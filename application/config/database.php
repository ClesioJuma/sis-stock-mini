<?php
defined('BASEPATH') or exit('No direct script access allowed');

$active_group = 'default';
$query_builder = true;

$db_socket = getenv('DB_SOCKET');
$db_host = getenv('DB_HOST');
$db_port = getenv('DB_PORT');
$db_user = getenv('DB_USERNAME');
$db_pass = getenv('DB_PASSWORD');
$db_name = getenv('DB_DATABASE');

$hostname = ($db_socket !== false && trim($db_socket) !== '')
    ? trim($db_socket)
    : (($db_host !== false && trim($db_host) !== '') ? trim($db_host) : 'db');

$db['default'] = array(
    'dsn' => '',
    'hostname' => $hostname,
    'username' => ($db_user !== false && $db_user !== '') ? $db_user : 'sis_stock',
    'password' => ($db_pass !== false) ? $db_pass : '',
    'port' => ($db_port !== false && is_numeric($db_port)) ? (int) $db_port : 3306,
    'database' => ($db_name !== false && $db_name !== '') ? $db_name : 'sis_stock_mini',
    'dbdriver' => 'mysqli',
    'dbprefix' => '',
    'pconnect' => false,
    'db_debug' => false,
    'cache_on' => false,
    'cachedir' => '',
    'char_set' => 'utf8mb4',
    'dbcollat' => 'utf8mb4_unicode_ci',
    'swap_pre' => '',
    'encrypt' => false,
    'compress' => false,
    'stricton' => false,
    'failover' => array(),
    'save_queries' => true,
);
