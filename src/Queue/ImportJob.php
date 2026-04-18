<?php
declare(strict_types=1);

namespace Ftd\ImportadorObras\Queue;

/**
 * Value object representing an import job.
 *
 * State machine:
 *   pending → processing → pending (more chunks)
 *                        → completed (all rows done)
 *                        → failed (fatal error OR max retries exceeded)
 *   failed  → pending (manual retry, if retryCount < MAX_RETRIES)
 *
 * Backoff:
 *   On failure, nextRunAfter is set to now + BACKOFF[retryCount].
 *   The worker/dequeue skips jobs whose nextRunAfter is in the future.
 */
class ImportJob
{
    // ── Status constants ──
    public const STATUS_PENDING    = 'pending';
    public const STATUS_PROCESSING = 'processing';
    public const STATUS_COMPLETED  = 'completed';
    public const STATUS_FAILED     = 'failed';

    // ── Target type constants ──
    public const TARGET_POST     = 'post';
    public const TARGET_TAXONOMY = 'taxonomy';

    // ── Retry config ──
    public const MAX_RETRIES = 3;

    /** Backoff delays in seconds, indexed by retry attempt (0-based). */
    private const BACKOFF = [
        0 => 60,    // 1st failure: wait 1 min
        1 => 300,   // 2nd failure: wait 5 min
        2 => 900,   // 3rd failure: wait 15 min
    ];

    // ── Properties ──
    public string $id;
    public string $status;
    public string $targetType;
    public string $filePath;
    public array  $mapping;
    public string $cpt;
    public string $upsertKey;
    public int    $totalRows;
    public int    $processedRows;
    public int    $createdCount;
    public int    $updatedCount;
    public int    $errorCount;
    public int    $chunkSize;
    public string $logJobId;
    public string $createdAt;
    public string $updatedAt;

    /** Number of times this job has been retried after failure. */
    public int    $retryCount;

    /** ISO timestamp — job must not run before this time. Empty = run immediately. */
    public string $nextRunAfter;

    /** @var array<string> Last N error messages for quick display */
    public array  $recentErrors;

    public function __construct(array $data = [])
    {
        $this->id            = $data['id']              ?? wp_generate_uuid4();
        $this->status        = $data['status']          ?? self::STATUS_PENDING;
        $this->targetType    = $data['target_type']     ?? self::TARGET_POST;
        $this->filePath      = $data['file_path']       ?? '';
        $this->mapping       = $data['mapping']         ?? [];
        $this->cpt           = $data['cpt']             ?? '';
        $this->upsertKey     = $data['upsert_key']      ?? 'post_title';
        $this->totalRows     = $data['total_rows']      ?? 0;
        $this->processedRows = $data['processed_rows']  ?? 0;
        $this->createdCount  = $data['created_count']   ?? 0;
        $this->updatedCount  = $data['updated_count']   ?? 0;
        $this->errorCount    = $data['error_count']     ?? 0;
        $this->chunkSize     = $data['chunk_size']      ?? 50;
        $this->logJobId      = $data['log_job_id']      ?? '';
        $this->createdAt     = $data['created_at']      ?? gmdate('Y-m-d\TH:i:s\Z');
        $this->updatedAt     = $data['updated_at']      ?? gmdate('Y-m-d\TH:i:s\Z');
        $this->retryCount    = $data['retry_count']     ?? 0;
        $this->nextRunAfter  = $data['next_run_after']  ?? '';
        $this->recentErrors  = $data['recent_errors']   ?? [];
    }

    public function toArray(): array
    {
        return [
            'id'              => $this->id,
            'status'          => $this->status,
            'target_type'     => $this->targetType,
            'file_path'       => $this->filePath,
            'mapping'         => $this->mapping,
            'cpt'             => $this->cpt,
            'upsert_key'      => $this->upsertKey,
            'total_rows'      => $this->totalRows,
            'processed_rows'  => $this->processedRows,
            'created_count'   => $this->createdCount,
            'updated_count'   => $this->updatedCount,
            'error_count'     => $this->errorCount,
            'chunk_size'      => $this->chunkSize,
            'log_job_id'      => $this->logJobId,
            'created_at'      => $this->createdAt,
            'updated_at'      => $this->updatedAt,
            'retry_count'     => $this->retryCount,
            'next_run_after'  => $this->nextRunAfter,
            'recent_errors'   => $this->recentErrors,
        ];
    }

    // ── State queries ──

    public function isFinished(): bool
    {
        return in_array($this->status, [self::STATUS_COMPLETED, self::STATUS_FAILED], true);
    }

    /**
     * Whether the job can be retried (not exceeded MAX_RETRIES).
     */
    public function canRetry(): bool
    {
        return $this->retryCount < self::MAX_RETRIES;
    }

    /**
     * Whether the job is eligible to run right now.
     * False if nextRunAfter is set and still in the future (backoff active).
     */
    public function canRunNow(): bool
    {
        if ($this->nextRunAfter === '') {
            return true;
        }
        return strtotime($this->nextRunAfter) <= time();
    }

    /**
     * Whether the job is in the "active" lifecycle (not done, not permanently failed).
     */
    public function isActive(): bool
    {
        return in_array($this->status, [self::STATUS_PENDING, self::STATUS_PROCESSING], true);
    }

    public function getProgressPercent(): float
    {
        if ($this->totalRows === 0) {
            return 0.0;
        }
        return round(($this->processedRows / $this->totalRows) * 100, 1);
    }

    // ── State transitions ──

    /**
     * Apply exponential backoff after a failure.
     * Increments retryCount and sets nextRunAfter.
     * If max retries exceeded, status stays as failed.
     */
    public function applyBackoff(): void
    {
        $delayIndex = min($this->retryCount, count(self::BACKOFF) - 1);
        $delaySec   = self::BACKOFF[$delayIndex];

        $this->nextRunAfter = gmdate('Y-m-d\TH:i:s\Z', time() + $delaySec);
        $this->retryCount++;
    }

    /**
     * Get the backoff delay in seconds for the current retry attempt.
     */
    public function getBackoffSeconds(): int
    {
        $delayIndex = min($this->retryCount, count(self::BACKOFF) - 1);
        return self::BACKOFF[$delayIndex];
    }

    /**
     * Human-readable remaining backoff time, or empty if ready.
     */
    public function getBackoffRemaining(): string
    {
        if ($this->nextRunAfter === '' || $this->canRunNow()) {
            return '';
        }
        $remaining = strtotime($this->nextRunAfter) - time();
        if ($remaining <= 0) {
            return '';
        }
        if ($remaining < 60) {
            return $remaining . 's';
        }
        return ceil($remaining / 60) . 'min';
    }
}
