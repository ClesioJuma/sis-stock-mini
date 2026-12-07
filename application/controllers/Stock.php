<?php
defined('BASEPATH') or exit('No direct script access allowed');

/**
 * Main controller for synthetic medicine batch control.
 */
class Stock extends CI_Controller
{
    public function __construct()
    {
        parent::__construct();
        $prev_reporting = error_reporting(0);
        $this->load->database();
        error_reporting($prev_reporting);
        $this->load->library('migration_guard');
        $this->load->model('M_stock_item');
    }

    public function index()
    {
        $table_ready = $this->M_stock_item->table_ready();
        $items = $table_ready ? $this->M_stock_item->list_all() : array();
        $optional_columns = $table_ready ? $this->M_stock_item->available_optional_columns() : array();

        $db_version = 0;
        if (isset($this->db) && !empty($this->db->conn_id) && $this->db->table_exists('migrations')) {
            $row = $this->db->select('version')->get('migrations')->row_array();
            $db_version = isset($row['version']) ? (int) $row['version'] : 0;
        }
        $disk_version = $this->migration_guard->max_version(
            $this->migration_guard->scan_migrations(APPPATH . 'migrations')
        );

        $data = array(
            'app_version' => (string) $this->config->item('app_version'),
            'db_version' => $db_version,
            'disk_version' => $disk_version,
            'table_ready' => $table_ready,
            'optional_columns' => $optional_columns,
            'items' => $items,
            'msg' => (string) $this->input->get('msg'),
            'err' => (string) $this->input->get('err'),
        );

        $this->load->view('stock_list', $data);
    }

    public function create()
    {
        if (strtoupper($this->input->method()) !== 'POST') {
            $this->output->set_status_header(405)->set_output('Method Not Allowed');
            return;
        }

        $validation = $this->M_stock_item->validate_payload($this->input->post());
        if (!$validation['valid']) {
            redirect('/?err=' . urlencode(implode(' ', $validation['errors'])));
            return;
        }

        if (!$this->M_stock_item->create($validation['data'])) {
            redirect('/?err=' . urlencode('Não foi possível gravar o lote. Verifique se as migrações foram aplicadas.'));
            return;
        }

        redirect('/?msg=' . urlencode('Lote registado com sucesso.'));
    }

    public function adjust($id = 0)
    {
        if (strtoupper($this->input->method()) !== 'POST') {
            $this->output->set_status_header(405)->set_output('Method Not Allowed');
            return;
        }

        $delta = (int) $this->input->post('delta');
        if (!$this->M_stock_item->adjust_quantity((int) $id, $delta)) {
            redirect('/?err=' . urlencode('Não foi possível ajustar a quantidade.'));
            return;
        }

        redirect('/?msg=' . urlencode('Quantidade actualizada.'));
    }
}
