<?php
if (!defined('ABSPATH')) exit;

$post_types = get_post_types(['public' => true], 'objects');
// All public taxonomies (excludes link_category and other internals)
$taxonomies = get_taxonomies(['public' => true], 'objects');
?>
<div class="wrap">
    <h1>Importador Dinâmico JSON</h1>

    <!-- Resume banner: shown when an active import is detected on page load -->
    <div id="ftd-resume-banner" class="ftd-resume-banner" style="display:none;" role="status" aria-live="polite">
        <div class="ftd-resume-content">
            <div class="ftd-resume-spinner" aria-hidden="true"></div>
            <div class="ftd-resume-text">
                <strong id="ftd-resume-title">Importação em andamento</strong>
                <p id="ftd-resume-subtitle">Detectamos uma importação ainda processando em segundo plano.</p>
            </div>
            <button type="button" class="button button-primary" id="ftd-resume-btn">Acompanhar progresso</button>
        </div>
    </div>

    <div class="ftd-card">
        <h3>Passo 1: Configuração Inicial</h3>
        
        <form id="ftd-import-setup" method="post" enctype="multipart/form-data">
            <?php wp_nonce_field('ftd_upload_json', 'nonce'); ?>
            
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
                <span class="spinner" id="ftd-spinner" style="float:none; margin-top:0;"></span>
            </p>

            <p id="ftd-row-count" style="display:none; margin-top:10px; font-weight:600; color:#1a73e8;"></p>
        </form>
    </div>

    <div id="ftd-mapping-container" class="ftd-card" style="display:none;">
        <h3>Passo 2: Correlação de Campos (Mapeamento)</h3>
        <p>O sistema identificou os campos do WordPress e do seu arquivo JSON. Faça o de/para abaixo.</p>
        <p><small>Os <span class="ftd-type-badge ftd-type-text">badges</span> indicam o tipo do campo no WordPress.</small></p>
        
        <form id="ftd-execute-import">
            <table class="wp-list-table widefat fixed striped" style="margin-bottom: 20px;">
                <thead>
                    <tr>
                        <th style="width: 55%;">Campo do WordPress (Destino)</th>
                        <th>Campo do Arquivo JSON (Origem)</th>
                    </tr>
                </thead>
                <tbody id="ftd-mapping-table-body">
                </tbody>
            </table>
            
            <hr>
            <p style="margin-top:20px;">
                <label for="upsert_key"><strong>Chave de Identificação Única (Upsert):</strong></label><br>
                <select name="upsert_key" id="upsert_key" required style="max-width:300px; margin-top:8px;">
                    </select>
                <br><small>Qual campo o sistema deve usar para saber se atualiza um post existente ou cria um novo?</small>
            </p>

            <div class="ftd-chunk-config">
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
        <div id="ftd-progress-container" class="ftd-progress-container">
            <div class="ftd-progress-header">
                <h4>
                    <span class="ftd-progress-spinner" id="ftd-progress-spinner" aria-hidden="true"></span>
                    <span id="ftd-progress-heading">Progresso da Importação</span>
                </h4>
                <span class="ftd-progress-status" id="ftd-progress-status">Iniciando…</span>
            </div>

            <div class="ftd-progress-bar-wrap">
                <div class="ftd-progress-bar processing" id="ftd-progress-bar" style="width: 0%;"></div>
                <div class="ftd-progress-text" id="ftd-progress-text">0%</div>
            </div>

            <div class="ftd-progress-meta">
                <span id="ftd-progress-rows">0 / 0 linhas</span>
                <span id="ftd-progress-eta"></span>
            </div>

            <div class="ftd-progress-stats">
                <div class="ftd-stat">
                    <span class="ftd-stat-value created" id="ftd-stat-created">0</span>
                    <span class="ftd-stat-label">Criados</span>
                </div>
                <div class="ftd-stat">
                    <span class="ftd-stat-value updated" id="ftd-stat-updated">0</span>
                    <span class="ftd-stat-label">Atualizados</span>
                </div>
                <div class="ftd-stat">
                    <span class="ftd-stat-value errors" id="ftd-stat-errors">0</span>
                    <span class="ftd-stat-label">Erros</span>
                </div>
            </div>

            <p class="ftd-background-notice" id="ftd-background-notice">
                A importação continua processando em segundo plano. Você pode fechar esta aba — ao retornar, retomamos o acompanhamento.
            </p>

            <!-- Error details -->
            <div style="display:none;">
                <h4>Erros Recentes</h4>
                <ul class="ftd-error-list" id="ftd-error-list"></ul>
            </div>
        </div>

        <div id="ftd-result-box"></div>
    </div>

    <!-- Import history -->
    <div id="ftd-history-container" class="ftd-card" style="display:none;">
        <div class="ftd-history-header">
            <h3>Histórico de Importações</h3>
            <button type="button" class="button" id="ftd-clear-history-btn">Limpar histórico</button>
        </div>
        <table class="wp-list-table widefat fixed striped ftd-history-table">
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
            <tbody id="ftd-history-tbody">
            </tbody>
        </table>
    </div>
</div>