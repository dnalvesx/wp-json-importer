<?php
declare(strict_types=1);

namespace Ftd\ImportadorObras\Admin;

class AdminPage
{
    public function registerHooks(): void
    {
        add_action('admin_menu', [$this, 'addMenuPage']);
        add_action('admin_enqueue_scripts', [$this, 'enqueueScripts']);
    }

    public function addMenuPage(): void
    {
        add_menu_page(
            'Importador FTD',
            'Importador FTD',
            'manage_options',
            'ftd-importador',
            [$this, 'renderPage'],
            'dashicons-upload',
            80
        );
    }

    public function enqueueScripts(string $hook): void
    {
        if ($hook !== 'toplevel_page_ftd-importador') {
            return;
        }

        $assetsDir = plugin_dir_url(dirname(__DIR__)) . 'src/Admin/assets/';
        $version   = '3.0.0';

        wp_enqueue_style(
            'ftd-admin-style',
            $assetsDir . 'admin-style.css',
            [],
            $version
        );

        wp_enqueue_script(
            'ftd-admin-import',
            $assetsDir . 'admin-import.js',
            [],
            $version,
            true
        );

        wp_localize_script('ftd-admin-import', 'ftdImporter', [
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonce'   => wp_create_nonce('ftd_upload_json'),
        ]);
    }

    public function renderPage(): void
    {
        $viewPath = __DIR__ . '/views/main-page.php';
        
        if (!file_exists($viewPath)) {
            echo '<div class="notice notice-error"><p>Erro crítico: View não encontrada em <code>' . esc_html($viewPath) . '</code>.</p></div>';
            return;
        }

        require $viewPath;
    }
}