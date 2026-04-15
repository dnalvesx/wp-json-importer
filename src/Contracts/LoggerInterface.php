<?php
declare(strict_types=1);

namespace Ftd\ImportadorObras\Contracts;

/**
 * Structured logger contract.
 * Inspired by PSR-3 but zero-dependency.
 */
interface LoggerInterface
{
    public function info(string $message, array $context = []): void;
    public function warning(string $message, array $context = []): void;
    public function error(string $message, array $context = []): void;

    /**
     * Return all log entries for this logger session.
     * @return array<array{timestamp: string, level: string, message: string, context: array}>
     */
    public function getEntries(): array;
}
