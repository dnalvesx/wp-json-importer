<?php
if (!defined('ABSPATH')) exit;

// Busca CPTs públicos
$post_types = get_post_types(['public' => true], 'objects');
?>
<div class="wrap">
    <h1>Importador Dinâmico JSON</h1>
    
    <style>
        .ftd-card {
            background: #fff;
            padding: 20px;
            border: 1px solid #ccd0d4;
            box-shadow: 0 1px 1px rgba(0,0,0,.04);
            max-width: 900px;
            margin-top: 20px;
        }
        .ftd-type-badge {
            display: inline-block;
            font-size: 10px;
            font-weight: 600;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            padding: 2px 6px;
            border-radius: 3px;
            margin-left: 4px;
            vertical-align: middle;
        }
        .ftd-type-text       { background: #e8f0fe; color: #1a73e8; }
        .ftd-type-number     { background: #fce8e6; color: #d93025; }
        .ftd-type-url        { background: #e6f4ea; color: #137333; }
        .ftd-type-wysiwyg    { background: #fef7e0; color: #b06000; }
        .ftd-type-taxonomy,
        .ftd-type-acfe_taxonomy_terms { background: #f3e8fd; color: #7627bb; }
        .ftd-type-image      { background: #fce4ec; color: #c2185b; }
        .ftd-type-gallery     { background: #fce4ec; color: #c2185b; }
        .ftd-type-relationship { background: #e0f2f1; color: #00695c; }
        .ftd-type-tab        { background: #f5f5f5; color: #999; }

        #ftd-result-box {
            display: none;
            margin-top: 20px;
            padding: 15px;
            border-radius: 4px;
        }
        #ftd-result-box.success {
            background: #e6f4ea;
            border: 1px solid #34a853;
            color: #137333;
        }
        #ftd-result-box.error {
            background: #fce8e6;
            border: 1px solid #ea4335;
            color: #d93025;
        }
    </style>

    <div class="ftd-card">
        <h3>Passo 1: Configuração Inicial</h3>
        
        <form id="ftd-import-setup" method="post" enctype="multipart/form-data">
            <?php wp_nonce_field('ftd_upload_json', 'ftd_nonce'); ?>
            
            <p>
                <label for="target_cpt"><strong>1. Selecione o Tipo de Post:</strong></label><br>
                <select name="target_cpt" id="target_cpt" required style="width:100%; max-width:400px; margin-top:8px;">
                    <option value="">-- Escolha --</option>
                    <?php foreach ($post_types as $cpt): ?>
                        <option value="<?php echo esc_attr($cpt->name); ?>"><?php echo esc_html($cpt->label); ?></option>
                    <?php endforeach; ?>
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

            <p style="margin-top:25px;">
                <button type="submit" class="button button-primary button-hero" id="btn-processar">Processar Importação</button>
            </p>
        </form>

        <div id="ftd-result-box"></div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function() {
    const setupForm = document.getElementById('ftd-import-setup');
    const executeForm = document.getElementById('ftd-execute-import');
    const mappingContainer = document.getElementById('ftd-mapping-container');
    const tableBody = document.getElementById('ftd-mapping-table-body');
    const upsertSelect = document.getElementById('upsert_key');
    const spinner = document.getElementById('ftd-spinner');
    const btnCarregar = document.getElementById('btn-carregar');
    const btnProcessar = document.getElementById('btn-processar');
    const resultBox = document.getElementById('ftd-result-box');

    let selectedCpt = '';

    /**
     * Safely set text inside a DOM element, preventing XSS.
     */
    function safeText(str) {
        return document.createTextNode(String(str));
    }

    /**
     * Returns a CSS class for the field type badge.
     */
    function getTypeBadgeClass(type) {
        const map = {
            text: 'ftd-type-text',
            number: 'ftd-type-number',
            url: 'ftd-type-url',
            wysiwyg: 'ftd-type-wysiwyg',
            taxonomy: 'ftd-type-taxonomy',
            acfe_taxonomy_terms: 'ftd-type-acfe_taxonomy_terms',
            image: 'ftd-type-image',
            gallery: 'ftd-type-gallery',
            relationship: 'ftd-type-relationship',
            tab: 'ftd-type-tab',
        };
        return map[type] || 'ftd-type-text';
    }

    /**
     * Returns a human-readable label for the field type.
     */
    function getTypeLabel(type) {
        const map = {
            text: 'texto',
            number: 'número',
            url: 'url',
            wysiwyg: 'editor',
            taxonomy: 'taxonomia',
            acfe_taxonomy_terms: 'termos',
            image: 'imagem',
            gallery: 'galeria',
            relationship: 'relação',
        };
        return map[type] || type;
    }

    function showResult(message, isSuccess) {
        resultBox.textContent = message;
        resultBox.className = isSuccess ? 'success' : 'error';
        resultBox.style.display = 'block';
    }

    // --- PASSO 1: Upload e Preparação do Mapeamento ---
    setupForm.addEventListener('submit', async function(e) {
        e.preventDefault();
        
        selectedCpt = document.getElementById('target_cpt').value;

        btnCarregar.disabled = true;
        spinner.classList.add('is-active');
        mappingContainer.style.display = 'none';
        tableBody.innerHTML = '';
        upsertSelect.innerHTML = '';
        resultBox.style.display = 'none';

        const formData = new FormData(this);
        formData.append('action', 'ftd_prepare_mapping');

        try {
            const response = await fetch(ajaxurl, {
                method: 'POST',
                body: formData
            });
            const result = await response.json();

            if (!result.success) {
                alert('Erro: ' + result.data);
                return;
            }

            const wpFields = result.data.wp_fields;
            const jsonKeys = result.data.json_keys;

            wpFields.forEach(field => {
                const tr = document.createElement('tr');
                
                const tdLabel = document.createElement('td');
                const badgeClass = getTypeBadgeClass(field.type || 'text');
                const typeLabel = getTypeLabel(field.type || 'text');

                const strong = document.createElement('strong');
                strong.appendChild(safeText(field.label));
                tdLabel.appendChild(strong);
                tdLabel.appendChild(safeText(' '));

                const badge = document.createElement('span');
                badge.className = 'ftd-type-badge ' + badgeClass;
                badge.appendChild(safeText(typeLabel));
                tdLabel.appendChild(badge);

                tdLabel.appendChild(document.createElement('br'));

                const small = document.createElement('small');
                small.style.color = '#666';
                small.appendChild(safeText('[' + field.group + '] '));
                const code = document.createElement('code');
                code.appendChild(safeText(field.key));
                small.appendChild(code);
                tdLabel.appendChild(small);
                tr.appendChild(tdLabel);

                const tdSelect = document.createElement('td');
                const select = document.createElement('select');
                select.name = `mapping[${field.key}]`;
                select.style.width = '100%';
                
                select.add(new Option('-- Não importar --', ''));

                jsonKeys.forEach(jsonKey => {
                    const option = new Option(jsonKey, jsonKey);
                    if (field.key === jsonKey) {
                        option.selected = true;
                    }
                    select.add(option);
                });
                
                tdSelect.appendChild(select);
                tr.appendChild(tdSelect);
                tableBody.appendChild(tr);

                upsertSelect.add(new Option(field.label, field.key));
            });

            mappingContainer.style.display = 'block';
            mappingContainer.scrollIntoView({ behavior: 'smooth' });

        } catch (error) {
            alert('Falha na comunicação com o servidor ao preparar o mapeamento.');
            console.error(error);
        } finally {
            btnCarregar.disabled = false;
            spinner.classList.remove('is-active');
        }
    });

    // --- PASSO 2: Execução da Importação ---
    executeForm.addEventListener('submit', async function(e) {
        e.preventDefault();
        
        const originalText = btnProcessar.innerText;
        btnProcessar.disabled = true;
        btnProcessar.innerText = 'Importando... Aguarde.';
        resultBox.style.display = 'none';

        const mappingData = {};
        const selects = this.querySelectorAll('select[name^="mapping["]');
        
        selects.forEach(select => {
            if (select.value !== '') { 
                const wpKey = select.name.match(/\[(.*?)\]/)[1];
                mappingData[wpKey] = select.value;
            }
        });

        const formData = new FormData();
        formData.append('action', 'ftd_execute_import');
        formData.append('nonce', document.getElementById('ftd_nonce').value);
        formData.append('upsert_key', document.getElementById('upsert_key').value);
        formData.append('target_cpt', selectedCpt);
        formData.append('mapping', JSON.stringify(mappingData));

        try {
            const response = await fetch(ajaxurl, {
                method: 'POST',
                body: formData
            });

            if (!response.ok && response.status === 500) {
                showResult('❌ Erro interno no servidor (500). Verifique o log de erros do PHP.', false);
                return;
            }

            const result = await response.json();

            if (result.success) {
                let msg = `✅ Sucesso! ${result.data.processed} obras foram processadas e salvas no banco.`;

                if (result.data.errors && result.data.errors.length > 0) {
                    msg += `\n\n⚠️ ${result.data.errors.length} erro(s) encontrado(s):\n`;
                    result.data.errors.forEach(err => { msg += `• ${err}\n`; });
                }

                showResult(msg, true);
            } else {
                const errMsg = typeof result.data === 'string'
                    ? result.data
                    : (result.data?.message ?? JSON.stringify(result.data));
                showResult('❌ Erro na importação: ' + errMsg, false);
            }
        } catch (error) {
            showResult('❌ Falha crítica ao executar a importação. Verifique o console.', false);
            console.error(error);
        } finally {
            btnProcessar.disabled = false;
            btnProcessar.innerText = originalText;
        }
    });
});
</script>