<?php
declare(strict_types=1);

namespace Ftd\ImportadorObras\Importer;

use Ftd\ImportadorObras\Common\Sanitizer;
use Ftd\ImportadorObras\Contracts\ImporterInterface;
use Ftd\ImportadorObras\Contracts\LoggerInterface;

class DynamicImporter implements ImporterInterface
{
    private ?FieldTypeResolver $resolver = null;
    private ?LoggerInterface $logger    = null;

    /** @var array<string, int> upsert_value => post_id pre-loaded before a chunk */
    private array $upsertCache = [];

    /** 'created'|'updated'|'skipped' — set after each importRow() call */
    private string $lastOperationType = 'skipped';

    /**
     * Pre-load existing post IDs for a whole chunk in a single query,
     * eliminating the per-row N+1 lookup during import.
     *
     * @param string[] $upsertValues Values to look up (e.g. ISBNs, titles)
     */
    public function preloadUpsertCache(array $upsertValues, string $cpt, string $upsertKey): void
    {
        $this->upsertCache = [];

        if (empty($upsertValues)) {
            return;
        }

        global $wpdb;
        $upsertValues = array_values(array_unique(array_filter(array_map('strval', $upsertValues))));
        $placeholders = implode(',', array_fill(0, count($upsertValues), '%s'));

        if ($upsertKey === 'post_title') {
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT ID, post_title
                   FROM {$wpdb->posts}
                  WHERE post_type = %s
                    AND post_status != 'trash'
                    AND post_title IN ($placeholders)",
                array_merge([$cpt], $upsertValues)
            ));
            foreach ($rows as $row) {
                $this->upsertCache[$row->post_title] = (int) $row->ID;
            }
        } else {
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT p.ID, pm.meta_value
                   FROM {$wpdb->posts} p
             INNER JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id
                  WHERE p.post_type = %s
                    AND p.post_status != 'trash'
                    AND pm.meta_key IN ('_ftd_external_id', %s)
                    AND pm.meta_value IN ($placeholders)",
                array_merge([$cpt, $upsertKey], $upsertValues)
            ));
            foreach ($rows as $row) {
                $this->upsertCache[$row->meta_value] = (int) $row->ID;
            }
        }
    }

    /**
     * Whether the last importRow() call created a new post, updated one, or skipped.
     */
    public function getLastOperationType(): string
    {
        return $this->lastOperationType;
    }

    /**
     * Optionally inject a FieldTypeResolver for type-aware imports.
     */
    public function setResolver(FieldTypeResolver $resolver): void
    {
        $this->resolver = $resolver;
    }

    /**
     * Inject a structured logger.
     */
    public function setLogger(LoggerInterface $logger): void
    {
        $this->logger = $logger;
    }

    /**
     * @param array  $rowData  Uma linha/objeto do arquivo JSON
     * @param array  $mapping  O "De/Para" feito na tela
     * @param string $cpt      O tipo de post destino
     * @param string $upsertKey A chave de busca para não duplicar
     */
    public function importRow(array $rowData, array $mapping, string $cpt, string $upsertKey): int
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

        $postData = [
            'post_type'   => $cpt,
            'post_status' => 'publish',
        ];

        if (isset($mapping['post_title']) && isset($rowData[$mapping['post_title']])) {
            $postData['post_title'] = sanitize_text_field((string)$rowData[$mapping['post_title']]);
        } else {
            $postData['post_title'] = sanitize_text_field((string)$upsertValue);
        }

        if (isset($mapping['post_content']) && isset($rowData[$mapping['post_content']])) {
            $postData['post_content'] = Sanitizer::cleanHtml((string)$rowData[$mapping['post_content']]);
        }

        if (isset($mapping['post_excerpt']) && isset($rowData[$mapping['post_excerpt']])) {
            $postData['post_excerpt'] = sanitize_text_field((string)$rowData[$mapping['post_excerpt']]);
        }

        $postId = $this->findExistingPost($cpt, $upsertKey, $upsertValue);
        $isUpdate = $postId > 0;

        if ($isUpdate) {
            $postData['ID'] = $postId;
            $result = wp_update_post($postData, true);
        } else {
            $result = wp_insert_post($postData, true);
        }

        if (is_wp_error($result)) {
            $this->lastOperationType = 'skipped';
            $this->log('error', 'Falha ao salvar post', [
                'upsert_value' => $upsertValue,
                'wp_error'     => $result->get_error_message(),
            ]);
            return 0;
        }

        $postId = (int) $result;
        $this->lastOperationType = $isUpdate ? 'updated' : 'created';
        // Keep cache warm for subsequent duplicate rows in the same chunk
        $this->upsertCache[(string) $upsertValue] = $postId;

        // Store external_id as post meta for reliable future upserts
        if ($upsertKey !== 'post_title') {
            update_post_meta($postId, '_ftd_external_id', sanitize_text_field((string)$upsertValue));
            update_post_meta($postId, '_ftd_upsert_key', sanitize_text_field($upsertKey));
        }

        // Handle featured image (post thumbnail)
        if (isset($mapping['featured_image']) && isset($rowData[$mapping['featured_image']])) {
            $imageUrl = (string) ($rowData[$mapping['featured_image']] ?? '');
            if (!empty($imageUrl)) {
                $attachmentId = Sanitizer::sideloadImage($imageUrl, $postId);
                if ($attachmentId > 0) {
                    set_post_thumbnail($postId, $attachmentId);
                } else {
                    $this->log('warning', 'Imagem destacada não pôde ser importada', [
                        'post_id'   => $postId,
                        'image_url' => $imageUrl,
                    ]);
                }
            }
        }

        // Process the mapped fields
        foreach ($mapping as $wpField => $jsonKey) {
            if (in_array($wpField, ['post_title', 'post_content', 'post_excerpt', 'featured_image'])) {
                continue;
            }

            $rawValue = $rowData[$jsonKey] ?? null;
            if ($rawValue === null) {
                continue;
            }

            // Native taxonomy prefix (tax_)
            if (strpos($wpField, 'tax_') === 0) {
                $taxSlug = str_replace('tax_', '', $wpField);
                $termsArray = Sanitizer::formatTerms((string)$rawValue);
                wp_set_object_terms($postId, $termsArray, $taxSlug, false);

                // Also update the corresponding ACF field (critical for acfe_taxonomy_terms
                // fields with save_terms=0, which store values in post meta, not the taxonomy table)
                if ($this->resolver !== null && function_exists('update_field')) {
                    $acfFields = $this->resolver->findFieldsByTaxonomy($taxSlug);
                    foreach ($acfFields as $acfFieldName) {
                        // Only update if this ACF field is NOT already separately mapped
                        // (to avoid double-processing)
                        if (!isset($mapping[$acfFieldName])) {
                            $resolvedValue = $this->resolver->resolve($acfFieldName, $rawValue, $postId);
                            update_field($acfFieldName, $resolvedValue, $postId);
                        }
                    }
                }

                continue;
            }

            // ACF field — use type-aware resolver when available
            if (function_exists('update_field')) {
                $resolvedValue = $this->resolveFieldValue($wpField, $rawValue, $postId);
                update_field($wpField, $resolvedValue, $postId);
            } else {
                update_post_meta($postId, $wpField, sanitize_text_field((string)$rawValue));
            }
        }

        clean_post_cache($postId);

        $action = $isUpdate ? 'atualizado' : 'criado';
        $this->log('info', "Post {$action}", [
            'post_id'      => $postId,
            'post_title'   => $postData['post_title'] ?? '',
            'upsert_key'   => $upsertKey,
            'upsert_value' => $upsertValue,
        ]);

        return $postId;
    }

    /**
     * Find an existing post by upsert key/value.
     * Checks the pre-loaded cache first to avoid per-row DB queries.
     */
    private function findExistingPost(string $cpt, string $upsertKey, mixed $upsertValue): int
    {
        // Fast path: check pre-loaded batch cache
        $cacheKey = (string) $upsertValue;
        if (isset($this->upsertCache[$cacheKey])) {
            return $this->upsertCache[$cacheKey];
        }

        if ($upsertKey === 'post_title') {
            $query = new \WP_Query([
                'post_type'      => $cpt,
                'post_status'    => 'any',
                'title'          => (string) $upsertValue,
                'posts_per_page' => 1,
                'fields'         => 'ids',
                'no_found_rows'  => true,
            ]);
            return !empty($query->posts) ? $query->posts[0] : 0;
        }

        // Try _ftd_external_id first (our canonical idempotency key)
        $query = new \WP_Query([
            'post_type'      => $cpt,
            'post_status'    => 'any',
            'posts_per_page' => 1,
            'fields'         => 'ids',
            'no_found_rows'  => true,
            'meta_query'     => [
                'relation' => 'OR',
                [
                    'key'     => '_ftd_external_id',
                    'value'   => (string) $upsertValue,
                    'compare' => '=',
                ],
                [
                    'key'     => $upsertKey,
                    'value'   => $upsertValue,
                    'compare' => '=',
                ],
            ],
        ]);

        return !empty($query->posts) ? $query->posts[0] : 0;
    }

    /**
     * Resolve a field value using the FieldTypeResolver if available,
     * otherwise fall back to basic sanitization.
     */
    private function resolveFieldValue(string $fieldName, mixed $rawValue, int $postId): mixed
    {
        if ($this->resolver !== null && $this->resolver->hasField($fieldName)) {
            return $this->resolver->resolve($fieldName, $rawValue, $postId);
        }

        // Fallback: basic handling
        if ($fieldName === 'item_relacionado') {
            return Sanitizer::formatRelationships((string)$rawValue);
        }

        return is_string($rawValue) ? sanitize_text_field($rawValue) : $rawValue;
    }

    /**
     * Log a message if a logger is available.
     */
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