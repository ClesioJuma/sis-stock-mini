<?php
defined('BASEPATH') or exit('No direct script access allowed');

$hook['post_controller_constructor'] = array(
    'class' => 'Maintenance_hook',
    'function' => 'enforce',
    'filename' => 'Maintenance_hook.php',
    'filepath' => 'hooks',
);
