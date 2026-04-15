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
        // Futuro: Enfileiramento de JS para o AJAX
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