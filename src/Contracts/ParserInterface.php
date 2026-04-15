<?php
declare(strict_types=1);

namespace Ftd\ImportadorObras\Contracts;

use Generator;

/**
 * Contract for file parsers (CSV, JSON, etc.).
 */
interface ParserInterface
{
    /**
     * Yield associative arrays from a data file.
     *
     * @param string $filePath Absolute path to the file
     * @return Generator<int, array<string, mixed>>
     */
    public function getRows(string $filePath): Generator;
}
