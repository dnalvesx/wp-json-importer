<?php
declare(strict_types=1);

namespace Ftd\ImportadorObras\Common;

use Ftd\ImportadorObras\Contracts\LoggerInterface;

/**
 * File-based structured logger.
 *
 * Writes JSON-lines to wp-content/uploads/ftd-logs/.
 * Each import job gets its own log file identified by $jobId.
 */
class ImportLogger implements LoggerInterface
{
    private string $logDir;
    private string $jobId;

    /** @var array<array{timestamp: string, level: string, message: string, context: array}> */
    private array $entries = [];

    /** @var resource|null */
    private $fileHandle = null;

    public function __construct(string $jobId = '')
    {
        $uploadDir = wp_upload_dir();
        $this->logDir = trailingslashit($uploadDir['basedir']) . 'ftd-logs';
        $this->jobId = $jobId ?: wp_generate_uuid4();

        $this->ensureLogDirectory();
    }

    public function getJobId(): string
    {
        return $this->jobId;
    }

    public function info(string $message, array $context = []): void
    {
        $this->log('info', $message, $context);
    }

    public function warning(string $message, array $context = []): void
    {
        $this->log('warning', $message, $context);
    }

    public function error(string $message, array $context = []): void
    {
        $this->log('error', $message, $context);
    }

    /**
     * @return array<array{timestamp: string, level: string, message: string, context: array}>
     */
    public function getEntries(): array
    {
        return $this->entries;
    }

    /**
     * Get only error-level entries.
     */
    public function getErrors(): array
    {
        return array_values(array_filter(
            $this->entries,
            fn(array $e) => $e['level'] === 'error'
        ));
    }

    /**
     * Summary counters for the log session.
     *
     * @return array{info: int, warning: int, error: int, total: int}
     */
    public function getSummary(): array
    {
        $counts = ['info' => 0, 'warning' => 0, 'error' => 0];
        foreach ($this->entries as $entry) {
            $counts[$entry['level']] = ($counts[$entry['level']] ?? 0) + 1;
        }
        $counts['total'] = count($this->entries);
        return $counts;
    }

    /**
     * Read a log file from disk and return parsed entries.
     *
     * @return array<array{timestamp: string, level: string, message: string, context: array}>
     */
    public static function readLog(string $jobId): array
    {
        $uploadDir = wp_upload_dir();
        $logFile = trailingslashit($uploadDir['basedir']) . 'ftd-logs/' . sanitize_file_name($jobId) . '.jsonl';

        if (!file_exists($logFile)) {
            return [];
        }

        $entries = [];
        $lines = file($logFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        foreach ($lines as $line) {
            $entry = json_decode($line, true);
            if (is_array($entry)) {
                $entries[] = $entry;
            }
        }

        return $entries;
    }

    /**
     * List all available log files, newest first.
     *
     * @return array<array{job_id: string, file: string, size: int, modified: int}>
     */
    public static function listLogs(): array
    {
        $uploadDir = wp_upload_dir();
        $logDir = trailingslashit($uploadDir['basedir']) . 'ftd-logs';

        if (!is_dir($logDir)) {
            return [];
        }

        $files = glob($logDir . '/*.jsonl');
        $logs = [];

        foreach ($files as $file) {
            $logs[] = [
                'job_id'   => basename($file, '.jsonl'),
                'file'     => $file,
                'size'     => filesize($file),
                'modified' => filemtime($file),
            ];
        }

        // Newest first
        usort($logs, fn($a, $b) => $b['modified'] <=> $a['modified']);

        return $logs;
    }

    public function __destruct()
    {
        if ($this->fileHandle !== null) {
            fclose($this->fileHandle);
        }
    }

    // ── Internal ──────────────────────────────────────────────

    private function log(string $level, string $message, array $context): void
    {
        $entry = [
            'timestamp' => gmdate('Y-m-d\TH:i:s\Z'),
            'level'     => $level,
            'message'   => $message,
            'context'   => $context,
        ];

        $this->entries[] = $entry;
        $this->writeToDisk($entry);
    }

    private function writeToDisk(array $entry): void
    {
        if ($this->fileHandle === null) {
            $filePath = $this->logDir . '/' . sanitize_file_name($this->jobId) . '.jsonl';
            $this->fileHandle = fopen($filePath, 'a');
            if ($this->fileHandle === false) {
                $this->fileHandle = null;
                return;
            }
        }

        fwrite($this->fileHandle, wp_json_encode($entry) . "\n");
        fflush($this->fileHandle);
    }

    private function ensureLogDirectory(): void
    {
        if (!is_dir($this->logDir)) {
            wp_mkdir_p($this->logDir);
        }

        // Protect log directory from public access
        $htaccess = $this->logDir . '/.htaccess';
        if (!file_exists($htaccess)) {
            file_put_contents($htaccess, "Deny from all\n");
        }

        $indexFile = $this->logDir . '/index.php';
        if (!file_exists($indexFile)) {
            file_put_contents($indexFile, "<?php // Silence is golden.\n");
        }
    }
}
