<?php
declare(strict_types=1);

namespace Ftd\ImportadorObras\Importer;

use Ftd\ImportadorObras\Common\ImportLogger;
use Ftd\ImportadorObras\Queue\ImportJob;
use Ftd\ImportadorObras\Queue\ImportQueue;
use Ftd\ImportadorObras\Queue\QueueWorker;

class AjaxHandler
{
    /** Rate limit: max requests per user per minute, per action group */
    private const RATE_LIMIT_PER_MINUTE = 120;

    public function registerHooks(): void
    {
        add_action('wp_ajax_ftd_prepare_mapping', [$this, 'handlePrepareMapping']);
        add_action('wp_ajax_ftd_execute_import', [$this, 'handleExecuteImport']);
        add_action('wp_ajax_ftd_process_chunk', [$this, 'handleProcessChunk']);
        add_action('wp_ajax_ftd_check_import_status', [$this, 'handleCheckStatus']);
        add_action('wp_ajax_ftd_retry_import', [$this, 'handleRetryImport']);
        add_action('wp_ajax_ftd_get_import_history', [$this, 'handleGetHistory']);
        add_action('wp_ajax_ftd_clear_history', [$this, 'handleClearHistory']);
    }

    /**
     * Simple per-user rate limiter using transients.
     * Sends an error response and exits if the limit is exceeded.
     */
    private function enforceRateLimit(string $bucket, int $maxPerMinute = self::RATE_LIMIT_PER_MINUTE): void
    {
        $userId = get_current_user_id();
        $key    = "ftd_rl_{$bucket}_{$userId}_" . gmdate('YmdHi');
        $count  = (int) get_transient($key);

        if ($count >= $maxPerMinute) {
            wp_send_json_error('Muitas requisições. Aguarde alguns segundos.', 429);
        }

        set_transient($key, $count + 1, 70);
    }

    public function handlePrepareMapping(): void
    {
        check_ajax_referer('ftd_upload_json', 'nonce');
        
        if (!current_user_can('manage_options')) {
            wp_send_json_error('Permissão negada.');
        }

        $this->enforceRateLimit('upload', 10); // 10 uploads/min

        $rawTarget = sanitize_text_field($_POST['target_cpt'] ?? '');
        if (empty($rawTarget)) {
            wp_send_json_error('Selecione um destino válido.');
        }

        // Parse "post:slug" or "tax:slug". Bare "slug" defaults to post (back-compat).
        if (str_starts_with($rawTarget, 'tax:')) {
            $targetType = 'taxonomy';
            $cpt        = substr($rawTarget, 4);
            if (!taxonomy_exists($cpt)) {
                wp_send_json_error('Taxonomia inválida.');
            }
        } else {
            $targetType = 'post';
            $cpt        = str_starts_with($rawTarget, 'post:') ? substr($rawTarget, 5) : $rawTarget;
            if (!post_type_exists($cpt)) {
                wp_send_json_error('Tipo de post inválido.');
            }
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

        // Validate structure: must be a flat array of objects (not nested arrays)
        $firstRow = reset($jsonData);
        if (!is_array($firstRow)) {
            wp_send_json_error('JSON deve ser um array de objetos. Exemplo: [{"campo": "valor"}, ...]');
        }

        // Validate that rows have string keys (associative arrays, not numeric)
        $jsonKeys = array_keys($firstRow);
        if (empty($jsonKeys) || is_int($jsonKeys[0])) {
            wp_send_json_error('Cada objeto do JSON deve ter chaves nomeadas (ex: {"titulo": "valor"}), não arrays numéricos.');
        }

        // Validate row consistency: sample up to 5 rows for key consistency
        $sampleSize = min(5, count($jsonData));
        $inconsistentRows = [];
        for ($i = 1; $i < $sampleSize; $i++) {
            if (!is_array($jsonData[$i])) {
                $inconsistentRows[] = $i + 1;
            }
        }
        if (!empty($inconsistentRows)) {
            wp_send_json_error('Linhas inconsistentes detectadas: ' . implode(', ', $inconsistentRows) . '. Todos os elementos devem ser objetos.');
        }

        $tempFile = wp_tempnam('ftd_import_');
        file_put_contents($tempFile, $fileContent);
        $userId = get_current_user_id();
        set_transient("ftd_current_import_file_{$userId}", $tempFile, HOUR_IN_SECONDS);
        set_transient("ftd_current_import_row_count_{$userId}", count($jsonData), HOUR_IN_SECONDS);

        // Build WordPress field list with type information
        if ($targetType === 'taxonomy') {
            // ── Taxonomy target: native term fields ──
            $wpFields = [
                ['key' => 'name',        'label' => 'Nome do Termo',  'group' => 'Nativo', 'type' => 'text'],
                ['key' => 'slug',        'label' => 'Slug',           'group' => 'Nativo', 'type' => 'text'],
                ['key' => 'description', 'label' => 'Descrição',      'group' => 'Nativo', 'type' => 'wysiwyg'],
                ['key' => 'parent',      'label' => 'Termo Pai (nome, slug ou ID)', 'group' => 'Nativo', 'type' => 'text'],
            ];

            // ACF fields registered for this taxonomy
            if (function_exists('acf_get_field_groups')) {
                $groups = acf_get_field_groups(['taxonomy' => $cpt]);
                if (!empty($groups)) {
                    foreach ($groups as $group) {
                        $fields = acf_get_fields($group['key']);
                        if (is_array($fields)) {
                            foreach ($fields as $field) {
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
        } else {
            // ── Post target: native post fields ──
            $wpFields = [
                ['key' => 'post_title',     'label' => 'Título do Post',     'group' => 'Nativo', 'type' => 'text'],
                ['key' => 'post_content',   'label' => 'Conteúdo/Descrição', 'group' => 'Nativo', 'type' => 'wysiwyg'],
                ['key' => 'post_excerpt',   'label' => 'Resumo (Excerpt)',   'group' => 'Nativo', 'type' => 'text'],
                ['key' => 'featured_image', 'label' => 'Imagem Destacada',   'group' => 'Nativo', 'type' => 'image'],
            ];

            // Add taxonomies attached to this CPT
            $taxonomies = get_object_taxonomies($cpt, 'objects');
            foreach ($taxonomies as $tax) {
                $wpFields[] = [
                    'key'   => 'tax_' . $tax->name,
                    'label' => $tax->label,
                    'group' => 'Taxonomias',
                    'type'  => 'taxonomy',
                ];
            }

            // ACF fields registered for this post type
            if (function_exists('acf_get_field_groups')) {
                $groups = acf_get_field_groups(['post_type' => $cpt]);
                if (!empty($groups)) {
                    foreach ($groups as $group) {
                        $fields = acf_get_fields($group['key']);
                        if (is_array($fields)) {
                            foreach ($fields as $field) {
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
        }

        wp_send_json_success([
            'json_keys'   => $jsonKeys,
            'wp_fields'   => $wpFields,
            'row_count'   => count($jsonData),
            'target_type' => $targetType,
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

        $userId = get_current_user_id();
        $tempFile = get_transient("ftd_current_import_file_{$userId}");
        if (!$tempFile || !file_exists($tempFile)) {
            wp_send_json_error('Sessão expirada. Faça o upload novamente.');
        }

        // Validate temp file path to prevent path traversal
        $realPath = realpath($tempFile);
        $tempDir  = realpath(sys_get_temp_dir());
        if ($realPath === false || $tempDir === false || !str_starts_with($realPath, $tempDir)) {
            wp_send_json_error('Caminho do arquivo temporário inválido.');
        }

        $mappingStr = stripslashes($_POST['mapping'] ?? '{}');
        $mapping    = json_decode($mappingStr, true);
        $upsertKey  = sanitize_text_field($_POST['upsert_key'] ?? 'post_title');
        $rawTarget  = sanitize_text_field($_POST['target_cpt'] ?? 'obra');
        $chunkSize  = (int) ($_POST['chunk_size'] ?? 50);
        $chunkSize  = max(10, min(200, $chunkSize)); // clamp 10-200

        // Parse "post:slug" or "tax:slug" prefix
        if (str_starts_with($rawTarget, 'tax:')) {
            $targetType = 'taxonomy';
            $targetCpt  = substr($rawTarget, 4);
        } else {
            $targetType = 'post';
            $targetCpt  = str_starts_with($rawTarget, 'post:') ? substr($rawTarget, 5) : $rawTarget;
        }

        if (empty($mapping) || !is_array($mapping)) {
            wp_send_json_error('Nenhum campo foi mapeado para importação.');
        }

        $totalRows = (int) get_transient("ftd_current_import_row_count_{$userId}");
        if ($totalRows === 0) {
            // Fallback: count from file
            $content = file_get_contents($tempFile);
            $data = json_decode($content, true);
            $totalRows = is_array($data) ? count($data) : 0;
        }

        if ($totalRows === 0) {
            wp_send_json_error('Arquivo JSON vazio ou sem linhas válidas.');
        }

        // Create a logger for this job
        $logger = new ImportLogger();
        $logger->info('Importação enfileirada', [
            'target_type'   => $targetType,
            'cpt'           => $targetCpt,
            'upsert_key'    => $upsertKey,
            'total_rows'    => $totalRows,
            'chunk_size'    => $chunkSize,
            'mapped_fields' => count($mapping),
        ]);

        // Create and enqueue the job — if this fails, transients stay intact
        // for the user to retry without re-uploading the file.
        try {
            $job = new ImportJob([
                'target_type' => $targetType,
                'file_path'   => $tempFile,
                'mapping'     => $mapping,
                'cpt'         => $targetCpt,
                'upsert_key'  => $upsertKey,
                'total_rows'  => $totalRows,
                'chunk_size'  => $chunkSize,
                'log_job_id'  => $logger->getJobId(),
            ]);

            $queue = new ImportQueue();
            $queue->enqueue($job);
        } catch (\Throwable $e) {
            $logger->error('Falha ao criar job', ['exception' => $e->getMessage()]);
            wp_send_json_error('Erro interno ao criar job de importação. Tente novamente.');
        }

        // Only clean up transients AFTER successful enqueue
        delete_transient("ftd_current_import_file_{$userId}");
        delete_transient("ftd_current_import_row_count_{$userId}");

        // Schedule immediate background processing
        QueueWorker::scheduleProcessing();

        wp_send_json_success([
            'job_id'     => $job->id,
            'total_rows' => $totalRows,
            'message'    => 'Importação enfileirada com sucesso. Processamento em segundo plano iniciado.',
        ]);
    }

    /**
     * Process exactly one chunk for a given job and return updated state.
     * Called by the JS chunk loop so the browser drives progress in real time.
     */
    public function handleProcessChunk(): void
    {
        check_ajax_referer('ftd_upload_json', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error('Permissão negada.');
        }

        $this->enforceRateLimit('chunk', 600); // 10/sec ceiling

        $jobId = sanitize_text_field($_POST['job_id'] ?? '');
        if (empty($jobId)) {
            wp_send_json_error('ID do job não informado.');
        }

        $worker = new QueueWorker();
        $job    = $worker->processJobChunk($jobId);

        if ($job === null) {
            wp_send_json_error('Job não encontrado.');
        }

        wp_send_json_success([
            'job_id'            => $job->id,
            'status'            => $job->status,
            'progress'          => $job->getProgressPercent(),
            'processed_rows'    => $job->processedRows,
            'total_rows'        => $job->totalRows,
            'created_count'     => $job->createdCount,
            'updated_count'     => $job->updatedCount,
            'error_count'       => $job->errorCount,
            'is_finished'       => $job->isFinished(),
            'recent_errors'     => $job->recentErrors,
            'retry_count'       => $job->retryCount,
            'max_retries'       => ImportJob::MAX_RETRIES,
            'backoff_remaining' => $job->getBackoffRemaining(),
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
            'job_id'            => $job->id,
            'status'            => $job->status,
            'target_type'       => $job->targetType,
            'cpt'               => $job->cpt,
            'total_rows'        => $job->totalRows,
            'processed_rows'    => $job->processedRows,
            'created_count'     => $job->createdCount,
            'updated_count'     => $job->updatedCount,
            'error_count'       => $job->errorCount,
            'progress'          => $job->getProgressPercent(),
            'recent_errors'     => $job->recentErrors,
            'is_finished'       => $job->isFinished(),
            'retry_count'       => $job->retryCount,
            'max_retries'       => ImportJob::MAX_RETRIES,
            'can_retry'         => $job->canRetry(),
            'next_run_after'    => $job->nextRunAfter,
            'backoff_remaining' => $job->getBackoffRemaining(),
            'created_at'        => $job->createdAt,
            'updated_at'        => $job->updatedAt,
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

        $mode = sanitize_text_field($_POST['mode'] ?? 'resume');
        if (!in_array($mode, ['resume', 'restart'], true)) {
            $mode = 'resume';
        }

        $queue = new ImportQueue();
        $job = $queue->retryJob($jobId, $mode);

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
                'job_id'            => $job->id,
                'status'            => $job->status,
                'target_type'       => $job->targetType,
                'cpt'               => $job->cpt,
                'total_rows'        => $job->totalRows,
                'processed_rows'    => $job->processedRows,
                'created_count'     => $job->createdCount,
                'updated_count'     => $job->updatedCount,
                'error_count'       => $job->errorCount,
                'progress'          => $job->getProgressPercent(),
                'retry_count'       => $job->retryCount,
                'max_retries'       => ImportJob::MAX_RETRIES,
                'can_retry'         => $job->canRetry(),
                'next_run_after'    => $job->nextRunAfter,
                'backoff_remaining' => $job->getBackoffRemaining(),
                'created_at'        => $job->createdAt,
                'updated_at'        => $job->updatedAt,
            ];
        }, $jobs);

        wp_send_json_success(['history' => $history]);
    }

    /**
     * Wipe all finished import history (active jobs are preserved).
     */
    public function handleClearHistory(): void
    {
        check_ajax_referer('ftd_upload_json', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error('Permissão negada.');
        }

        $this->enforceRateLimit('clear', 5); // 5 clears/min — defensive

        $queue  = new ImportQueue();
        $result = $queue->clearHistory();

        wp_send_json_success([
            'deleted'   => $result['deleted'],
            'preserved' => $result['preserved'],
            'message'   => sprintf(
                '%d importação(ões) removida(s)%s.',
                $result['deleted'],
                $result['preserved'] > 0
                    ? sprintf(', %d em andamento foi(ram) mantida(s)', $result['preserved'])
                    : ''
            ),
        ]);
    }
}