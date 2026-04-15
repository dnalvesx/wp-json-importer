/**
 * FTD Importador — Admin Import JS (v3.0)
 *
 * Two-step import flow with async queue + progress polling.
 * Uses ftdImporter global (localized via wp_localize_script).
 */
(function () {
    'use strict';

    document.addEventListener('DOMContentLoaded', function () {
        const setupForm = document.getElementById('ftd-import-setup');
        const executeForm = document.getElementById('ftd-execute-import');
        const mappingContainer = document.getElementById('ftd-mapping-container');
        const tableBody = document.getElementById('ftd-mapping-table-body');
        const upsertSelect = document.getElementById('upsert_key');
        const spinner = document.getElementById('ftd-spinner');
        const btnCarregar = document.getElementById('btn-carregar');
        const btnProcessar = document.getElementById('btn-processar');
        const resultBox = document.getElementById('ftd-result-box');
        const progressContainer = document.getElementById('ftd-progress-container');
        const progressBar = document.getElementById('ftd-progress-bar');
        const progressText = document.getElementById('ftd-progress-text');
        const historyContainer = document.getElementById('ftd-history-container');

        let selectedCpt = '';
        let pollTimer = null;

        // --- Helpers ---

        function safeText(str) {
            return document.createTextNode(String(str));
        }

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

        function getTypeLabel(type) {
            const map = {
                text: 'texto', number: 'número', url: 'url',
                wysiwyg: 'editor', taxonomy: 'taxonomia',
                acfe_taxonomy_terms: 'termos', image: 'imagem',
                gallery: 'galeria', relationship: 'relação',
            };
            return map[type] || type;
        }

        function showResult(message, className) {
            resultBox.textContent = message;
            resultBox.className = className;
            resultBox.style.display = 'block';
        }

        function getStatusLabel(status) {
            const map = {
                pending: 'Pendente', processing: 'Processando',
                completed: 'Concluído', failed: 'Falhou',
            };
            return map[status] || status;
        }

        function formatDate(isoStr) {
            if (!isoStr) return '—';
            try {
                const d = new Date(isoStr);
                return d.toLocaleString('pt-BR');
            } catch (e) {
                return isoStr;
            }
        }

        async function ajaxPost(action, data) {
            const formData = new FormData();
            formData.append('action', action);
            formData.append('nonce', ftdImporter.nonce);
            for (const [k, v] of Object.entries(data)) {
                formData.append(k, v);
            }
            const resp = await fetch(ftdImporter.ajaxUrl, { method: 'POST', body: formData });
            return resp.json();
        }

        // --- Progress tracking ---

        function showProgress() {
            progressContainer.style.display = 'block';
            updateProgressUI(0, 0, 0, 0, 0);
        }

        function updateProgressUI(percent, processed, created, updated, errors) {
            progressBar.style.width = percent + '%';
            progressText.textContent = percent + '% (' + processed + ' linhas)';

            const els = {
                created: document.getElementById('ftd-stat-created'),
                updated: document.getElementById('ftd-stat-updated'),
                errors: document.getElementById('ftd-stat-errors'),
            };
            if (els.created) els.created.textContent = created;
            if (els.updated) els.updated.textContent = updated;
            if (els.errors) els.errors.textContent = errors;
        }

        function startPolling(jobId) {
            if (pollTimer) clearInterval(pollTimer);

            pollTimer = setInterval(async function () {
                try {
                    const result = await ajaxPost('ftd_check_import_status', { job_id: jobId });

                    if (!result.success) {
                        clearInterval(pollTimer);
                        showResult('❌ Erro ao verificar status: ' + (result.data || ''), 'error');
                        return;
                    }

                    const d = result.data;
                    updateProgressUI(d.progress, d.processed_rows, d.created_count, d.updated_count, d.error_count);

                    // Show errors if any
                    if (d.recent_errors && d.recent_errors.length > 0) {
                        const errorList = document.getElementById('ftd-error-list');
                        if (errorList) {
                            errorList.innerHTML = '';
                            d.recent_errors.forEach(function (err) {
                                const li = document.createElement('li');
                                li.appendChild(safeText(err));
                                errorList.appendChild(li);
                            });
                            errorList.parentElement.style.display = 'block';
                        }
                    }

                    if (d.is_finished) {
                        clearInterval(pollTimer);
                        pollTimer = null;

                        if (d.status === 'completed') {
                            let msg = '✅ Importação concluída!\n';
                            msg += d.created_count + ' criados, ' + d.updated_count + ' atualizados';
                            if (d.error_count > 0) {
                                msg += ', ' + d.error_count + ' erros';
                            }
                            showResult(msg, 'success');
                        } else {
                            showResult('❌ Importação falhou. Verifique os erros abaixo.', 'error');
                        }

                        btnProcessar.disabled = false;
                        btnProcessar.textContent = 'Processar Importação';
                        loadHistory();
                    }
                } catch (err) {
                    console.error('Polling error:', err);
                }
            }, 2000);
        }

        // --- History ---

        async function loadHistory() {
            try {
                const result = await ajaxPost('ftd_get_import_history', {});
                if (!result.success || !result.data.history) return;

                const tbody = document.getElementById('ftd-history-tbody');
                if (!tbody) return;
                tbody.innerHTML = '';

                if (result.data.history.length === 0) {
                    const tr = document.createElement('tr');
                    const td = document.createElement('td');
                    td.colSpan = 6;
                    td.style.textAlign = 'center';
                    td.style.color = '#666';
                    td.appendChild(safeText('Nenhuma importação realizada ainda.'));
                    tr.appendChild(td);
                    tbody.appendChild(tr);
                    return;
                }

                result.data.history.forEach(function (job) {
                    const tr = document.createElement('tr');

                    // CPT
                    const tdCpt = document.createElement('td');
                    tdCpt.appendChild(safeText(job.cpt));
                    tr.appendChild(tdCpt);

                    // Status
                    const tdStatus = document.createElement('td');
                    const badge = document.createElement('span');
                    badge.className = 'ftd-status-badge ftd-status-' + job.status;
                    badge.appendChild(safeText(getStatusLabel(job.status)));
                    tdStatus.appendChild(badge);
                    tr.appendChild(tdStatus);

                    // Progress
                    const tdProgress = document.createElement('td');
                    tdProgress.appendChild(safeText(job.processed_rows + '/' + job.total_rows));
                    tr.appendChild(tdProgress);

                    // Results
                    const tdResults = document.createElement('td');
                    tdResults.appendChild(safeText(
                        job.created_count + ' criados, ' + job.updated_count + ' atualizados' +
                        (job.error_count > 0 ? ', ' + job.error_count + ' erros' : '')
                    ));
                    tr.appendChild(tdResults);

                    // Date
                    const tdDate = document.createElement('td');
                    tdDate.appendChild(safeText(formatDate(job.created_at)));
                    tr.appendChild(tdDate);

                    // Actions
                    const tdActions = document.createElement('td');
                    if (job.status === 'failed') {
                        const retryBtn = document.createElement('button');
                        retryBtn.className = 'button button-small';
                        retryBtn.appendChild(safeText('Retry'));
                        retryBtn.addEventListener('click', function () {
                            retryImport(job.job_id);
                        });
                        tdActions.appendChild(retryBtn);
                    }
                    tr.appendChild(tdActions);

                    tbody.appendChild(tr);
                });

                historyContainer.style.display = 'block';
            } catch (err) {
                console.error('History load error:', err);
            }
        }

        async function retryImport(jobId) {
            try {
                const result = await ajaxPost('ftd_retry_import', { job_id: jobId });
                if (result.success) {
                    showResult('🔄 Importação reagendada para reprocessamento.', 'info');
                    showProgress();
                    startPolling(jobId);
                    loadHistory();
                } else {
                    alert('Erro: ' + (result.data || 'Falha ao reagendar'));
                }
            } catch (err) {
                alert('Erro de comunicação ao tentar retry.');
            }
        }

        // --- STEP 1: Upload & prepare mapping ---
        if (setupForm) {
            setupForm.addEventListener('submit', async function (e) {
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
                    const response = await fetch(ftdImporter.ajaxUrl, { method: 'POST', body: formData });
                    const result = await response.json();

                    if (!result.success) {
                        alert('Erro: ' + result.data);
                        return;
                    }

                    const wpFields = result.data.wp_fields;
                    const jsonKeys = result.data.json_keys;

                    // Row count info
                    const rowCountInfo = document.getElementById('ftd-row-count');
                    if (rowCountInfo && result.data.row_count) {
                        rowCountInfo.textContent = result.data.row_count + ' linhas encontradas no arquivo.';
                        rowCountInfo.style.display = 'block';
                    }

                    wpFields.forEach(function (field) {
                        const tr = document.createElement('tr');

                        const tdLabel = document.createElement('td');
                        const badgeClass = getTypeBadgeClass(field.type || 'text');
                        const typeLabel = getTypeLabel(field.type || 'text');

                        const strong = document.createElement('strong');
                        strong.appendChild(safeText(field.label));
                        tdLabel.appendChild(strong);
                        tdLabel.appendChild(safeText(' '));

                        const typeBadge = document.createElement('span');
                        typeBadge.className = 'ftd-type-badge ' + badgeClass;
                        typeBadge.appendChild(safeText(typeLabel));
                        tdLabel.appendChild(typeBadge);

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
                        select.name = 'mapping[' + field.key + ']';
                        select.style.width = '100%';
                        select.add(new Option('-- Não importar --', ''));

                        jsonKeys.forEach(function (jsonKey) {
                            const option = new Option(jsonKey, jsonKey);
                            if (field.key === jsonKey) option.selected = true;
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
        }

        // --- STEP 2: Execute import (async) ---
        if (executeForm) {
            executeForm.addEventListener('submit', async function (e) {
                e.preventDefault();

                btnProcessar.disabled = true;
                btnProcessar.textContent = 'Enfileirando...';
                resultBox.style.display = 'none';

                const mappingData = {};
                const selects = this.querySelectorAll('select[name^="mapping["]');
                selects.forEach(function (select) {
                    if (select.value !== '') {
                        const wpKey = select.name.match(/\[(.*?)\]/)[1];
                        mappingData[wpKey] = select.value;
                    }
                });

                const chunkInput = document.getElementById('chunk_size');
                const chunkSize = chunkInput ? chunkInput.value : '50';

                try {
                    const result = await ajaxPost('ftd_execute_import', {
                        upsert_key: document.getElementById('upsert_key').value,
                        target_cpt: selectedCpt,
                        mapping: JSON.stringify(mappingData),
                        chunk_size: chunkSize,
                    });

                    if (result.success) {
                        showResult('🚀 ' + result.data.message, 'info');
                        btnProcessar.textContent = 'Importando...';
                        showProgress();
                        startPolling(result.data.job_id);
                    } else {
                        const errMsg = typeof result.data === 'string'
                            ? result.data
                            : (result.data?.message ?? JSON.stringify(result.data));
                        showResult('❌ Erro: ' + errMsg, 'error');
                        btnProcessar.disabled = false;
                        btnProcessar.textContent = 'Processar Importação';
                    }
                } catch (error) {
                    showResult('❌ Falha crítica ao enfileirar importação.', 'error');
                    console.error(error);
                    btnProcessar.disabled = false;
                    btnProcessar.textContent = 'Processar Importação';
                }
            });
        }

        // Load history on page load
        loadHistory();
    });
})();
