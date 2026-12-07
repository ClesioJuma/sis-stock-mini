<?php
defined('BASEPATH') or exit('No direct script access allowed');

/**
 * Migration controller implementing status, threshold-guarded sync (409),
 * batch safe_catchup with MAINTENANCE_MODE (503), and clear_maintenance.
 */
class Migration extends CI_Controller
{
    const MAINTENANCE_FLAG_FILE = APPPATH . 'cache/MAINTENANCE_MODE';

    public function __construct()
    {
        parent::__construct();
        $prev_reporting = error_reporting(0);
        $this->load->database();
        error_reporting($prev_reporting);
        $this->load->library('migration');
        $this->load->library('migration_guard');
    }

    public function index()
    {
        $this->status();
    }

    public function status()
    {
        $db_version = $this->get_db_version();
        $disk_migrations = $this->migration_guard->scan_migrations(APPPATH . 'migrations');
        $disk_version = $this->migration_guard->max_version($disk_migrations);
        $batch_limit = $this->migration_guard->resolve_batch_limit(getenv('MIGRATION_BATCH_LIMIT'));
        $pending = max(0, $disk_version - $db_version);
        $maintenance = is_file(self::MAINTENANCE_FLAG_FILE);

        $list = array();
        foreach ($disk_migrations as $ver => $info) {
            $list[] = array(
                'version' => sprintf('%03d', $ver),
                'file' => $info['file'],
                'status' => $ver <= $db_version ? 'applied' : 'pending',
            );
        }

        $payload = array(
            'status' => 'ok',
            'app_version' => (string) $this->config->item('app_version'),
            'db_version' => $db_version,
            'disk_version' => $disk_version,
            'pending' => $pending,
            'batch_limit' => $batch_limit,
            'maintenance' => $maintenance,
            'migrations' => $list,
        );

        $this->respond(200, 'Estado das Migrações', $payload);
    }

    public function sync()
    {
        $db_version = $this->get_db_version();
        $disk_migrations = $this->migration_guard->scan_migrations(APPPATH . 'migrations');
        $disk_version = $this->migration_guard->max_version($disk_migrations);
        $batch_limit = $this->migration_guard->resolve_batch_limit(getenv('MIGRATION_BATCH_LIMIT'));

        $decision = $this->migration_guard->evaluate_sync($db_version, $disk_version, $batch_limit);

        if ($decision['action'] === 'rewind_pointer') {
            $this->set_db_version($disk_version);
            $this->respond(200, 'Sincronização de Migrações', array(
                'status' => 'ok',
                'action' => 'rewind_pointer',
                'db_version' => $disk_version,
                'disk_version' => $disk_version,
                'pending' => 0,
                'message' => "Ponteiro da BD ajustado de {$db_version} para {$disk_version}.",
            ));
            return;
        }

        if ($decision['action'] === 'up_to_date') {
            $this->clear_maintenance_flag();
            $this->respond(200, 'Sincronização de Migrações', array(
                'status' => 'ok',
                'action' => 'up_to_date',
                'db_version' => $db_version,
                'disk_version' => $disk_version,
                'pending' => 0,
                'message' => "Base de dados já actualizada na versão {$db_version}.",
            ));
            return;
        }

        if ($decision['action'] === 'blocked_threshold') {
            $pending = $decision['pending'];
            $this->respond(409, 'Sincronização Bloqueada por Limiar', array(
                'status' => 'blocked_threshold',
                'db_version' => $db_version,
                'disk_version' => $disk_version,
                'pending' => $pending,
                'batch_limit' => $batch_limit,
                'next_step' => 'migration/safe_catchup',
                'message' => "Existem {$pending} migrações pendentes (limiar automático: {$batch_limit}). Execute migration/safe_catchup em lotes.",
            ));
            return;
        }

        $result = $this->migration->version($disk_version);
        if ($result === false) {
            $this->respond(500, 'Erro na Migração', array(
                'status' => 'error',
                'db_version' => $this->get_db_version(),
                'disk_version' => $disk_version,
                'message' => $this->migration->error_string(),
            ));
            return;
        }

        $final_version = $this->get_db_version();
        $pending = max(0, $disk_version - $final_version);
        if ($pending === 0) {
            $this->clear_maintenance_flag();
        }
        $this->respond(200, 'Sincronização de Migrações', array(
            'status' => 'ok',
            'action' => 'migrated',
            'db_version' => $final_version,
            'disk_version' => $disk_version,
            'pending' => $pending,
            'message' => "Migrações aplicadas com sucesso até à versão {$final_version}.",
        ));
    }

    public function latest()
    {
        $this->sync();
    }

    public function safe_catchup($batch_size = null)
    {
        $size = $this->migration_guard->resolve_catchup_size($batch_size);
        $disk_migrations = $this->migration_guard->scan_migrations(APPPATH . 'migrations');
        $disk_version = $this->migration_guard->max_version($disk_migrations);
        $db_version = $this->get_db_version();

        if ($db_version >= $disk_version) {
            $this->clear_maintenance_flag();
            $this->respond(200, 'Catch-up Seguro Concluído', array(
                'status' => 'ok',
                'db_version' => $db_version,
                'disk_version' => $disk_version,
                'pending' => 0,
                'maintenance' => false,
                'message' => "Base de dados já actualizada na versão {$db_version}.",
            ));
            return;
        }

        $target = min($db_version + $size, $disk_version);
        $this->set_maintenance_flag(
            "Catch-up em curso: migrações {$db_version} -> {$target} de {$disk_version}."
        );

        $failed_error = null;
        for ($ver = $db_version + 1; $ver <= $target; $ver++) {
            try {
                $res = $this->migration->version($ver);
            } catch (\Throwable $e) {
                $res = false;
                $failed_error = get_class($e) . ': ' . $e->getMessage();
            }

            if ($res === false) {
                if ($failed_error === null) {
                    $failed_error = $this->migration->error_string();
                }
                break;
            }
        }

        $new_version = $this->get_db_version();
        $remaining = max(0, $disk_version - $new_version);

        if ($failed_error !== null) {
            $this->respond(500, 'Falha no Catch-up Seguro', array(
                'status' => 'error',
                'db_version' => $new_version,
                'disk_version' => $disk_version,
                'pending' => $remaining,
                'maintenance' => true,
                'message' => "Falha ao migrar (BD parada na versão {$new_version}): {$failed_error}. Modo de manutenção mantido.",
            ));
            return;
        }

        if ($remaining === 0) {
            $this->clear_maintenance_flag();
            $this->respond(200, 'Catch-up Seguro Concluído', array(
                'status' => 'ok',
                'db_version' => $new_version,
                'disk_version' => $disk_version,
                'pending' => 0,
                'maintenance' => false,
                'message' => "Catch-up concluído na versão {$new_version}. Modo de manutenção desactivado.",
            ));
            return;
        }

        $this->set_maintenance_flag(
            "Catch-up parcial concluído ({$new_version}/{$disk_version}). Restam {$remaining} migrações."
        );
        $this->respond(200, 'Catch-up Seguro (Lote Concluído)', array(
            'status' => 'partial',
            'db_version' => $new_version,
            'disk_version' => $disk_version,
            'pending' => $remaining,
            'maintenance' => true,
            'next_step' => "migration/safe_catchup/{$size}",
            'message' => "Lote aplicado até {$new_version}. Faltam {$remaining} migrações; execute migration/safe_catchup/{$size} novamente.",
        ));
    }

    public function clear_maintenance()
    {
        $this->clear_maintenance_flag();
        $this->respond(200, 'Manutenção Limpa', array(
            'status' => 'ok',
            'maintenance' => false,
            'message' => 'Modo de manutenção desactivado.',
        ));
    }

    private function get_db_version()
    {
        if (!isset($this->db) || empty($this->db->conn_id)) {
            return 0;
        }
        // Reset CI3's cached table list so migrations created earlier in the same request are detected.
        unset($this->db->data_cache['table_names']);
        if (!$this->db->table_exists('migrations')) {
            return 0;
        }
        $row = $this->db->select('version')->get('migrations')->row_array();
        return isset($row['version']) ? (int) $row['version'] : 0;
    }

    private function set_db_version($version)
    {
        if (!isset($this->db) || empty($this->db->conn_id) || !$this->db->table_exists('migrations')) {
            return;
        }
        $this->db->update('migrations', array('version' => (int) $version));
    }

    private function set_maintenance_flag($message)
    {
        $dir = dirname(self::MAINTENANCE_FLAG_FILE);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        @file_put_contents(self::MAINTENANCE_FLAG_FILE, (string) $message);
    }

    private function clear_maintenance_flag()
    {
        if (is_file(self::MAINTENANCE_FLAG_FILE)) {
            @unlink(self::MAINTENANCE_FLAG_FILE);
        }
    }

    private function respond($http_code, $title, array $payload)
    {
        if (is_cli()) {
            echo json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;
            if ((int) $http_code >= 400) {
                exit(1);
            }
            return;
        }

        $accept = isset($_SERVER['HTTP_ACCEPT']) ? (string) $_SERVER['HTTP_ACCEPT'] : '';
        $wants_json = strpos($accept, 'application/json') !== false
            || $this->input->get('format') === 'json'
            || strpos($accept, 'text/html') === false;

        if ($wants_json) {
            $this->output
                ->set_status_header((int) $http_code)
                ->set_content_type('application/json', 'utf-8')
                ->set_output(json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            return;
        }

        $this->output->set_status_header((int) $http_code);
        $this->output->set_content_type('text/html', 'utf-8');
        $json = htmlspecialchars(json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), ENT_QUOTES, 'UTF-8');
        $safe_title = htmlspecialchars($title, ENT_QUOTES, 'UTF-8');
        $html = '<!DOCTYPE html><html lang="pt"><head><meta charset="utf-8">'
            . '<title>' . $safe_title . '</title>'
            . '<link rel="stylesheet" href="' . base_url('assets/vendor/bootstrap/css/bootstrap.min.css') . '">'
            . '</head><body class="container" style="margin-top:30px;">'
            . '<h2>' . $safe_title . ' <small>(HTTP ' . (int) $http_code . ')</small></h2>'
            . '<pre>' . $json . '</pre>'
            . '<p><a class="btn btn-default" href="' . site_url('/') . '">Voltar ao Stock</a> '
            . '<a class="btn btn-info" href="' . site_url('migration/status') . '">Status</a> '
            . '<a class="btn btn-warning" href="' . site_url('migration/safe_catchup') . '">Catch-up Seguro</a> '
            . '<a class="btn btn-success" href="' . site_url('migration/clear_maintenance') . '">Limpar Manutenção</a></p>'
            . '</body></html>';
        $this->output->set_output($html);
    }
}
