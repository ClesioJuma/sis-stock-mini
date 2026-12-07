<?php
defined('BASEPATH') or exit('No direct script access allowed');

/**
 * Stock items model with automatic detection of additive migration columns.
 */
class M_stock_item extends CI_Model
{
    const TABLE = 'stock_items';

    private $optional_columns = array(
        'expiry_date',
        'min_stock',
        'location_note',
        'supplier_code',
    );

    public function __construct()
    {
        parent::__construct();
        $ci = function_exists('get_instance') ? get_instance() : null;
        if (is_object($ci) && !isset($ci->db)) {
            $prev_reporting = error_reporting(0);
            $this->load->database();
            error_reporting($prev_reporting);
        }
    }

    /**
     * Resolves the CI database object safely without relying on isset($this->db)
     * on CI_Model (which uses __get without __isset).
     *
     * @return object|null
     */
    private function db_conn()
    {
        $ci = function_exists('get_instance') ? get_instance() : null;
        if (is_object($ci) && isset($ci->db) && is_object($ci->db)) {
            return $ci->db;
        }
        $db = $this->db;
        return is_object($db) ? $db : null;
    }

    /**
     * @return bool
     */
    public function table_ready()
    {
        $db = $this->db_conn();
        if (!is_object($db) || empty($db->conn_id)) {
            return false;
        }
        return (bool) $db->table_exists(self::TABLE);
    }

    /**
     * Returns optional columns present in the current schema (added by 002..005).
     *
     * @return array<int, string>
     */
    public function available_optional_columns()
    {
        if (!$this->table_ready()) {
            return array();
        }

        $db = $this->db_conn();
        $present = array();
        foreach ($this->optional_columns as $col) {
            if ($db->field_exists($col, self::TABLE)) {
                $present[] = $col;
            }
        }
        return $present;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function list_all()
    {
        if (!$this->table_ready()) {
            return array();
        }

        $db = $this->db_conn();
        $query = $db->order_by('id', 'DESC')->get(self::TABLE);
        if (!$query) {
            return array();
        }
        return $query->result_array();
    }

    /**
     * Validates synthetic batch input on the server side.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed> ['valid' => bool, 'errors' => string[], 'data' => array]
     */
    public function validate_payload(array $input)
    {
        $errors = array();
        $medicine = isset($input['medicine_name']) ? trim((string) $input['medicine_name']) : '';
        $batch = isset($input['batch_code']) ? trim((string) $input['batch_code']) : '';
        $unit = isset($input['unit']) ? trim((string) $input['unit']) : 'Caixa';
        $qty_raw = isset($input['quantity']) ? trim((string) $input['quantity']) : '';

        if ($medicine === '' || mb_strlen($medicine, 'UTF-8') > 120) {
            $errors[] = 'O nome do medicamento é obrigatório (máx. 120 caracteres).';
        }
        if ($batch === '' || mb_strlen($batch, 'UTF-8') > 50) {
            $errors[] = 'O código do lote é obrigatório (máx. 50 caracteres).';
        }
        if ($qty_raw === '' || !preg_match('/^\d+$/', $qty_raw)) {
            $errors[] = 'A quantidade deve ser um número inteiro maior ou igual a 0.';
        }
        if ($unit === '' || mb_strlen($unit, 'UTF-8') > 30) {
            $unit = 'Caixa';
        }

        $data = array(
            'medicine_name' => $medicine,
            'batch_code' => $batch,
            'quantity' => (int) $qty_raw,
            'unit' => $unit,
        );

        if (isset($input['expiry_date']) && trim((string) $input['expiry_date']) !== '') {
            $exp = trim((string) $input['expiry_date']);
            if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $exp, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
                $errors[] = 'A data de validade deve ser uma data válida no formato AAAA-MM-DD.';
            } else {
                $data['expiry_date'] = $exp;
            }
        }
        if (isset($input['min_stock']) && trim((string) $input['min_stock']) !== '') {
            $min_raw = trim((string) $input['min_stock']);
            if (!preg_match('/^\d+$/', $min_raw)) {
                $errors[] = 'O stock mínimo deve ser um inteiro >= 0.';
            } else {
                $data['min_stock'] = (int) $min_raw;
            }
        }
        if (isset($input['location_note']) && trim((string) $input['location_note']) !== '') {
            $data['location_note'] = mb_substr(trim((string) $input['location_note']), 0, 120, 'UTF-8');
        }
        if (isset($input['supplier_code']) && trim((string) $input['supplier_code']) !== '') {
            $data['supplier_code'] = mb_substr(trim((string) $input['supplier_code']), 0, 40, 'UTF-8');
        }

        return array(
            'valid' => empty($errors),
            'errors' => $errors,
            'data' => $data,
        );
    }

    /**
     * @param array<string, mixed> $data
     * @return bool
     */
    public function create(array $data)
    {
        if (!$this->table_ready()) {
            return false;
        }

        $available = $this->available_optional_columns();
        $row = array(
            'medicine_name' => $data['medicine_name'],
            'batch_code' => $data['batch_code'],
            'quantity' => (int) $data['quantity'],
            'unit' => $data['unit'],
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        );

        foreach ($available as $col) {
            if (array_key_exists($col, $data)) {
                $row[$col] = $data[$col];
            }
        }

        $db = $this->db_conn();
        return (bool) $db->insert(self::TABLE, $row);
    }

    /**
     * @param int $id
     * @param int $delta
     * @return bool
     */
    public function adjust_quantity($id, $delta)
    {
        if (!$this->table_ready()) {
            return false;
        }

        $id = (int) $id;
        $delta = (int) $delta;
        if ($id <= 0 || !in_array($delta, array(-1, 1), true)) {
            return false;
        }

        $db = $this->db_conn();
        $query = $db->get_where(self::TABLE, array('id' => $id));
        if (!$query || $query->num_rows() === 0) {
            return false;
        }

        $row = $query->row_array();
        $next_qty = max(0, ((int) $row['quantity']) + $delta);

        return (bool) $db
            ->where('id', $id)
            ->update(self::TABLE, array(
                'quantity' => $next_qty,
                'updated_at' => date('Y-m-d H:i:s'),
            ));
    }
}
