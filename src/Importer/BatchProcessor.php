<?php
declare(strict_types=1);

namespace Ftd\ImportadorObras\Importer;

class BatchProcessor
{
    public function registerHooks(): void
    {
        add_action('wp_ajax_ftd_process_batch', [$this, 'handleAjax']);
    }

    public function handleAjax(): void
    {
        check_ajax_referer('ftd_upload_json', 'nonce');
        
        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => 'Permissão negada.']);
        }

        wp_suspend_cache_addition(true);

        $filePath = get_transient('ftd_csv_upload_path');
        $offset = isset($_POST['offset']) ? (int) $_POST['offset'] : 0;
        $batchSize = 50; 

        if (!$filePath || !file_exists($filePath)) {
            wp_send_json_error(['message' => 'Arquivo CSV não encontrado.']);
        }

        $parser = new CsvParser();
        $importer = new ObraImporter();
        
        $processed = 0;
        $currentIndex = 0;

        try {
            foreach ($parser->getRows($filePath) as $row) {
                if ($currentIndex >= $offset && $processed < $batchSize) {
                    $importer->importRow($row);
                    $processed++;
                }
                $currentIndex++;
                
                if ($processed >= $batchSize) {
                    break;
                }
            }
        } catch (\Exception $e) {
            wp_send_json_error(['message' => $e->getMessage()]);
        }

        wp_suspend_cache_addition(false);

        $isDone = ($processed < $batchSize);
        wp_send_json_success([
            'offset' => $offset + $processed,
            'done'   => $isDone
        ]);
    }
}
