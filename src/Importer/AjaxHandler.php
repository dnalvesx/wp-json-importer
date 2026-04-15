<?php
declare(strict_types=1);

namespace Ftd\ImportadorObras\Importer;

class AjaxHandler
{
    public function registerHooks(): void
    {
        add_action('wp_ajax_ftd_prepare_mapping', [$this, 'handlePrepareMapping']);
        add_action('wp_ajax_ftd_execute_import', [$this, 'handleExecuteImport']);
    }

    public function handlePrepareMapping(): void
    {
        check_ajax_referer('ftd_upload_json', 'ftd_nonce');
        
        if (!current_user_can('manage_options')) {
            wp_send_json_error('Permissão negada.');
        }

        $cpt = sanitize_text_field($_POST['target_cpt'] ?? '');
        if (empty($cpt)) {
            wp_send_json_error('Selecione um Tipo de Post válido.');
        }

        if (empty($_FILES['import_file']['tmp_name'])) {
            wp_send_json_error('Nenhum arquivo enviado ou falha no upload.');
        }

        $maxSize = 10 * 1024 * 1024; // 10 MB
        if ($_FILES['import_file']['size'] > $maxSize) {
            wp_send_json_error('Arquivo muito grande. Limite máximo: 10MB.');
        }

        $finfo    = new \finfo(FILEINFO_MIME_TYPE);
        $mimeType = $finfo->file($_FILES['import_file']['tmp_name']);
        if (!in_array($mimeType, ['application/json', 'text/plain'], true)) {
            wp_send_json_error('Tipo de arquivo inválido. Apenas arquivos JSON são permitidos.');
        }

        $fileContent = file_get_contents($_FILES['import_file']['tmp_name']);
        $jsonData = json_decode($fileContent, true);

        if (json_last_error() !== JSON_ERROR_NONE || !is_array($jsonData) || empty($jsonData)) {
            wp_send_json_error('Arquivo JSON inválido ou mal formatado.');
        }

        $firstRow = reset($jsonData); 
        $jsonKeys = array_keys($firstRow);

        $tempFile = wp_tempnam('ftd_import_');
        file_put_contents($tempFile, $fileContent);
        set_transient('ftd_current_import_file', $tempFile, HOUR_IN_SECONDS);

        // Build WordPress field list with type information
        $wpFields = [
            ['key' => 'post_title',     'label' => 'Título do Post',     'group' => 'Nativo', 'type' => 'text'],
            ['key' => 'post_content',   'label' => 'Conteúdo/Descrição', 'group' => 'Nativo', 'type' => 'wysiwyg'],
            ['key' => 'post_excerpt',   'label' => 'Resumo (Excerpt)',   'group' => 'Nativo', 'type' => 'text'],
            ['key' => 'featured_image', 'label' => 'Imagem Destacada',   'group' => 'Nativo', 'type' => 'image'],
        ];

        // Add taxonomies
        $taxonomies = get_object_taxonomies($cpt, 'objects');
        foreach ($taxonomies as $tax) {
            $wpFields[] = [
                'key'   => 'tax_' . $tax->name,
                'label' => $tax->label,
                'group' => 'Taxonomias',
                'type'  => 'taxonomy',
            ];
        }

        // Add ACF fields with type info
        if (function_exists('acf_get_field_groups')) {
            $groups = acf_get_field_groups(['post_type' => $cpt]);
            if (!empty($groups)) {
                foreach ($groups as $group) {
                    $fields = acf_get_fields($group['key']);
                    if (is_array($fields)) {
                        foreach ($fields as $field) {
                            // Skip UI-only fields (tabs, messages, etc.)
                            if (in_array($field['type'], ['tab', 'message', 'accordion'], true)) {
                                continue;
                            }
                            $wpFields[] = [
                                'key'      => $field['name'],
                                'label'    => $field['label'],
                                'group'    => 'ACF: ' . $group['title'],
                                'type'     => $field['type'],
                                'taxonomy' => $field['taxonomy'] ?? null,
                                'multiple' => !empty($field['multiple']),
                            ];
                        }
                    }
                }
            }
        }

        wp_send_json_success([
            'json_keys' => $jsonKeys,
            'wp_fields' => $wpFields
        ]);
    }

    public function handleExecuteImport(): void
    {
        check_ajax_referer('ftd_upload_json', 'nonce');
        
        if (!current_user_can('manage_options')) {
            wp_send_json_error('Permissão negada.');
        }

        $tempFile = get_transient('ftd_current_import_file');
        if (!$tempFile || !file_exists($tempFile)) {
            wp_send_json_error('Sessão expirada. Faça o upload novamente.');
        }

        $mappingStr = stripslashes($_POST['mapping'] ?? '{}');
        $mapping    = json_decode($mappingStr, true);
        $upsertKey  = sanitize_text_field($_POST['upsert_key'] ?? 'post_title');
        $targetCpt  = sanitize_text_field($_POST['target_cpt'] ?? 'obra');

        if (empty($mapping) || !is_array($mapping)) {
            wp_send_json_error('Nenhum campo foi mapeado para importação.');
        }

        $fileContent = file_get_contents($tempFile);
        $jsonData    = json_decode($fileContent, true);

        if (!is_array($jsonData)) {
            wp_send_json_error('Falha ao ler os dados do JSON.');
        }

        // Build the FieldTypeResolver from the live ACF schema
        $resolver = new FieldTypeResolver();
        $resolver->loadFromAcf($targetCpt);

        // Allowlist valid mapping keys to prevent arbitrary post-meta writes
        $nativeFields  = ['post_title', 'post_content', 'post_excerpt', 'featured_image'];
        $taxFields     = array_map(static fn($t) => 'tax_' . $t, get_object_taxonomies($targetCpt));
        $allowedFields = array_merge($nativeFields, $taxFields, $resolver->getFieldNames());
        $mapping       = array_intersect_key($mapping, array_flip($allowedFields));

        if (empty($mapping)) {
            wp_send_json_error('Nenhum campo válido foi mapeado para importação.');
        }

        $importer = new DynamicImporter();
        $importer->setResolver($resolver);

        $processedCount = 0;
        $errors = [];

        wp_suspend_cache_addition(true);

        foreach ($jsonData as $index => $row) {
            if (!is_array($row)) continue;

            try {
                $postId = $importer->importRow($row, $mapping, $targetCpt, $upsertKey);
                if ($postId > 0) {
                    $processedCount++;
                }
            } catch (\Throwable $e) {
                $errors[] = sprintf('Linha %d: %s', $index + 1, $e->getMessage());
                if (count($errors) >= 10) {
                    break; // Limit error collection
                }
            }
        }

        wp_suspend_cache_addition(false);

        if (file_exists($tempFile)) {
            unlink($tempFile);
        }
        delete_transient('ftd_current_import_file');

        $response = ['processed' => $processedCount];
        if (!empty($errors)) {
            $response['errors'] = $errors;
        }

        wp_send_json_success($response);
    }
}