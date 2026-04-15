<?php
declare(strict_types=1);

namespace Ftd\ImportadorObras\Queue;

/**
 * Option-based import job queue.
 *
 * Uses wp_options to store jobs — zero custom tables required.
 * Each job is stored as a separate option: ftd_import_job_{id}
 * A master index option (ftd_import_job_index) tracks all job IDs.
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
        $job->status    = ImportJob::STATUS_PENDING;
        $job->updatedAt = gmdate('Y-m-d\TH:i:s\Z');

        update_option(self::JOB_PREFIX . $job->id, $job->toArray(), false);
        $this->addToIndex($job->id);

        return $job;
    }

    /**
     * Get the next pending job from the queue and mark it as processing.
     */
    public function dequeue(): ?ImportJob
    {
        $index = $this->getIndex();

        foreach ($index as $jobId) {
            $job = $this->getJob($jobId);
            if ($job !== null && $job->status === ImportJob::STATUS_PENDING) {
                $job->status    = ImportJob::STATUS_PROCESSING;
                $job->updatedAt = gmdate('Y-m-d\TH:i:s\Z');
                $this->saveJob($job);
                return $job;
            }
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
        $job->status = ImportJob::STATUS_COMPLETED;
        $this->saveJob($job);
    }

    /**
     * Mark a job as failed.
     */
    public function failJob(ImportJob $job): void
    {
        $job->status = ImportJob::STATUS_FAILED;
        $this->saveJob($job);
    }

    /**
     * Reset a failed/completed job to pending for retry.
     */
    public function retryJob(string $jobId): ?ImportJob
    {
        $job = $this->getJob($jobId);
        if ($job === null) {
            return null;
        }

        $job->status        = ImportJob::STATUS_PENDING;
        $job->processedRows = 0;
        $job->createdCount  = 0;
        $job->updatedCount  = 0;
        $job->errorCount    = 0;
        $job->recentErrors  = [];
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
        $jobs = [];

        // Index is stored newest-first
        foreach (array_slice($index, 0, $limit) as $jobId) {
            $job = $this->getJob($jobId);
            if ($job !== null) {
                $jobs[] = $job;
            }
        }

        return $jobs;
    }

    /**
     * Check if there are any pending or processing jobs.
     */
    public function hasPendingWork(): bool
    {
        $index = $this->getIndex();

        foreach ($index as $jobId) {
            $job = $this->getJob($jobId);
            if ($job !== null && in_array($job->status, [ImportJob::STATUS_PENDING, ImportJob::STATUS_PROCESSING], true)) {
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

    // ── Internal ──────────────────────────────────────────────

    /**
     * @return string[]
     */
    private function getIndex(): array
    {
        $index = get_option(self::INDEX_OPTION, []);
        return is_array($index) ? $index : [];
    }

    private function addToIndex(string $jobId): void
    {
        $index = $this->getIndex();
        // Prepend (newest first)
        array_unshift($index, $jobId);
        update_option(self::INDEX_OPTION, $index, false);
    }
}
