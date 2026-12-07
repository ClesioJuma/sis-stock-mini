<?php
defined('BASEPATH') or exit('No direct script access allowed');

/**
 * Returns HTTP 503 for user-facing routes while MAINTENANCE_MODE is active,
 * keeping /health and /migration/* accessible for monitoring and catch-up.
 */
class Maintenance_hook
{
    public function enforce()
    {
        if (is_cli()) {
            return;
        }

        $flag_file = APPPATH . 'cache/MAINTENANCE_MODE';
        if (!is_file($flag_file)) {
            return;
        }

        $ci = &get_instance();
        $controller = strtolower((string) $ci->router->fetch_class());
        if (in_array($controller, array('health', 'migration'), true)) {
            return;
        }

        $message = trim((string) @file_get_contents($flag_file));
        if ($message === '') {
            $message = 'Sistema em manutenção programada para actualização da base de dados.';
        }

        header('HTTP/1.1 503 Service Unavailable', true, 503);
        header('Retry-After: 30');
        header('Content-Type: text/html; charset=UTF-8');
        echo '<!DOCTYPE html><html lang="pt"><head><meta charset="utf-8">'
            . '<title>Manutenção — SIS Stock Mini</title></head><body style="font-family:sans-serif;margin:40px;">'
            . '<h1>503 — Sistema em Manutenção</h1>'
            . '<p>' . htmlspecialchars($message, ENT_QUOTES, 'UTF-8') . '</p>'
            . '<p><a href="/health">Verificar /health</a> | <a href="/migration/status">Estado das migrações</a></p>'
            . '</body></html>';
        exit(0);
    }
}
