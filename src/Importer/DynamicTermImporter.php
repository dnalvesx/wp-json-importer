<?php
declare(strict_types=1);

namespace Ftd\ImportadorObras\Importer;

use Ftd\ImportadorObras\Common\Sanitizer;
use Ftd\ImportadorObras\Contracts\ImporterInterface;
use Ftd\ImportadorObras\Contracts\LoggerInterface;

/**
 * Imports rows into a WordPress taxonomy as terms.
 *
 * Parallel to DynamicImporter but uses term APIs (wp_insert_term,
 * wp_update_term, update_term_meta) instead of post APIs.
 *
 * Field mapping accepts:
 *   - name        (required, the term name)
 *   - slug        (optional)
 *   - description (optional)
 *   - parent      (optional — by name, slug, or ID; auto-resolved within the same taxonomy)
 *   - any ACF field registered for the taxonomy (stored as term meta via update_field)
 *   - any other key → stored via update_term_meta
 */
class DynamicTermImporter implements ImporterInterface
{
    private ?FieldTypeResolver $resolver = null;
    private ?LoggerInterface   $logger   = null;

    /** @var array<string, int> upsert_value => term_id, primed per chunk */
    private array $upsertCache = [];

    /** 'created'|'updated'|'skipped' */
    private string $lastOperationType = 'skipped';

    public function setResolver(FieldTypeResolver $resolver): void
    {
        $this->resolver = $resolver;
    }

    public function setLogger(LoggerInterface $logger): void
    {
        $this->logger = $logger;
    }

    public function getLastOperationType(): string
    {
        return $this->lastOperationType;
    }

    /**
     * Pre-load existing term IDs for a whole chunk in one query.
     *
     * @param string[] $upsertValues
     */
    public function preloadUpsertCache(array $upsertValues, string $taxonomy, string $upsertKey): void
    {
        $this->upsertCache = [];

        if (empty($upsertValues)) {
            return;
        }

        $upsertValues = array_values(array_unique(array_filter(array_map('strval', $upsertValues))));

        global $wpdb;

        if ($upsertKey === 'name' || $upsertKey === 'slug') {
            $column      = $upsertKey === 'name' ? 't.name' : 't.slug';
            $placeholders = implode(',', array_fill(0, count($upsertValues), '%s'));

            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT t.term_id, {$column} AS lookup_value
                   FROM {$wpdb->terms} t
             INNER JOIN {$wpdb->term_taxonomy} tt ON t.term_id = tt.term_id
                  WHERE tt.taxonomy = %s
                    AND {$column} IN ($placeholders)",
                array_merge([$taxonomy], $upsertValues)
            ));
            foreach ($rows as $row) {
                $this->upsertCache[(string) $row->lookup_value] = (int) $row->term_id;
            }
            return;
        }

        // Fallback: upsert by term meta
        $placeholders = implode(',', array_fill(0, count($upsertValues), '%s'));
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT tm.term_id, tm.meta_value
               FROM {$wpdb->termmeta} tm
         INNER JOIN {$wpdb->term_taxonomy} tt ON tm.term_id = tt.term_id
              WHERE tt.taxonomy = %s
                AND tm.meta_key IN ('_ftd_external_id', %s)
                AND tm.meta_value IN ($placeholders)",
            array_merge([$taxonomy, $upsertKey], $upsertValues)
        ));
        foreach ($rows as $row) {
            $this->upsertCache[(string) $row->meta_value] = (int) $row->term_id;
        }
    }

    /**
     * @param array  $rowData
     * @param array  $mapping    WP field => JSON key
     * @param string $taxonomy   Target taxonomy slug
     * @param string $upsertKey  Field used to dedupe (name, slug, or term meta key)
     */
    public function importRow(array $rowData, array $mapping, string $taxonomy, string $upsertKey): int
    {
        $jsonKeyForUpsert = $mapping[$upsertKey] ?? null;
        $upsertValue      = $jsonKeyForUpsert ? ($rowData[$jsonKeyForUpsert] ?? '') : '';

        if (empty($upsertValue)) {
            $this->lastOperationType = 'skipped';
            $this->log('warning', 'Linha ignorada: valor de upsert vazio', [
                'upsert_key' => $upsertKey,
            ]);
            return 0;
        }

        // Resolve term name — required by WP. Falls back to the upsert value.
        $name = isset($mapping['name']) && isset($rowData[$mapping['name']])
            ? sanitize_text_field((string) $rowData[$mapping['name']])
            : sanitize_text_field((string) $upsertValue);

        if ($name === '') {
            $this->lastOperationType = 'skipped';
            $this->log('warning', 'Linha ignorada: nome do termo vazio', [
                'upsert_value' => $upsertValue,
            ]);
            return 0;
        }

        // Build wp_insert_term / wp_update_term args
        $args = [];
        if (isset($mapping['slug']) && isset($rowData[$mapping['slug']])) {
            $args['slug'] = sanitize_title((string) $rowData[$mapping['slug']]);
        }
        if (isset($mapping['description']) && isset($rowData[$mapping['description']])) {
            $args['description'] = wp_kses_post((string) $rowData[$mapping['description']]);
        }
        if (isset($mapping['parent']) && isset($rowData[$mapping['parent']])) {
            $parentId = $this->resolveParent((string) $rowData[$mapping['parent']], $taxonomy);
            if ($parentId > 0) {
                $args['parent'] = $parentId;
            }
        }

        $termId  = $this->findExistingTerm($taxonomy, $upsertKey, (string) $upsertValue);
        $isUpdate = $termId > 0;

        if ($isUpdate) {
            $args['name'] = $name;
            $result = wp_update_term($termId, $taxonomy, $args);
        } else {
            $result = wp_insert_term($name, $taxonomy, $args);
        }

        if (is_wp_error($result)) {
            // wp_insert_term returns term_exists error with the existing term_id
            $existingId = $result->get_error_data();
            if (is_array($existingId) && isset($existingId['term_id'])) {
                $termId = (int) $existingId['term_id'];
                $this->lastOperationType = 'updated';
            } else {
                $this->lastOperationType = 'skipped';
                $this->log('error', 'Falha ao salvar termo', [
                    'upsert_value' => $upsertValue,
                    'wp_error'     => $result->get_error_message(),
                ]);
                return 0;
            }
        } else {
            $termId = (int) $result['term_id'];
            $this->lastOperationType = $isUpdate ? 'updated' : 'created';
        }

        $this->upsertCache[(string) $upsertValue] = $termId;

        // Persist external_id for reliable future upserts
        if ($upsertKey !== 'name' && $upsertKey !== 'slug') {
            update_term_meta($termId, '_ftd_external_id', sanitize_text_field((string) $upsertValue));
            update_term_meta($termId, '_ftd_upsert_key', sanitize_text_field($upsertKey));
        }

        // Process remaining mapped fields (ACF + custom term meta)
        $nativeKeys = ['name', 'slug', 'description', 'parent'];
        foreach ($mapping as $wpField => $jsonKey) {
            if (in_array($wpField, $nativeKeys, true)) {
                continue;
            }

            $rawValue = $rowData[$jsonKey] ?? null;
            if ($rawValue === null) {
                continue;
            }

            // ACF fields use update_field with a term reference: "term_{$termId}"
            // for older ACF, or a "{$taxonomy}_{$termId}" prefixed string.
            // Since ACF 5+, passing "term_{$termId}" works for any taxonomy.
            if (function_exists('update_field')) {
                $resolvedValue = $this->resolveFieldValue($wpField, $rawValue, 0);
                update_field($wpField, $resolvedValue, 'term_' . $termId);
            } else {
                update_term_meta($termId, $wpField, sanitize_text_field((string) $rawValue));
            }
        }

        $action = $isUpdate ? 'atualizado' : 'criado';
        $this->log('info', "Termo {$action}", [
            'term_id'      => $termId,
            'name'         => $name,
            'taxonomy'     => $taxonomy,
            'upsert_value' => $upsertValue,
        ]);

        return $termId;
    }

    private function findExistingTerm(string $taxonomy, string $upsertKey, string $upsertValue): int
    {
        $cacheKey = $upsertValue;
        if (isset($this->upsertCache[$cacheKey])) {
            return $this->upsertCache[$cacheKey];
        }

        if ($upsertKey === 'name') {
            $term = get_term_by('name', $upsertValue, $taxonomy);
            return $term ? (int) $term->term_id : 0;
        }

        if ($upsertKey === 'slug') {
            $term = get_term_by('slug', $upsertValue, $taxonomy);
            return $term ? (int) $term->term_id : 0;
        }

        // Lookup by term meta — try _ftd_external_id first
        $terms = get_terms([
            'taxonomy'   => $taxonomy,
            'hide_empty' => false,
            'number'     => 1,
            'fields'     => 'ids',
            'meta_query' => [
                'relation' => 'OR',
                ['key' => '_ftd_external_id', 'value' => $upsertValue, 'compare' => '='],
                ['key' => $upsertKey,         'value' => $upsertValue, 'compare' => '='],
            ],
        ]);

        if (is_wp_error($terms) || empty($terms)) {
            return 0;
        }

        return (int) $terms[0];
    }

    /**
     * Resolve a parent reference (numeric ID, name, or slug) to a term ID
     * within the same taxonomy.
     */
    private function resolveParent(string $value, string $taxonomy): int
    {
        $value = trim($value);
        if ($value === '') {
            return 0;
        }
        if (ctype_digit($value)) {
            return (int) $value;
        }

        $term = get_term_by('slug', $value, $taxonomy)
             ?: get_term_by('name', $value, $taxonomy);

        return $term ? (int) $term->term_id : 0;
    }

    private function resolveFieldValue(string $fieldName, mixed $rawValue, int $postId): mixed
    {
        if ($this->resolver !== null && $this->resolver->hasField($fieldName)) {
            return $this->resolver->resolve($fieldName, $rawValue, $postId);
        }
        return is_string($rawValue) ? sanitize_text_field($rawValue) : $rawValue;
    }

    private function log(string $level, string $message, array $context = []): void
    {
        if ($this->logger === null) {
            return;
        }
        match ($level) {
            'info'    => $this->logger->info($message, $context),
            'warning' => $this->logger->warning($message, $context),
            'error'   => $this->logger->error($message, $context),
            default   => $this->logger->info($message, $context),
        };
    }
}
