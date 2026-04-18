<?php
/**
 * Plugin Name: WP JSON Importer
 * Description: Visual JSON importer with dynamic field mapping for CPTs and ACF.
 * Version: 3.5.1
 * Author: Engineering Team
 */

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

// PHP version guard — must run before autoloader to avoid parse errors on older PHP
register_activation_hook(__FILE__, static function (): void {
    if (version_compare(PHP_VERSION, '8.0', '<')) {
        deactivate_plugins(plugin_basename(__FILE__));
        wp_die(
            'WP JSON Importer requires PHP 8.0 ou superior. ' .
            'Versão detectada: ' . PHP_VERSION,
            'Requisito não atendido',
            ['back_link' => true]
        );
    }
});

require_once __DIR__ . '/src/Autoloader.php';

use WpJsonImporter\Autoloader;
use WpJsonImporter\Admin\AdminPage;
use WpJsonImporter\Importer\AjaxHandler;
use WpJsonImporter\Queue\QueueWorker;

$autoloader = new Autoloader();
$autoloader->register();
$autoloader->addNamespace('WpJsonImporter', __DIR__ . '/src');

add_action('plugins_loaded', function () {
    (new AdminPage())->registerHooks();
    (new AjaxHandler())->registerHooks();
    (new QueueWorker())->registerHooks();
});
