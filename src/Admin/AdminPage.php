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

        $assetsUrl  = plugin_dir_url(dirname(__DIR__)) . 'src/Admin/assets/';
        $assetsPath = plugin_dir_path(dirname(__DIR__)) . 'src/Admin/assets/';

        // Use filemtime for cache-busting; fall back to plugin version
        // when the file is missing (defensive — should never happen in prod).
        $cssFile = $assetsPath . 'admin-style.css';
        $jsFile  = $assetsPath . 'admin-import.js';

        $cssVer = file_exists($cssFile) ? (string) filemtime($cssFile) : '3.0.0';
        $jsVer  = file_exists($jsFile)  ? (string) filemtime($jsFile)  : '3.0.0';

        wp_enqueue_style(
            'ftd-admin-style',
            $assetsUrl . 'admin-style.css',
            [],
            $cssVer
        );

        wp_enqueue_script(
            'ftd-admin-import',
            $assetsUrl . 'admin-import.js',
            [],
            $jsVer,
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