const fs = require('fs');
const path = require('path');

// --- SETUP FTD Importador Obras ---
// DATA: 15/04/2026
// PROJETO: Importador visual JSON com mapeamento dinâmico de CPTs e ACF.

const PLUGIN_SLUG = 'ftd-importador-obras';
const ROOT_DIR = path.resolve(PLUGIN_SLUG);

console.log(`>>> Gerando Estrutura de Engenharia para: ${PLUGIN_SLUG}`);

const files = {
  // 1. Plugin Main File
  'ftd-importador-obras.php': `<?php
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

use Ftd\\ImportadorObras\\Autoloader;
use Ftd\\ImportadorObras\\Admin\\AdminPage;
use Ftd\\ImportadorObras\\Importer\\AjaxHandler;
use Ftd\\ImportadorObras\\Queue\\QueueWorker;

$autoloader = new Autoloader();
$autoloader->register();
$autoloader->addNamespace('Ftd\\ImportadorObras', __DIR__ . '/src');

add_action('plugins_loaded', function () {
    (new AdminPage())->registerHooks();
    (new AjaxHandler())->registerHooks();
    (new QueueWorker())->registerHooks();
});
`,

  // 2. Autoloader
  'src/Autoloader.php': `<?php
declare(strict_types=1);

namespace Ftd\\ImportadorObras;

class Autoloader {
    private array $namespaces = [];

    public function register(): void {
        spl_autoload_register(function ($class) {
            foreach ($this->namespaces as $namespace => $prefix) {
                if (strpos($class, $namespace) === 0) {
                    $relative_class = substr($class, strlen($namespace));
                    $file = $prefix . str_replace('\\\\', '/', $relative_class) . '.php';
                    if (file_exists($file)) {
                        require_once $file;
                    }
                }
            }
        });
    }

    public function addNamespace(string $namespace, string $prefix): void {
        $this->namespaces[$namespace] = rtrim($prefix, '/') . '/';
    }
}
`,

  // 3. Common/ImportLogger.php
  'src/Common/ImportLogger.php': `<?php
declare(strict_types=1);

namespace Ftd\\ImportadorObras\\Common;

use Ftd\\ImportadorObras\\Contracts\\LoggerInterface;

class ImportLogger implements LoggerInterface {
    public function log(string $message, string $level = 'info'): void {
        // Implementação de log simples
        error_log("[FTD-IMPORT] [{$level}] {$message}");
    }
}
`,

  // 4. Contracts/ImporterInterface.php
  'src/Contracts/ImporterInterface.php': `<?php
declare(strict_types=1);

namespace Ftd\\ImportadorObras\\Contracts;

interface ImporterInterface {
    public function import(array $data, array $mapping): array;
}
`,

  // 5. Importer/AjaxHandler.php
  'src/Importer/AjaxHandler.php': `<?php
declare(strict_types=1);

namespace Ftd\\ImportadorObras\\Importer;

class AjaxHandler {
    public function registerHooks(): void {
        add_action('wp_ajax_ftd_start_import', [$this, 'handleStartImport']);
    }

    public function handleStartImport(): void {
        check_ajax_referer('ftd_import_nonce');
        if (!current_user_can('manage_options')) {
            wp_send_json_error('Permissão negada');
        }
        // Lógica de início de importação
        wp_send_json_success(['message' => 'Importação iniciada']);
    }
}
`,

  // 6. Queue/QueueWorker.php
  'src/Queue/QueueWorker.php': `<?php
declare(strict_types=1);

namespace Ftd\\ImportadorObras\\Queue;

class QueueWorker {
    public function registerHooks(): void {
        add_action('ftd_process_import_queue', [$this, 'process']);
    }

    public function process(): void {
        // Lógica de processamento da fila
    }
}
`,

  // 7. README.md
  'README.md': `# FTD Importador Dinâmico (Enterprise)

Importador visual de arquivos JSON com mapeamento dinâmico de Custom Post Types (CPTs) e Advanced Custom Fields (ACF).

## Instalação
1. Clone o repositório.
2. Ative o plugin no painel do WordPress.

## Requisitos
- PHP 8.0+
- WordPress 5.8+
`,

  '.distignore': '.git\n.gitignore\nnode_modules\nsetup.js'
};

// --- EXECUÇÃO ---
if (!fs.existsSync(ROOT_DIR)) fs.mkdirSync(ROOT_DIR);
Object.keys(files).forEach(fileName => {
  const filePath = path.join(ROOT_DIR, fileName);
  const dir = path.dirname(filePath);
  if (!fs.existsSync(dir)) fs.mkdirSync(dir, { recursive: true });
  fs.writeFileSync(filePath, files[fileName]);
  console.log(`[CRIADO/ATUALIZADO]: ${fileName}`);
});
console.log(`[SETUP FTD Importador Obras CONCLUÍDO]`);