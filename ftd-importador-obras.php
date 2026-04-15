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
