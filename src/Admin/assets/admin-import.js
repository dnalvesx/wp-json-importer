/**
 * WP JSON Importer — Admin Import JS (v3.1)
 *
 * - Two-step import flow (upload+map → execute)
 * - Async queue with browser-driven chunk loop
 * - Auto-detection and resume of in-progress imports on page load
 * - ETA calculation, status indicators, beforeunload warning
 *
 * Uses wpjiImporter global (localized via wp_localize_script).
 */
(function () {
    'use strict';

    document.addEventListener('DOMContentLoaded', function () {
        const setupForm        = document.getElementById('wpji-import-setup');
        const executeForm      = document.getElementById('wpji-execute-import');
        const mappingContainer = document.getElementById('wpji-mapping-container');
        const tableBody        = document.getElementById('wpji-mapping-table-body');
        const upsertSelect     = document.getElementById('upsert_key');
        const spinner          = document.getElementById('wpji-spinner');
        const btnCarregar      = document.getElementById('btn-carregar');
        const btnProcessar     = document.getElementById('btn-processar');
        const resultBox        = document.getElementById('wpji-result-box');
        const progressContainer= document.getElementById('wpji-progress-container');
        const progressBar      = document.getElementById('wpji-progress-bar');
        const progressText     = document.getElementById('wpji-progress-text');
        const progressSpinner  = document.getElementById('wpji-progress-spinner');
        const progressStatus   = document.getElementById('wpji-progress-status');
        const progressRows     = document.getElementById('wpji-progress-rows');
        const progressEta      = document.getElementById('wpji-progress-eta');
        const backgroundNotice = document.getElementById('wpji-background-notice');
        const historyContainer = document.getElementById('wpji-history-container');
        const resumeBanner     = document.getElementById('wpji-resume-banner');
        const resumeBtn        = document.getElementById('wpji-resume-btn');
        const resumeTitle      = document.getElementById('wpji-resume-title');
        const resumeSubtitle   = document.getElementById('wpji-resume-subtitle');

        let selectedCpt        = '';
        let chunkLoopActive    = false;
        let activeJobId        = null;
        let etaSamples         = []; // {time, processed} for sliding-window ETA
        let beforeUnloadBound  = false;

        // --- Helpers ---

        function safeText(str) {
            return document.createTextNode(String(str));
        }

        function getTypeBadgeClass(type) {
            const map = {
                text: 'wpji-type-text', number: 'wpji-type-number', url: 'wpji-type-url',
                wysiwyg: 'wpji-type-wysiwyg', taxonomy: 'wpji-type-taxonomy',
                acfe_taxonomy_terms: 'wpji-type-acfe_taxonomy_terms',
                image: 'wpji-type-image', gallery: 'wpji-type-gallery',
                relationship: 'wpji-type-relationship', tab: 'wpji-type-tab',
            };
            return map[type] || 'wpji-type-text';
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
                return new Date(isoStr).toLocaleString('pt-BR');
            } catch (e) {
                return isoStr;
            }
        }

        function formatDuration(seconds) {
            if (!isFinite(seconds) || seconds <= 0) return '';
            if (seconds < 60) return Math.ceil(seconds) + 's';
            if (seconds < 3600) {
                const m = Math.floor(seconds / 60);
                const s = Math.ceil(seconds % 60);
                return s > 0 ? `${m}min ${s}s` : `${m}min`;
            }
            const h = Math.floor(seconds / 3600);
            const m = Math.ceil((seconds % 3600) / 60);
            return `${h}h ${m}min`;
        }

        async function ajaxPost(action, data) {
            const formData = new FormData();
            formData.append('action', action);
            formData.append('nonce', wpjiImporter.nonce);
            for (const [k, v] of Object.entries(data)) {
                formData.append(k, v);
            }
            const resp = await fetch(wpjiImporter.ajaxUrl, { method: 'POST', body: formData });
            return resp.json();
        }

        // --- Active-import detection & resume ---

        async function checkForActiveImport() {
            try {
                const result = await ajaxPost('wpji_get_import_history', {});
                if (!result.success || !result.data.history) return null;

                // Find the newest job that is still pending or processing
                const active = result.data.history.find(j =>
                    j.status === 'pending' || j.status === 'processing'
                );
                return active || null;
            } catch (err) {
                console.error('Failed to check for active import:', err);
                return null;
            }
        }

        function showResumeBanner(job) {
            if (!resumeBanner) return;

            const pct = job.progress || 0;
            resumeTitle.textContent = `Importação em andamento — ${pct}% concluído`;
            resumeSubtitle.textContent =
                `${job.processed_rows} de ${job.total_rows} linhas processadas no CPT "${job.cpt}". ` +
                `Clique para reconectar e acompanhar em tempo real.`;
            resumeBanner.style.display = 'block';

            resumeBtn.onclick = function () {
                resumeBanner.style.display = 'none';
                attachToJob(job.job_id);
            };
        }

        function attachToJob(jobId) {
            // Reattach the chunk loop to a job already in progress.
            // The atomic lock on the server prevents this from colliding
            // with a cron worker or another browser tab.
            activeJobId = jobId;
            etaSamples  = [];
            showProgress();
            setProgressStatus('processing', 'Retomando…');
            bindBeforeUnload();
            startChunkLoop(jobId);
        }

        // --- beforeunload warning ---

        function beforeUnloadHandler(e) {
            const msg = 'Há uma importação em andamento. Sair desta página interrompe o acompanhamento em tempo real (o processamento continua em segundo plano).';
            e.preventDefault();
            e.returnValue = msg;
            return msg;
        }

        function bindBeforeUnload() {
            if (!beforeUnloadBound) {
                window.addEventListener('beforeunload', beforeUnloadHandler);
                beforeUnloadBound = true;
            }
        }

        function unbindBeforeUnload() {
            if (beforeUnloadBound) {
                window.removeEventListener('beforeunload', beforeUnloadHandler);
                beforeUnloadBound = false;
            }
        }

        // --- Progress UI ---

        function setProgressStatus(level, label) {
            if (!progressStatus) return;
            progressStatus.className = 'wpji-progress-status ' + level;
            progressStatus.textContent = label;
            if (progressSpinner) {
                progressSpinner.classList.toggle('hidden',
                    level === 'completed' || level === 'failed' || level === 'idle');
            }
            if (progressBar) {
                progressBar.classList.toggle('processing',
                    level !== 'completed' && level !== 'failed' && level !== 'idle');
            }
        }

        function showProgress() {
            progressContainer.style.display = 'block';
            backgroundNotice.classList.add('visible');
        }

        function updateProgressUI(d) {
            const pct       = d.progress || 0;
            const processed = d.processed_rows || 0;
            const total     = d.total_rows || 0;

            progressBar.style.width = pct + '%';
            progressText.textContent = pct.toFixed(1) + '%';

            progressRows.innerHTML = '';
            const strong = document.createElement('strong');
            strong.appendChild(safeText(processed.toLocaleString('pt-BR')));
            progressRows.appendChild(strong);
            progressRows.appendChild(safeText(' de ' + total.toLocaleString('pt-BR') + ' linhas'));

            // ETA via sliding window over last ~10 samples
            updateEta(processed, total);

            // Status pill text reflects current state
            if (!d.is_finished) {
                setProgressStatus('processing', `Processando — ${pct.toFixed(1)}%`);
            }

            // Counters
            const els = {
                created: document.getElementById('wpji-stat-created'),
                updated: document.getElementById('wpji-stat-updated'),
                errors:  document.getElementById('wpji-stat-errors'),
            };
            if (els.created) els.created.textContent = (d.created_count || 0).toLocaleString('pt-BR');
            if (els.updated) els.updated.textContent = (d.updated_count || 0).toLocaleString('pt-BR');
            if (els.errors)  els.errors.textContent  = (d.error_count || 0).toLocaleString('pt-BR');
        }

        function updateEta(processed, total) {
            const now = Date.now();
            etaSamples.push({ time: now, processed });
            if (etaSamples.length > 10) etaSamples.shift();

            if (etaSamples.length < 2 || total <= processed) {
                progressEta.textContent = '';
                return;
            }

            const first = etaSamples[0];
            const last  = etaSamples[etaSamples.length - 1];
            const dt    = (last.time - first.time) / 1000; // seconds
            const dRows = last.processed - first.processed;

            if (dt <= 0 || dRows <= 0) {
                progressEta.textContent = '';
                return;
            }

            const rate      = dRows / dt; // rows/sec
            const remaining = total - processed;
            const etaSec    = remaining / rate;

            progressEta.textContent = `~${formatDuration(etaSec)} restante (${rate.toFixed(1)} linhas/s)`;
        }

        function startChunkLoop(jobId) {
            chunkLoopActive = true;
            activeJobId = jobId;
            btnProcessar.textContent = 'Importando…';
            btnProcessar.disabled = true;
            bindBeforeUnload();
            processNextChunk(jobId);
        }

        async function processNextChunk(jobId) {
            if (!chunkLoopActive) return;

            try {
                const result = await ajaxPost('wpji_process_chunk', { job_id: jobId });

                if (!result.success) {
                    chunkLoopActive = false;
                    unbindBeforeUnload();
                    const errMsg = typeof result.data === 'string'
                        ? result.data
                        : (result.data?.message ?? JSON.stringify(result.data));
                    setProgressStatus('failed', 'Erro');
                    showResult('❌ Erro no chunk: ' + errMsg, 'error');
                    btnProcessar.disabled = false;
                    btnProcessar.textContent = 'Processar Importação';
                    return;
                }

                const d = result.data;
                updateProgressUI(d);

                // Show row errors if any
                if (d.recent_errors && d.recent_errors.length > 0) {
                    const errorList = document.getElementById('wpji-error-list');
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
                    chunkLoopActive = false;
                    unbindBeforeUnload();
                    backgroundNotice.classList.remove('visible');

                    if (d.status === 'completed') {
                        setProgressStatus('completed', 'Concluído');
                        let msg = '✅ Importação concluída! ';
                        msg += d.created_count + ' criados, ' + d.updated_count + ' atualizados';
                        if (d.error_count > 0) {
                            msg += ', ' + d.error_count + ' erros';
                        }
                        showResult(msg, 'success');
                    } else {
                        var retryNote = (d.retry_count >= d.max_retries)
                            ? ' Máximo de ' + d.max_retries + ' tentativas atingido.'
                            : '';
                        setProgressStatus('failed', 'Falhou');
                        showResult('Importação falhou.' + retryNote + ' Verifique os erros abaixo.', 'error');
                    }

                    btnProcessar.disabled = false;
                    btnProcessar.textContent = 'Processar Importação';
                    activeJobId = null;
                    loadHistory();
                } else if (d.backoff_remaining && d.status === 'pending') {
                    // Job is in backoff (failed a chunk, auto-retrying after delay)
                    var retryInfo = 'Tentativa ' + d.retry_count + ' de ' + d.max_retries;
                    setProgressStatus('processing',
                        'Aguardando retry automático em ' + d.backoff_remaining + ' (' + retryInfo + ')'
                    );
                    // Poll every 10s until backoff expires
                    setTimeout(function() { processNextChunk(jobId); }, 10000);
                } else {
                    // Yield briefly to keep UI responsive, then continue
                    setTimeout(() => processNextChunk(jobId), 50);
                }
            } catch (err) {
                console.error('Chunk loop error:', err);
                chunkLoopActive = false;
                unbindBeforeUnload();
                setProgressStatus('failed', 'Erro de rede');
                showResult('Falha de comunicação durante a importação. O processamento pode continuar em segundo plano via cron — recarregue a página em alguns minutos.', 'error');
                btnProcessar.disabled = false;
                btnProcessar.textContent = 'Processar Importação';
            }
        }

        // --- History ---

        async function loadHistory() {
            try {
                const result = await ajaxPost('wpji_get_import_history', {});
                if (!result.success || !result.data.history) return;

                const tbody = document.getElementById('wpji-history-tbody');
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
                    historyContainer.style.display = 'block';
                    return;
                }

                result.data.history.forEach(function (job) {
                    const tr = document.createElement('tr');

                    const tdCpt = document.createElement('td');
                    const typePrefix = job.target_type === 'taxonomy' ? 'tax: ' : '';
                    tdCpt.appendChild(safeText(typePrefix + job.cpt));
                    tr.appendChild(tdCpt);

                    const tdStatus = document.createElement('td');
                    const badge = document.createElement('span');
                    badge.className = 'wpji-status-badge wpji-status-' + job.status;
                    badge.appendChild(safeText(getStatusLabel(job.status)));
                    tdStatus.appendChild(badge);
                    tr.appendChild(tdStatus);

                    const tdProgress = document.createElement('td');
                    tdProgress.appendChild(safeText(
                        job.processed_rows + '/' + job.total_rows +
                        ' (' + job.progress + '%)'
                    ));
                    tr.appendChild(tdProgress);

                    const tdResults = document.createElement('td');
                    var resultText = job.created_count + ' criados, ' + job.updated_count + ' atualizados';
                    if (job.error_count > 0) resultText += ', ' + job.error_count + ' erros';
                    if (job.retry_count > 0) resultText += ' (retry ' + job.retry_count + '/' + job.max_retries + ')';
                    if (job.backoff_remaining) resultText += ' — aguardando ' + job.backoff_remaining;
                    tdResults.appendChild(safeText(resultText));
                    tr.appendChild(tdResults);

                    const tdDate = document.createElement('td');
                    tdDate.appendChild(safeText(formatDate(job.created_at)));
                    tr.appendChild(tdDate);

                    const tdActions = document.createElement('td');
                    if (job.status === 'failed') {
                        if (job.can_retry || job.retry_count >= job.max_retries) {
                            const retryBtn = document.createElement('button');
                            retryBtn.className = 'button button-small';
                            retryBtn.appendChild(safeText('Continuar'));
                            retryBtn.title = 'Retomar do ponto de falha (' + job.retry_count + '/' + job.max_retries + ' retries)';
                            retryBtn.addEventListener('click', () => retryImport(job.job_id, 'resume'));
                            tdActions.appendChild(retryBtn);

                            const restartBtn = document.createElement('button');
                            restartBtn.className = 'button button-small';
                            restartBtn.style.marginLeft = '4px';
                            restartBtn.appendChild(safeText('Reiniciar'));
                            restartBtn.title = 'Zerar contadores e reprocessar tudo (reseta retries)';
                            restartBtn.addEventListener('click', () => retryImport(job.job_id, 'restart'));
                            tdActions.appendChild(restartBtn);
                        }
                    } else if (job.status === 'pending' && job.backoff_remaining) {
                        const waitLabel = document.createElement('span');
                        waitLabel.style.color = '#b06000';
                        waitLabel.style.fontSize = '12px';
                        waitLabel.appendChild(safeText('retry em ' + job.backoff_remaining));
                        tdActions.appendChild(waitLabel);
                    } else if (job.status === 'pending' || job.status === 'processing') {
                        // No action button — the top banner already lets the user reconnect
                        const muted = document.createElement('span');
                        muted.style.color = '#999';
                        muted.style.fontSize = '12px';
                        muted.appendChild(safeText('em andamento'));
                        tdActions.appendChild(muted);
                    }
                    tr.appendChild(tdActions);

                    tbody.appendChild(tr);
                });

                historyContainer.style.display = 'block';
            } catch (err) {
                console.error('History load error:', err);
            }
        }

        async function retryImport(jobId, mode) {
            try {
                const result = await ajaxPost('wpji_retry_import', { job_id: jobId, mode: mode || 'resume' });
                if (result.success) {
                    showResult('Importação reagendada (' + (mode === 'restart' ? 'reiniciada' : 'continuando') + ').', 'info');
                    attachToJob(jobId);
                    loadHistory();
                } else {
                    alert('Erro: ' + (result.data || 'Falha ao reagendar'));
                }
            } catch (err) {
                alert('Erro de comunicação ao tentar retry.');
            }
        }

        async function clearHistory() {
            if (!confirm('Remover todo o histórico de importações? Importações em andamento serão preservadas.')) {
                return;
            }
            const btn = document.getElementById('wpji-clear-history-btn');
            if (btn) { btn.disabled = true; btn.textContent = 'Limpando…'; }

            try {
                const result = await ajaxPost('wpji_clear_history', {});
                if (result.success) {
                    showResult(result.data.message, 'info');
                    loadHistory();
                } else {
                    alert('Erro: ' + (result.data || 'Falha ao limpar histórico.'));
                }
            } catch (err) {
                alert('Erro de comunicação ao limpar histórico.');
            } finally {
                if (btn) { btn.disabled = false; btn.textContent = 'Limpar histórico'; }
            }
        }

        const clearBtn = document.getElementById('wpji-clear-history-btn');
        if (clearBtn) clearBtn.addEventListener('click', clearHistory);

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
                formData.append('action', 'wpji_prepare_mapping');

                try {
                    const response = await fetch(wpjiImporter.ajaxUrl, { method: 'POST', body: formData });
                    const result = await response.json();

                    if (!result.success) {
                        alert('Erro: ' + result.data);
                        return;
                    }

                    const wpFields = result.data.wp_fields;
                    const jsonKeys = result.data.json_keys;

                    const rowCountInfo = document.getElementById('wpji-row-count');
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
                        typeBadge.className = 'wpji-type-badge ' + badgeClass;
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
                btnProcessar.textContent = 'Enfileirando…';
                resultBox.style.display = 'none';
                etaSamples = [];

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
                    const result = await ajaxPost('wpji_execute_import', {
                        upsert_key: document.getElementById('upsert_key').value,
                        target_cpt: selectedCpt,
                        mapping: JSON.stringify(mappingData),
                        chunk_size: chunkSize,
                    });

                    if (result.success) {
                        showResult(result.data.message, 'info');
                        showProgress();
                        setProgressStatus('processing', 'Iniciando…');
                        startChunkLoop(result.data.job_id);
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

        // --- Initial page load: detect active import & load history ---
        (async function init() {
            const activeJob = await checkForActiveImport();
            if (activeJob) {
                showResumeBanner(activeJob);
            }
            loadHistory();
        })();
    });
})();
