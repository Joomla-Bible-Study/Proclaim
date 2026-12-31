/**
 * Proclaim CWM Admin Page Handler
 *
 * Handles lazy loading of statistics, form submissions, and thumbnail resize operations.
 *
 * @package    Proclaim.Admin
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @since      10.1.0
 */

((Joomla) => {
    'use strict';

    // Local helper: Joomla.Text._() returns the raw key string when a key
    // is unregistered (truthy), so `Joomla.Text._('K') || 'fallback'` never
    // fires the fallback. Compare against the key itself to detect misses.
    const t = (key, fallback) => {
        const v = Joomla.Text._(key);
        return v === key ? fallback : v;
    };

    // Escape a value for HTML text content.
    const escapeText = (value) => String(value ?? '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#39;');

    /**
   * CWM Admin Page Manager
   */
    class ProclaimCwmadmin {
        constructor() {
            this.token = Joomla.getOptions('csrf.token') || '';
            this.form = null;
            this.thumbnailModal = null;
            this.aliasModal = null;
            this.playerToolsModal = null;
            this.liveRegion = null;
        }

        /**
     * Initialize the module
     */
        init() {
            this.form = document.getElementById('item-admin');
            this.createLiveRegion();
            this.bindEvents();
            this.setupLazyStats();
            this.setupJoomlaSubmitbutton();
        }

        /**
     * Create ARIA live region for screen reader announcements
     */
        createLiveRegion() {
            if (!document.getElementById('cwmadmin-live-region')) {
                const liveRegion = document.createElement('div');
                liveRegion.id = 'cwmadmin-live-region';
                liveRegion.className = 'visually-hidden';
                liveRegion.setAttribute('aria-live', 'polite');
                liveRegion.setAttribute('aria-atomic', 'true');
                liveRegion.setAttribute('role', 'status');
                document.body.appendChild(liveRegion);
            }
            this.liveRegion = document.getElementById('cwmadmin-live-region');
        }

        /**
     * Announce message to screen readers
     * @param {string} message - Message to announce
     */
        announceToScreenReader(message) {
            if (this.liveRegion && message) {
                this.liveRegion.textContent = '';
                setTimeout(() => {
                    this.liveRegion.textContent = message;
                }, 50);
            }
        }

        /**
     * Get CSRF token value for AJAX requests
     * @returns {string} Token value
     */
        getToken() {
            const tokenInput = document.querySelector(`input[name="${this.token}"]`);
            return tokenInput ? tokenInput.value : '1';
        }

        /**
     * Make AJAX request and return JSON
     * @param {string} url - Request URL
     * @param {object} options - Fetch options
     * @returns {Promise<object>} Response JSON
     */
        async fetchJson(url, options = {}) {
            const defaultOptions = {
                method: 'GET',
                headers: {
                    'X-CSRF-Token': this.getToken(),
                },
            };

            return window.ProclaimFetch.fetchJson(
                url,
                { ...defaultOptions, ...options },
                { timeout: 30000, retries: 1 },
            );
        }

        /**
     * Defer player/popup stat loading until the Player Settings tab is shown.
     * Avoids firing 2 AJAX calls on every page load.
     */
        setupLazyStats() {
            let loaded = false;
            const load = () => {
                if (loaded) return;
                loaded = true;
                this.loadPlayerStats();
                this.loadPopupStats();
            };

            document.addEventListener('joomla.tab.shown', (e) => {
                if (e.target.getAttribute('aria-controls') === 'playersettings') load();
            });

            // DOMContentLoaded fires after joomla-tab recall; check active attribute (not CSS class)
            setTimeout(() => {
                if (!loaded && document.getElementById('playersettings')?.hasAttribute('active')) {
                    load();
                }
            }, 0);
        }

        /**
     * Bind event listeners
     */
        bindEvents() {
            // Tool form buttons
            document.querySelectorAll('[data-cwmadmin-tool]').forEach((btn) => {
                btn.addEventListener('click', (e) => {
                    e.preventDefault();
                    const tooltype = btn.dataset.cwmadminTool;
                    const task = btn.dataset.cwmadminTask || 'cwmadmin.tools';
                    this.submitToolForm(tooltype, task);
                });
            });

            // Initialize Bootstrap 5 modal for thumbnail resize
            const modalEl = document.getElementById('dialog_thumbnail_resize');
            if (modalEl && typeof bootstrap !== 'undefined') {
                this.thumbnailModal = new bootstrap.Modal(modalEl, {
                    backdrop: 'static',
                    keyboard: false,
                });
            }

            // Initialize Bootstrap 5 modal for alias update
            const aliasModalEl = document.getElementById('alias-update-modal');
            if (aliasModalEl && typeof bootstrap !== 'undefined') {
                this.aliasModal = new bootstrap.Modal(aliasModalEl, {
                    backdrop: 'static',
                    keyboard: false,
                });

                // Bind alias update button
                const aliasBtn = document.getElementById('btn-alias-update');
                if (aliasBtn) {
                    aliasBtn.addEventListener('click', () => this.handleAliasUpdate());
                }

                // Bind alias modal close button
                const aliasCloseBtn = aliasModalEl.querySelector('.btn-close-alias-modal');
                if (aliasCloseBtn) {
                    aliasCloseBtn.addEventListener('click', () => {
                        if (this.aliasModal) this.aliasModal.hide();
                    });
                }
            }

            // Initialize Bootstrap 5 modal for schema sync
            const schemaSyncModalEl = document.getElementById('schema-sync-modal');
            if (schemaSyncModalEl && typeof bootstrap !== 'undefined') {
                this.schemaSyncModal = new bootstrap.Modal(schemaSyncModalEl);

                const schemaSyncBtn = document.getElementById('btn-schema-sync');
                if (schemaSyncBtn) {
                    schemaSyncBtn.addEventListener('click', () => {
                        // Reset to choice view
                        const choose = schemaSyncModalEl.querySelector('.schema-sync-choose');
                        const progress = schemaSyncModalEl.querySelector('.schema-sync-progress');
                        const footer = schemaSyncModalEl.querySelector('.modal-footer');
                        if (choose) choose.style.display = 'block';
                        if (progress) progress.style.display = 'none';
                        if (footer) footer.style.display = 'none';
                        this.schemaSyncModal.show();
                    });
                }

                schemaSyncModalEl.querySelectorAll('.btn-schema-sync-run').forEach((btn) => {
                    btn.addEventListener('click', () => this.handleSchemaSync(btn.dataset.mode || 'smart'));
                });

                const schemaCloseBtn = schemaSyncModalEl.querySelector('.btn-close-schema-modal');
                if (schemaCloseBtn) {
                    schemaCloseBtn.addEventListener('click', () => {
                        if (this.schemaSyncModal) this.schemaSyncModal.hide();
                    });
                }
            }

            // Initialize Bootstrap 5 modal for player tools
            const playerToolsModalEl = document.getElementById('player-tools-modal');
            if (playerToolsModalEl && typeof bootstrap !== 'undefined') {
                this.playerToolsModal = new bootstrap.Modal(playerToolsModalEl, {
                    backdrop: 'static',
                    keyboard: false,
                });

                // Bind player tools buttons
                document.querySelectorAll('[data-player-tool]').forEach((btn) => {
                    btn.addEventListener('click', () => this.handlePlayerTools(btn));
                });

                // Bind reset-stats buttons (two-step inline confirm)
                document.querySelectorAll('[data-reset-stat]').forEach((btn) => {
                    btn.addEventListener('click', () => this.promptResetStat(btn.dataset.resetStat));
                });
                const confirmResetBtn = document.getElementById('btn-reset-stats-confirm');
                const cancelResetBtn = document.getElementById('btn-reset-stats-cancel');
                if (confirmResetBtn) confirmResetBtn.addEventListener('click', () => this.executeResetStat());
                if (cancelResetBtn) cancelResetBtn.addEventListener('click', () => this.cancelResetStat());

                // Bind player tools modal close button
                const playerToolsCloseBtn = playerToolsModalEl.querySelector('.btn-close-player-tools-modal');
                if (playerToolsCloseBtn) {
                    playerToolsCloseBtn.addEventListener('click', () => {
                        if (this.playerToolsModal) this.playerToolsModal.hide();
                    });
                }
            }
        }

        /**
     * Load player statistics via AJAX
     */
        async loadPlayerStats() {
            const container = document.getElementById('player-stats-container');
            if (!container) return;

            try {
                const url = `index.php?option=com_proclaim&task=cwmadmin.getPlayerStatsXHR&${this.token}=1`;
                const result = await this.fetchJson(url);

                if (result.success && result.data) {
                    container.innerHTML = result.data.html;
                    this.announceToScreenReader(t('JBS_ADM_STATS_LOADED', 'Statistics loaded'));
                } else {
                    container.innerHTML = `<span class="text-danger">${escapeText(result.message || 'Error loading stats')}</span>`;
                }
            } catch (error) {
                console.error('Error loading player stats:', error);
                container.innerHTML = '<span class="text-danger">Error loading statistics</span>';
            }
        }

        /**
     * Load popup statistics via AJAX
     */
        async loadPopupStats() {
            const container = document.getElementById('popup-stats-container');
            if (!container) return;

            try {
                const url = `index.php?option=com_proclaim&task=cwmadmin.getPopupStatsXHR&${this.token}=1`;
                const result = await this.fetchJson(url);

                if (result.success && result.data) {
                    container.innerHTML = result.data.html;
                } else {
                    container.innerHTML = `<span class="text-danger">${escapeText(result.message || 'Error loading stats')}</span>`;
                }
            } catch (error) {
                console.error('Error loading popup stats:', error);
                container.innerHTML = '<span class="text-danger">Error loading statistics</span>';
            }
        }

        /**
     * Submit tool form with specified tooltype and task
     * @param {string} tooltype - Tool type (players, popups, mediaimages, etc.)
     * @param {string} task - Task to execute
     */
        submitToolForm(tooltype, task) {
            if (!this.form) {
                console.error('Form not found');
                return;
            }

            const tooltypeInput = this.form.querySelector('[name="tooltype"]');
            const taskInput = this.form.querySelector('[name="task"]');

            if (tooltypeInput) tooltypeInput.value = tooltype;
            if (taskInput) taskInput.value = task;

            this.form.submit();
        }

        /**
     * Setup Joomla.submitbutton for form validation and thumbnail resize
     */
        setupJoomlaSubmitbutton() {
            const self = this;

            Joomla.submitbutton = function (task) {
                // Tasks that bypass validation
                const bypassTasks = [
                    'cwmadmin.cancel',
                    'cwmadmin.aliasUpdate',
                ];

                if (bypassTasks.includes(task)) {
                    Joomla.submitform(task, document.getElementById('item-admin'));
                    return;
                }

                // Validate form
                if (!document.formvalidator.isValid(document.getElementById('item-admin'))) {
                    const rawText = Joomla.Text._('JGLOBAL_VALIDATION_FORM_FAILED');
                    const errorText = (rawText && rawText !== 'JGLOBAL_VALIDATION_FORM_FAILED') ? rawText : 'Form validation failed';
                    Joomla.renderMessages({ error: [errorText] });
                    return;
                }

                // Check for save/apply tasks that might trigger thumbnail resize
                if (task === 'cwmadmin.save' || task === 'cwmadmin.apply') {
                    self.handleThumbnailResize(task);
                }
            };
        }

        /**
     * Handle alias update via AJAX with modal and auto-close
     */
        async handleAliasUpdate() {
            const modal = document.getElementById('alias-update-modal');
            const spinner = modal?.querySelector('.alias-spinner');
            const statusText = modal?.querySelector('.alias-status-text');
            const resultText = modal?.querySelector('.alias-result-text');
            const footer = modal?.querySelector('.modal-footer');

            // Reset modal state
            if (spinner) spinner.style.display = 'block';
            if (statusText) statusText.textContent = t('JBS_ADM_ALIAS_UPDATING', 'Updating aliases...');
            if (resultText) resultText.textContent = '';
            if (footer) footer.style.display = 'none';

            // Show modal
            if (this.aliasModal) {
                this.aliasModal.show();
            }

            try {
                const url = `index.php?option=com_proclaim&task=cwmadmin.aliasUpdateXHR&${this.token}=1`;
                const result = await this.fetchJson(url);

                // Hide spinner
                if (spinner) spinner.style.display = 'none';

                if (result.success) {
                    // Show success state
                    if (statusText) {
                        statusText.innerHTML = `<i class="icon-checkmark text-success me-2"></i>${
                            t('JBS_ADM_ALIAS_COMPLETE', 'Alias update complete!')}`;
                    }
                    if (resultText) {
                        const count = result.count || 0;
                        if (count > 0) {
                            resultText.textContent = result.message || `${count} aliases updated`;
                        } else {
                            resultText.textContent = t('JBS_ADM_ALIAS_NONE', 'No aliases needed to be updated.');
                        }
                    }

                    this.announceToScreenReader(result.message || 'Alias update complete');

                    // Auto-close after 3 seconds
                    setTimeout(() => {
                        if (this.aliasModal) this.aliasModal.hide();
                    }, 3000);
                } else {
                    // Show error state
                    if (statusText) {
                        statusText.innerHTML = `<i class="icon-warning text-danger me-2"></i>${
                            t('JBS_ADM_ERROR', 'Error')}`;
                    }
                    if (resultText) {
                        resultText.textContent = result.message || 'An error occurred';
                    }
                    if (footer) footer.style.display = 'flex';
                }
            } catch (error) {
                console.error('Alias update error:', error);

                // Hide spinner and show error
                if (spinner) spinner.style.display = 'none';
                if (statusText) {
                    statusText.innerHTML = `<i class="icon-warning text-danger me-2"></i>${
                        t('JBS_ADM_ERROR', 'Error')}`;
                }
                if (resultText) {
                    resultText.textContent = error.message || 'An error occurred';
                }
                if (footer) footer.style.display = 'flex';
            }
        }

        /**
         * Schema.org Sync — bulk-populate #__schemaorg for all items.
         * @param {string} mode - 'smart', 'new', or 'force'
         */
        async handleSchemaSync(mode = 'smart') {
            const modal = document.getElementById('schema-sync-modal');
            const choose = modal?.querySelector('.schema-sync-choose');
            const progress = modal?.querySelector('.schema-sync-progress');
            const spinner = modal?.querySelector('.schema-sync-spinner');
            const statusText = modal?.querySelector('.schema-sync-status-text');
            const resultText = modal?.querySelector('.schema-sync-result-text');
            const footer = modal?.querySelector('.modal-footer');

            // Switch from choice to progress view
            if (choose) choose.style.display = 'none';
            if (progress) progress.style.display = 'block';
            if (spinner) spinner.style.display = 'block';
            if (statusText) statusText.textContent = t('JBS_ADM_SCHEMA_SYNCING', 'Syncing schema data...');
            if (resultText) resultText.textContent = '';
            if (footer) footer.style.display = 'none';

            try {
                // The server processes a bounded batch per request and hands back a
                // cursor, so a large library is synced across several short requests
                // instead of one that can outlive max_execution_time. Keep the running
                // totals here — each response only reports its own batch.
                const totals = {
                    messages: 0, teachers: 0, series: 0, skipped: 0,
                };
                let cursor = { type: 'messages', lastId: 0 };
                let result;
                let guard = 0;

                // Bounds the loop if a server-side cursor bug ever stops advancing.
                const MAX_CHUNKS = 5000;

                do {
                    const url = `index.php?option=com_proclaim&task=cwmadmin.schemaSyncXHR&mode=${mode}`
                        + `&cursorType=${encodeURIComponent(cursor.type)}`
                        + `&cursorLastId=${encodeURIComponent(cursor.lastId)}`
                        + `&${this.token}=1`;
                    result = await this.fetchJson(url);

                    if (!result.success) break;

                    Object.keys(totals).forEach((key) => {
                        totals[key] += result.counts?.[key] || 0;
                    });

                    cursor = result.cursor || cursor;
                    guard += 1;

                    const processed = totals.messages + totals.teachers + totals.series + totals.skipped;

                    if (statusText && !result.done) {
                        statusText.textContent = t('JBS_ADM_SCHEMA_SYNCING', 'Syncing schema data...');
                    }
                    if (resultText && !result.done) {
                        resultText.textContent = `${processed}`;
                    }
                } while (!result.done && guard < MAX_CHUNKS);

                if (spinner) spinner.style.display = 'none';

                // Each response only describes its own batch, so the final summary
                // is composed here from the running totals.
                const fmt = (key, fallback, values) => {
                    let i = -1;
                    return t(key, fallback).replace(/%d/g, () => {
                        i += 1;
                        return values[i] ?? 0;
                    });
                };

                let summary = fmt(
                    'JBS_ADM_SCHEMA_SYNC_RESULT',
                    'Synced: %d messages, %d teachers, %d series',
                    [totals.messages, totals.teachers, totals.series],
                );

                if (totals.skipped > 0) {
                    summary += ` ${fmt('JBS_ADM_SCHEMA_SYNC_SKIPPED', '(%d skipped — manually edited)', [totals.skipped])}`;
                }

                if (result.success) {
                    if (statusText) {
                        statusText.innerHTML = `<i class="icon-checkmark text-success me-2"></i>${
                            t('JBS_ADM_SCHEMA_SYNC_COMPLETE', 'Schema sync complete!')}`;
                    }
                    if (resultText) {
                        resultText.textContent = summary;
                    }

                    this.announceToScreenReader(summary);

                    setTimeout(() => {
                        if (this.schemaSyncModal) this.schemaSyncModal.hide();
                    }, 4000);
                } else {
                    if (statusText) {
                        statusText.innerHTML = `<i class="icon-warning text-danger me-2"></i>${
                            t('JBS_ADM_ERROR', 'Error')}`;
                    }
                    if (resultText) {
                        resultText.textContent = result.message || 'An error occurred';
                    }
                    if (footer) footer.style.display = 'flex';
                }
            } catch (error) {
                console.error('Schema sync error:', error);

                if (spinner) spinner.style.display = 'none';
                if (statusText) {
                    statusText.innerHTML = `<i class="icon-warning text-danger me-2"></i>${
                        t('JBS_ADM_ERROR', 'Error')}`;
                }
                if (resultText) {
                    resultText.textContent = error.message || 'An error occurred';
                }
                if (footer) footer.style.display = 'flex';
            }
        }

        /**
     * Step 1 of reset-stat: show inline confirm panel
     * @param {string} field - 'hits' | 'downloads' | 'plays'
     */
        promptResetStat(field) {
            this._pendingResetField = field;
            const confirmEl = document.getElementById('reset-stats-confirm');
            const textEl = document.getElementById('reset-stats-confirm-text');
            const statusEl = document.getElementById('reset-stats-status');
            const keys = {
                hits: 'JBS_ADM_RESET_STATS_CONFIRM_HITS',
                downloads: 'JBS_ADM_RESET_STATS_CONFIRM_DOWNLOADS',
                plays: 'JBS_ADM_RESET_STATS_CONFIRM_PLAYS',
            };
            if (statusEl) statusEl.style.display = 'none';
            if (textEl) textEl.textContent = t(keys[field], `Reset all ${field} to zero?`);
            if (confirmEl) confirmEl.style.display = '';
        }

        /**
     * Step 2 of reset-stat: cancel — hide the confirm panel
     */
        cancelResetStat() {
            this._pendingResetField = null;
            const confirmEl = document.getElementById('reset-stats-confirm');
            if (confirmEl) confirmEl.style.display = 'none';
        }

        /**
     * Step 3 of reset-stat: execute the AJAX call
     */
        async executeResetStat() {
            const field = this._pendingResetField;
            if (!field) return;
            this._pendingResetField = null;

            const confirmEl = document.getElementById('reset-stats-confirm');
            const statusEl = document.getElementById('reset-stats-status');
            const confirmBtn = document.getElementById('btn-reset-stats-confirm');
            if (confirmEl) confirmEl.style.display = 'none';
            if (confirmBtn) confirmBtn.disabled = true;

            const taskMap = { hits: 'resetHitsXHR', downloads: 'resetDownloadsXHR', plays: 'resetPlaysXHR' };
            const task = taskMap[field];

            try {
                const url = `index.php?option=com_proclaim&task=cwmadmin.${task}&${this.token}=1`;
                const result = await this.fetchJson(url);
                if (statusEl) {
                    statusEl.style.display = 'block';
                    const doneKey = t('JBS_ADM_RESET_STATS_DONE', '%s record(s) reset to zero.');
                    if (result.success) {
                        statusEl.innerHTML = `<div class="alert alert-success mb-0"><i class="icon-checkmark me-1" aria-hidden="true"></i>${escapeText(doneKey.replace('%s', result.updated))}</div>`;
                    } else {
                        statusEl.innerHTML = `<div class="alert alert-danger mb-0">${escapeText(result.error || 'Error')}</div>`;
                    }
                }
            } catch (err) {
                if (statusEl) {
                    statusEl.style.display = 'block';
                    statusEl.innerHTML = `<div class="alert alert-danger mb-0">${escapeText(err.message || 'Network error')}</div>`;
                }
            } finally {
                if (confirmBtn) confirmBtn.disabled = false;
            }
        }

        /**
     * Handle player tools operations via AJAX with modal and auto-close
     * @param {HTMLElement} btn - The button that was clicked
     */
        async handlePlayerTools(btn) {
            const toolType = btn.dataset.playerTool;
            const fromFieldId = btn.dataset.fromField;
            const toFieldId = btn.dataset.toField;
            const title = btn.dataset.title || 'Player Tools';

            const fromField = document.getElementById(fromFieldId);
            const toField = document.getElementById(toFieldId);

            if (!fromField || !toField) {
                Joomla.renderMessages({ error: ['Form fields not found'] });
                return;
            }

            const fromValue = fromField.value;
            const toValue = toField.value;

            // Validate selections
            if (!fromValue || fromValue === 'x' || !toValue || toValue === 'x') {
                Joomla.renderMessages({
                    error: [t('JBS_ADM_SELECT_FROM_TO', 'Please select both From and To values.')],
                });
                return;
            }

            const modal = document.getElementById('player-tools-modal');
            const modalTitle = modal?.querySelector('.modal-title-text');
            const spinner = modal?.querySelector('.player-tools-spinner');
            const statusText = modal?.querySelector('.player-tools-status-text');
            const resultText = modal?.querySelector('.player-tools-result-text');
            const footer = modal?.querySelector('.modal-footer');

            // Reset modal state
            if (modalTitle) modalTitle.textContent = title;
            if (spinner) spinner.style.display = 'block';
            if (statusText) statusText.textContent = t('JBS_ADM_PLAYER_TOOLS_PROCESSING', 'Processing changes...');
            if (resultText) resultText.textContent = '';
            if (footer) footer.style.display = 'none';

            // Show modal
            if (this.playerToolsModal) {
                this.playerToolsModal.show();
            }

            try {
                // Build URL based on tool type
                let url;
                switch (toolType) {
                    case 'players':
                        url = `index.php?option=com_proclaim&task=cwmadmin.changePlayersXHR&${this.token}=1&from=${encodeURIComponent(fromValue)}&to=${encodeURIComponent(toValue)}`;
                        break;
                    case 'popups':
                        url = `index.php?option=com_proclaim&task=cwmadmin.changePopupXHR&${this.token}=1&from=${encodeURIComponent(fromValue)}&to=${encodeURIComponent(toValue)}`;
                        break;
                    case 'playerbymediatype':
                        url = `index.php?option=com_proclaim&task=cwmadmin.changePlayerByMediaTypeXHR&${this.token}=1&mediatype=${encodeURIComponent(fromValue)}&player=${encodeURIComponent(toValue)}`;
                        break;
                    default:
                        throw new Error(`Unknown tool type: ${toolType}`);
                }

                const result = await this.fetchJson(url);

                // Hide spinner
                if (spinner) spinner.style.display = 'none';

                if (result.success) {
                    // Show success state
                    if (statusText) {
                        statusText.innerHTML = `<i class="icon-checkmark text-success me-2"></i>${
                            t('JBS_ADM_PLAYER_TOOLS_COMPLETE', 'Operation complete!')}`;
                    }
                    if (resultText) {
                        resultText.textContent = result.message || `${result.count} records updated`;
                    }

                    this.announceToScreenReader(result.message || 'Operation complete');

                    // Reload stats to reflect changes
                    this.loadPlayerStats();
                    this.loadPopupStats();

                    // Auto-close after 3 seconds
                    setTimeout(() => {
                        if (this.playerToolsModal) this.playerToolsModal.hide();
                    }, 3000);
                } else {
                    // Show error state
                    if (statusText) {
                        statusText.innerHTML = `<i class="icon-warning text-danger me-2"></i>${
                            t('JBS_ADM_ERROR', 'Error')}`;
                    }
                    if (resultText) {
                        resultText.textContent = result.message || 'An error occurred';
                    }
                    if (footer) footer.style.display = 'flex';
                }
            } catch (error) {
                console.error('Player tools error:', error);

                // Hide spinner and show error
                if (spinner) spinner.style.display = 'none';
                if (statusText) {
                    statusText.innerHTML = `<i class="icon-warning text-danger me-2"></i>${
                        t('JBS_ADM_ERROR', 'Error')}`;
                }
                if (resultText) {
                    resultText.textContent = error.message || 'An error occurred';
                }
                if (footer) footer.style.display = 'flex';
            }
        }

        /**
     * Handle thumbnail resize check and execution
     * @param {string} task - Save task to execute after resize
     */
        async handleThumbnailResize(task) {
            const thumbnailChanges = [];

            // Check for thumbnail size changes
            const teacherOld = document.getElementById('thumbnail_teacher_size_old');
            const seriesOld = document.getElementById('thumbnail_series_size_old');
            const studyOld = document.getElementById('thumbnail_study_size_old');

            const teacherNew = document.getElementById('jform_params_thumbnail_teacher_size');
            const seriesNew = document.getElementById('jform_params_thumbnail_series_size');
            const studyNew = document.getElementById('jform_params_thumbnail_study_size');

            if (teacherOld && teacherNew && teacherOld.value !== teacherNew.value && teacherOld.value !== '') {
                thumbnailChanges.push('teachers');
            }
            if (seriesOld && seriesNew && seriesOld.value !== seriesNew.value && seriesOld.value !== '') {
                thumbnailChanges.push('series');
            }
            if (studyOld && studyNew && studyOld.value !== studyNew.value && studyOld.value !== '') {
                thumbnailChanges.push('studies');
            }

            // If no thumbnail changes, just submit the form
            if (thumbnailChanges.length === 0) {
                Joomla.submitform(task, document.getElementById('item-admin'));
                return;
            }

            // Confirm thumbnail resize
            const confirmMsg = t('JBS_ADM_THUMBNAIL_RESIZE_CONFIRM', `You modified the default thumbnail size(s). Thumbnails will be recreated for: ${thumbnailChanges.join(', ')}. Click OK to continue.`);

            if (!await window.cwmConfirm(confirmMsg)) {
                return;
            }

            // Show modal and start resize process
            await this.performThumbnailResize(thumbnailChanges, task);
        }

        /**
     * Perform thumbnail resize operation using the batch regeneration system.
     *
     * The new sizes come from the form fields (not yet saved to DB), so they are
     * passed as `size` URL params to regenerateThumbsXHR which forwards them to
     * CwmImageMigration::regenerateThumbnails() as $sizeOverride.
     *
     * @param {string[]} imageTypes - Changed types: 'teachers', 'series', 'studies'
     * @param {string} task - Joomla save task to execute after completion
     */
        async performThumbnailResize(imageTypes, task) {
            const modal = document.getElementById('dialog_thumbnail_resize');
            const progressBar = modal?.querySelector('.progress-bar');
            const statusText = modal?.querySelector('.status-text');
            const progressContainer = progressBar?.parentElement;

            // Map form field IDs to types
            const typeSizes = {
                teachers: parseInt(document.getElementById('jform_params_thumbnail_teacher_size')?.value || '300', 10),
                studies: parseInt(document.getElementById('jform_params_thumbnail_study_size')?.value || '600', 10),
                series: parseInt(document.getElementById('jform_params_thumbnail_series_size')?.value || '300', 10),
            };

            if (this.thumbnailModal) {
                this.thumbnailModal.show();
            }

            try {
                // Get total counts (filtered to changed types only) for progress display
                const countsUrl = `index.php?option=com_proclaim&task=cwmadmin.getThumbRegenCountXHR&${this.token}=1`;
                const counts = await this.fetchJson(countsUrl);
                const grandTotal = imageTypes.reduce((sum, type) => sum + (counts[type] || 0), 0);

                if (grandTotal === 0) {
                    if (this.thumbnailModal) this.thumbnailModal.hide();
                    Joomla.submitform(task, document.getElementById('item-admin'));
                    return;
                }

                let totalProcessed = 0;
                let totalErrors = 0;

                const updateProgress = () => {
                    const done = totalProcessed + totalErrors;
                    const pct = Math.min(100, Math.round((done / grandTotal) * 100));
                    if (progressBar) {
                        progressBar.style.width = `${pct}%`;
                        progressBar.textContent = `${pct}%`;
                    }
                    if (progressContainer) {
                        progressContainer.setAttribute('aria-valuenow', pct);
                    }
                };

                const regenLabel = t('JBS_ADM_REGENERATING', 'Regenerating');

                for (const type of imageTypes) {
                    const newSize = typeSizes[type] || 300;
                    let offset = 0;

                    while (true) {
                        if (statusText) {
                            statusText.textContent = `${regenLabel} ${type}… ${totalProcessed + totalErrors} / ${grandTotal}`;
                        }

                        const url = 'index.php?option=com_proclaim&task=cwmadmin.regenerateThumbsXHR'
              + `&${this.token}=1&type=${type}&limit=10&offset=${offset}&size=${newSize}`;
                        const data = await this.fetchJson(url);

                        if (data.error) {
                            throw new Error(data.error);
                        }

                        totalProcessed += data.processed || 0;
                        totalErrors += data.errors || 0;
                        offset += (data.processed || 0) + (data.errors || 0);
                        updateProgress();

                        if ((data.remaining || 0) === 0) {
                            break;
                        }
                    }
                }

                if (progressBar) {
                    progressBar.style.width = '100%';
                    progressBar.textContent = '100%';
                }
                if (statusText) {
                    statusText.textContent = totalErrors > 0
                        ? `${totalProcessed} processed, ${totalErrors} errors`
                        : `${totalProcessed} processed`;
                }

                if (this.thumbnailModal) this.thumbnailModal.hide();
                Joomla.submitform(task, document.getElementById('item-admin'));
            } catch (error) {
                console.error('Thumbnail resize error:', error);
                if (this.thumbnailModal) this.thumbnailModal.hide();
                Joomla.renderMessages({ error: [`Error resizing thumbnails: ${error.message}`] });
            }
        }
    }

    // Initialize when DOM is ready
    document.addEventListener('DOMContentLoaded', () => {
        const cwmadmin = new ProclaimCwmadmin();
        cwmadmin.init();

        // Expose for external use if needed
        window.ProclaimCwmadmin = cwmadmin;
    });
})(Joomla);
