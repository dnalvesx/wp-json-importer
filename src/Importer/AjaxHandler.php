<?php
declare(strict_types=1);

namespace Ftd\ImportadorObras\Importer;

use Ftd\ImportadorObras\Common\ImportLogger;
use Ftd\ImportadorObras\Queue\ImportJob;
use Ftd\ImportadorObras\Queue\ImportQueue;
use Ftd\ImportadorObras\Queue\QueueWorker;

class AjaxHandler
{
    public function registerHooks(): void
    {
        add_action('wp_ajax_ftd_prepare_mapping', [$this, 'handlePrepareMapping']);
        add_action('wp_ajax_ftd_execute_import', [$this, 'handleExecuteImport']);
        add_action('wp_ajax_ftd_check_import_status', [$this, 'handleCheckStatus']);
        add_action('wp_ajax_ftd_retry_import', [$this, 'handleRetryImport']);
        add_action('wp_ajax_ftd_get_import_history', [$this, 'handleGetHistory']);
    }

    public function handlePrepareMapping(): void
    {
        check_ajax_referer('ftd_upload_json', 'ftd_nonce');
        
        if (!current_user_can('manage_options')) {
            wp_send_json_error('Permissão negada.');
        }

        $cpt = sanitize_text_field($_POST['target_cpt'] ?? '');
        if (empty($cpt)) {
            wp_send_json_error('Selecione um Tipo de Post válido.');
        }

        if (empty($_FILES['import_file']['tmp_name'])) {
            wp_send_json_error('Nenhum arquivo enviado ou falha no upload.');
        }

        $maxSize = 10 * 1024 * 1024; // 10 MB
        if ($_FILES['import_file']['size'] > $maxSize) {
            wp_send_json_error('Arquivo muito grande. Limite máximo: 10MB.');
        }

        $finfo    = new \finfo(FILEINFO_MIME_TYPE);
        $mimeType = $finfo->file($_FILES['import_file']['tmp_name']);
        if (!in_array($mimeType, ['application/json', 'text/plain'], true)) {
            wp_send_json_error('Tipo de arquivo inválido. Apenas arquivos JSON são permitidos.');
        }

        $fileContent = file_get_contents($_FILES['import_file']['tmp_name']);
        $jsonData = json_decode($fileContent, true);

        if (json_last_error() !== JSON_ERROR_NONE || !is_array($jsonData) || empty($jsonData)) {
            wp_send_json_error('Arquivo JSON inválido ou mal formatado.');
        }

        $firstRow = reset($jsonData); 
        $jsonKeys = array_keys($firstRow);

        $tempFile = wp_tempnam('ftd_import_');
        file_put_contents($tempFile, $fileContent);
        set_transient('ftd_current_import_file', $tempFile, HOUR_IN_SECONDS);
        set_transient('ftd_current_import_row_count', count($jsonData), HOUR_IN_SECONDS);

        // Build WordPress field list with type information
        $wpFields = [
            ['key' => 'post_title',     'label' => 'Título do Post',     'group' => 'Nativo', 'type' => 'text'],
            ['key' => 'post_content',   'label' => 'Conteúdo/Descrição', 'group' => 'Nativo', 'type' => 'wysiwyg'],
            ['key' => 'post_excerpt',   'label' => 'Resumo (Excerpt)',   'group' => 'Nativo', 'type' => 'text'],
            ['key' => 'featured_image', 'label' => 'Imagem Destacada',   'group' => 'Nativo', 'type' => 'image'],
        ];

        // Add taxonomies
        $taxonomies = get_object_taxonomies($cpt, 'objects');
        foreach ($taxonomies as $tax) {
            $wpFields[] = [
                'key'   => 'tax_' . $tax->name,
                'label' => $tax->label,
                'group' => 'Taxonomias',
                'type'  => 'taxonomy',
            ];
        }

        // Add ACF fields with type info
        if (function_exists('acf_get_field_groups')) {
            $groups = acf_get_field_groups(['post_type' => $cpt]);
            if (!empty($groups)) {
                foreach ($groups as $group) {
                    $fields = acf_get_fields($group['key']);
                    if (is_array($fields)) {
                        foreach ($fields as $field) {
                            // Skip UI-only fields (tabs, messages, etc.)
                            if (in_array($field['type'], ['tab', 'message', 'accordion'], true)) {
                                continue;
                            }
                            $wpFields[] = [
                                'key'      => $field['name'],
                                'label'    => $field['label'],
                                'group'    => 'ACF: ' . $group['title'],
                                'type'     => $field['type'],
                                'taxonomy' => $field['taxonomy'] ?? null,
                                'multiple' => !empty($field['multiple']),
                            ];
                        }
                    }
                }
            }
        }

        wp_send_json_success([
            'json_keys'  => $jsonKeys,
            'wp_fields'  => $wpFields,
            'row_count'  => count($jsonData),
        ]);
    }

    /**
     * Handles import execution by enqueueing a background job
     * instead of processing synchronously.
     */
    public function handleExecuteImport(): void
    {
        check_ajax_referer('ftd_upload_json', 'nonce');
        
        if (!current_user_can('manage_options')) {
            wp_send_json_error('Permissão negada.');
        }

        $tempFile = get_transient('ftd_current_import_file');
        if (!$tempFile || !file_exists($tempFile)) {
            wp_send_json_error('Sessão expirada. Faça o upload novamente.');
        }

        $mappingStr = stripslashes($_POST['mapping'] ?? '{}');
        $mapping    = json_decode($mappingStr, true);
        $upsertKey  = sanitize_text_field($_POST['upsert_key'] ?? 'post_title');
        $targetCpt  = sanitize_text_field($_POST['target_cpt'] ?? 'obra');
        $chunkSize  = (int) ($_POST['chunk_size'] ?? 50);
        $chunkSize  = max(10, min(200, $chunkSize)); // clamp 10-200

        if (empty($mapping) || !is_array($mapping)) {
            wp_send_json_error('Nenhum campo foi mapeado para importação.');
        }

        $totalRows = (int) get_transient('ftd_current_import_row_count');
        if ($totalRows === 0) {
            // Fallback: count from file
            $content = file_get_contents($tempFile);
            $data = json_decode($content, true);
            $totalRows = is_array($data) ? count($data) : 0;
        }

        // Create a logger for this job
        $logger = new ImportLogger();
        $logger->info('Importação enfileirada', [
            'cpt'         => $targetCpt,
            'upsert_key'  => $upsertKey,
            'total_rows'  => $totalRows,
            'chunk_size'  => $chunkSize,
            'mapped_fields' => count($mapping),
        ]);

        // Create and enqueue the job
        $job = new ImportJob([
            'file_path'  => $tempFile,
            'mapping'    => $mapping,
            'cpt'        => $targetCpt,
            'upsert_key' => $upsertKey,
            'total_rows' => $totalRows,
            'chunk_size' => $chunkSize,
            'log_job_id' => $logger->getJobId(),
        ]);

        $queue = new ImportQueue();
        $queue->enqueue($job);

        // Clean up transients
        delete_transient('ftd_current_import_file');
        delete_transient('ftd_current_import_row_count');

        // Schedule immediate background processing
        QueueWorker::scheduleProcessing();

        wp_send_json_success([
            'job_id'     => $job->id,
            'total_rows' => $totalRows,
            'message'    => 'Importação enfileirada com sucesso. Processamento em segundo plano iniciado.',
        ]);
    }

    /**
     * Poll endpoint for checking import job status.
     */
    public function handleCheckStatus(): void
    {
        check_ajax_referer('ftd_upload_json', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error('Permissão negada.');
        }

        $jobId = sanitize_text_field($_POST['job_id'] ?? '');
        if (empty($jobId)) {
            wp_send_json_error('ID do job não informado.');
        }

        $queue = new ImportQueue();
        $job = $queue->getJob($jobId);

        if ($job === null) {
            wp_send_json_error('Job não encontrado.');
        }

        $response = [
            'job_id'         => $job->id,
            'status'         => $job->status,
            'total_rows'     => $job->totalRows,
            'processed_rows' => $job->processedRows,
            'created_count'  => $job->createdCount,
            'updated_count'  => $job->updatedCount,
            'error_count'    => $job->errorCount,
            'progress'       => $job->getProgressPercent(),
            'recent_errors'  => $job->recentErrors,
            'is_finished'    => $job->isFinished(),
            'created_at'     => $job->createdAt,
            'updated_at'     => $job->updatedAt,
        ];

        wp_send_json_success($response);
    }

    /**
     * Retry a failed import job.
     */
    public function handleRetryImport(): void
    {
        check_ajax_referer('ftd_upload_json', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error('Permissão negada.');
        }

        $jobId = sanitize_text_field($_POST['job_id'] ?? '');
        if (empty($jobId)) {
            wp_send_json_error('ID do job não informado.');
        }

        $queue = new ImportQueue();
        $job = $queue->retryJob($jobId);

        if ($job === null) {
            wp_send_json_error('Job não encontrado.');
        }

        QueueWorker::scheduleProcessing();

        wp_send_json_success([
            'job_id'  => $job->id,
            'message' => 'Importação reagendada para reprocessamento.',
        ]);
    }

    /**
     * Return recent import history.
     */
    public function handleGetHistory(): void
    {
        check_ajax_referer('ftd_upload_json', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error('Permissão negada.');
        }

        $queue = new ImportQueue();
        $jobs = $queue->getHistory(20);

        $history = array_map(function (ImportJob $job) {
            return [
                'job_id'         => $job->id,
                'status'         => $job->status,
                'cpt'            => $job->cpt,
                'total_rows'     => $job->totalRows,
                'processed_rows' => $job->processedRows,
                'created_count'  => $job->createdCount,
                'updated_count'  => $job->updatedCount,
                'error_count'    => $job->errorCount,
                'progress'       => $job->getProgressPercent(),
                'created_at'     => $job->createdAt,
                'updated_at'     => $job->updatedAt,
            ];
        }, $jobs);

        wp_send_json_success(['history' => $history]);
    }
}