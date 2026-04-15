<?php
/**
 * Plugin Name: FTD Importador Dinâmico (Enterprise)
 * Description: Importador visual JSON com mapeamento dinâmico de CPTs e ACF.
 * Version: 3.0.0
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
            'FTD Importador Dinâmico requer PHP 8.0 ou superior. ' .
            'Versão detectada: ' . PHP_VERSION,
            'Requisito não atendido',
            ['back_link' => true]
        );
    }
});

require_once __DIR__ . '/src/Autoloader.php';

use Ftd\ImportadorObras\Autoloader;
use Ftd\ImportadorObras\Admin\AdminPage;
use Ftd\ImportadorObras\Importer\AjaxHandler;
use Ftd\ImportadorObras\Queue\QueueWorker;

$autoloader = new Autoloader();
$autoloader->register();
$autoloader->addNamespace('Ftd\\ImportadorObras', __DIR__ . '/src');

add_action('plugins_loaded', function () {
    (new AdminPage())->registerHooks();
    (new AjaxHandler())->registerHooks();
    (new QueueWorker())->registerHooks();
});
