<?php
/**
 * Plugin Name: MySQL8
 * Plugin URI: https://github.com/virtuosoft-dev/hcpp-mysql8
 * Description: Run MySQL 8 side-by-side with MariaDB on HestiaCP.
 * Version: 1.1.0
 * Author: Virtuosoft (Stephen J. Carnam)
 */

// Register the install and uninstall scripts
global $hcpp;
require_once dirname(__FILE__) . '/mysql8.php';

$hcpp->register_install_script(dirname(__FILE__) . '/install');
$hcpp->register_plugin(Mysql8::class);
