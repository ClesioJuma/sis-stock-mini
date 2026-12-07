<?php
defined('BASEPATH') or exit('No direct script access allowed');

$route['default_controller'] = 'stock';
$route['404_override'] = '';
$route['translate_uri_dashes'] = false;

$route['health'] = 'health/index';
$route['stock/create'] = 'stock/create';
$route['stock/adjust/(:num)'] = 'stock/adjust/$1';

$route['migration'] = 'migration/status';
$route['migration/status'] = 'migration/status';
$route['migration/sync'] = 'migration/sync';
$route['migration/latest'] = 'migration/sync';
$route['migration/safe_catchup'] = 'migration/safe_catchup';
$route['migration/safe_catchup/(:num)'] = 'migration/safe_catchup/$1';
$route['migration/clear_maintenance'] = 'migration/clear_maintenance';
