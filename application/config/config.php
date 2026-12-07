<?php
defined('BASEPATH') or exit('No direct script access allowed');

$app_base_url = getenv('APP_BASE_URL');
if ($app_base_url !== false && trim($app_base_url) !== '') {
    $config['base_url'] = rtrim(trim($app_base_url), '/') . '/';
} else {
    $is_https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
    $protocol = $is_https ? 'https://' : 'http://';
    $host = isset($_SERVER['HTTP_HOST']) && $_SERVER['HTTP_HOST'] !== '' ? $_SERVER['HTTP_HOST'] : 'localhost';
    $script = isset($_SERVER['SCRIPT_NAME']) ? $_SERVER['SCRIPT_NAME'] : '/index.php';
    $base_path = str_replace(basename($script), '', $script);
    $config['base_url'] = $protocol . $host . $base_path;
}

$config['index_page'] = '';
$config['uri_protocol'] = 'REQUEST_URI';
$config['url_suffix'] = '';
$config['language'] = 'english';
$config['charset'] = 'UTF-8';
$config['enable_hooks'] = true;
$config['subclass_prefix'] = 'MY_';
$config['composer_autoload'] = false;
$config['permitted_uri_chars'] = 'a-z 0-9~%.:_\-';
$config['allow_get_array'] = true;
$config['enable_query_strings'] = false;
$config['controller_trigger'] = 'c';
$config['function_trigger'] = 'm';
$config['directory_trigger'] = 'd';
$config['log_threshold'] = 1;
$config['log_path'] = '';
$config['log_file_extension'] = '';
$config['log_file_permissions'] = 0644;
$config['log_date_format'] = 'Y-m-d H:i:s';
$config['error_views_path'] = '';
$config['cache_path'] = '';
$config['cache_query_string'] = false;

$app_key = getenv('APP_KEY');
$config['encryption_key'] = ($app_key !== false && $app_key !== '') ? $app_key : 'sis-stock-mini-dev-key';

$config['sess_driver'] = 'files';
$config['sess_cookie_name'] = 'sis_stock_session';
$config['sess_expiration'] = 7200;
$config['sess_save_path'] = sys_get_temp_dir();
$config['sess_match_ip'] = false;
$config['sess_time_to_update'] = 300;
$config['sess_regenerate_destroy'] = false;
$config['cookie_prefix'] = '';
$config['cookie_domain'] = '';
$config['cookie_path'] = '/';
$config['cookie_secure'] = false;
$config['cookie_httponly'] = true;
$config['standardize_newlines'] = false;
$config['global_xss_filtering'] = false;
$config['csrf_protection'] = false;
$config['csrf_token_name'] = 'csrf_test_name';
$config['csrf_cookie_name'] = 'csrf_cookie_name';
$config['csrf_expire'] = 7200;
$config['csrf_regenerate'] = true;
$config['csrf_exclude_uris'] = array();
$config['compress_output'] = false;
$config['time_reference'] = 'Africa/Maputo';
$config['rewrite_short_tags'] = false;
$config['proxy_ips'] = '';

$app_version = getenv('APP_VERSION');
$config['app_version'] = ($app_version !== false && trim($app_version) !== '') ? trim($app_version) : 'dev';
