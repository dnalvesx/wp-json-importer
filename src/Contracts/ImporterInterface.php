<?php
declare(strict_types=1);

namespace Ftd\ImportadorObras\Contracts;

/**
 * Contract for row-level import logic.
 */
interface ImporterInterface
{
    /**
     * Import a single row of data.
     *
     * @param array<string, mixed> $rowData  Raw row from the parsed file
     * @param array<string, string> $mapping  WP field => JSON key mapping
     * @param string $cpt       Target custom post type slug
     * @param string $upsertKey Field used for deduplication
     * @return int              Created/updated post ID, or 0 on skip/failure
     */
    public function importRow(array $rowData, array $mapping, string $cpt, string $upsertKey): int;
}
