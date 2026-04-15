<?php
declare(strict_types=1);

namespace Ftd\ImportadorObras\Queue;

use Ftd\ImportadorObras\Common\ImportLogger;
use Ftd\ImportadorObras\Importer\DynamicImporter;
use Ftd\ImportadorObras\Importer\FieldTypeResolver;

/**
 * Background worker that processes import jobs via WP-Cron.
 *
 * Each invocation processes one chunk of rows, then reschedules
 * itself if more rows remain. This avoids PHP timeouts and allows
 * WordPress to continue serving other requests.
 */
class QueueWorker
{
    public const CRON_HOOK = 'ftd_process_import_queue';

    /** Maximum seconds per chunk before self-rescheduling */
    private const TIME_LIMIT_SECONDS = 25;

    /** Memory usage threshold (fraction of WP_MEMORY_LIMIT) */
    private const MEMORY_THRESHOLD = 0.85;

    private ImportQueue $queue;

    public function __construct()
    {
        $this->queue = new ImportQueue();
    }

    /**
     * Register the cron hook.
     */
    public function registerHooks(): void
    {
        add_action(self::CRON_HOOK, [$this, 'processNextJob']);
    }

    /**
     * Schedule an immediate cron event to start processing.
     */
    public static function scheduleProcessing(): void
    {
        if (!wp_next_scheduled(self::CRON_HOOK)) {
            wp_schedule_single_event(time(), self::CRON_HOOK);
        }
    }

    /**
     * Main entry: pick a pending job and process one chunk.
     */
    public function processNextJob(): void
    {
        $job = $this->queue->dequeue();

        if ($job === null) {
            return; // Nothing to do
        }

        $logger = new ImportLogger($job->logJobId);

        try {
            $this->processChunk($job, $logger);
        } catch (\Throwable $e) {
            $logger->error('Erro fatal no worker', [
                'exception' => $e->getMessage(),
                'file'      => $e->getFile(),
                'line'      => $e->getLine(),
            ]);
            $this->queue->failJob($job);
        }

        // If there's more work, reschedule
        if ($this->queue->hasPendingWork()) {
            self::scheduleProcessing();
        }
    }

    /**
     * Process one chunk of rows for the given job.
     */
    private function processChunk(ImportJob $job, ImportLogger $logger): void
    {
        if (!file_exists($job->filePath)) {
            $logger->error('Arquivo de importação não encontrado', ['path' => $job->filePath]);
            $this->queue->failJob($job);
            return;
        }

        $fileContent = file_get_contents($job->filePath);
        $jsonData    = json_decode($fileContent, true);

        if (!is_array($jsonData)) {
            $logger->error('JSON inválido no arquivo de importação');
            $this->queue->failJob($job);
            return;
        }

        // If totalRows not set yet, set it now
        if ($job->totalRows === 0) {
            $job->totalRows = count($jsonData);
            $this->queue->saveJob($job);
        }

        $logger->info('Iniciando chunk', [
            'offset'     => $job->processedRows,
            'chunk_size' => $job->chunkSize,
            'total'      => $job->totalRows,
        ]);

        // Build importer
        $resolver = new FieldTypeResolver();
        $resolver->loadFromAcf($job->cpt);

        $importer = new DynamicImporter();
        $importer->setResolver($resolver);
        $importer->setLogger($logger);

        // Allowlist valid mapping keys
        $nativeFields  = ['post_title', 'post_content', 'post_excerpt', 'featured_image'];
        $taxFields     = array_map(static fn($t) => 'tax_' . $t, get_object_taxonomies($job->cpt));
        $allowedFields = array_merge($nativeFields, $taxFields, $resolver->getFieldNames());
        $mapping       = array_intersect_key($job->mapping, array_flip($allowedFields));

        wp_suspend_cache_addition(true);

        $startTime     = microtime(true);
        $memoryLimit   = $this->getMemoryLimitBytes();
        $offset        = $job->processedRows;
        $chunkEnd      = min($offset + $job->chunkSize, count($jsonData));
        $processed     = 0;
        $created       = 0;
        $updated       = 0;
        $errors        = 0;

        for ($i = $offset; $i < $chunkEnd; $i++) {
            // Time guard
            if ((microtime(true) - $startTime) > self::TIME_LIMIT_SECONDS) {
                $logger->warning('Tempo limite do chunk atingido, reagendando', [
                    'processed_in_chunk' => $processed,
                    'elapsed_seconds'    => round(microtime(true) - $startTime, 2),
                ]);
                break;
            }

            // Memory guard
            if (memory_get_usage(true) > ($memoryLimit * self::MEMORY_THRESHOLD)) {
                $logger->warning('Limite de memória próximo, reagendando', [
                    'memory_usage_mb' => round(memory_get_usage(true) / 1048576, 1),
                ]);
                break;
            }

            $row = $jsonData[$i] ?? null;
            if (!is_array($row)) {
                $processed++;
                continue;
            }

            try {
                $existingId = $this->findExistingPostForRow($row, $mapping, $job->cpt, $job->upsertKey);
                $postId = $importer->importRow($row, $mapping, $job->cpt, $job->upsertKey);

                if ($postId > 0) {
                    if ($existingId > 0) {
                        $updated++;
                    } else {
                        $created++;
                    }
                }
            } catch (\Throwable $e) {
                $errors++;
                $errorMsg = sprintf('Linha %d: %s', $i + 1, $e->getMessage());
                $logger->error($errorMsg, ['row_index' => $i]);

                // Keep last 20 errors for quick display
                $job->recentErrors[] = $errorMsg;
                if (count($job->recentErrors) > 20) {
                    $job->recentErrors = array_slice($job->recentErrors, -20);
                }
            }

            $processed++;
        }

        wp_suspend_cache_addition(false);

        // Update job counters
        $job->processedRows += $processed;
        $job->createdCount  += $created;
        $job->updatedCount  += $updated;
        $job->errorCount    += $errors;

        $elapsed = round(microtime(true) - $startTime, 2);
        $throughput = $processed > 0 ? round($processed / $elapsed, 1) : 0;

        $logger->info('Chunk concluído', [
            'processed'      => $processed,
            'created'        => $created,
            'updated'        => $updated,
            'errors'         => $errors,
            'elapsed_seconds' => $elapsed,
            'throughput'     => $throughput . ' items/s',
            'progress'       => $job->getProgressPercent() . '%',
        ]);

        // Check if job is complete
        if ($job->processedRows >= $job->totalRows) {
            $this->queue->completeJob($job);
            $logger->info('Importação concluída', [
                'total_processed' => $job->processedRows,
                'total_created'   => $job->createdCount,
                'total_updated'   => $job->updatedCount,
                'total_errors'    => $job->errorCount,
            ]);

            // Cleanup temp file
            if (file_exists($job->filePath)) {
                unlink($job->filePath);
            }
        } else {
            // More rows remain — set back to pending for next cron run
            $job->status = ImportJob::STATUS_PENDING;
            $this->queue->saveJob($job);
        }
    }

    /**
     * Quick check if this row would be an update (for counting purposes).
     */
    private function findExistingPostForRow(array $row, array $mapping, string $cpt, string $upsertKey): int
    {
        $jsonKey     = $mapping[$upsertKey] ?? null;
        $upsertValue = $jsonKey ? ($row[$jsonKey] ?? '') : '';

        if (empty($upsertValue)) {
            return 0;
        }

        if ($upsertKey === 'post_title') {
            $query = new \WP_Query([
                'post_type'      => $cpt,
                'post_status'    => 'any',
                'title'          => (string) $upsertValue,
                'posts_per_page' => 1,
                'fields'         => 'ids',
                'no_found_rows'  => true,
            ]);
            return !empty($query->posts) ? $query->posts[0] : 0;
        }

        $query = new \WP_Query([
            'post_type'      => $cpt,
            'post_status'    => 'any',
            'posts_per_page' => 1,
            'fields'         => 'ids',
            'no_found_rows'  => true,
            'meta_query'     => [
                'relation' => 'OR',
                [
                    'key'     => '_ftd_external_id',
                    'value'   => (string) $upsertValue,
                    'compare' => '=',
                ],
                [
                    'key'     => $upsertKey,
                    'value'   => $upsertValue,
                    'compare' => '=',
                ],
            ],
        ]);

        return !empty($query->posts) ? $query->posts[0] : 0;
    }

    /**
     * Parse WP_MEMORY_LIMIT into bytes.
     */
    private function getMemoryLimitBytes(): int
    {
        $limit = defined('WP_MEMORY_LIMIT') ? WP_MEMORY_LIMIT : '256M';

        if (is_numeric($limit)) {
            return (int) $limit;
        }

        $value = (int) $limit;
        $unit  = strtoupper(substr($limit, -1));

        return match ($unit) {
            'G' => $value * 1073741824,
            'M' => $value * 1048576,
            'K' => $value * 1024,
            default => $value,
        };
    }
}
