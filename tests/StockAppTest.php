<?php

if (!defined('BASEPATH')) {
    define('BASEPATH', dirname(__DIR__) . '/system/');
}
if (!defined('APPPATH')) {
    define('APPPATH', dirname(__DIR__) . '/application/');
}

require_once APPPATH . 'libraries/Migration_guard.php';

use PHPUnit\Framework\TestCase;

/**
 * Unit and contract tests for sis-stock-mini (PHP 7.0 compatible, no DB required).
 */
class StockAppTest extends TestCase
{
    /** @var Migration_guard */
    private $guard;

    /** @var string */
    private $tmpDir;

    protected function setUp()
    {
        parent::setUp();
        $this->guard = new Migration_guard();
        $this->tmpDir = sys_get_temp_dir() . '/sis_stock_mini_test_' . uniqid();
        mkdir($this->tmpDir, 0775, true);
    }

    protected function tearDown()
    {
        $this->remove_dir($this->tmpDir);
        parent::tearDown();
    }

    private function remove_dir($dir)
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $item;
            if (is_dir($path)) {
                $this->remove_dir($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }

    public function test_scans_active_and_sample_migrations_correctly()
    {
        $active = $this->guard->scan_migrations(APPPATH . 'migrations');
        $this->assertCount(1, $active);
        $this->assertSame(1, $this->guard->max_version($active));
        $this->assertSame('001_create_stock_items.php', $active[1]['file']);

        $samples = $this->guard->scan_migrations(APPPATH . 'migrations/samples');
        $this->assertCount(4, $samples);
        $this->assertSame(5, $this->guard->max_version($samples));
    }

    public function test_sync_decision_blocks_above_batch_limit()
    {
        $limit = $this->guard->resolve_batch_limit('3');
        $this->assertSame(3, $limit);

        $ok = $this->guard->evaluate_sync(1, 4, $limit);
        $this->assertTrue($ok['allowed']);
        $this->assertSame('migrate', $ok['action']);
        $this->assertSame(3, $ok['pending']);

        $blocked = $this->guard->evaluate_sync(1, 5, $limit);
        $this->assertFalse($blocked['allowed']);
        $this->assertSame('blocked_threshold', $blocked['action']);
        $this->assertSame(4, $blocked['pending']);
    }

    public function test_sync_decision_handles_up_to_date_and_branch_rewind()
    {
        $upToDate = $this->guard->evaluate_sync(2, 2, 3);
        $this->assertSame('up_to_date', $upToDate['action']);
        $this->assertTrue($upToDate['allowed']);

        $rewind = $this->guard->evaluate_sync(4, 2, 3);
        $this->assertSame('rewind_pointer', $rewind['action']);
        $this->assertTrue($rewind['allowed']);
    }

    public function test_catchup_size_defaults_and_clamps()
    {
        $this->assertSame(2, $this->guard->resolve_catchup_size(null));
        $this->assertSame(2, $this->guard->resolve_catchup_size('invalid'));
        $this->assertSame(4, $this->guard->resolve_catchup_size('4'));
        $this->assertSame(50, $this->guard->resolve_catchup_size('200'));
    }

    public function test_health_override_precedence_and_flags()
    {
        $this->assertNull($this->guard->check_health_override($this->tmpDir, '0'));

        file_put_contents($this->tmpDir . '/MAINTENANCE_MODE', 'Em catch-up');
        $maint = $this->guard->check_health_override($this->tmpDir, '0');
        $this->assertSame(503, $maint['http_code']);
        $this->assertSame('maintenance', $maint['status']);

        $envFail = $this->guard->check_health_override($this->tmpDir, '1');
        $this->assertSame(500, $envFail['http_code']);
        $this->assertSame('unhealthy', $envFail['status']);

        @unlink($this->tmpDir . '/MAINTENANCE_MODE');
        file_put_contents($this->tmpDir . '/FORCE_UNHEALTHY', '1');
        $fileFail = $this->guard->check_health_override($this->tmpDir, '0');
        $this->assertSame(500, $fileFail['http_code']);
        $this->assertSame('unhealthy', $fileFail['status']);
    }

    public function test_required_project_assets_and_deploy_files_exist()
    {
        $root = dirname(__DIR__);
        $required = array(
            'system/core/CodeIgniter.php',
            'assets/vendor/bootstrap/css/bootstrap.min.css',
            'assets/vendor/bootstrap/js/bootstrap.min.js',
            'assets/vendor/jquery/jquery.min.js',
            'Dockerfile',
            'docker/entrypoint.sh',
            'docker/vhost.conf',
            'docker-compose.yml',
            'deploy/docker-compose.deploy.yml',
            'deploy/instalacoes.yml',
            'deploy/agent.sh',
            '.github/workflows/ci-publish.yml',
        );

        foreach ($required as $relPath) {
            $this->assertFileExists($root . '/' . $relPath, $relPath);
        }
    }

    public function test_stock_model_detects_ready_table_via_ci_superobject_db()
    {
        if (!function_exists('log_message')) {
            eval('function log_message($level, $message) {}');
        }
        if (!class_exists('CI_Model', false)) {
            require_once BASEPATH . 'core/Model.php';
        }
        if (!function_exists('get_instance')) {
            eval('
                class SisStockMiniTestFakeLoader {
                    public function database() {}
                }
                class SisStockMiniTestFakeDb {
                    public $conn_id = true;
                    public function table_exists($name) { return $name === "stock_items"; }
                }
                class SisStockMiniTestFakeController {
                    public $db;
                    public $load;
                    public function __construct() {
                        $this->db = new SisStockMiniTestFakeDb();
                        $this->load = new SisStockMiniTestFakeLoader();
                    }
                }
                function &get_instance() {
                    static $instance = null;
                    if ($instance === null) {
                        $instance = new SisStockMiniTestFakeController();
                    }
                    return $instance;
                }
            ');
        }

        require_once APPPATH . 'models/M_stock_item.php';
        $model = new M_stock_item();
        $this->assertTrue(
            $model->table_ready(),
            'M_stock_item::table_ready() must not fail due to isset($this->db) on CI_Model::__get()'
        );

        $invalidDate = $model->validate_payload(array(
            'medicine_name' => 'Paracetamol 500mg',
            'batch_code' => 'LOTE-SYN-010',
            'quantity' => '10',
            'expiry_date' => '2026-02-31',
        ));
        $this->assertFalse($invalidDate['valid']);

        $validDate = $model->validate_payload(array(
            'medicine_name' => 'Paracetamol 500mg',
            'batch_code' => 'LOTE-SYN-010',
            'quantity' => '10',
            'expiry_date' => '2026-12-31',
        ));
        $this->assertTrue($validDate['valid']);
        $this->assertSame('2026-12-31', $validDate['data']['expiry_date']);
    }
}
