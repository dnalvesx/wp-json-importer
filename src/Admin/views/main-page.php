<?php
if (!defined('ABSPATH')) exit;

$post_types = get_post_types(['public' => true], 'objects');
// All public taxonomies (excludes link_category and other internals)
$taxonomies = get_taxonomies(['public' => true], 'objects');
?>
<div class="wrap">
    <h1>WP JSON Importer</h1>

    <!-- Resume banner: shown when an active import is detected on page load -->
    <div id="wpji-resume-banner" class="wpji-resume-banner" style="display:none;" role="status" aria-live="polite">
        <div class="wpji-resume-content">
            <div class="wpji-resume-spinner" aria-hidden="true"></div>
            <div class="wpji-resume-text">
                <strong id="wpji-resume-title">Importação em andamento</strong>
                <p id="wpji-resume-subtitle">Detectamos uma importação ainda processando em segundo plano.</p>
            </div>
            <button type="button" class="button button-primary" id="wpji-resume-btn">Acompanhar progresso</button>
        </div>
    </div>

    <div class="wpji-card">
        <h3>Passo 1: Configuração Inicial</h3>
        
        <form id="wpji-import-setup" method="post" enctype="multipart/form-data">
            <?php wp_nonce_field('wpji_upload_json', 'nonce'); ?>
            
            <p>
                <label for="target_cpt"><strong>1. Selecione o destino da importação:</strong></label><br>
                <select name="target_cpt" id="target_cpt" required style="width:100%; max-width:400px; margin-top:8px;">
                    <option value="">-- Escolha --</option>
                    <optgroup label="Tipos de Post">
                        <?php foreach ($post_types as $cpt): ?>
                            <option value="post:<?php echo esc_attr($cpt->name); ?>"><?php echo esc_html($cpt->label); ?></option>
                        <?php endforeach; ?>
                    </optgroup>
                    <optgroup label="Taxonomias">
                        <?php foreach ($taxonomies as $tax): ?>
                            <option value="tax:<?php echo esc_attr($tax->name); ?>"><?php echo esc_html($tax->label); ?></option>
                        <?php endforeach; ?>
                    </optgroup>
                </select>
            </p>

            <p style="margin-top:20px;">
                <label for="import_file"><strong>2. Faça o upload do arquivo JSON:</strong></label><br>
                <input type="file" name="import_file" id="import_file" accept=".json" required style="margin-top:8px;">
            </p>

            <p style="margin-top:25px;">
                <button type="submit" class="button button-primary" id="btn-carregar">Carregar Campos e Mapear</button>
                <span class="spinner" id="wpji-spinner" style="float:none; margin-top:0;"></span>
            </p>

            <p id="wpji-row-count" style="display:none; margin-top:10px; font-weight:600; color:#1a73e8;"></p>
        </form>
    </div>

    <div id="wpji-mapping-container" class="wpji-card" style="display:none;">
        <h3>Passo 2: Correlação de Campos (Mapeamento)</h3>
        <p>O sistema identificou os campos do WordPress e do seu arquivo JSON. Faça o de/para abaixo.</p>
        <p><small>Os <span class="wpji-type-badge wpji-type-text">badges</span> indicam o tipo do campo no WordPress.</small></p>
        
        <form id="wpji-execute-import">
            <table class="wp-list-table widefat fixed striped" style="margin-bottom: 20px;">
                <thead>
                    <tr>
                        <th style="width: 55%;">Campo do WordPress (Destino)</th>
                        <th>Campo do Arquivo JSON (Origem)</th>
                    </tr>
                </thead>
                <tbody id="wpji-mapping-table-body">
                </tbody>
            </table>
            
            <hr>
            <p style="margin-top:20px;">
                <label for="upsert_key"><strong>Chave de Identificação Única (Upsert):</strong></label><br>
                <select name="upsert_key" id="upsert_key" required style="max-width:300px; margin-top:8px;">
                    </select>
                <br><small>Qual campo o sistema deve usar para saber se atualiza um post existente ou cria um novo?</small>
            </p>

            <div class="wpji-chunk-config">
                <label for="chunk_size"><strong>Tamanho do lote (chunk):</strong>
                    <input type="number" id="chunk_size" name="chunk_size" value="50" min="10" max="200">
                </label>
                <br><small>Quantidade de linhas processadas por ciclo. Valores menores são mais seguros em servidores limitados.</small>
            </div>

            <p style="margin-top:25px;">
                <button type="submit" class="button button-primary button-hero" id="btn-processar">Processar Importação</button>
            </p>
        </form>

        <!-- Progress tracker -->
        <div id="wpji-progress-container" class="wpji-progress-container">
            <div class="wpji-progress-header">
                <h4>
                    <span class="wpji-progress-spinner" id="wpji-progress-spinner" aria-hidden="true"></span>
                    <span id="wpji-progress-heading">Progresso da Importação</span>
                </h4>
                <span class="wpji-progress-status" id="wpji-progress-status">Iniciando…</span>
            </div>

            <div class="wpji-progress-bar-wrap">
                <div class="wpji-progress-bar processing" id="wpji-progress-bar" style="width: 0%;"></div>
                <div class="wpji-progress-text" id="wpji-progress-text">0%</div>
            </div>

            <div class="wpji-progress-meta">
                <span id="wpji-progress-rows">0 / 0 linhas</span>
                <span id="wpji-progress-eta"></span>
            </div>

            <div class="wpji-progress-stats">
                <div class="wpji-stat">
                    <span class="wpji-stat-value created" id="wpji-stat-created">0</span>
                    <span class="wpji-stat-label">Criados</span>
                </div>
                <div class="wpji-stat">
                    <span class="wpji-stat-value updated" id="wpji-stat-updated">0</span>
                    <span class="wpji-stat-label">Atualizados</span>
                </div>
                <div class="wpji-stat">
                    <span class="wpji-stat-value errors" id="wpji-stat-errors">0</span>
                    <span class="wpji-stat-label">Erros</span>
                </div>
            </div>

            <p class="wpji-background-notice" id="wpji-background-notice">
                A importação continua processando em segundo plano. Você pode fechar esta aba — ao retornar, retomamos o acompanhamento.
            </p>

            <!-- Error details -->
            <div style="display:none;">
                <h4>Erros Recentes</h4>
                <ul class="wpji-error-list" id="wpji-error-list"></ul>
            </div>
        </div>

        <div id="wpji-result-box"></div>
    </div>

    <!-- Import history -->
    <div id="wpji-history-container" class="wpji-card" style="display:none;">
        <div class="wpji-history-header">
            <h3>Histórico de Importações</h3>
            <button type="button" class="button" id="wpji-clear-history-btn">Limpar histórico</button>
        </div>
        <table class="wp-list-table widefat fixed striped wpji-history-table">
            <thead>
                <tr>
                    <th>Destino</th>
                    <th>Status</th>
                    <th>Progresso</th>
                    <th>Resultado</th>
                    <th>Data</th>
                    <th>Ações</th>
                </tr>
            </thead>
            <tbody id="wpji-history-tbody">
            </tbody>
        </table>
    </div>
</div>