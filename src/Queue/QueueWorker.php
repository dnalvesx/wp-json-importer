<?php
declare(strict_types=1);

namespace Ftd\ImportadorObras\Queue;

use Ftd\ImportadorObras\Common\ImportLogger;
use Ftd\ImportadorObras\Importer\DynamicImporter;
use Ftd\ImportadorObras\Importer\DynamicTermImporter;
use Ftd\ImportadorObras\Importer\FieldTypeResolver;
use Ftd\ImportadorObras\Importer\JsonStreamReader;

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
     * Schedule a cron event as a fallback (fires if the browser closes mid-import).
     */
    public static function scheduleProcessing(): void
    {
        if (!wp_next_scheduled(self::CRON_HOOK)) {
            wp_schedule_single_event(time(), self::CRON_HOOK);
        }
    }

    /**
     * Process exactly one chunk for a given job and return the updated job.
     *
     * Called directly by the AJAX handler so the browser drives progress
     * in real time — no passive cron polling required.
     *
     * Uses an atomic transient lock to prevent concurrent chunk processing.
     */
    public function processJobChunk(string $jobId): ?ImportJob
    {
        $job = $this->queue->getJob($jobId);

        if ($job === null || $job->isFinished()) {
            return $job;
        }

        // Respect backoff: if the job failed and is waiting, don't process yet
        if (!$job->canRunNow()) {
            return $job;
        }

        // Atomic lock: only one chunk at a time per job.
        $lockKey = 'ftd_job_lock_' . $jobId;
        if (!$this->acquireLock($lockKey, self::TIME_LIMIT_SECONDS + 10)) {
            return $job;
        }

        // Re-read after acquiring lock to get freshest state
        $job = $this->queue->getJob($jobId);
        if ($job === null || $job->isFinished() || !$job->canRunNow()) {
            $this->releaseLock($lockKey);
            return $job;
        }

        $job->status = ImportJob::STATUS_PROCESSING;
        $this->queue->saveJob($job);

        $logger = new ImportLogger($job->logJobId);

        try {
            $this->processChunk($job, $logger);
        } catch (\Throwable $e) {
            $logger->error('Erro fatal no worker', [
                'exception'   => $e->getMessage(),
                'file'        => $e->getFile(),
                'line'        => $e->getLine(),
                'retry_count' => $job->retryCount,
                'can_retry'   => $job->canRetry(),
            ]);
            // failJob now applies exponential backoff and auto-retries
            // if retryCount < MAX_RETRIES; otherwise marks as permanently failed
            $this->queue->failJob($job);
        } finally {
            $this->releaseLock($lockKey);
        }

        return $this->queue->getJob($jobId);
    }

    /**
     * Main entry: pick a pending job and process one chunk.
     * Also locks the job to prevent collision with AJAX-driven chunks.
     */
    public function processNextJob(): void
    {
        $job = $this->queue->dequeue();

        if ($job === null) {
            return; // Nothing to do
        }

        $lockKey = 'ftd_job_lock_' . $job->id;
        if (!$this->acquireLock($lockKey, self::TIME_LIMIT_SECONDS + 10)) {
            // AJAX is already processing this job — let it
            return;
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
        } finally {
            $this->releaseLock($lockKey);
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

        // Set totalRows on first chunk using streaming counter
        if ($job->totalRows === 0) {
            $job->totalRows = JsonStreamReader::countElements($job->filePath);
            if ($job->totalRows === 0) {
                $logger->error('JSON inválido ou vazio no arquivo de importação');
                $this->queue->failJob($job);
                return;
            }
            $this->queue->saveJob($job);
        }

        $logger->info('Iniciando chunk', [
            'offset'     => $job->processedRows,
            'chunk_size' => $job->chunkSize,
            'total'      => $job->totalRows,
        ]);

        // Build importer — branch on target type
        $resolver = new FieldTypeResolver();
        $isTaxonomyImport = $job->targetType === ImportJob::TARGET_TAXONOMY;

        if ($isTaxonomyImport) {
            $resolver->loadFromAcfTaxonomy($job->cpt);

            $importer = new DynamicTermImporter();
            $importer->setResolver($resolver);
            $importer->setLogger($logger);

            // Allowlist: native term fields + ACF term meta
            $nativeFields  = ['name', 'slug', 'description', 'parent'];
            $allowedFields = array_merge($nativeFields, $resolver->getFieldNames());
        } else {
            $resolver->loadFromAcf($job->cpt);

            $importer = new DynamicImporter();
            $importer->setResolver($resolver);
            $importer->setLogger($logger);

            // Allowlist: native post fields + taxonomies + ACF post meta
            $nativeFields  = ['post_title', 'post_content', 'post_excerpt', 'featured_image'];
            $taxFields     = array_map(static fn($t) => 'tax_' . $t, get_object_taxonomies($job->cpt));
            $allowedFields = array_merge($nativeFields, $taxFields, $resolver->getFieldNames());
        }

        $mapping = array_intersect_key($job->mapping, array_flip($allowedFields));

        $startTime   = microtime(true);
        $memoryLimit = $this->getMemoryLimitBytes();
        $offset      = $job->processedRows;
        $processed   = 0;
        $created     = 0;
        $updated     = 0;
        $errors      = 0;

        // Pre-load chunk rows for upsert cache priming.
        // Memory usage: O(chunkSize) — bounded, not O(file size).
        $chunkRows = [];
        foreach (JsonStreamReader::stream($job->filePath, $offset, $job->chunkSize) as $row) {
            $chunkRows[] = $row;
        }

        $jsonUpsertKey = $mapping[$job->upsertKey] ?? null;
        $upsertValues  = $jsonUpsertKey
            ? array_filter(array_column($chunkRows, $jsonUpsertKey))
            : [];
        $importer->preloadUpsertCache(array_values($upsertValues), $job->cpt, $job->upsertKey);

        wp_suspend_cache_addition(true);
        wp_defer_term_counting(true);

        foreach ($chunkRows as $localIdx => $row) {
            $globalIdx = $offset + $localIdx;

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

            if (!is_array($row)) {
                $processed++;
                continue;
            }

            try {
                $postId = $importer->importRow($row, $mapping, $job->cpt, $job->upsertKey);

                if ($postId > 0) {
                    match ($importer->getLastOperationType()) {
                        'created' => $created++,
                        'updated' => $updated++,
                        default   => null,
                    };
                }
            } catch (\Throwable $e) {
                $errors++;
                $errorMsg = sprintf('Linha %d: %s', $globalIdx + 1, $e->getMessage());
                $logger->error($errorMsg, ['row_index' => $globalIdx]);

                // Keep last 20 errors for quick display
                $job->recentErrors[] = $errorMsg;
                if (count($job->recentErrors) > 20) {
                    $job->recentErrors = array_slice($job->recentErrors, -20);
                }
            }

            $processed++;
        }

        wp_defer_term_counting(false);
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

    /**
     * Acquire an atomic lock using wp_options INSERT IGNORE.
     * Returns true if the lock was acquired, false if already held.
     */
    private function acquireLock(string $lockKey, int $ttlSeconds): bool
    {
        global $wpdb;

        $expiration = time() + $ttlSeconds;

        // Try to insert lock row — INSERT IGNORE is atomic
        // If the row already exists, affected_rows = 0
        $inserted = $wpdb->query($wpdb->prepare(
            "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload)
             VALUES (%s, %s, 'no')",
            '_transient_' . $lockKey,
            (string) $expiration
        ));

        if ($inserted) {
            return true; // We got the lock
        }

        // Row exists — check if the lock has expired
        $existingExpiration = (int) get_option('_transient_' . $lockKey, 0);
        if ($existingExpiration > 0 && $existingExpiration < time()) {
            // Expired lock — force release and retry once
            $this->releaseLock($lockKey);
            return $this->acquireLock($lockKey, $ttlSeconds);
        }

        return false; // Lock held by another process
    }

    /**
     * Release a previously acquired lock.
     */
    private function releaseLock(string $lockKey): void
    {
        delete_option('_transient_' . $lockKey);
    }
}
