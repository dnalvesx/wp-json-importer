<?php
declare(strict_types=1);

namespace Ftd\ImportadorObras\Importer;

use Generator;
use RuntimeException;

/**
 * Streaming JSON reader for top-level arrays.
 *
 * Uses a single-pass tokenizer that emits one decoded element at a time
 * without holding the whole array in memory. Designed for the import
 * use case where the file is a JSON array of objects (one per row).
 *
 * Memory usage: O(largest single element), not O(file size).
 *
 * Supports skipping to a given offset, so a chunked importer can
 * resume mid-file without re-decoding earlier rows.
 */
class JsonStreamReader
{
    /**
     * Yield decoded elements from a top-level JSON array.
     *
     * @param string $filePath Absolute path to the JSON file
     * @param int    $skipFirst Number of elements to skip from the start
     * @param int    $maxItems Stop after yielding this many items (0 = no limit)
     * @return Generator<int, array<string, mixed>>
     * @throws RuntimeException
     */
    public static function stream(string $filePath, int $skipFirst = 0, int $maxItems = 0): Generator
    {
        if (!file_exists($filePath) || !is_readable($filePath)) {
            throw new RuntimeException('Arquivo JSON não encontrado ou ilegível.');
        }

        $handle = fopen($filePath, 'r');
        if ($handle === false) {
            throw new RuntimeException('Falha ao abrir o arquivo JSON.');
        }

        try {
            $state = self::skipWhitespace($handle);
            if ($state !== '[') {
                throw new RuntimeException('JSON deve ser um array no nível raiz.');
            }

            $skipped = 0;
            $yielded = 0;
            $index   = 0;

            while (true) {
                $next = self::skipWhitespace($handle);
                if ($next === false) {
                    throw new RuntimeException('Fim de arquivo inesperado.');
                }
                if ($next === ']') {
                    return; // End of array
                }
                if ($next === ',') {
                    continue;
                }

                // Push the character back and read one full JSON value
                fseek($handle, -1, SEEK_CUR);
                $raw = self::readJsonValue($handle);

                if ($skipped < $skipFirst) {
                    $skipped++;
                    $index++;
                    continue;
                }

                $decoded = json_decode($raw, true);
                if ($decoded === null && json_last_error() !== JSON_ERROR_NONE) {
                    // Skip malformed elements rather than abort the whole import
                    $index++;
                    continue;
                }

                yield $index => $decoded;
                $index++;
                $yielded++;

                if ($maxItems > 0 && $yielded >= $maxItems) {
                    return;
                }
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * Count elements in a top-level JSON array without holding them in memory.
     */
    public static function countElements(string $filePath): int
    {
        if (!file_exists($filePath)) {
            return 0;
        }

        $handle = fopen($filePath, 'r');
        if ($handle === false) {
            return 0;
        }

        $count = 0;
        try {
            $state = self::skipWhitespace($handle);
            if ($state !== '[') {
                return 0;
            }

            while (true) {
                $next = self::skipWhitespace($handle);
                if ($next === false || $next === ']') {
                    return $count;
                }
                if ($next === ',') {
                    continue;
                }

                fseek($handle, -1, SEEK_CUR);
                self::skipJsonValue($handle);
                $count++;
            }
        } finally {
            fclose($handle);
        }

        return $count;
    }

    // ── Internal tokenizer ──────────────────────────────────────

    /**
     * Read a single JSON value (object, array, string, number, bool, null)
     * and return its raw string form.
     *
     * @param resource $handle
     */
    private static function readJsonValue($handle): string
    {
        $first = fread($handle, 1);
        if ($first === '' || $first === false) {
            throw new RuntimeException('Fim de arquivo lendo valor JSON.');
        }

        if ($first === '{' || $first === '[') {
            return $first . self::readBalanced($handle, $first);
        }
        if ($first === '"') {
            return $first . self::readString($handle);
        }

        // Number, true, false, null — read until separator
        $buffer = $first;
        while (($ch = fread($handle, 1)) !== '' && $ch !== false) {
            if ($ch === ',' || $ch === ']' || $ch === '}' || ctype_space($ch)) {
                fseek($handle, -1, SEEK_CUR);
                break;
            }
            $buffer .= $ch;
        }
        return $buffer;
    }

    /**
     * Skip a single JSON value without buffering it.
     *
     * @param resource $handle
     */
    private static function skipJsonValue($handle): void
    {
        $first = fread($handle, 1);
        if ($first === '' || $first === false) {
            return;
        }

        if ($first === '{' || $first === '[') {
            self::readBalanced($handle, $first);
            return;
        }
        if ($first === '"') {
            self::readString($handle);
            return;
        }

        while (($ch = fread($handle, 1)) !== '' && $ch !== false) {
            if ($ch === ',' || $ch === ']' || $ch === '}' || ctype_space($ch)) {
                fseek($handle, -1, SEEK_CUR);
                return;
            }
        }
    }

    /**
     * Read until the matching closing bracket, respecting nested
     * brackets and string literals.
     *
     * @param resource $handle
     */
    private static function readBalanced($handle, string $opener): string
    {
        $closer = $opener === '{' ? '}' : ']';
        $depth  = 1;
        $buffer = '';

        while (($ch = fread($handle, 1)) !== '' && $ch !== false) {
            $buffer .= $ch;

            if ($ch === '"') {
                $buffer .= self::readString($handle);
                continue;
            }

            if ($ch === $opener) {
                $depth++;
            } elseif ($ch === $closer) {
                $depth--;
                if ($depth === 0) {
                    return $buffer;
                }
            }
        }

        throw new RuntimeException('JSON malformado: bracket sem fechamento.');
    }

    /**
     * Read a JSON string literal (the opening " has already been consumed).
     * Returns everything up to and including the closing ".
     *
     * @param resource $handle
     */
    private static function readString($handle): string
    {
        $buffer = '';
        while (($ch = fread($handle, 1)) !== '' && $ch !== false) {
            $buffer .= $ch;
            if ($ch === '\\') {
                // Escape sequence — consume next character verbatim
                $next = fread($handle, 1);
                if ($next !== false && $next !== '') {
                    $buffer .= $next;
                }
                continue;
            }
            if ($ch === '"') {
                return $buffer;
            }
        }
        throw new RuntimeException('JSON malformado: string sem fechamento.');
    }

    /**
     * Read characters until a non-whitespace one is found.
     * Returns that character, or false on EOF.
     *
     * @param resource $handle
     * @return string|false
     */
    private static function skipWhitespace($handle)
    {
        while (($ch = fread($handle, 1)) !== '' && $ch !== false) {
            if (!ctype_space($ch)) {
                return $ch;
            }
        }
        return false;
    }
}
