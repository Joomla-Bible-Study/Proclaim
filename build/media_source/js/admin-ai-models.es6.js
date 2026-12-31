/**
 * AI Model Fetcher — Dynamic model dropdown for AI provider settings
 *
 * Fetches available models from the selected AI provider's API and
 * populates the model dropdown. Scopes models to the active provider.
 * Caches the model list in localStorage (1 hour TTL) to avoid repeated
 * API calls on every page load.
 *
 * @package  Proclaim
 * @since    10.1.0
 */
(() => {
    'use strict';

    // Picking a suggested faith tradition fills "Other sources it may cite"
    // with that tradition's usual writings, when the box is empty.
    const traditionEl = document.getElementById('jform_params_ai_tradition');
    const sourcesEl   = document.getElementById('jform_params_ai_sources');
    const traditions  = (window.Joomla && typeof Joomla.getOptions === 'function'
        && Joomla.getOptions('com_proclaim.aiTraditions')) || [];

    if (traditionEl && sourcesEl && traditions.length) {
        const fillSources = () => {
            const name   = traditionEl.value.trim().toLowerCase();
            const picked = traditions.find((tradition) => tradition.name.toLowerCase() === name);

            if (picked && picked.sources && sourcesEl.value.trim() === '') {
                sourcesEl.value = picked.sources;
            }
        };

        // Only a pick or a finished entry fills it: typing "Reformed Baptist"
        // passes through "Reformed" on the way.
        traditionEl.addEventListener('change', fillSources);
        traditionEl.addEventListener('input', (event) => {
            if (event.inputType === 'insertReplacementText') {
                fillSources();
            }
        });
    }

    // Showon checks the key on keyup and change, and a key pasted or dropped
    // with the mouse fires neither until the field loses focus.
    const apiKeyEl = document.getElementById('jform_params_ai_api_key');

    if (apiKeyEl) {
        apiKeyEl.addEventListener('input', (event) => {
            if (event.inputType === 'insertFromPaste' || event.inputType === 'insertFromDrop') {
                apiKeyEl.dispatchEvent(new Event('change', { bubbles: true }));
            }
        });
    }

    const config       = document.getElementById('ai-models-config');
    const providerSel  = document.getElementById('jform_params_ai_provider');
    const modelSel     = document.getElementById('jform_params_ai_model');
    const fetchBtn     = document.getElementById('btn-fetch-ai-models');
    const statusEl     = document.getElementById('ai-models-status');

    if (!config || !providerSel || !modelSel) {
        return;
    }

    const token         = config.dataset.token || '';
    const savedModel    = config.dataset.savedModel || '';
    const savedProvider = config.dataset.savedProvider || 'claude';
    const baseUrl    = 'index.php?option=com_proclaim&format=raw';

    /** Cache TTL: 1 hour in milliseconds */
    const CACHE_TTL = 60 * 60 * 1000;

    /**
     * Build a localStorage cache key for the given provider.
     *
     * @param {string} provider
     * @returns {string}
     */
    function cacheKey(provider) {
        return `cwm_ai_models_${provider}`;
    }

    /**
     * Read cached models from localStorage.
     *
     * @param {string} provider
     * @returns {Array<{id: string, name: string}>|null}  Models array or null if expired/missing
     */
    function getCachedModels(provider) {
        try {
            const raw = localStorage.getItem(cacheKey(provider));

            if (!raw) {
                return null;
            }

            const entry = JSON.parse(raw);

            if (!entry || !entry.ts || !Array.isArray(entry.models)) {
                return null;
            }

            if (Date.now() - entry.ts > CACHE_TTL) {
                localStorage.removeItem(cacheKey(provider));

                return null;
            }

            return entry.models;
        } catch {
            return null;
        }
    }

    /**
     * Write models to localStorage cache.
     *
     * @param {string} provider
     * @param {Array<{id: string, name: string}>} models
     */
    function setCachedModels(provider, models) {
        try {
            localStorage.setItem(cacheKey(provider), JSON.stringify({
                ts: Date.now(),
                models,
            }));
        } catch {
            // localStorage full or unavailable — ignore
        }
    }

    /**
     * Read the current API key value from the password input.
     *
     * @returns {string}
     */
    function getApiKey() {
        const field = document.getElementById('jform_params_ai_api_key');

        return field ? field.value : '';
    }

    /**
     * Whether a key is available for the selected provider: one typed into the
     * field, or the saved one, which the page never prints and the server only
     * uses for the provider it was saved with.
     *
     * @returns {boolean}
     */
    function hasApiKey() {
        if (getApiKey()) {
            return true;
        }

        const saved = document.getElementById('jform_params_ai_api_key_saved');

        return !!saved && saved.value === '1' && (providerSel.value || 'claude') === savedProvider;
    }

    /**
     * Replace the model <select> options with fetched models.
     *
     * @param {Array<{id: string, name: string}>} models
     * @param {string} restoreValue  Previously saved model ID to re-select
     */
    function setModelOptions(models, restoreValue) {
        const defaultOpt = modelSel.querySelector('option[value=""]');

        modelSel.innerHTML = '';

        if (defaultOpt) {
            modelSel.appendChild(defaultOpt);
        } else {
            const opt = document.createElement('option');
            opt.value = '';
            opt.textContent = (Joomla.Text._ && Joomla.Text._('JBS_ADM_AI_MODEL_DEFAULT'))
                || 'Provider Default';
            modelSel.appendChild(opt);
        }

        models.forEach((model) => {
            const opt = document.createElement('option');
            opt.value = model.id;
            opt.textContent = model.name;
            modelSel.appendChild(opt);
        });

        // Restore the previously saved model if it exists in the list
        if (restoreValue) {
            const exists = Array.from(modelSel.options).some((o) => o.value === restoreValue);

            if (exists) {
                modelSel.value = restoreValue;
            }
        }
    }

    /**
     * Fetch available models from the selected provider.
     *
     * @param {boolean} [bypassCache=false]  Skip localStorage cache (force fresh fetch)
     */
    async function fetchModels(bypassCache) {
        const provider = providerSel.value || 'claude';
        const apiKey   = getApiKey();

        if (!hasApiKey()) {
            if (statusEl) {
                statusEl.textContent = (Joomla.Text._ && Joomla.Text._('JBS_CMN_AI_NO_API_KEY'))
                    || 'No API key configured.';
            }

            return;
        }

        // Try localStorage cache first (unless explicitly bypassed)
        if (!bypassCache) {
            const cached = getCachedModels(provider);

            if (cached) {
                setModelOptions(cached, savedModel);

                if (statusEl) {
                    const tpl = (Joomla.Text._ && Joomla.Text._('JBS_ADM_AI_MODELS_LOADED'))
                        || '%d models loaded';
                    statusEl.textContent = tpl.replace('%d', cached.length);
                }

                return;
            }
        }

        if (fetchBtn) {
            fetchBtn.disabled = true;
        }

        if (statusEl) {
            statusEl.textContent = (Joomla.Text._ && Joomla.Text._('JBS_ADM_AI_FETCHING_MODELS'))
                || 'Fetching models...';
        }

        // ⚠️ POST, with the key in the body. As a query parameter it was
        // written verbatim into the web server's access log on every call —
        // and an access log is read by more people, kept longer, and shipped
        // further than the component parameter the key is stored in. It also
        // reached browser history and any intermediate proxy. Nothing about
        // the request needs to be in the URL, so none of it is.
        //
        // The CSRF token goes in the body too: the task checks it with
        // Session::checkToken('post'), which never reads the query string.
        const url    = `${baseUrl}&task=cwmadmin.fetchAiModelsXHR`;
        const params = new URLSearchParams();
        params.append('provider', provider);
        params.append('api_key', apiKey);
        params.append(token, '1');

        try {
            const data = await window.ProclaimFetch.fetchJson(
                url,
                { method: 'POST', body: params },
                { retries: 1 },
            );

            if (data.success && data.models) {
                setCachedModels(provider, data.models);
                setModelOptions(data.models, savedModel);

                if (statusEl) {
                    const tpl = (Joomla.Text._ && Joomla.Text._('JBS_ADM_AI_MODELS_LOADED'))
                        || '%d models loaded';
                    statusEl.textContent = tpl.replace('%d', data.models.length);
                }
            } else if (statusEl) {
                statusEl.textContent = data.error || 'Failed to fetch models.';
            }
        } catch (err) {
            if (statusEl) {
                statusEl.textContent = err.message || 'Request failed.';
            }
        } finally {
            if (fetchBtn) {
                fetchBtn.disabled = false;
            }
        }
    }

    // Bind fetch button — always bypasses cache for a fresh list
    if (fetchBtn) {
        fetchBtn.addEventListener('click', () => fetchModels(true));
    }

    // Restore the model list on page load, from the cache or the API, whenever
    // a key is typed or saved. "Provider Default" needs the list as much as a saved model
    // does; restoring only for a saved model left the dropdown empty.
    if (hasApiKey()) {
        fetchModels(false);
    }

    // Reset the model dropdown when the provider changes. Each provider keeps
    // its own cached list, so no cache is cleared.
    providerSel.addEventListener('change', () => {
        const defaultOpt = modelSel.querySelector('option[value=""]');

        modelSel.innerHTML = '';

        if (defaultOpt) {
            modelSel.appendChild(defaultOpt);
        }

        modelSel.value = '';

        if (statusEl) {
            statusEl.textContent = (Joomla.Text._ && Joomla.Text._('JBS_ADM_AI_PROVIDER_CHANGED'))
                || 'Provider changed. Click "Fetch Models" to load available models.';
        }
    });
})();
