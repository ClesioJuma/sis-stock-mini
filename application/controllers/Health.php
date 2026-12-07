<?php
defined('BASEPATH') or exit('No direct script access allowed');

/**
 * Health check endpoint verifying PHP runtime, maintenance/failure flags,
 * MySQL connectivity, and schema version.
 */
class Health extends CI_Controller
{
    public function __construct()
    {
        parent::__construct();
        $this->load->library('migration_guard');
    }

    public function index()
    {
        $version = (string) $this->config->item('app_version');

        $override = $this->migration_guard->check_health_override(
            APPPATH . 'cache',
            getenv('SIMULATE_HEALTH_FAIL')
        );

        if ($override !== null) {
            $this->json_response($override['http_code'], array(
                'status' => $override['status'],
                'app' => 'sis-stock-mini',
                'version' => $version,
            ));
            return;
        }

        $prev_reporting = error_reporting(0);
        $this->load->database();
        error_reporting($prev_reporting);

        if (!isset($this->db) || empty($this->db->conn_id)) {
            $this->json_response(500, array(
                'status' => 'db_error',
                'app' => 'sis-stock-mini',
                'version' => $version,
            ));
            return;
        }

        $ping = @$this->db->query('SELECT 1 AS ok');
        if (!$ping) {
            $this->json_response(500, array(
                'status' => 'db_error',
                'app' => 'sis-stock-mini',
                'version' => $version,
            ));
            return;
        }

        $db_version = 0;
        if ($this->db->table_exists('migrations')) {
            $row = $this->db->select('version')->get('migrations')->row_array();
            $db_version = isset($row['version']) ? (int) $row['version'] : 0;
        }

        $disk_migrations = $this->migration_guard->scan_migrations(APPPATH . 'migrations');
        $disk_version = $this->migration_guard->max_version($disk_migrations);

        $this->json_response(200, array(
            'status' => 'ok',
            'app' => 'sis-stock-mini',
            'version' => $version,
            'db_version' => $db_version,
            'disk_version' => $disk_version,
        ));
    }

    private function json_response($http_code, array $payload)
    {
        $this->output
            ->set_status_header((int) $http_code)
            ->set_content_type('application/json', 'utf-8')
            ->set_output(json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
}
