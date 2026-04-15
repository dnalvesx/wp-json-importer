<?php
declare(strict_types=1);

namespace Ftd\ImportadorObras\Importer;

use Ftd\ImportadorObras\Common\Sanitizer;

class DynamicImporter
{
    private ?FieldTypeResolver $resolver = null;

    /**
     * Optionally inject a FieldTypeResolver for type-aware imports.
     */
    public function setResolver(FieldTypeResolver $resolver): void
    {
        $this->resolver = $resolver;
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

        if ($postId > 0) {
            $postData['ID'] = $postId;
            wp_update_post($postData);
        } else {
            $postId = wp_insert_post($postData);
        }

        if (is_wp_error($postId) || $postId === 0) {
            return 0;
        }

        // Handle featured image (post thumbnail)
        if (isset($mapping['featured_image']) && isset($rowData[$mapping['featured_image']])) {
            $imageUrl = (string) ($rowData[$mapping['featured_image']] ?? '');
            if (!empty($imageUrl)) {
                $attachmentId = Sanitizer::sideloadImage($imageUrl, $postId);
                if ($attachmentId > 0) {
                    set_post_thumbnail($postId, $attachmentId);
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

        return $postId;
    }

    /**
     * Find an existing post by upsert key/value.
     */
    private function findExistingPost(string $cpt, string $upsertKey, mixed $upsertValue): int
    {
        if ($upsertKey === 'post_title') {
            $query = new \WP_Query([
                'post_type'      => $cpt,
                'post_status'    => 'any',
                'title'          => (string) $upsertValue,
                'posts_per_page' => 1,
                'fields'         => 'ids',
            ]);
            return !empty($query->posts) ? $query->posts[0] : 0;
        }

        $query = new \WP_Query([
            'post_type'      => $cpt,
            'post_status'    => 'any',
            'meta_key'       => $upsertKey,
            'meta_value'     => $upsertValue,
            'posts_per_page' => 1,
            'fields'         => 'ids'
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
}