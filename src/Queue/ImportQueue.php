<?php
declare(strict_types=1);

namespace Ftd\ImportadorObras\Queue;

/**
 * Option-based import job queue.
 *
 * Uses wp_options to store jobs — zero custom tables required.
 * Each job is stored as a separate option: ftd_import_job_{id}
 * A master index option (ftd_import_job_index) tracks all job IDs.
 *
 * Concurrency safety:
 *   dequeue() uses an atomic compare-and-swap UPDATE to claim a job.
 *   Two workers calling dequeue() simultaneously will never both claim
 *   the same job — the SQL WHERE clause includes the serialized status,
 *   so only the first UPDATE wins ($wpdb->rows_affected === 1).
 */
class ImportQueue
{
    private const INDEX_OPTION = 'ftd_import_job_index';
    private const JOB_PREFIX   = 'ftd_import_job_';
    private const MAX_HISTORY  = 50;

    /**
     * Add a new job to the queue.
     */
    public function enqueue(ImportJob $job): ImportJob
    {
        $job->status       = ImportJob::STATUS_PENDING;
        $job->retryCount   = 0;
        $job->nextRunAfter = '';
        $job->updatedAt    = gmdate('Y-m-d\TH:i:s\Z');

        update_option(self::JOB_PREFIX . $job->id, $job->toArray(), false);
        $this->addToIndex($job->id);

        return $job;
    }

    /**
     * Atomically claim the next eligible job and set it to processing.
     *
     * Uses a SQL-level compare-and-swap: the UPDATE only succeeds if
     * the option value still matches the serialized pending state.
     * If another worker claimed it first, the WHERE clause won't match
     * and $wpdb->rows_affected will be 0 — we skip and try the next one.
     *
     * Respects backoff: jobs with nextRunAfter in the future are skipped.
     */
    public function dequeue(): ?ImportJob
    {
        global $wpdb;

        $index = $this->getIndex();

        foreach ($index as $jobId) {
            $job = $this->getJob($jobId);
            if ($job === null) {
                continue;
            }

            // Only claim pending jobs that are past their backoff window
            if ($job->status !== ImportJob::STATUS_PENDING || !$job->canRunNow()) {
                continue;
            }

            // Snapshot the current serialized value for CAS
            $optionName   = self::JOB_PREFIX . $jobId;
            $oldSerialized = maybe_serialize($job->toArray());

            // Build the claimed version
            $job->status    = ImportJob::STATUS_PROCESSING;
            $job->updatedAt = gmdate('Y-m-d\TH:i:s\Z');
            $newSerialized  = maybe_serialize($job->toArray());

            // Atomic compare-and-swap: only succeeds if no one else changed the row
            $affected = $wpdb->update(
                $wpdb->options,
                ['option_value' => $newSerialized],
                [
                    'option_name'  => $optionName,
                    'option_value' => $oldSerialized,
                ]
            );

            if ($affected === 1) {
                // We claimed it — clear WordPress option cache for this key
                wp_cache_delete($optionName, 'options');
                return $job;
            }

            // CAS failed → someone else got it, try the next job
        }

        return null;
    }

    /**
     * Retrieve a job by ID.
     */
    public function getJob(string $jobId): ?ImportJob
    {
        $data = get_option(self::JOB_PREFIX . $jobId, null);
        if (!is_array($data)) {
            return null;
        }
        return new ImportJob($data);
    }

    /**
     * Persist job state changes.
     */
    public function saveJob(ImportJob $job): void
    {
        $job->updatedAt = gmdate('Y-m-d\TH:i:s\Z');
        update_option(self::JOB_PREFIX . $job->id, $job->toArray(), false);
    }

    /**
     * Mark a job as completed.
     */
    public function completeJob(ImportJob $job): void
    {
        $job->status       = ImportJob::STATUS_COMPLETED;
        $job->nextRunAfter = '';
        $this->saveJob($job);
    }

    /**
     * Mark a job as failed WITH exponential backoff.
     *
     * If the job still has retries left, it applies backoff and sets
     * status back to pending (it will auto-retry after the delay).
     * If max retries exceeded, it stays as failed permanently.
     */
    public function failJob(ImportJob $job): void
    {
        if ($job->canRetry()) {
            // Apply backoff and put back in the queue
            $job->applyBackoff();
            $job->status = ImportJob::STATUS_PENDING;
            $this->saveJob($job);
        } else {
            // Exhausted all retries — permanently failed
            $job->status = ImportJob::STATUS_FAILED;
            $this->saveJob($job);
        }
    }

    /**
     * Manual retry of a failed/completed job.
     *
     * @param string $jobId The job to retry
     * @param string $mode  'resume' keeps progress, 'restart' resets counters
     * @return ImportJob|null null if job not found or retries exhausted
     */
    public function retryJob(string $jobId, string $mode = 'resume'): ?ImportJob
    {
        $job = $this->getJob($jobId);
        if ($job === null) {
            return null;
        }

        // Check retry limit (manual retries also count)
        if (!$job->canRetry() && $job->status === ImportJob::STATUS_FAILED) {
            // Allow one more manual attempt by resetting counter to MAX-1
            // This gives the admin one last shot after exhausting auto-retries
            $job->retryCount = ImportJob::MAX_RETRIES - 1;
        }

        if ($mode === 'restart') {
            $job->processedRows = 0;
            $job->createdCount  = 0;
            $job->updatedCount  = 0;
            $job->errorCount    = 0;
            $job->retryCount    = 0; // full reset
        }

        $job->status       = ImportJob::STATUS_PENDING;
        $job->nextRunAfter = ''; // run immediately on manual retry
        $job->recentErrors = [];
        $this->saveJob($job);

        return $job;
    }

    /**
     * Get recent import history, newest first.
     *
     * @return ImportJob[]
     */
    public function getHistory(int $limit = 20): array
    {
        $index = $this->getIndex();
        $jobs  = [];

        foreach (array_slice($index, 0, $limit) as $jobId) {
            $job = $this->getJob($jobId);
            if ($job !== null) {
                $jobs[] = $job;
            }
        }

        return $jobs;
    }

    /**
     * Check if there are any runnable pending or active jobs.
     * Respects backoff: jobs waiting for their delay are NOT counted.
     */
    public function hasPendingWork(): bool
    {
        $index = $this->getIndex();

        foreach ($index as $jobId) {
            $job = $this->getJob($jobId);
            if ($job === null) {
                continue;
            }
            if ($job->status === ImportJob::STATUS_PROCESSING) {
                return true;
            }
            if ($job->status === ImportJob::STATUS_PENDING && $job->canRunNow()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Clean up old jobs beyond MAX_HISTORY.
     */
    public function pruneHistory(): void
    {
        $index = $this->getIndex();

        if (count($index) <= self::MAX_HISTORY) {
            return;
        }

        $toRemove = array_slice($index, self::MAX_HISTORY);
        foreach ($toRemove as $jobId) {
            delete_option(self::JOB_PREFIX . $jobId);
        }

        $index = array_slice($index, 0, self::MAX_HISTORY);
        update_option(self::INDEX_OPTION, $index, false);
    }

    /**
     * Wipe all import history (active jobs preserved).
     *
     * @return array{deleted: int, preserved: int}
     */
    public function clearHistory(): array
    {
        $index     = $this->getIndex();
        $deleted   = 0;
        $preserved = 0;
        $newIndex  = [];

        foreach ($index as $jobId) {
            $job = $this->getJob($jobId);
            if ($job !== null && !$job->isFinished()) {
                $newIndex[] = $jobId;
                $preserved++;
                continue;
            }
            delete_option(self::JOB_PREFIX . $jobId);
            $deleted++;
        }

        if (empty($newIndex)) {
            delete_option(self::INDEX_OPTION);
        } else {
            update_option(self::INDEX_OPTION, $newIndex, false);
        }

        return ['deleted' => $deleted, 'preserved' => $preserved];
    }

    // ── Internal ──────────────────────────────────────────────

    /** @return string[] */
    private function getIndex(): array
    {
        $index = get_option(self::INDEX_OPTION, []);
        return is_array($index) ? $index : [];
    }

    private function addToIndex(string $jobId): void
    {
        $index = $this->getIndex();
        array_unshift($index, $jobId);
        update_option(self::INDEX_OPTION, $index, false);
    }
}
