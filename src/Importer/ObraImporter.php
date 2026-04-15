<?php
declare(strict_types=1);

namespace Ftd\ImportadorObras\Importer;

use Ftd\ImportadorObras\Common\Sanitizer;

class ObraImporter
{
    public function importRow(array $row): int
    {
        $title = sanitize_text_field($row['post_title'] ?? '');
        if (empty($title)) {
            return 0;
        }

        $postData = [
            'post_title'   => $title,
            'post_content' => Sanitizer::cleanHtml($row['post_content'] ?? ''),
            'post_type'    => 'obra',
            'post_status'  => 'publish',
        ];

        $lookup = new \WP_Query([
            'post_type'      => 'obra',
            'post_status'    => 'any',
            'title'          => $title,
            'posts_per_page' => 1,
            'fields'         => 'ids',
            'no_found_rows'  => true,
        ]);
        if (!empty($lookup->posts)) {
            $postData['ID'] = $lookup->posts[0];
            $postId = wp_update_post($postData);
        } else {
            $postId = wp_insert_post($postData);
        }

        if (is_wp_error($postId) || $postId === 0) {
            return 0;
        }

        $this->syncAcfFields($postId, $row);
        $this->syncTaxonomies($postId, $row);

        clean_post_cache($postId);

        return $postId;
    }

    private function syncAcfFields(int $postId, array $row): void
    {
        if (!function_exists('update_field')) {
            return;
        }

        $acfMap = [
            'codigo_ftd'             => sanitize_text_field($row['codigo_ftd'] ?? ''),
            'ano_da_edicao'          => sanitize_text_field($row['ano_da_edicao'] ?? ''),
            'isbn'                   => sanitize_text_field($row['isbn'] ?? ''),
            'autores'                => sanitize_text_field($row['autores'] ?? ''),
            'descricao_da_obra'      => Sanitizer::cleanHtml($row['descricao_da_obra'] ?? ''),
            'numero_de_paginas'      => (int) ($row['numero_de_paginas'] ?? 0),
            'item_relacionado'       => Sanitizer::formatRelationships($row['item_relacionado'] ?? ''),
        ];

        foreach ($acfMap as $fieldKey => $value) {
            update_field($fieldKey, $value, $postId);
        }
    }

    private function syncTaxonomies(int $postId, array $row): void
    {
        $taxMap = [
            'destaque'           => Sanitizer::parseBoolean($row['tax_destaque'] ?? '') ? 'Sim' : 'Não',
            'segmento_escolar'   => $row['tax_segmento_escolar'] ?? '',
            'indicacao-etaria'   => $row['tax_indicacao_etaria'] ?? '',
            'tema'               => $row['tax_tema'] ?? '',
            'versao-digital'     => Sanitizer::parseBoolean($row['tax_versao_digital'] ?? '') ? 'Sim' : 'Não',
        ];

        foreach ($taxMap as $taxSlug => $termsStr) {
            $terms = Sanitizer::formatTerms((string)$termsStr);
            wp_set_object_terms($postId, $terms, $taxSlug, false);
        }

        $autoresGroup = array_merge(
            Sanitizer::formatTerms($row['autor_do_texto'] ?? ''),
            Sanitizer::formatTerms($row['autor_da_ilustracao'] ?? ''),
            Sanitizer::formatTerms($row['traducao'] ?? '')
        );
        $autoresGroup = array_unique($autoresGroup);
        wp_set_object_terms($postId, $autoresGroup, 'autor', false);
    }
}
