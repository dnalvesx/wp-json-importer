<?php
declare(strict_types=1);

namespace Ftd\ImportadorObras\Importer;

use Ftd\ImportadorObras\Common\Sanitizer;

/**
 * Resolves ACF field values based on their type definition.
 * Converts raw import data into the correct format expected by update_field().
 */
class FieldTypeResolver
{
    /**
     * Schema indexed by field name => field definition.
     * @var array<string, array>
     */
    private array $schema = [];

    /**
     * Build the resolver from an ACF field group definition.
     *
     * @param array $fieldGroup The full ACF field group (with 'fields' key)
     */
    public function loadFromFieldGroup(array $fieldGroup): void
    {
        $fields = $fieldGroup['fields'] ?? [];
        foreach ($fields as $field) {
            $name = $field['name'] ?? '';
            if ($name === '') {
                continue; // skip tabs and UI-only fields
            }
            $this->schema[$name] = $field;
        }
    }

    /**
     * Load schema directly from the live ACF registration for a CPT.
     */
    public function loadFromAcf(string $cpt): void
    {
        if (!function_exists('acf_get_field_groups') || !function_exists('acf_get_fields')) {
            return;
        }

        $groups = acf_get_field_groups(['post_type' => $cpt]);
        foreach ($groups as $group) {
            $fields = acf_get_fields($group['key']);
            if (!is_array($fields)) {
                continue;
            }
            foreach ($fields as $field) {
                $name = $field['name'] ?? '';
                if ($name === '') {
                    continue;
                }
                $this->schema[$name] = $field;
            }
        }
    }

    /**
     * Load schema from the ACF registration for a taxonomy
     * (uses 'taxonomy' as the location filter instead of 'post_type').
     */
    public function loadFromAcfTaxonomy(string $taxonomy): void
    {
        if (!function_exists('acf_get_field_groups') || !function_exists('acf_get_fields')) {
            return;
        }

        $groups = acf_get_field_groups(['taxonomy' => $taxonomy]);
        foreach ($groups as $group) {
            $fields = acf_get_fields($group['key']);
            if (!is_array($fields)) {
                continue;
            }
            foreach ($fields as $field) {
                $name = $field['name'] ?? '';
                if ($name === '') {
                    continue;
                }
                $this->schema[$name] = $field;
            }
        }
    }

    /**
     * Return all registered field names.
     * Used by AjaxHandler to build the mapping allowlist.
     *
     * @return array<string>
     */
    public function getFieldNames(): array
    {
        return array_keys($this->schema);
    }

    /**
     * Check if a field name exists in the schema.
     */
    public function hasField(string $fieldName): bool
    {
        return isset($this->schema[$fieldName]);
    }

    /**
     * Get the field definition for a field name.
     */
    public function getFieldDef(string $fieldName): ?array
    {
        return $this->schema[$fieldName] ?? null;
    }

    /**
     * Get the type of a field. Returns 'text' as fallback.
     */
    public function getFieldType(string $fieldName): string
    {
        return $this->schema[$fieldName]['type'] ?? 'text';
    }

    /**
     * Find ALL ACF field names that manage a given taxonomy.
     * Multiple fields can share the same taxonomy (e.g., autor_do_texto,
     * autor_da_ilustracao, traducao all use taxonomy 'autor').
     *
     * @param string $taxonomySlug The taxonomy slug (e.g. 'tema', 'autor')
     * @return array<string> Array of ACF field names
     */
    public function findFieldsByTaxonomy(string $taxonomySlug): array
    {
        $matches = [];
        foreach ($this->schema as $name => $def) {
            $type = $def['type'] ?? '';
            if ($type !== 'acfe_taxonomy_terms' && $type !== 'taxonomy') {
                continue;
            }

            $tax = $def['taxonomy'] ?? [];
            $fieldTax = is_array($tax) ? ($tax[0] ?? '') : (string) $tax;

            if ($fieldTax === $taxonomySlug) {
                $matches[] = $name;
            }
        }
        return $matches;
    }

    /**
     * Resolve a raw import value into the correct format for update_field().
     *
     * @param string    $fieldName The ACF field name
     * @param mixed     $rawValue  The raw value from the import JSON
     * @param int       $postId    The post ID (needed for image sideloading)
     * @return mixed    The resolved value ready for update_field()
     */
    public function resolve(string $fieldName, mixed $rawValue, int $postId = 0): mixed
    {
        $def = $this->schema[$fieldName] ?? null;

        if ($def === null) {
            // No schema info — fall back to sanitized text
            return is_string($rawValue) ? sanitize_text_field($rawValue) : $rawValue;
        }

        $type = $def['type'] ?? 'text';

        return match ($type) {
            'text'                 => $this->resolveText($rawValue),
            'number'               => $this->resolveNumber($rawValue),
            'url'                  => $this->resolveUrl($rawValue),
            'wysiwyg'              => $this->resolveWysiwyg($rawValue),
            'acfe_taxonomy_terms'  => $this->resolveTaxonomyTerms($rawValue, $def),
            'taxonomy'             => $this->resolveTaxonomy($rawValue, $def),
            'image'                => $this->resolveImage($rawValue, $postId),
            'gallery'              => $this->resolveGallery($rawValue, $postId),
            'relationship'         => $this->resolveRelationship($rawValue, $def),
            default                => is_string($rawValue) ? sanitize_text_field($rawValue) : $rawValue,
        };
    }

    // ─── Type-specific resolvers ───────────────────────────────

    private function resolveText(mixed $value): string
    {
        return sanitize_text_field((string) $value);
    }

    private function resolveNumber(mixed $value): int|float
    {
        if (is_numeric($value)) {
            return str_contains((string) $value, '.') ? (float) $value : (int) $value;
        }
        return 0;
    }

    private function resolveUrl(mixed $value): string
    {
        return esc_url_raw((string) $value);
    }

    private function resolveWysiwyg(mixed $value): string
    {
        return Sanitizer::cleanHtml((string) $value);
    }

    /**
     * Resolve acfe_taxonomy_terms fields.
     * Accepts a string (comma/semicolon separated) or an array of term names.
     * Auto-creates terms that don't exist.
     *
     * IMPORTANT: update_field() always expects term IDs, regardless of return_format.
     * The return_format only affects what get_field() returns when reading.
     */
    private function resolveTaxonomyTerms(mixed $value, array $def): mixed
    {
        $taxonomies = $def['taxonomy'] ?? [];
        $taxonomy   = is_array($taxonomies) ? ($taxonomies[0] ?? '') : (string) $taxonomies;
        $fieldType  = $def['field_type'] ?? 'select';

        // checkbox and multi_select are inherently multi-value; radio is always single
        $isMultiple = !empty($def['multiple']) || $fieldType === 'checkbox' || $fieldType === 'multi_select';

        if (empty($taxonomy)) {
            return $value;
        }

        // Normalize input to an array of term names
        $termNames = $this->normalizeToArray($value);

        if (empty($termNames)) {
            return $isMultiple ? [] : '';
        }

        $termIds = [];
        foreach ($termNames as $termName) {
            $termName = trim($termName);
            if ($termName === '') {
                continue;
            }
            $termId = Sanitizer::resolveOrCreateTerm($termName, $taxonomy);
            if ($termId > 0) {
                $termIds[] = $termId;
            }
        }

        // update_field() always expects term IDs
        if (!$isMultiple) {
            return !empty($termIds) ? $termIds[0] : '';
        }

        return $termIds;
    }

    /**
     * Resolve native WP taxonomy fields.
     * update_field() always expects term IDs.
     */
    private function resolveTaxonomy(mixed $value, array $def): mixed
    {
        $taxonomy  = $def['taxonomy'] ?? '';
        $fieldType = $def['field_type'] ?? 'select';

        if (empty($taxonomy)) {
            return $value;
        }

        $termNames = $this->normalizeToArray($value);
        $termIds   = [];

        foreach ($termNames as $termName) {
            $termName = trim($termName);
            if ($termName === '') {
                continue;
            }
            $termId = Sanitizer::resolveOrCreateTerm($termName, $taxonomy);
            if ($termId > 0) {
                $termIds[] = $termId;
            }
        }

        $isMultiple = !empty($def['multiple']) || $fieldType === 'checkbox' || $fieldType === 'multi_select';
        if (!$isMultiple) {
            return !empty($termIds) ? $termIds[0] : '';
        }
        return $termIds;
    }

    /**
     * Resolve image fields. Accepts a URL (sideloads) or an attachment ID.
     */
    private function resolveImage(mixed $value, int $postId): int
    {
        if (empty($value)) {
            return 0;
        }

        // Already an attachment ID
        if (is_numeric($value)) {
            return (int) $value;
        }

        // URL — sideload it
        if (filter_var((string) $value, FILTER_VALIDATE_URL)) {
            return Sanitizer::sideloadImage((string) $value, $postId);
        }

        return 0;
    }

    /**
     * Resolve gallery fields. Accepts comma-separated URLs/IDs or an array.
     */
    private function resolveGallery(mixed $value, int $postId): array
    {
        $items = $this->normalizeToArray($value);
        $ids   = [];

        foreach ($items as $item) {
            $item = trim($item);
            if ($item === '') {
                continue;
            }
            $id = $this->resolveImage($item, $postId);
            if ($id > 0) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    /**
     * Resolve relationship fields.
     * Accepts an array or comma-separated list of lookup values.
     *
     * Each value is resolved via a meta_query against the configured
     * lookup meta key (defaults to 'codigo_ftd'). This ensures that
     * numeric strings like "9010302000434" are treated as external IDs
     * to look up — NOT as WordPress post IDs.
     *
     * The target post type(s) and lookup meta key are read from the
     * ACF field definition. Defaults: post_type=any, meta_key='codigo_ftd'.
     */
    private function resolveRelationship(mixed $value, ?array $def = null): array
    {
        $items = $this->normalizeToArray($value);
        $ids   = [];

        // Read target post type(s) and lookup key from the field definition.
        $postTypes = $def['post_type'] ?? [];
        if (empty($postTypes) || $postTypes === ['']) {
            $postTypes = 'any';
        }
        $lookupKey = $def['ftd_lookup_meta_key'] ?? 'codigo_ftd';

        foreach ($items as $item) {
            $item = trim((string) $item);
            if ($item === '') {
                continue;
            }

            // Always look up by the configured meta key.
            // Do NOT short-circuit on ctype_digit — external IDs like
            // "9010302000434" are numeric but are NOT WordPress post IDs.
            $query = new \WP_Query([
                'post_type'      => $postTypes,
                'post_status'    => 'any',
                'posts_per_page' => 1,
                'fields'         => 'ids',
                'no_found_rows'  => true,
                'meta_query'     => [
                    'relation' => 'OR',
                    [
                        'key'     => 'codigo_ftd',
                        'value'   => $item,
                        'compare' => '=',
                    ],
                    [
                        'key'     => '_ftd_external_id',
                        'value'   => $item,
                        'compare' => '=',
                    ],
                    [
                        'key'     => $lookupKey,
                        'value'   => $item,
                        'compare' => '=',
                    ],
                ],
            ]);

            if (!empty($query->posts)) {
                $ids[] = (int) $query->posts[0];
            }
        }

        return $ids;
    }

    // ─── Helpers ───────────────────────────────────────────────

    /**
     * Normalize a value to a flat array of strings.
     * Handles: array, comma-separated string, semicolon-separated string.
     */
    private function normalizeToArray(mixed $value): array
    {
        if (is_array($value)) {
            return $value;
        }

        $str = (string) $value;
        if ($str === '') {
            return [];
        }

        return Sanitizer::formatTerms($str);
    }
}
