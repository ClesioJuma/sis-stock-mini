<?php
defined('BASEPATH') or exit('No direct script access allowed');

/**
 * Pure helper for sequential migration inspection, batch-limit checks,
 * and health/maintenance flag evaluation.
 */
class Migration_guard
{
    const DEFAULT_BATCH_LIMIT = 3;
    const DEFAULT_CATCHUP_SIZE = 2;

    /**
     * Scans a directory for CI3 sequential migration files (NNN_*.php).
     *
     * @param string $dir
     * @return array<int, array<string, mixed>>
     */
    public function scan_migrations($dir)
    {
        $migrations = array();
        if (!is_dir($dir)) {
            return $migrations;
        }

        $files = glob(rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . '*.php');
        if (!is_array($files)) {
            return $migrations;
        }

        foreach ($files as $path) {
            $base = basename($path);
            if (preg_match('/^(\d+)_(.+)\.php$/', $base, $matches)) {
                $version = (int) $matches[1];
                if ($version > 0) {
                    $migrations[$version] = array(
                        'version' => $version,
                        'name' => $matches[2],
                        'file' => $base,
                        'path' => $path,
                    );
                }
            }
        }

        ksort($migrations);
        return $migrations;
    }

    /**
     * @param array<int, array<string, mixed>> $migrations
     * @return int
     */
    public function max_version(array $migrations)
    {
        if (empty($migrations)) {
            return 0;
        }
        $keys = array_keys($migrations);
        return (int) max($keys);
    }

    /**
     * @param mixed $env_limit
     * @return int
     */
    public function resolve_batch_limit($env_limit = null)
    {
        if ($env_limit !== null && $env_limit !== false && is_numeric($env_limit) && (int) $env_limit > 0) {
            return (int) $env_limit;
        }
        return self::DEFAULT_BATCH_LIMIT;
    }

    /**
     * @param mixed $batch_size
     * @return int
     */
    public function resolve_catchup_size($batch_size = null)
    {
        if ($batch_size !== null && is_numeric($batch_size) && (int) $batch_size > 0) {
            return min(50, (int) $batch_size);
        }
        return self::DEFAULT_CATCHUP_SIZE;
    }

    /**
     * Evaluates whether /migration/sync can proceed automatically.
     *
     * @param int $db_version
     * @param int $disk_version
     * @param int $batch_limit
     * @return array<string, mixed>
     */
    public function evaluate_sync($db_version, $disk_version, $batch_limit)
    {
        $db_version = (int) $db_version;
        $disk_version = (int) $disk_version;
        $batch_limit = max(1, (int) $batch_limit);

        if ($db_version > $disk_version) {
            return array(
                'action' => 'rewind_pointer',
                'pending' => 0,
                'allowed' => true,
            );
        }

        $pending = max(0, $disk_version - $db_version);
        if ($pending === 0) {
            return array(
                'action' => 'up_to_date',
                'pending' => 0,
                'allowed' => true,
            );
        }

        if ($pending > $batch_limit) {
            return array(
                'action' => 'blocked_threshold',
                'pending' => $pending,
                'allowed' => false,
            );
        }

        return array(
            'action' => 'migrate',
            'pending' => $pending,
            'allowed' => true,
        );
    }

    /**
     * Evaluates non-DB health overrides (simulated failure or maintenance mode).
     *
     * @param string $cache_dir
     * @param mixed  $simulate_env
     * @return array<string, mixed>|null
     */
    public function check_health_override($cache_dir, $simulate_env = null)
    {
        $cache_dir = rtrim($cache_dir, '/\\') . DIRECTORY_SEPARATOR;

        if (is_file($cache_dir . 'FORCE_UNHEALTHY') || (string) $simulate_env === '1') {
            return array(
                'http_code' => 500,
                'status' => 'unhealthy',
            );
        }

        if (is_file($cache_dir . 'MAINTENANCE_MODE')) {
            return array(
                'http_code' => 503,
                'status' => 'maintenance',
            );
        }

        return null;
    }
}
