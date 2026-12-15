/**
 * @package    Proclaim.Admin
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 *
 * Image Tools tab: migration, orphan cleanup, and WebP generation.
 *
 * Reads CSRF token from #imagetools-config[data-token].
 * All UI strings use Joomla.Text._('JBS_ADM_KEY') — auto-registered via CwmlangHelper.
 */
document.addEventListener('DOMContentLoaded', () => {
    const config = document.getElementById('imagetools-config');
    if (!config) return;

    const { token } = config.dataset;

    // Local helper: Joomla.Text._() returns the raw key string when a key
    // is unregistered (truthy), so `Joomla.Text._('K') || 'fallback'` never
    // fires the fallback. Compare against the key itself to detect misses.
    const t = (key, fallback) => {
        const v = Joomla.Text._(key);
        return v === key ? fallback : v;
    };

    // All XHR requests must bypass browser cache — counts and batch responses
    // change on every call as images are migrated/recovered/converted.
    const noCache = { cache: 'no-store' };

    /** Fetch JSON via ProclaimFetch with no-cache + timeout + 1 retry */
    const cwmFetch = (url, opts = {}) => window.ProclaimFetch.fetchJson(
        url, { ...noCache, ...opts }, { timeout: 30000, retries: 1 },
    );

    // Store counts for progress calculation
    let migrationTotals = {
        studies: 0, teachers: 0, series: 0, total: 0,
    };
    let webpTotals = {
        studies: 0, teachers: 0, series: 0, total: 0,
    };

    let relinkTotals = {
        studies: 0, teachers: 0, series: 0, total: 0,
    };

    // ---- Navigation guard ----
    let activeOperation = null; // null | 'migration' | 'webp' | 'orphan' | 'relink'

    // ---- Pipeline state ----
    let pipelineMode = false;
    let pipelineCancelled = false;
    let pipelineStepDone = null; // resolve() for current step's Promise

    function onBeforeUnload(e) {
        if (activeOperation) {
            e.preventDefault();
            // Modern browsers ignore custom text but still show a prompt
            e.returnValue = '';
        }
    }
    window.addEventListener('beforeunload', onBeforeUnload);

    // Show/hide the big warning banner and disable form controls during operations
    function setOperationRunning(running) {
        const banner = document.getElementById('imagetools-nav-warning');
        if (banner) {
            banner.style.cssText = running ? 'display: flex !important;' : 'display: none !important;';
        }
        // Disable the Joomla toolbar Save/Close buttons and tab nav links
        document.querySelectorAll('#toolbar button, #toolbar a, .subhead button').forEach((el) => {
            el.toggleAttribute('disabled', running);
            if (running) el.style.pointerEvents = 'none';
            else el.style.pointerEvents = '';
        });
        // Disable tab switching
        document.querySelectorAll('[data-bs-toggle="tab"], .nav-link').forEach((el) => {
            if (running) {
                el.classList.add('disabled');
                el.style.pointerEvents = 'none';
            } else {
                el.classList.remove('disabled');
                el.style.pointerEvents = '';
            }
        });
    }

    // Intercept clicks outside imagetools section while running
    function blockNavigation(e) {
        if (!activeOperation) return;
        const target = e.target.closest('a[href], button[type="submit"], .nav-link, [data-bs-toggle="tab"]');
        if (!target) return;
        // Allow clicks inside our own imagetools section (including accordion toggles and pipelines)
        if (target.closest('#imagetools, #imagetools-row2, #imagetools-pipeline-panel, #cleanup-pipeline-panel, #imagetools-accordion')) return;
        e.preventDefault();
        e.stopPropagation();
    }
    document.addEventListener('click', blockNavigation, true);

    // ---- Image Migration ----

    function loadMigrationCounts() {
        return cwmFetch(`index.php?option=com_proclaim&task=cwmadmin.getMigrationCountsXHR&${token}=1`)
            .then((data) => {
                migrationTotals = data;

                if (data.total === 0) {
                    document.getElementById('migration-counts').innerHTML = `<div class="alert alert-success mb-0"><i class="icon-checkmark me-1" aria-hidden="true"></i>${Joomla.Text._('JBS_ADM_MIGRATION_ALL_DONE')}</div>`;
                } else {
                    const items = [];
                    if (data.studies > 0) items.push(`<li>${Joomla.Text._('JBS_ADM_MIGRATION_COUNT_MESSAGES').replace('%s', data.studies)}</li>`);
                    if (data.teachers > 0) items.push(`<li>${Joomla.Text._('JBS_ADM_MIGRATION_COUNT_TEACHERS').replace('%s', data.teachers)}</li>`);
                    if (data.series > 0) items.push(`<li>${Joomla.Text._('JBS_ADM_MIGRATION_COUNT_SERIES').replace('%s', data.series)}</li>`);
                    document.getElementById('migration-counts').innerHTML = `<ul class="list-unstyled mb-0">${items.join('')}</ul>
             <div class="mt-2 fw-bold">${Joomla.Text._('JBS_CMN_TOTAL')}: ${data.total}</div>`;
                }

                document.getElementById('btn-start-migration').disabled = (data.total === 0);
            })
            .catch((err) => {
                document.getElementById('migration-counts').innerHTML = `<span class="text-danger">${Joomla.Text._('JBS_ADM_ERROR_LOADING')}: ${err.message || err}</span>`;
            });
    }

    document.getElementById('btn-start-migration').addEventListener('click', function () {
        this.disabled = true;
        activeOperation = 'migration';
        setOperationRunning(true);
        const progressEl = document.getElementById('migration-progress');
        const barEl = progressEl.querySelector('.progress-bar');
        const statusEl = document.getElementById('migration-status');
        const reportEl = document.getElementById('migration-error-report');
        progressEl.style.display = 'block';
        if (reportEl) reportEl.style.display = 'none';
        barEl.classList.add('progress-bar-striped', 'progress-bar-animated');

        const types = ['studies', 'teachers', 'series'];
        let typeIndex = 0;
        let totalMigrated = 0;
        let totalErrors = 0;
        let totalRelocated = 0;
        const errorDetails = []; // Collect {type, id, title, path, error}
        const relocatedDetails = []; // Collect {type, id, title, originalPath, foundAt, newPath}
        const failedIds = new Set(); // Track 'type-id' keys that already failed — prevents duplicate processing
        const grandTotal = migrationTotals.total;

        function updateBar() {
            const pct = grandTotal > 0 ? Math.min(100, Math.round(((totalMigrated + totalErrors) / grandTotal) * 100)) : 0;
            barEl.style.width = `${pct}%`;
            barEl.textContent = `${pct}%`;
        }

        function showRelocatedReport() {
            if (!reportEl || relocatedDetails.length === 0) return;
            const summary = Joomla.Text._('JBS_ADM_RELOCATED_FOUND').replace('%s', relocatedDetails.length);
            let html = `<div class="alert alert-info mt-3">
        <h5><i class="icon-checkmark me-1" aria-hidden="true"></i>${summary}</h5>
        <p class="small mb-2">${Joomla.Text._('JBS_ADM_RELOCATED_DESC')}</p>
        <div style="max-height: 300px; overflow-y: auto;">
        <table class="table table-sm table-striped mb-0">
          <thead><tr><th>Type</th><th>ID</th><th>Title</th><th>${Joomla.Text._('JBS_ADM_EXPECTED_PATH')}</th><th>${Joomla.Text._('JBS_ADM_FOUND_AT_PATH')}</th></tr></thead>
          <tbody>`;
            relocatedDetails.forEach((r) => {
                html += `<tr><td>${r.type}</td><td>${r.id}</td><td><small>${r.title}</small></td><td><small class="text-muted">${r.originalPath}</small></td><td><small class="text-success">${r.foundAt}</small></td></tr>`;
            });
            html += '</tbody></table></div></div>';
            // Prepend before error report
            reportEl.innerHTML = html + reportEl.innerHTML;
            reportEl.style.display = 'block';
        }

        function showErrorReport() {
            if (!reportEl || errorDetails.length === 0) return;

            // Split errors: "Source file not found" vs other processing errors
            const missing = errorDetails.filter((e) => e.error === 'Source file not found');
            const processing = errorDetails.filter((e) => e.error !== 'Source file not found');
            let html = '';

            if (missing.length > 0) {
                html += `<div class="alert alert-warning mt-3">
          <h5>${Joomla.Text._('JBS_ADM_MISSING_FILES')} (${missing.length})</h5>
          <p class="small mb-2">${Joomla.Text._('JBS_ADM_MISSING_FILES_DESC')}</p>
          <div style="max-height: 300px; overflow-y: auto;">
          <table class="table table-sm table-striped mb-0">
            <thead><tr><th>Type</th><th>ID</th><th>Title</th><th>${Joomla.Text._('JBS_ADM_MISSING_PATH')}</th></tr></thead>
            <tbody>`;
                missing.forEach((e) => {
                    html += `<tr><td>${e.type}</td><td>${e.id}</td><td><small>${e.title}</small></td><td><small class="text-danger">${e.path}</small></td></tr>`;
                });
                html += '</tbody></table></div></div>';
            }

            if (processing.length > 0) {
                html += `<div class="alert alert-danger mt-3">
          <h5>${Joomla.Text._('JBS_ADM_PROCESSING_ERRORS')} (${processing.length})</h5>
          <p class="small mb-2">${Joomla.Text._('JBS_ADM_PROCESSING_ERRORS_DESC')}</p>
          <div style="max-height: 300px; overflow-y: auto;">
          <table class="table table-sm table-striped mb-0">
            <thead><tr><th>Type</th><th>ID</th><th>Title</th><th>${Joomla.Text._('JBS_ADM_MISSING_PATH')}</th><th>${Joomla.Text._('JBS_ADM_ERROR_REASON')}</th></tr></thead>
            <tbody>`;
                processing.forEach((e) => {
                    html += `<tr><td>${e.type}</td><td>${e.id}</td><td><small>${e.title}</small></td><td><small>${e.path}</small></td><td><small class="text-danger">${e.error}</small></td></tr>`;
                });
                html += '</tbody></table></div></div>';
            }

            reportEl.innerHTML = html;
            reportEl.style.display = 'block';
        }

        function migrateType() {
            if (typeIndex >= types.length) {
                activeOperation = null;
                setOperationRunning(false);
                barEl.classList.remove('progress-bar-striped', 'progress-bar-animated');
                barEl.style.width = '100%';
                barEl.textContent = '100%';
                let msg = `<span class="text-success">${Joomla.Text._('JBS_ADM_MIGRATION_COMPLETE')} ${totalMigrated} ${Joomla.Text._('JBS_ADM_RECORDS_MIGRATED')}</span>`;
                if (totalRelocated > 0) {
                    msg += ` <span class="text-info">(${totalRelocated} ${Joomla.Text._('JBS_ADM_RELOCATED')})</span>`;
                }
                if (totalErrors > 0) {
                    msg += ` <span class="text-warning">(${totalErrors} ${Joomla.Text._('JBS_ADM_MIGRATION_ERRORS')})</span>`;
                }
                statusEl.innerHTML = msg;
                showRelocatedReport();
                showErrorReport();
                loadWebPCounts();

                if (pipelineMode && pipelineStepDone) {
                    const resolve = pipelineStepDone;
                    pipelineStepDone = null;
                    resolve();
                    return; // skip Done button in pipeline mode
                }

                // Show a "Done" button — user must acknowledge before Start Migration re-enables
                const startBtn = document.getElementById('btn-start-migration');
                const doneBtn = document.createElement('button');
                doneBtn.type = 'button';
                doneBtn.className = 'btn btn-success mt-3';
                doneBtn.innerHTML = `<i class="icon-checkmark" aria-hidden="true"></i> ${Joomla.Text._('JBS_ADM_MIGRATION_DONE')}`;
                doneBtn.addEventListener('click', () => {
                    doneBtn.remove();
                    loadMigrationCounts(); // Refreshes counts and re-enables Start Migration if needed
                });
                // Insert after the start button
                startBtn.parentNode.insertBefore(doneBtn, startBtn.nextSibling);
                return;
            }

            // Skip types with zero count
            if (migrationTotals[types[typeIndex]] === 0) {
                typeIndex += 1;
                migrateType();
                return;
            }

            statusEl.innerHTML = `${Joomla.Text._('JBS_ADM_MIGRATING')} ${types[typeIndex]}... <strong>0</strong> / ${migrationTotals[types[typeIndex]]}`;
            migrateBatch(types[typeIndex], 0);
        }

        function migrateBatch(type, typeProcessed) {
            // Collect failed IDs for this type so PHP can skip them in the query
            const typeFailedIds = [];
            failedIds.forEach((key) => {
                if (key.startsWith(`${type}-`)) {
                    typeFailedIds.push(key.substring(type.length + 1));
                }
            });
            const excludeParam = typeFailedIds.length > 0 ? `&exclude=${typeFailedIds.join(',')}` : '';

            cwmFetch(`index.php?option=com_proclaim&task=cwmadmin.getMigrationBatchXHR&${token}=1&type=${type}&limit=5${excludeParam}`)
                .then((data) => {
                    // No more records to process for this type (PHP already excluded failed IDs)
                    if (data.records.length === 0) {
                        typeIndex += 1;
                        migrateType();
                        return;
                    }

                    let batchDone = 0;
                    const batchTotal = data.records.length;
                    const typeTotal = migrationTotals[type];

                    const promises = data.records.map((record) => {
                        const recordTitle = record.studytitle || record.teachername || record.title || '';

                        return cwmFetch(`index.php?option=com_proclaim&task=cwmadmin.migrateRecordXHR&${token}=1&type=${type}&id=${record.id}`)
                            .then((result) => {
                                if (result.success) {
                                    totalMigrated += 1;
                                    if (result.relocated) {
                                        totalRelocated += 1;
                                        relocatedDetails.push({
                                            type,
                                            id: record.id,
                                            title: recordTitle,
                                            originalPath: result.originalPath || '',
                                            foundAt: result.foundAt || '',
                                            newPath: result.newPath || '',
                                        });
                                    }
                                } else {
                                    failedIds.add(`${type}-${record.id}`);
                                    totalErrors += 1;
                                    errorDetails.push({
                                        type,
                                        id: record.id,
                                        title: recordTitle,
                                        path: result.missingPath || record.image_path || '',
                                        error: result.error || 'Unknown error',
                                    });
                                }
                            })
                            .catch(() => {
                                failedIds.add(`${type}-${record.id}`);
                                totalErrors += 1;
                                errorDetails.push({
                                    type,
                                    id: record.id,
                                    title: recordTitle,
                                    path: record.image_path || '',
                                    error: 'Network error',
                                });
                            })
                            .finally(() => {
                                batchDone += 1;
                                const displayed = Math.min(typeProcessed + batchDone, typeTotal);
                                statusEl.innerHTML = `${Joomla.Text._('JBS_ADM_MIGRATING')} ${types[typeIndex]}... <strong>${displayed}</strong> / ${typeTotal}`;
                                updateBar();
                            });
                    });

                    Promise.all(promises).then(() => {
                        const newTypeProcessed = typeProcessed + batchTotal;

                        // Move to next type when: no remaining, or counter exceeds total (safety cap)
                        if (data.remaining <= 0 || newTypeProcessed >= typeTotal) {
                            typeIndex += 1;
                            migrateType();
                        } else {
                            migrateBatch(type, newTypeProcessed);
                        }
                    });
                })
                .catch(() => {
                    activeOperation = null;
                    setOperationRunning(false);
                    statusEl.innerHTML = `<span class="text-danger">${Joomla.Text._('JBS_ADM_MIGRATION_ERROR')}</span>`;
                    showErrorReport();
                    if (pipelineMode && pipelineStepDone) {
                        const resolve = pipelineStepDone;
                        pipelineStepDone = null;
                        resolve();
                    }
                });
        }

        migrateType();
    });

    // ---- Orphan Cleanup ----
    document.getElementById('btn-scan-orphans').addEventListener('click', async function () {
        const btn = this;

        // Warn if migration or unresolvable cleanup hasn't been done yet
        if (migrationTotals.total > 0) {
            if (!await window.cwmConfirm(Joomla.Text._('JBS_ADM_ORPHAN_MIGRATION_WARNING'))) {
                return;
            }
        }

        btn.disabled = true;
        btn.innerHTML = `<span class="spinner-border spinner-border-sm" aria-hidden="true"></span> ${Joomla.Text._('JBS_ADM_SCANNING')}`;

        cwmFetch(`index.php?option=com_proclaim&task=cwmadmin.getOrphanedFoldersXHR&${token}=1`)
            .then((data) => {
                btn.disabled = false;
                btn.innerHTML = `<i class="icon-search" aria-hidden="true"></i> ${Joomla.Text._('JBS_ADM_SCAN_ORPHANS')}`;
                document.getElementById('orphan-results').style.display = 'block';

                // Update step indicator
                const stepEl = document.getElementById('orphan-step-indicator');
                if (stepEl) stepEl.textContent = Joomla.Text._('JBS_ADM_ORPHAN_STEP2');

                document.getElementById('orphan-summary').innerHTML = `${Joomla.Text._('JBS_ADM_FOUND')} <strong>${data.totals.folders}</strong> ${Joomla.Text._('JBS_ADM_ORPHAN_FOLDERS')} (${data.totals.size_formatted})`;

                if (data.totals.folders > 0) {
                    let tableHtml = `<table class="table table-sm table-striped">
            <thead><tr>
              <th><input type="checkbox" id="select-all-orphans" aria-label="${Joomla.Text._('JBS_ADM_SELECT_ALL')}"></th>
              <th>${Joomla.Text._('JBS_ADM_FOLDER')}</th><th>${Joomla.Text._('JBS_ADM_FILES')}</th><th>${Joomla.Text._('JBS_ADM_SIZE')}</th>
            </tr></thead><tbody>`;

                    ['studies', 'teachers', 'series'].forEach((type) => {
                        if (data.orphans[type]) {
                            data.orphans[type].forEach((orphan) => {
                                tableHtml += `<tr>
                  <td><input type="checkbox" class="orphan-checkbox" value="${orphan.path}" aria-label="${orphan.path}"></td>
                  <td><small>${orphan.path}</small></td>
                  <td>${orphan.files}</td>
                  <td>${formatBytes(orphan.size)}</td>
                </tr>`;
                            });
                        }
                    });

                    tableHtml += '</tbody></table>';
                    document.getElementById('orphan-list').innerHTML = tableHtml;
                    document.getElementById('btn-delete-orphans').style.display = 'inline-block';
                    document.getElementById('select-all-orphans').addEventListener('change', function () {
                        document.querySelectorAll('.orphan-checkbox').forEach((cb) => { cb.checked = this.checked; });
                    });
                } else {
                    document.getElementById('orphan-list').innerHTML = `<p class="text-success">${Joomla.Text._('JBS_ADM_NO_ORPHANS')}</p>`;
                    document.getElementById('btn-delete-orphans').style.display = 'none';
                }
            })
            .catch(() => {
                btn.disabled = false;
                btn.innerHTML = `<i class="icon-search" aria-hidden="true"></i> ${Joomla.Text._('JBS_ADM_SCAN_ORPHANS')}`;
            });
    });

    document.getElementById('btn-delete-orphans').addEventListener('click', function () {
        const selected = [];
        document.querySelectorAll('.orphan-checkbox:checked').forEach((cb) => selected.push(cb.value));
        if (selected.length === 0) return;

        const btn = this;
        btn.disabled = true;
        activeOperation = 'orphan';
        setOperationRunning(true);
        const params = new URLSearchParams();
        selected.forEach((path) => params.append('paths[]', path));

        cwmFetch(`index.php?option=com_proclaim&task=cwmadmin.deleteOrphanedFoldersXHR&${token}=1`, {
            method: 'POST',
            body: params,
        })
            .then(() => {
                activeOperation = null;
                setOperationRunning(false);
                btn.disabled = false;
                document.getElementById('btn-scan-orphans').click();
            })
            .catch(() => { activeOperation = null; setOperationRunning(false); btn.disabled = false; });
    });

    // ---- WebP Generation ----

    function loadWebPCounts() {
        return cwmFetch(`index.php?option=com_proclaim&task=cwmadmin.getWebPCountsXHR&${token}=1`)
            .then((data) => {
                webpTotals = data;

                if (data.total === 0) {
                    document.getElementById('webp-counts').innerHTML = `<div class="alert alert-success mb-0"><i class="icon-checkmark me-1" aria-hidden="true"></i>${Joomla.Text._('JBS_ADM_WEBP_ALL_DONE')}</div>`;
                    document.getElementById('btn-start-webp').disabled = true;
                } else {
                    const items = [];
                    if (data.studies > 0) items.push(`<li>${Joomla.Text._('JBS_ADM_WEBP_COUNT_MESSAGES').replace('%s', data.studies)}</li>`);
                    if (data.teachers > 0) items.push(`<li>${Joomla.Text._('JBS_ADM_WEBP_COUNT_TEACHERS').replace('%s', data.teachers)}</li>`);
                    if (data.series > 0) items.push(`<li>${Joomla.Text._('JBS_ADM_WEBP_COUNT_SERIES').replace('%s', data.series)}</li>`);
                    document.getElementById('webp-counts').innerHTML = `<ul class="list-unstyled mb-0">${items.join('')}</ul>
             <div class="mt-2 fw-bold">${Joomla.Text._('JBS_CMN_TOTAL')}: ${data.total}</div>`;
                    document.getElementById('btn-start-webp').disabled = false;
                }
            })
            .catch(() => {
                document.getElementById('webp-counts').innerHTML = `<span class="text-danger">${Joomla.Text._('JBS_ADM_ERROR_LOADING')}</span>`;
            });
    }

    document.getElementById('btn-start-webp').addEventListener('click', function () {
        this.disabled = true;
        activeOperation = 'webp';
        setOperationRunning(true);
        const progressEl = document.getElementById('webp-progress');
        const barEl = progressEl.querySelector('.progress-bar');
        const statusEl = document.getElementById('webp-status');
        progressEl.style.display = 'block';
        barEl.classList.add('progress-bar-striped', 'progress-bar-animated');

        const types = ['studies', 'teachers', 'series'];
        let typeIndex = 0;
        let totalConverted = 0;
        let totalErrors = 0;
        const grandTotal = webpTotals.total;

        function updateBar() {
            const pct = grandTotal > 0 ? Math.min(100, Math.round(((totalConverted + totalErrors) / grandTotal) * 100)) : 0;
            barEl.style.width = `${pct}%`;
            barEl.textContent = `${pct}%`;
        }

        function convertType() {
            if (typeIndex >= types.length) {
                activeOperation = null;
                setOperationRunning(false);
                barEl.classList.remove('progress-bar-striped', 'progress-bar-animated');
                barEl.style.width = '100%';
                barEl.textContent = '100%';
                let msg = `<span class="text-success">${Joomla.Text._('JBS_ADM_WEBP_COMPLETE')} ${totalConverted} ${Joomla.Text._('JBS_ADM_IMAGES_CONVERTED')}</span>`;
                if (totalErrors > 0) {
                    msg += ` <span class="text-warning">(${totalErrors} ${Joomla.Text._('JBS_ADM_MIGRATION_ERRORS')})</span>`;
                }
                statusEl.innerHTML = msg;
                loadWebPCounts();
                if (pipelineMode && pipelineStepDone) {
                    const resolve = pipelineStepDone;
                    pipelineStepDone = null;
                    resolve();
                }
                return;
            }

            // Skip types with zero count
            if (webpTotals[types[typeIndex]] === 0) {
                typeIndex += 1;
                convertType();
                return;
            }

            statusEl.innerHTML = `${Joomla.Text._('JBS_ADM_CONVERTING')} ${types[typeIndex]}... <strong>0</strong> / ${webpTotals[types[typeIndex]]}`;
            convertBatch(types[typeIndex], 0);
        }

        function convertBatch(type, typeConverted) {
            cwmFetch(`index.php?option=com_proclaim&task=cwmadmin.migrateToWebPXHR&${token}=1&type=${type}&limit=5`)
                .then((data) => {
                    // PHP-level error (exception caught in controller)
                    if (data.error) {
                        statusEl.replaceChildren(Object.assign(document.createElement('span'), {
                            className: 'text-danger',
                            textContent: Joomla.Text._('JBS_ADM_WEBP_ERROR') + ': ' + data.error,
                        }));
                        // Still continue to next type — don't abort entirely
                        typeIndex += 1;
                        convertType();
                        return;
                    }

                    totalConverted += data.converted;
                    totalErrors += (data.errors || 0);
                    const newTypeConverted = typeConverted + data.converted + (data.errors || 0);
                    const typeTotal = webpTotals[type];
                    const displayed = Math.min(newTypeConverted, typeTotal);
                    statusEl.innerHTML = `${Joomla.Text._('JBS_ADM_CONVERTING')} ${types[typeIndex]}... <strong>${displayed}</strong> / ${typeTotal}`;
                    updateBar();

                    if (data.remaining > 0 && newTypeConverted < typeTotal) {
                        convertBatch(type, newTypeConverted);
                    } else {
                        typeIndex += 1;
                        convertType();
                    }
                })
                .catch((err) => {
                    activeOperation = null;
                    setOperationRunning(false);
                    statusEl.innerHTML = `<span class="text-danger">${Joomla.Text._('JBS_ADM_WEBP_ERROR')}: ${err.message || err}</span>`;
                    if (pipelineMode && pipelineStepDone) {
                        const resolve = pipelineStepDone;
                        pipelineStepDone = null;
                        resolve();
                    }
                });
        }

        convertType();
    });

    // ---- Thumbnail & WebP Regeneration (studies + teachers + series) ----

    function loadThumbRegenCounts() {
        cwmFetch(`index.php?option=com_proclaim&task=cwmadmin.getThumbRegenCountXHR&${token}=1`)
            .then((data) => {
                if (data.total === 0) {
                    document.getElementById('thumb-regen-counts').innerHTML = `<div class="alert alert-success mb-0"><i class="icon-checkmark me-1" aria-hidden="true"></i>${Joomla.Text._('JBS_ADM_THUMB_REGEN_ALL_DONE')}</div>`;
                } else {
                    const parts = [];
                    if (data.studies > 0) parts.push(Joomla.Text._('JBS_ADM_THUMB_REGEN_COUNT_MESSAGES').replace('%s', data.studies));
                    if (data.teachers > 0) parts.push(Joomla.Text._('JBS_ADM_THUMB_REGEN_COUNT_TEACHERS').replace('%s', data.teachers));
                    if (data.series > 0) parts.push(Joomla.Text._('JBS_ADM_THUMB_REGEN_COUNT_SERIES').replace('%s', data.series));
                    document.getElementById('thumb-regen-counts').innerHTML = `<div class="mb-0">${parts.join(', ')} (${data.total} total)</div>`;
                }
                // Always enable — regeneration is a force-redo action regardless of count
                document.getElementById('btn-start-thumb-regen').disabled = false;
            })
            .catch(() => {
                document.getElementById('thumb-regen-counts').innerHTML = `<span class="text-danger">${Joomla.Text._('JBS_ADM_ERROR_LOADING')}</span>`;
            });
    }

    document.getElementById('btn-start-thumb-regen').addEventListener('click', function () {
        this.disabled = true;
        activeOperation = 'thumbregen';
        setOperationRunning(true);
        const progressEl = document.getElementById('thumb-regen-progress');
        const barEl = progressEl.querySelector('.progress-bar');
        const statusEl = document.getElementById('thumb-regen-status');
        progressEl.style.display = 'block';
        barEl.classList.add('progress-bar-striped', 'progress-bar-animated');

        let totalProcessed = 0;
        let totalErrors = 0;

        // Re-fetch counts for accurate progress
        cwmFetch(`index.php?option=com_proclaim&task=cwmadmin.getThumbRegenCountXHR&${token}=1`)
            .then((data) => {
                const grandTotal = data.total;
                const types = ['studies', 'teachers', 'series'].filter((type) => data[type] > 0);
                processNextType(types, 0, grandTotal);
            });

        function updateBar(grandTotal) {
            const pct = grandTotal > 0 ? Math.min(100, Math.round(((totalProcessed + totalErrors) / grandTotal) * 100)) : 0;
            barEl.style.width = `${pct}%`;
            barEl.textContent = `${pct}%`;
        }

        function processNextType(types, typeIdx, grandTotal) {
            if (typeIdx >= types.length) {
                // All types done
                activeOperation = null;
                setOperationRunning(false);
                barEl.classList.remove('progress-bar-striped', 'progress-bar-animated');
                barEl.style.width = '100%';
                barEl.textContent = '100%';
                let msg = `<span class="text-success">${Joomla.Text._('JBS_ADM_THUMB_REGEN_COMPLETE')} ${totalProcessed} processed.</span>`;
                if (totalErrors > 0) {
                    msg += ` <span class="text-warning">(${totalErrors} errors)</span>`;
                }
                statusEl.innerHTML = msg;
                loadThumbRegenCounts();
                return;
            }

            const currentType = types[typeIdx];
            let offset = 0;
            processTypeBatch();

            function processTypeBatch() {
                statusEl.innerHTML = `${Joomla.Text._('JBS_ADM_REGENERATING')} ${currentType}... <strong>${totalProcessed}</strong> / ${grandTotal}`;

                cwmFetch(`index.php?option=com_proclaim&task=cwmadmin.regenerateThumbsXHR&${token}=1&type=${currentType}&limit=10&offset=${offset}`)
                    .then((data) => {
                        if (data.error) {
                            statusEl.replaceChildren(Object.assign(document.createElement('span'), {
                                className: 'text-danger',
                                textContent: 'Error: ' + data.error,
                            }));
                            activeOperation = null;
                            setOperationRunning(false);
                            return;
                        }

                        totalProcessed += data.processed;
                        totalErrors += (data.errors || 0);
                        offset += data.processed + (data.errors || 0);
                        updateBar(grandTotal);
                        statusEl.innerHTML = `${Joomla.Text._('JBS_ADM_REGENERATING')} ${currentType}... <strong>${totalProcessed}</strong> / ${grandTotal}`;

                        if (data.remaining > 0) {
                            processTypeBatch();
                        } else {
                            // Move to next type
                            processNextType(types, typeIdx + 1, grandTotal);
                        }
                    })
                    .catch((err) => {
                        activeOperation = null;
                        setOperationRunning(false);
                        statusEl.innerHTML = `<span class="text-danger">Error: ${err.message || err}</span>`;
                    });
            }
        }
    });

    // ---- Image file names that don't match their type ----

    function loadImageTypeCounts() {
        const countsEl = document.getElementById('image-types-counts');
        const button = document.getElementById('btn-start-image-types');

        if (!countsEl || !button) return;

        cwmFetch(`index.php?option=com_proclaim&task=cwmadmin.getImageTypeCountXHR&${token}=1`)
            .then((data) => {
                if (data.error) throw new Error(data.error);

                if (data.total === 0) {
                    countsEl.innerHTML = `<div class="alert alert-success mb-0"><i class="icon-checkmark me-1" aria-hidden="true"></i>${Joomla.Text._('JBS_ADM_IMAGE_TYPES_NONE')}</div>`;
                    button.disabled = true;
                    return;
                }

                countsEl.textContent = Joomla.Text._(data.total === 1 ? 'JBS_ADM_IMAGE_TYPES_COUNT_1' : 'JBS_ADM_IMAGE_TYPES_COUNT_MORE').replace('%s', data.total);

                // A lone image is "it"; otherwise the note counts how many of them.
                const one = data.total === 1;
                [
                    ['outside', one ? 'JBS_ADM_IMAGE_TYPES_OUTSIDE_ONE' : 'JBS_ADM_IMAGE_TYPES_OUTSIDE_COUNT'],
                    ['taken', one ? 'JBS_ADM_IMAGE_TYPES_TAKEN_ONE' : 'JBS_ADM_IMAGE_TYPES_TAKEN_COUNT'],
                ].forEach(([key, text]) => {
                    if (data[key] > 0) {
                        const note = document.createElement('div');
                        note.className = 'text-body-secondary small';
                        note.textContent = Joomla.Text._(text).replace('%s', data[key]);
                        countsEl.append(note);
                    }
                });

                // Nothing to do when every one of them is left as it is.
                button.disabled = data.total === (data.outside || 0) + (data.taken || 0);
            })
            .catch(() => {
                countsEl.innerHTML = `<span class="text-danger">${Joomla.Text._('JBS_ADM_ERROR_LOADING')}</span>`;
            });
    }

    document.getElementById('btn-start-image-types')?.addEventListener('click', function () {
        const resultEl = document.getElementById('image-types-result');
        const failed = [];
        let renamed = 0;

        this.disabled = true;
        activeOperation = 'imagetypes';
        setOperationRunning(true);
        resultEl.textContent = Joomla.Text._('JBS_ADM_IMAGE_TYPES_PROGRESS').replace('%s', renamed);

        const finish = (error) => {
            activeOperation = null;
            setOperationRunning(false);

            const summary = document.createElement('div');
            summary.className = renamed > 0 ? 'text-success' : '';
            summary.textContent = Joomla.Text._(renamed === 1 ? 'JBS_ADM_IMAGE_TYPES_DONE_1' : 'JBS_ADM_IMAGE_TYPES_DONE_MORE').replace('%s', renamed);
            resultEl.replaceChildren(summary);

            // Paths come from the database, so they go in as text, never markup.
            if (failed.length > 0) {
                const heading = document.createElement('div');
                heading.className = 'text-warning mt-2';
                heading.textContent = Joomla.Text._('JBS_ADM_IMAGE_TYPES_NOT_RENAMED');

                const list = document.createElement('ul');
                list.className = 'small mb-0';

                failed.forEach((item) => {
                    const li = document.createElement('li');
                    li.textContent = `${item.path}: ${item.reason}`;
                    list.append(li);
                });

                resultEl.append(heading, list);
            }

            if (error) {
                const errorEl = document.createElement('div');
                errorEl.className = 'text-danger mt-2';
                errorEl.textContent = `${Joomla.Text._('JBS_ADM_IMAGE_TYPES_ERROR')} ${error}`;
                resultEl.append(errorEl);
            }

            loadImageTypeCounts();
        };

        const next = (after) => {
            cwmFetch(`index.php?option=com_proclaim&task=cwmadmin.repairImageTypesXHR&${token}=1&limit=25&after=${encodeURIComponent(after)}`)
                .then((data) => {
                    if (data.error) {
                        finish(data.error);
                        return;
                    }

                    renamed += data.renamed || 0;
                    failed.push(...(data.failed || []));
                    resultEl.textContent = Joomla.Text._('JBS_ADM_IMAGE_TYPES_PROGRESS').replace('%s', renamed);

                    // Stop when nothing is left, or when a batch didn't move past its start.
                    if (data.remaining > 0 && data.last !== after) {
                        next(data.last);
                    } else {
                        finish();
                    }
                })
                .catch((err) => finish(err.message || String(err)));
        };

        next('');
    });

    // ---- Recover Bare-ID Folders ----
    let recoveryTotals = {
        studies: 0, teachers: 0, series: 0, total: 0,
    };

    function loadRecoveryCounts() {
        return cwmFetch(`index.php?option=com_proclaim&task=cwmadmin.getRecoveryCountsXHR&${token}=1`)
            .then((data) => {
                recoveryTotals = data;

                if (data.total === 0) {
                    document.getElementById('recovery-counts').innerHTML = `<div class="alert alert-success mb-0"><i class="icon-checkmark me-1" aria-hidden="true"></i>${Joomla.Text._('JBS_ADM_RECOVER_IMAGES_NONE')}</div>`;
                    document.getElementById('btn-start-recovery').disabled = true;
                } else {
                    const items = [];
                    if (data.studies > 0) items.push(`<li>${Joomla.Text._('JBS_ADM_RECOVER_COUNT_MESSAGES').replace('%s', data.studies)}</li>`);
                    if (data.teachers > 0) items.push(`<li>${Joomla.Text._('JBS_ADM_RECOVER_COUNT_TEACHERS').replace('%s', data.teachers)}</li>`);
                    if (data.series > 0) items.push(`<li>${Joomla.Text._('JBS_ADM_RECOVER_COUNT_SERIES').replace('%s', data.series)}</li>`);
                    document.getElementById('recovery-counts').innerHTML = `<ul class="list-unstyled mb-0">${items.join('')}</ul>
             <div class="mt-2 fw-bold">${Joomla.Text._('JBS_CMN_TOTAL')}: ${data.total}</div>`;
                    document.getElementById('btn-start-recovery').disabled = false;
                }
            })
            .catch(() => {
                document.getElementById('recovery-counts').innerHTML = `<span class="text-danger">${Joomla.Text._('JBS_ADM_ERROR_LOADING')}</span>`;
            });
    }

    document.getElementById('btn-start-recovery').addEventListener('click', function () {
        this.disabled = true;
        activeOperation = 'recovery';
        setOperationRunning(true);
        const progressEl = document.getElementById('recovery-progress');
        const barEl = progressEl.querySelector('.progress-bar');
        const statusEl = document.getElementById('recovery-status');
        progressEl.style.display = 'block';
        barEl.classList.add('progress-bar-striped', 'progress-bar-animated');

        const types = ['studies', 'teachers', 'series'];
        let typeIndex = 0;
        let totalRecovered = 0;
        let totalErrors = 0;
        let totalSkipped = 0;
        const allErrorDetails = [];
        const grandTotal = recoveryTotals.total;

        function updateBar() {
            const pct = grandTotal > 0 ? Math.min(100, Math.round(((totalRecovered + totalErrors) / grandTotal) * 100)) : 0;
            barEl.style.width = `${pct}%`;
            barEl.textContent = `${pct}%`;
        }

        function recoverType() {
            if (typeIndex >= types.length) {
                activeOperation = null;
                setOperationRunning(false);
                barEl.classList.remove('progress-bar-striped', 'progress-bar-animated');
                barEl.style.width = '100%';
                barEl.textContent = '100%';
                let msg = `<span class="text-success">${Joomla.Text._('JBS_ADM_RECOVER_COMPLETE')} ${totalRecovered} ${Joomla.Text._('JBS_ADM_FOLDERS_RECOVERED')}</span>`;
                if (totalSkipped > 0) {
                    msg += ` <span class="text-muted">(${totalSkipped} skipped — no DB record)</span>`;
                }
                if (totalErrors > 0) {
                    msg += ` <span class="text-warning">(${totalErrors} ${Joomla.Text._('JBS_ADM_MIGRATION_ERRORS')})</span>`;
                }
                statusEl.innerHTML = msg;
                // Show error details if any
                if (allErrorDetails.length > 0) {
                    const detailHtml = allErrorDetails.map((d) => `<li class="small text-danger">${d}</li>`).join('');
                    statusEl.innerHTML += `<ul class="mt-2 mb-0">${detailHtml}</ul>`;
                }
                loadRecoveryCounts();
                loadMigrationCounts();
                if (pipelineMode && pipelineStepDone) {
                    const resolve = pipelineStepDone;
                    pipelineStepDone = null;
                    resolve();
                }
                return;
            }

            if (recoveryTotals[types[typeIndex]] === 0) {
                typeIndex += 1;
                recoverType();
                return;
            }

            statusEl.innerHTML = `${Joomla.Text._('JBS_ADM_RECOVERING')} ${types[typeIndex]}...`;
            recoverBatch(types[typeIndex]);
        }

        function recoverBatch(type) {
            cwmFetch(`index.php?option=com_proclaim&task=cwmadmin.recoverBareIdFoldersXHR&${token}=1&type=${type}&limit=10`)
                .then((data) => {
                    totalRecovered += data.recovered;
                    totalErrors += data.errors;
                    totalSkipped += data.skipped;
                    if (data.errorDetails && data.errorDetails.length > 0) {
                        allErrorDetails.push(...data.errorDetails);
                    }
                    updateBar();
                    statusEl.innerHTML = `${Joomla.Text._('JBS_ADM_RECOVERING')} ${types[typeIndex]}... <strong>${totalRecovered}</strong> / ${grandTotal}`;

                    // Stop if remaining folders exist but none were recovered in this batch —
                    // the remaining folders are all failing/skipping and would loop forever.
                    if (data.remaining > 0 && data.recovered > 0) {
                        recoverBatch(type);
                    } else {
                        typeIndex += 1;
                        recoverType();
                    }
                })
                .catch(() => {
                    activeOperation = null;
                    setOperationRunning(false);
                    statusEl.innerHTML = `<span class="text-danger">${Joomla.Text._('JBS_ADM_MIGRATION_ERROR')}</span>`;
                    if (pipelineMode && pipelineStepDone) {
                        const resolve = pipelineStepDone;
                        pipelineStepDone = null;
                        resolve();
                    }
                });
        }

        recoverType();
    });

    // ---- Relink Images ----
    function loadRelinkCounts() {
        return cwmFetch(`index.php?option=com_proclaim&task=cwmadmin.getRelinkCountsXHR&${token}=1`)
            .then((data) => {
                relinkTotals = data;

                if (data.total === 0) {
                    document.getElementById('relink-counts').innerHTML = `<div class="alert alert-success mb-0"><i class="icon-checkmark me-1" aria-hidden="true"></i>${Joomla.Text._('JBS_ADM_RELINK_NONE')}</div>`;
                    document.getElementById('btn-start-relink').disabled = true;
                } else {
                    const msg = Joomla.Text._('JBS_ADM_RELINK_COUNTS')
                        .replace('%s', data.studies)
                        .replace('%s', data.teachers)
                        .replace('%s', data.series);
                    document.getElementById('relink-counts').innerHTML = `<div class="mb-0">${msg}</div>
             <div class="mt-2 fw-bold">${Joomla.Text._('JBS_CMN_TOTAL')}: ${data.total}</div>`;
                    document.getElementById('btn-start-relink').disabled = false;
                }
            })
            .catch(() => {
                document.getElementById('relink-counts').innerHTML = `<span class="text-danger">${Joomla.Text._('JBS_ADM_ERROR_LOADING')}</span>`;
            });
    }

    document.getElementById('btn-start-relink').addEventListener('click', function () {
        this.disabled = true;
        activeOperation = 'relink';
        setOperationRunning(true);
        const progressEl = document.getElementById('relink-progress');
        const barEl = progressEl.querySelector('.progress-bar');
        const statusEl = document.getElementById('relink-status');
        progressEl.style.display = 'block';
        barEl.classList.add('progress-bar-striped', 'progress-bar-animated');

        const types = ['studies', 'teachers', 'series'];
        let typeIndex = 0;
        let totalRelinked = 0;
        let totalErrors = 0;
        let totalSkipped = 0;
        const allErrorDetails = [];
        const grandTotal = relinkTotals.total;

        function updateBar() {
            const pct = grandTotal > 0 ? Math.min(100, Math.round(((totalRelinked + totalErrors + totalSkipped) / grandTotal) * 100)) : 0;
            barEl.style.width = `${pct}%`;
            barEl.textContent = `${pct}%`;
        }

        function relinkType() {
            if (typeIndex >= types.length) {
                activeOperation = null;
                setOperationRunning(false);
                barEl.classList.remove('progress-bar-striped', 'progress-bar-animated');
                barEl.style.width = '100%';
                barEl.textContent = '100%';
                const msg = Joomla.Text._('JBS_ADM_RELINK_COMPLETE')
                    .replace('%s', totalRelinked)
                    .replace('%s', totalSkipped)
                    .replace('%s', totalErrors);
                statusEl.innerHTML = `<span class="text-success">${msg}</span>`;
                if (allErrorDetails.length > 0) {
                    const detailHtml = allErrorDetails.map((d) => `<li class="small text-danger">${d}</li>`).join('');
                    statusEl.innerHTML += `<ul class="mt-2 mb-0">${detailHtml}</ul>`;
                }
                loadRelinkCounts();
                return;
            }

            if (relinkTotals[types[typeIndex]] === 0) {
                typeIndex += 1;
                relinkType();
                return;
            }

            statusEl.innerHTML = `${Joomla.Text._('JBS_ADM_RELINKING')} ${types[typeIndex]}...`;
            relinkBatch(types[typeIndex]);
        }

        function relinkBatch(type) {
            cwmFetch(`index.php?option=com_proclaim&task=cwmadmin.relinkBatchXHR&${token}=1&type=${type}&limit=10`)
                .then((data) => {
                    totalRelinked += data.relinked;
                    totalErrors += data.errors;
                    totalSkipped += data.skipped;
                    if (data.errorDetails && data.errorDetails.length > 0) {
                        allErrorDetails.push(...data.errorDetails);
                    }
                    updateBar();
                    statusEl.innerHTML = `${Joomla.Text._('JBS_ADM_RELINKING')} ${types[typeIndex]}... <strong>${totalRelinked}</strong> / ${grandTotal}`;

                    // Stop if remaining > 0 but nothing was relinked (avoid infinite loop)
                    if (data.remaining > 0 && data.relinked > 0) {
                        relinkBatch(type);
                    } else {
                        typeIndex += 1;
                        relinkType();
                    }
                })
                .catch(() => {
                    activeOperation = null;
                    setOperationRunning(false);
                    statusEl.innerHTML = `<span class="text-danger">${Joomla.Text._('JBS_ADM_MIGRATION_ERROR')}</span>`;
                });
        }

        relinkType();
    });

    // ---- Legacy Files Report ----
    document.getElementById('btn-scan-legacy').addEventListener('click', function () {
        const btn = this;
        btn.disabled = true;
        btn.innerHTML = `<span class="spinner-border spinner-border-sm" aria-hidden="true"></span> ${Joomla.Text._('JBS_ADM_SCANNING')}`;
        const resultsEl = document.getElementById('legacy-results');

        cwmFetch(`index.php?option=com_proclaim&task=cwmadmin.getLegacyFolderReportXHR&${token}=1`)
            .then((data) => {
                btn.disabled = false;
                btn.innerHTML = `<i class="icon-search" aria-hidden="true"></i> ${Joomla.Text._('JBS_ADM_SCAN_LEGACY')}`;
                resultsEl.style.display = 'block';

                if (data.error) {
                    resultsEl.replaceChildren(Object.assign(document.createElement('span'), {
                        className: 'text-danger',
                        textContent: Joomla.Text._('JBS_ADM_ERROR_LOADING') + ': ' + data.error,
                    }));
                    return;
                }

                if (data.total_files === 0) {
                    resultsEl.innerHTML = `<div class="alert alert-success"><i class="icon-checkmark me-1" aria-hidden="true"></i>${Joomla.Text._('JBS_ADM_LEGACY_NO_FILES')}</div>`;
                    return;
                }

                const summary = Joomla.Text._('JBS_ADM_LEGACY_FILES_FOUND')
                    .replace('%s', data.total_files)
                    .replace('%s', formatBytes(data.total_size));

                let html = `<div class="alert alert-warning"><i class="icon-warning me-1" aria-hidden="true"></i>${summary}</div>`;
                html += '<div style="max-height: 400px; overflow-y: auto;">';
                html += `<table class="table table-sm table-striped">
          <thead><tr>
            <th><input type="checkbox" id="select-all-legacy" aria-label="${Joomla.Text._('JBS_ADM_SELECT_ALL')}"></th>
            <th>${Joomla.Text._('JBS_ADM_FOLDER')}</th><th>${Joomla.Text._('JBS_ADM_FILES')}</th><th>${Joomla.Text._('JBS_ADM_SIZE')}</th><th>${Joomla.Text._('JBS_ADM_FILENAMES')}</th>
          </tr></thead><tbody>`;

                data.folders.forEach((folder) => {
                    const names = folder.filenames.length <= 5
                        ? folder.filenames.join(', ')
                        : `${folder.filenames.slice(0, 5).join(', ')} ... +${folder.filenames.length - 5} more`;
                    html += `<tr>
            <td><input type="checkbox" class="legacy-checkbox" value="${folder.path}" aria-label="${folder.path}"></td>
            <td><small>${folder.path}</small></td>
            <td>${folder.files}</td>
            <td>${formatBytes(folder.size)}</td>
            <td><small class="text-muted">${names}</small></td>
          </tr>`;
                });

                html += '</tbody></table></div>';
                html += `<div class="mt-3 d-flex gap-2">
          <button type="button" class="btn btn-danger" id="btn-delete-legacy" style="display:none;">
            <i class="icon-trash" aria-hidden="true"></i> ${Joomla.Text._('JBS_ADM_DELETE_SELECTED')}
          </button>
        </div>`;
                resultsEl.innerHTML = html;

                // Wire up select-all checkbox
                const selectAllLegacy = document.getElementById('select-all-legacy');
                if (selectAllLegacy) {
                    selectAllLegacy.addEventListener('change', function () {
                        document.querySelectorAll('.legacy-checkbox').forEach((cb) => { cb.checked = this.checked; });
                        updateLegacyDeleteBtn();
                    });
                }
                // Show/hide delete button based on selection
                document.querySelectorAll('.legacy-checkbox').forEach((cb) => {
                    cb.addEventListener('change', updateLegacyDeleteBtn);
                });

                function updateLegacyDeleteBtn() {
                    const checked = document.querySelectorAll('.legacy-checkbox:checked').length;
                    const delBtn = document.getElementById('btn-delete-legacy');
                    if (delBtn) delBtn.style.display = checked > 0 ? '' : 'none';
                }

                // Delete selected legacy folders
                const delLegacyBtn = document.getElementById('btn-delete-legacy');
                if (delLegacyBtn) {
                    delLegacyBtn.addEventListener('click', async () => {
                        const selected = [];
                        document.querySelectorAll('.legacy-checkbox:checked').forEach((cb) => selected.push(cb.value));
                        if (selected.length === 0) return;

                        const message = Joomla.Text._('JBS_ADM_CONFIRM_DELETE_LEGACY').replace('%s', selected.length);

                        if (!await window.cwmConfirm(message)) return;

                        delLegacyBtn.disabled = true;
                        delLegacyBtn.innerHTML = `<span class="spinner-border spinner-border-sm" aria-hidden="true"></span> ${Joomla.Text._('JBS_ADM_DELETING')}`;

                        const params = new URLSearchParams();
                        selected.forEach((path) => params.append('paths[]', path));

                        cwmFetch(`index.php?option=com_proclaim&task=cwmadmin.deleteLegacyFoldersXHR&${token}=1`, {
                            method: 'POST',
                            body: params,
                        })
                            .then((result) => {
                                delLegacyBtn.disabled = false;
                                delLegacyBtn.innerHTML = `<i class="icon-trash" aria-hidden="true"></i> ${Joomla.Text._('JBS_ADM_DELETE_SELECTED')}`;

                                if (result.deleted > 0) {
                                    // Re-scan to refresh the list
                                    btn.click();
                                }
                            })
                            .catch(() => {
                                delLegacyBtn.disabled = false;
                                delLegacyBtn.innerHTML = `<i class="icon-trash" aria-hidden="true"></i> ${Joomla.Text._('JBS_ADM_DELETE_SELECTED')}`;
                            });
                    });
                }
            })
            .catch((err) => {
                btn.disabled = false;
                btn.innerHTML = `<i class="icon-search" aria-hidden="true"></i> ${Joomla.Text._('JBS_ADM_SCAN_LEGACY')}`;
                resultsEl.style.display = 'block';
                resultsEl.innerHTML = `<span class="text-danger">${Joomla.Text._('JBS_ADM_ERROR_LOADING')}: ${err.message || err}</span>`;
            });
    });

    // ---- Clear Unresolvable Images ----
    const previewBtn = document.getElementById('btn-preview-unresolvable');
    const clearBtn = document.getElementById('btn-clear-unresolvable');
    const downloadLogBtn = document.getElementById('btn-download-cleared-log');
    const previewEl = document.getElementById('unresolvable-preview');
    const unresStatusEl = document.getElementById('unresolvable-status');

    if (previewBtn) {
        previewBtn.addEventListener('click', () => {
            previewBtn.disabled = true;
            previewBtn.innerHTML = `<span class="spinner-border spinner-border-sm" aria-hidden="true"></span> ${Joomla.Text._('JBS_ADM_SCANNING')}`;
            if (previewEl) previewEl.style.display = 'none';
            if (clearBtn) clearBtn.style.display = 'none';
            if (unresStatusEl) unresStatusEl.style.display = 'none';

            cwmFetch(`index.php?option=com_proclaim&task=cwmadmin.getUnresolvableCountXHR&${token}=1`)
                .then((data) => {
                    previewBtn.disabled = false;
                    previewBtn.innerHTML = `<i class="icon-search" aria-hidden="true"></i> ${Joomla.Text._('JBS_ADM_PREVIEW_UNRESOLVABLE')}`;

                    if (!data.count || data.count === 0) {
                        if (previewEl) {
                            previewEl.style.display = 'block';
                            previewEl.innerHTML = `<div class="alert alert-success"><i class="icon-checkmark me-1" aria-hidden="true"></i>${Joomla.Text._('JBS_ADM_NO_UNRESOLVABLE')}</div>`;
                        }
                        return;
                    }

                    // Show preview table
                    const summary = Joomla.Text._('JBS_ADM_UNRESOLVABLE_FOUND').replace('%s', data.count);
                    let html = `<div class="alert alert-warning"><i class="icon-warning me-1" aria-hidden="true"></i>${summary}</div>`;
                    html += '<div style="max-height: 300px; overflow-y: auto;">';
                    html += `<table class="table table-sm table-striped mb-0">
            <thead><tr><th>Type</th><th>ID</th><th>Title</th><th>${Joomla.Text._('JBS_ADM_MISSING_PATH')}</th></tr></thead><tbody>`;
                    data.records.forEach((r) => {
                        html += `<tr><td>${r.type}</td><td>${r.id}</td><td><small>${r.title}</small></td><td><small class="text-danger">${r.path}</small></td></tr>`;
                    });
                    html += '</tbody></table></div>';

                    if (previewEl) {
                        previewEl.innerHTML = html;
                        previewEl.style.display = 'block';
                    }

                    // Show clear button
                    if (clearBtn) {
                        clearBtn.style.display = '';
                        clearBtn.dataset.count = data.count;
                    }
                })
                .catch((err) => {
                    previewBtn.disabled = false;
                    previewBtn.innerHTML = `<i class="icon-search" aria-hidden="true"></i> ${Joomla.Text._('JBS_ADM_PREVIEW_UNRESOLVABLE')}`;
                    if (previewEl) {
                        previewEl.style.display = 'block';
                        previewEl.innerHTML = `<span class="text-danger">${Joomla.Text._('JBS_ADM_ERROR_LOADING')}: ${err.message || err}</span>`;
                    }
                });
        });
    }

    if (clearBtn) {
        clearBtn.addEventListener('click', async () => {
            const count = clearBtn.dataset.count || '?';
            const message = Joomla.Text._('JBS_ADM_CONFIRM_CLEAR_UNRESOLVABLE').replace('%s', count);

            if (!await window.cwmConfirm(message)) {
                return;
            }

            clearBtn.disabled = true;
            clearBtn.innerHTML = `<span class="spinner-border spinner-border-sm" aria-hidden="true"></span> ${Joomla.Text._('JBS_ADM_CLEARING')}`;

            cwmFetch(`index.php?option=com_proclaim&task=cwmadmin.clearUnresolvableXHR&${token}=1`)
                .then((data) => {
                    clearBtn.style.display = 'none';

                    if (data.success) {
                        const msg = Joomla.Text._('JBS_ADM_CLEAR_COMPLETE').replace('%s', data.cleared);
                        if (unresStatusEl) {
                            unresStatusEl.style.display = 'block';
                            unresStatusEl.innerHTML = `<div class="alert alert-success"><i class="icon-checkmark me-1" aria-hidden="true"></i>${msg}</div>`;
                        }
                        // Show download log button
                        if (downloadLogBtn) downloadLogBtn.style.display = '';
                        // Refresh migration counts
                        loadMigrationCounts();
                    } else {
                        if (unresStatusEl) {
                            unresStatusEl.style.display = 'block';
                            unresStatusEl.replaceChildren(Object.assign(document.createElement('span'), {
                                className: 'text-danger',
                                textContent: data.error || Joomla.Text._('JBS_ADM_ERROR_LOADING'),
                            }));
                        }
                        clearBtn.disabled = false;
                        clearBtn.style.display = '';
                        clearBtn.innerHTML = `<i class="icon-trash" aria-hidden="true"></i> ${Joomla.Text._('JBS_ADM_CLEAR_UNRESOLVABLE_BTN')}`;
                    }
                })
                .catch((err) => {
                    clearBtn.disabled = false;
                    clearBtn.innerHTML = `<i class="icon-trash" aria-hidden="true"></i> ${Joomla.Text._('JBS_ADM_CLEAR_UNRESOLVABLE_BTN')}`;
                    if (unresStatusEl) {
                        unresStatusEl.style.display = 'block';
                        unresStatusEl.innerHTML = `<span class="text-danger">${Joomla.Text._('JBS_ADM_ERROR_LOADING')}: ${err.message || err}</span>`;
                    }
                });
        });
    }

    // Note: download log button visibility is checked inside initImagetoolsCounts() on tab show

    // ---- Pipeline ----
    function setPipelineBadge(stepId, state) {
        const badge = document.querySelector(`[data-pipeline-badge="${stepId}"]`);
        if (!badge) return;
        if (state === 'clear') {
            badge.style.display = 'none';
            return;
        }
        badge.style.display = '';
        const stateClasses = {
            pending: 'bg-secondary',
            running: 'bg-primary',
            done: 'bg-success',
            skipped: 'bg-info text-dark',
            error: 'bg-danger',
        };
        badge.className = `badge ms-auto ${stateClasses[state] || 'bg-secondary'}`;
        const pipelineKeys = {
            running: 'JBS_ADM_PIPELINE_RUNNING', done: 'JBS_ADM_PIPELINE_DONE', skipped: 'JBS_ADM_PIPELINE_SKIPPED', error: 'JBS_ADM_PIPELINE_ERROR',
        };
        badge.textContent = t(pipelineKeys[state] || '', state);
    }

    function setPipelineStatus(text) {
        const el = document.getElementById('pipeline-status-text');
        if (el) el.textContent = text;
    }

    function setPipelineProgress(pct, done = false) {
        const wrap = document.getElementById('pipeline-progress-wrap');
        const bar = document.getElementById('pipeline-progress-bar');
        if (!wrap || !bar) return;
        wrap.style.display = 'block';
        bar.style.width = `${pct}%`;
        bar.setAttribute('aria-valuenow', pct);
        if (done) {
            bar.classList.remove('progress-bar-striped', 'progress-bar-animated');
        } else {
            bar.classList.add('progress-bar-striped', 'progress-bar-animated');
        }
    }

    function runStepAsync(btnId) {
        return new Promise((resolve) => {
            pipelineStepDone = resolve;
            const btn = document.getElementById(btnId);
            if (btn && !btn.disabled) {
                btn.click();
            } else {
                // Button disabled — nothing to do, resolve immediately
                pipelineStepDone = null;
                resolve();
            }
        });
    }

    const runPipeline = async () => {
        pipelineMode = true;
        pipelineCancelled = false;
        const runBtn = document.getElementById('btn-run-pipeline');
        const cancelBtn = document.getElementById('btn-cancel-pipeline');
        if (runBtn) runBtn.style.display = 'none';
        if (cancelBtn) cancelBtn.style.display = '';
        if (cancelBtn) cancelBtn.disabled = false;

        ['migrate', 'recover', 'webp'].forEach((s) => setPipelineBadge(s, 'clear'));
        setPipelineStatus('');
        setPipelineProgress(0);

        try {
            // Step 1: Image Migration
            setPipelineBadge('migrate', 'running');
            setPipelineStatus(Joomla.Text._('JBS_ADM_PIPELINE_RUNNING'));
            await loadMigrationCounts();
            if (migrationTotals.total > 0) {
                await runStepAsync('btn-start-migration');
                setPipelineBadge('migrate', 'done');
            } else {
                setPipelineBadge('migrate', 'skipped');
            }
            setPipelineProgress(35);

            if (pipelineCancelled) throw new Error('cancelled');

            // Step 2: Recover Bare-ID Folders
            setPipelineBadge('recover', 'running');
            await loadRecoveryCounts();
            if (recoveryTotals.total > 0) {
                await runStepAsync('btn-start-recovery');
                setPipelineBadge('recover', 'done');
            } else {
                setPipelineBadge('recover', 'skipped');
            }
            setPipelineProgress(70);

            if (pipelineCancelled) throw new Error('cancelled');

            // Step 3: WebP Generation
            setPipelineBadge('webp', 'running');
            await loadWebPCounts();
            if (webpTotals.total > 0) {
                await runStepAsync('btn-start-webp');
                setPipelineBadge('webp', 'done');
            } else {
                setPipelineBadge('webp', 'skipped');
            }
            setPipelineProgress(100, true);

            setPipelineStatus(Joomla.Text._('JBS_ADM_PIPELINE_COMPLETE'));
        } catch (err) {
            if (err.message === 'cancelled') {
                setPipelineStatus(Joomla.Text._('JBS_ADM_PIPELINE_CANCELLED'));
            } else {
                setPipelineStatus(`${Joomla.Text._('JBS_ADM_PIPELINE_ERROR')}: ${err.message || err}`);
            }
        } finally {
            pipelineMode = false;
            pipelineStepDone = null;
            if (runBtn) runBtn.style.display = '';
            if (cancelBtn) cancelBtn.style.display = 'none';
        }
    };

    const runPipelineBtn = document.getElementById('btn-run-pipeline');
    if (runPipelineBtn) {
        runPipelineBtn.addEventListener('click', runPipeline);
    }

    const cancelPipelineBtn = document.getElementById('btn-cancel-pipeline');
    if (cancelPipelineBtn) {
        cancelPipelineBtn.addEventListener('click', () => {
            pipelineCancelled = true;
            setPipelineStatus(Joomla.Text._('JBS_ADM_PIPELINE_CANCELLING'));
            cancelPipelineBtn.disabled = true;
        });
    }

    // ---- Cleanup Pipeline ----
    let cleanupPipelineCancelled = false;
    let cleanupPipelineConfirmResolve = null;

    function setCleanupBadge(stepId, state) {
        const badge = document.querySelector(`[data-cleanup-badge="${stepId}"]`);
        if (!badge) return;
        if (state === 'clear') {
            badge.style.display = 'none';
            return;
        }
        badge.style.display = '';
        const stateClasses = {
            running: 'bg-primary',
            done: 'bg-success',
            skipped: 'bg-info text-dark',
            error: 'bg-danger',
        };
        badge.className = `badge ms-auto ${stateClasses[state] || 'bg-secondary'}`;
        const cleanupKeys = {
            running: 'JBS_ADM_CLEANUP_PIPELINE_RUNNING', done: 'JBS_ADM_CLEANUP_PIPELINE_DONE', skipped: 'JBS_ADM_CLEANUP_PIPELINE_SKIPPED', error: 'JBS_ADM_CLEANUP_PIPELINE_ERROR',
        };
        badge.textContent = t(cleanupKeys[state] || '', state);
    }

    function setCleanupStatus(text) {
        const el = document.getElementById('cleanup-pipeline-status-text');
        if (el) el.textContent = text;
    }

    function setCleanupProgress(pct, done = false) {
        const wrap = document.getElementById('cleanup-pipeline-progress-wrap');
        const bar = document.getElementById('cleanup-pipeline-progress-bar');
        if (!wrap || !bar) return;
        wrap.style.display = 'block';
        bar.style.width = `${pct}%`;
        bar.setAttribute('aria-valuenow', pct);
        if (done) {
            bar.classList.remove('progress-bar-striped', 'progress-bar-animated');
        } else {
            bar.classList.add('progress-bar-striped', 'progress-bar-animated');
        }
    }

    function showCleanupConfirm(count, messageKey) {
        return new Promise((resolve) => {
            cleanupPipelineConfirmResolve = resolve;
            const confirmDiv = document.getElementById('cleanup-pipeline-confirm');
            const textEl = document.getElementById('cleanup-pipeline-confirm-text');
            if (!confirmDiv || !textEl) { resolve(false); return; }
            textEl.textContent = Joomla.Text._(messageKey).replace('%s', count);
            confirmDiv.style.display = '';
        });
    }

    const cleanupConfirmDeleteBtn = document.getElementById('btn-cleanup-confirm-delete');
    const cleanupConfirmSkipBtn = document.getElementById('btn-cleanup-confirm-skip');
    const cleanupConfirmDiv = document.getElementById('cleanup-pipeline-confirm');

    function resolveCleanupConfirm(value) {
        if (cleanupConfirmDiv) cleanupConfirmDiv.style.display = 'none';
        if (cleanupPipelineConfirmResolve) {
            const resolve = cleanupPipelineConfirmResolve;
            cleanupPipelineConfirmResolve = null;
            resolve(value);
        }
    }

    if (cleanupConfirmDeleteBtn) {
        cleanupConfirmDeleteBtn.addEventListener('click', () => resolveCleanupConfirm(true));
    }
    if (cleanupConfirmSkipBtn) {
        cleanupConfirmSkipBtn.addEventListener('click', () => resolveCleanupConfirm(false));
    }

    const runCleanupPipeline = async () => {
        cleanupPipelineCancelled = false;
        const runBtn = document.getElementById('btn-run-cleanup-pipeline');
        const cancelBtn = document.getElementById('btn-cancel-cleanup-pipeline');
        if (runBtn) runBtn.style.display = 'none';
        if (cancelBtn) cancelBtn.style.display = '';
        if (cancelBtn) cancelBtn.disabled = false;

        ['unresolvable', 'legacy', 'orphans'].forEach((s) => setCleanupBadge(s, 'clear'));
        setCleanupStatus('');
        setCleanupProgress(0);

        try {
            // Step 1: Clear Unresolvable References (auto — DB only, no file deletion)
            setCleanupBadge('unresolvable', 'running');
            setCleanupStatus(Joomla.Text._('JBS_ADM_CLEANUP_PIPELINE_RUNNING'));

            const unresData = await cwmFetch(
                `index.php?option=com_proclaim&task=cwmadmin.getUnresolvableCountXHR&${token}=1`,
            );

            if (unresData.count > 0) {
                const clearResult = await cwmFetch(
                    `index.php?option=com_proclaim&task=cwmadmin.clearUnresolvableXHR&${token}=1`,
                );
                if (clearResult.success) {
                    setCleanupBadge('unresolvable', 'done');
                    setCleanupStatus(Joomla.Text._('JBS_ADM_CLEANUP_PIPELINE_CLEARED').replace('%s', clearResult.cleared));
                    loadMigrationCounts(); // refresh dependent counts
                } else {
                    setCleanupBadge('unresolvable', 'error');
                }
            } else {
                setCleanupBadge('unresolvable', 'skipped');
            }
            setCleanupProgress(35);

            if (cleanupPipelineCancelled) throw new Error('cancelled');

            // Step 2: Legacy Files (scan → inline confirm → delete all)
            setCleanupBadge('legacy', 'running');
            setCleanupStatus(Joomla.Text._('JBS_ADM_CLEANUP_PIPELINE_RUNNING'));

            const legacyData = await cwmFetch(
                `index.php?option=com_proclaim&task=cwmadmin.getLegacyFolderReportXHR&${token}=1`,
            );

            if (legacyData.total_files > 0) {
                const shouldDelete = await showCleanupConfirm(legacyData.total_files, 'JBS_ADM_CLEANUP_PIPELINE_CONFIRM_LEGACY');
                if (shouldDelete) {
                    const paths = (legacyData.folders || []).map((f) => f.path);
                    const params = new URLSearchParams();
                    paths.forEach((p) => params.append('paths[]', p));
                    activeOperation = 'legacy';
                    setOperationRunning(true);
                    const result = await cwmFetch(
                        `index.php?option=com_proclaim&task=cwmadmin.deleteLegacyFoldersXHR&${token}=1`,
                        { method: 'POST', body: params },
                    );
                    activeOperation = null;
                    setOperationRunning(false);
                    setCleanupBadge('legacy', result.deleted > 0 ? 'done' : 'error');
                } else {
                    setCleanupBadge('legacy', 'skipped');
                }
            } else {
                setCleanupBadge('legacy', 'skipped');
            }
            setCleanupProgress(70);

            if (cleanupPipelineCancelled) throw new Error('cancelled');

            // Step 3: Orphan Folders (scan → inline confirm → delete all)
            setCleanupBadge('orphans', 'running');
            setCleanupStatus(Joomla.Text._('JBS_ADM_CLEANUP_PIPELINE_RUNNING'));

            const orphanData = await cwmFetch(
                `index.php?option=com_proclaim&task=cwmadmin.getOrphanedFoldersXHR&${token}=1`,
            );

            const orphanCount = orphanData.totals ? orphanData.totals.folders : 0;

            if (orphanCount > 0) {
                const shouldDelete = await showCleanupConfirm(orphanCount, 'JBS_ADM_CLEANUP_PIPELINE_CONFIRM_ORPHANS');
                if (shouldDelete) {
                    const paths = [];
                    if (orphanData.orphans) {
                        ['studies', 'teachers', 'series'].forEach((type) => {
                            (orphanData.orphans[type] || []).forEach((o) => paths.push(o.path));
                        });
                    }
                    const params = new URLSearchParams();
                    paths.forEach((p) => params.append('paths[]', p));
                    activeOperation = 'orphan';
                    setOperationRunning(true);
                    await cwmFetch(
                        `index.php?option=com_proclaim&task=cwmadmin.deleteOrphanedFoldersXHR&${token}=1`,
                        { method: 'POST', body: params },
                    );
                    activeOperation = null;
                    setOperationRunning(false);
                    setCleanupBadge('orphans', 'done');
                } else {
                    setCleanupBadge('orphans', 'skipped');
                }
            } else {
                setCleanupBadge('orphans', 'skipped');
            }
            setCleanupProgress(100, true);
            setCleanupStatus(Joomla.Text._('JBS_ADM_CLEANUP_PIPELINE_COMPLETE'));
        } catch (err) {
            if (activeOperation) {
                activeOperation = null;
                setOperationRunning(false);
            }
            // Hide any pending confirm if we're aborting
            resolveCleanupConfirm(false);
            if (err.message === 'cancelled') {
                setCleanupStatus(Joomla.Text._('JBS_ADM_CLEANUP_PIPELINE_CANCELLED'));
            } else {
                setCleanupStatus(`${Joomla.Text._('JBS_ADM_CLEANUP_PIPELINE_ERROR')}: ${err.message || err}`);
            }
        } finally {
            cleanupPipelineConfirmResolve = null;
            if (runBtn) runBtn.style.display = '';
            if (cancelBtn) cancelBtn.style.display = 'none';
        }
    };

    const runCleanupPipelineBtn = document.getElementById('btn-run-cleanup-pipeline');
    if (runCleanupPipelineBtn) {
        runCleanupPipelineBtn.addEventListener('click', runCleanupPipeline);
    }

    const cancelCleanupPipelineBtn = document.getElementById('btn-cancel-cleanup-pipeline');
    if (cancelCleanupPipelineBtn) {
        cancelCleanupPipelineBtn.addEventListener('click', () => {
            cleanupPipelineCancelled = true;
            setCleanupStatus(Joomla.Text._('JBS_ADM_CLEANUP_PIPELINE_CANCELLING'));
            cancelCleanupPipelineBtn.disabled = true;
        });
    }

    // ---- Lazy init: defer count loading until imagetools tab is first shown ----
    let imagetoolsInitDone = false;
    function initImagetoolsCounts() {
        if (imagetoolsInitDone) return;
        imagetoolsInitDone = true;
        loadMigrationCounts();
        loadWebPCounts();
        loadThumbRegenCounts();
        loadImageTypeCounts();
        loadRecoveryCounts();
        loadRelinkCounts();

        // Check if a cleared-images log exists and show the download button if so
        // downloadLogBtn already declared in outer scope (line ~937)
        if (downloadLogBtn) {
            window.ProclaimFetch.fetch(`index.php?option=com_proclaim&task=cwmadmin.downloadClearedLogXHR&${token}=1`, { method: 'HEAD', cache: 'no-store' }, { timeout: 30000, retries: 1 })
                .then((r) => {
                    if (r.ok && r.headers.get('content-type')?.includes('text/csv')) {
                        downloadLogBtn.style.display = '';
                    }
                })
                .catch(() => { /* HEAD probe — 404 is expected when no log exists */ });
        }
    }
    document.addEventListener('joomla.tab.shown', (e) => {
        if (e.target.getAttribute('aria-controls') === 'imagetools') initImagetoolsCounts();
    });
    // DOMContentLoaded fires after joomla-tab recall; check active attribute (not CSS class)
    setTimeout(() => {
        if (!imagetoolsInitDone && document.getElementById('imagetools')?.hasAttribute('active')) {
            initImagetoolsCounts();
        }
    }, 0);

    // ---- Utility ----
    function formatBytes(bytes) {
        if (bytes === 0) return '0 Bytes';
        const k = 1024;
        const sizes = ['Bytes', 'KB', 'MB', 'GB'];
        const i = Math.floor(Math.log(bytes) / Math.log(k));
        return `${parseFloat((bytes / k ** i).toFixed(2))} ${sizes[i]}`;
    }
});
