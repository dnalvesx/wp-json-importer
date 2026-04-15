<?php
declare(strict_types=1);

namespace Ftd\ImportadorObras\Queue;

/**
 * Value object representing an import job.
 */
class ImportJob
{
    // Status constants
    public const STATUS_PENDING    = 'pending';
    public const STATUS_PROCESSING = 'processing';
    public const STATUS_COMPLETED  = 'completed';
    public const STATUS_FAILED     = 'failed';

    public string $id;
    public string $status;
    public string $filePath;
    public array $mapping;
    public string $cpt;
    public string $upsertKey;
    public int $totalRows;
    public int $processedRows;
    public int $createdCount;
    public int $updatedCount;
    public int $errorCount;
    public int $chunkSize;
    public string $logJobId;
    public string $createdAt;
    public string $updatedAt;

    /** @var array<string> Last N error messages for quick display */
    public array $recentErrors;

    public function __construct(array $data = [])
    {
        $this->id            = $data['id']             ?? wp_generate_uuid4();
        $this->status        = $data['status']         ?? self::STATUS_PENDING;
        $this->filePath      = $data['file_path']      ?? '';
        $this->mapping       = $data['mapping']        ?? [];
        $this->cpt           = $data['cpt']            ?? '';
        $this->upsertKey     = $data['upsert_key']     ?? 'post_title';
        $this->totalRows     = $data['total_rows']     ?? 0;
        $this->processedRows = $data['processed_rows'] ?? 0;
        $this->createdCount  = $data['created_count']  ?? 0;
        $this->updatedCount  = $data['updated_count']  ?? 0;
        $this->errorCount    = $data['error_count']    ?? 0;
        $this->chunkSize     = $data['chunk_size']     ?? 50;
        $this->logJobId      = $data['log_job_id']     ?? '';
        $this->createdAt     = $data['created_at']     ?? gmdate('Y-m-d\TH:i:s\Z');
        $this->updatedAt     = $data['updated_at']     ?? gmdate('Y-m-d\TH:i:s\Z');
        $this->recentErrors  = $data['recent_errors']  ?? [];
    }

    public function toArray(): array
    {
        return [
            'id'             => $this->id,
            'status'         => $this->status,
            'file_path'      => $this->filePath,
            'mapping'        => $this->mapping,
            'cpt'            => $this->cpt,
            'upsert_key'     => $this->upsertKey,
            'total_rows'     => $this->totalRows,
            'processed_rows' => $this->processedRows,
            'created_count'  => $this->createdCount,
            'updated_count'  => $this->updatedCount,
            'error_count'    => $this->errorCount,
            'chunk_size'     => $this->chunkSize,
            'log_job_id'     => $this->logJobId,
            'created_at'     => $this->createdAt,
            'updated_at'     => $this->updatedAt,
            'recent_errors'  => $this->recentErrors,
        ];
    }

    public function isFinished(): bool
    {
        return in_array($this->status, [self::STATUS_COMPLETED, self::STATUS_FAILED], true);
    }

    public function getProgressPercent(): float
    {
        if ($this->totalRows === 0) {
            return 0.0;
        }
        return round(($this->processedRows / $this->totalRows) * 100, 1);
    }
}
