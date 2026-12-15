/**
 * Proclaim Setup Wizard — multi-step first-run configuration.
 *
 * Reads initial state from window.ProcSetupWizard (injected by HtmlView).
 *
 * @package    Proclaim.Admin
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @since      10.3.0
 */

'use strict';

(function () {
    // Local helper: Joomla.Text._() returns the raw key string when a key
    // is unregistered (truthy), so `Joomla.Text._('K') || 'fallback'` never
    // fires the fallback. Compare against the key itself to detect misses.
    const t = (key, fallback) => {
        const v = Joomla.Text._(key);
        return v === key ? fallback : v;
    };

    const config = window.ProcSetupWizard || {};
    const token = config.token || '';
    const baseUrl = config.baseUrl || '';
    const presets = config.presets || {};

    let currentStep = 1;
    const totalSteps = 5;

    function esc(str) {
        const el = document.createElement('span');
        el.textContent = String(str);
        return el.innerHTML;
    }

    // DOM references
    const progressBar = document.getElementById('wizard-progress-bar');
    const prevBtn = document.getElementById('wizard-prev-btn');
    const nextBtn = document.getElementById('wizard-next-btn');
    const applyBtn = document.getElementById('wizard-apply-btn');
    const dismissBtn = document.getElementById('wizard-dismiss-btn');
    const reviewSummary = document.getElementById('wizard-review-summary');

    // AI step: picking a suggested faith tradition fills the other sources it may
    // cite, when that box is empty, as the Admin Center does. Runs on the wizard
    // and on the AI-only page the control panel's prompt opens.
    (() => {
        const traditionEl = document.getElementById('wizard-ai-tradition');
        const sourcesEl = document.getElementById('wizard-ai-sources');
        const traditions = (window.Joomla && typeof Joomla.getOptions === 'function'
            && Joomla.getOptions('com_proclaim.aiTraditions')) || [];

        if (!traditionEl || !sourcesEl || !traditions.length) {
            return;
        }

        const fillSources = () => {
            const name = traditionEl.value.trim().toLowerCase();
            const picked = traditions.find((tradition) => tradition.name.toLowerCase() === name);

            if (picked && picked.sources && sourcesEl.value.trim() === '') {
                sourcesEl.value = picked.sources;
            }
        };

        // Only a pick or a finished entry fills it, not each keystroke on the way.
        traditionEl.addEventListener('change', fillSources);
        traditionEl.addEventListener('input', (event) => {
            if (event.inputType === 'insertReplacementText') {
                fillSources();
            }
        });
    })();

    // The AI-only page has no steps to drive.
    if (!nextBtn) {
        return;
    }

    /**
   * Navigate to a specific step.
   *
   * @param {number} step  Step number (1-5).
   */
    function goToStep(step) {
        if (step < 1 || step > totalSteps) return;

        // Hide all steps
        document.querySelectorAll('.wizard-step').forEach(el => {
            el.classList.add('d-none');
            el.classList.remove('active');
        });

        // Show target step
        const target = document.querySelector(`.wizard-step[data-step="${step}"]`);
        if (target) {
            target.classList.remove('d-none');
            target.classList.add('active');
        }

        currentStep = step;

        // Update progress bar
        const pct = Math.round((step / totalSteps) * 100);
        progressBar.style.width = pct + '%';
        progressBar.setAttribute('aria-valuenow', pct);

        // Update step labels
        document.querySelectorAll('.wizard-step-label').forEach(label => {
            const labelStep = parseInt(label.dataset.step, 10);
            label.classList.remove('bg-success', 'bg-secondary');
            label.classList.add(labelStep <= step ? 'bg-success' : 'bg-secondary');
        });

        // Button visibility
        prevBtn.classList.toggle('d-none', step === 1);
        nextBtn.classList.toggle('d-none', step === totalSteps);
        applyBtn.classList.toggle('d-none', step !== totalSteps);
        dismissBtn.classList.toggle('d-none', step === totalSteps);

        // Build review summary on last step
        if (step === totalSteps) {
            buildReview();
        }

        // Update next button state
        updateNextButton();
    }

    /**
   * Check if the current step is valid and enable/disable Next.
   */
    function updateNextButton() {
        let valid = true;

        if (currentStep === 1) {
            valid = document.getElementById('wizard-ministry-style').value !== '';
        } else if (currentStep === 2) {
            valid = document.getElementById('wizard-org-name').value.trim() !== '';
        }

        nextBtn.disabled = !valid;
    }

    /**
   * Apply preset defaults when a ministry style is selected (Step 1).
   *
   * @param {string} styleKey  Preset key.
   */
    function applyPresetDefaults(styleKey) {
        const preset = presets[styleKey];
        if (!preset) return;

        // Update content toggles (Step 3)
        const seriesEl = document.getElementById('wizard-use-series');
        const topicsEl = document.getElementById('wizard-use-topics');
        const locationsEl = document.getElementById('wizard-use-locations');

        if (seriesEl) seriesEl.checked = preset.use_series !== false;
        if (topicsEl) topicsEl.checked = preset.use_topics === true;
        if (locationsEl) locationsEl.checked = preset.use_locations === true;

        // Show/hide conditional sections based on style
        const simpleOpts = document.getElementById('wizard-simple-options');
        const campusNote = document.getElementById('wizard-campus-note');
        const podcastSection = document.getElementById('wizard-podcast-section');
        const locationDetails = document.getElementById('wizard-location-details');

        if (simpleOpts) simpleOpts.classList.toggle('d-none', styleKey !== 'simple');
        if (campusNote) campusNote.classList.toggle('d-none', styleKey !== 'multi_campus');
        if (podcastSection) podcastSection.classList.toggle('d-none', styleKey === 'simple');
        if (locationDetails) locationDetails.classList.toggle('d-none', styleKey === 'simple');

        // Comments default: off for simple, on for full/multi
        const commentsEl = document.getElementById('wizard-enable-comments');
        if (commentsEl) commentsEl.checked = styleKey !== 'simple';
    }

    /**
   * Show/hide media-specific config panels based on radio selection.
   */
    function updateMediaConfig() {
        const selected = document.querySelector('input[name="wizard-media"]:checked')?.value || 'local';
        const ytConfig = document.getElementById('wizard-youtube-config');
        const vimeoConfig = document.getElementById('wizard-vimeo-config');

        if (ytConfig) ytConfig.classList.toggle('d-none', selected !== 'youtube');
        if (vimeoConfig) vimeoConfig.classList.toggle('d-none', selected !== 'vimeo');
    }

    /**
   * Collect all wizard data from form fields.
   *
   * @returns {Object}  Wizard data payload.
   */
    function collectData() {
        const style = document.getElementById('wizard-ministry-style').value;
        const media = document.querySelector('input[name="wizard-media"]:checked')?.value || 'local';

        const bibleProvider = document.querySelector('input[name="wizard-bible-provider"]:checked')?.value || 'getbible';

        const data = {
            ministry_style: style,
            org_name: document.getElementById('wizard-org-name').value.trim(),
            teacher_name: document.getElementById('wizard-teacher-name')?.value.trim() || '',
            default_bible_version: document.getElementById('wizard-bible-version').value,
            uploadpath: document.getElementById('wizard-upload-path').value.trim(),
            provider_getbible: bibleProvider === 'getbible' ? 1 : 0,
            provider_api_bible: bibleProvider === 'apibible' ? 1 : 0,
            api_bible_api_key: document.getElementById('wizard-apibible-key')?.value.trim() || '',
            metadesc: document.getElementById('wizard-metadesc')?.value.trim() || '',
            primary_media: media,
            create_sample_content: document.getElementById('wizard-sample-content').checked,
            fetch_demo_content: document.getElementById('wizard-fetch-demo-content')?.checked || false,
            use_default_images: document.getElementById('wizard-default-images')?.checked || false,
            enable_ai: document.getElementById('wizard-enable-ai').checked,
            ai_voice: document.getElementById('wizard-ai-voice')?.value || 'third_person',
            enable_podcast: document.getElementById('wizard-enable-podcast')?.checked || false,
            enable_backup: document.getElementById('wizard-enable-backup')?.checked || false,
            enable_comments: document.getElementById('wizard-enable-comments')?.checked || false,
            social_sharing: document.getElementById('wizard-social-sharing')?.checked || false,
            studylistlimit: document.getElementById('wizard-items-per-page')?.value || '20',
            download_button_text: document.querySelector('input[name="wizard-download-text"]:checked')?.value || 'Listen',
            gdpr_mode: document.getElementById('wizard-gdpr-mode')?.checked ? 1 : 0,
            analytics_enabled: 1,
            // Location details
            location_address: document.getElementById('wizard-loc-address')?.value.trim() || '',
            location_city: document.getElementById('wizard-loc-city')?.value.trim() || '',
            location_state: document.getElementById('wizard-loc-state')?.value.trim() || '',
            location_postcode: document.getElementById('wizard-loc-postcode')?.value.trim() || '',
            location_phone: document.getElementById('wizard-loc-phone')?.value.trim() || '',
        };

        // AI Assist's fields go only with its switch on, so a key typed and then
        // switched off is never sent.
        if (data.enable_ai) {
            data.ai_provider = document.getElementById('wizard-ai-provider')?.value || 'claude';
            data.ai_api_key = document.getElementById('wizard-ai-api-key')?.value.trim() || '';
            data.ai_tradition = document.getElementById('wizard-ai-tradition')?.value.trim() || '';
            data.ai_sources = document.getElementById('wizard-ai-sources')?.value.trim() || '';
        }

        // Simple mode template choice
        if (style === 'simple') {
            data.simple_mode_template = document.querySelector('input[name="wizard-simple-template"]:checked')?.value || 'simple_mode1';
            data.simplegridtextoverlay = document.getElementById('wizard-text-overlay')?.checked ? 1 : 0;
        }

        // YouTube config
        if (media === 'youtube') {
            data.youtube_api_key = document.getElementById('wizard-yt-api-key')?.value.trim() || '';
            data.youtube_channel_id = document.getElementById('wizard-yt-channel')?.value.trim() || '';
        }

        // Vimeo config
        if (media === 'vimeo') {
            data.vimeo_access_token = document.getElementById('wizard-vimeo-token')?.value.trim() || '';
        }

        // Podcast details
        if (data.enable_podcast) {
            data.podcast_title = document.getElementById('wizard-podcast-title')?.value.trim() || '';
            data.podcast_description = document.getElementById('wizard-podcast-description')?.value.trim() || '';
            data.podcast_author = document.getElementById('wizard-podcast-author')?.value.trim() || '';
            data.podcast_email = document.getElementById('wizard-podcast-email')?.value.trim() || '';
        }

        return data;
    }

    /**
   * Build the review summary (Step 5).
   */
    function buildReview() {
        const data = collectData();
        const preset = presets[data.ministry_style] || {};
        const styleLabel = preset.label ? Joomla.Text._(preset.label) || data.ministry_style : data.ministry_style;

        const mediaLabels = {
            local: 'Local Uploads',
            youtube: 'YouTube',
            vimeo: 'Vimeo',
            direct: 'Direct Links',
        };

        let html = '<table class="table table-striped mb-0">';
        html += `<tr><th style="width:40%">Ministry Style</th><td>${esc(styleLabel)}</td></tr>`;
        html += `<tr><th>Organization</th><td>${data.org_name ? esc(data.org_name) : '<em>Not set</em>'}</td></tr>`;
        if (data.teacher_name) {
            html += `<tr><th>Default Teacher</th><td>${esc(data.teacher_name)}</td></tr>`;
        }
        html += `<tr><th>Bible Version</th><td>${esc(data.default_bible_version.toUpperCase())}</td></tr>`;
        html += `<tr><th>Upload Path</th><td><code>${esc(data.uploadpath)}</code></td></tr>`;
        html += `<tr><th>Primary Media</th><td>${esc(mediaLabels[data.primary_media] || data.primary_media)}</td></tr>`;

        if (data.primary_media === 'youtube' && data.youtube_api_key) {
            html += `<tr><th>YouTube API Key</th><td><code>${esc(data.youtube_api_key.substring(0, 8))}...</code></td></tr>`;
        }
        if (data.primary_media === 'vimeo' && data.vimeo_access_token) {
            html += `<tr><th>Vimeo Token</th><td><code>${esc(data.vimeo_access_token.substring(0, 8))}...</code></td></tr>`;
        }
        html += `<tr><th>Download Button</th><td>${esc(data.download_button_text)}</td></tr>`;

        if (data.enable_podcast) {
            html += `<tr><th>Podcasting</th><td>Enabled</td></tr>`;
            if (data.podcast_title) {
                html += `<tr><th>Podcast Title</th><td>${esc(data.podcast_title)}</td></tr>`;
            }
        }

        html += `<tr><th>Social Sharing</th><td>${data.social_sharing ? 'Enabled' : 'Disabled'}</td></tr>`;
        html += `<tr><th>Comments</th><td>${data.enable_comments ? 'Enabled' : 'Disabled'}</td></tr>`;
        html += `<tr><th>Items Per Page</th><td>${esc(data.studylistlimit)}</td></tr>`;
        html += `<tr><th>Sample Content</th><td>${data.create_sample_content ? 'Yes' : 'No'}</td></tr>`;
        if (document.getElementById('wizard-fetch-demo-content')) {
            html += `<tr><th>Downloaded Demo Content</th><td>${data.fetch_demo_content ? 'Yes' : 'No'}</td></tr>`;
        }
        html += `<tr><th>AI Assistant</th><td>${data.enable_ai ? 'Enabled' : 'Disabled'}</td></tr>`;

        if (data.enable_ai) {
            const voiceLabels = {
                third_person: 'Third Person',
                first_person: 'First Person',
                conversational: 'Conversational',
                summary: 'Summary',
            };
            html += `<tr><th>AI Writing Voice</th><td>${esc(voiceLabels[data.ai_voice] || data.ai_voice)}</td></tr>`;

            const providerEl = document.getElementById('wizard-ai-provider');
            const providerLabel = providerEl?.selectedOptions[0]?.textContent || data.ai_provider;

            // Whether a key is entered or saved, never the key itself.
            let keyState = t('JBS_WIZARD_AI_REVIEW_KEY_NONE', 'Not set');

            if (data.ai_api_key) {
                keyState = t('JBS_WIZARD_AI_REVIEW_KEY_ENTERED', 'Entered');
            } else if (document.getElementById('wizard-ai-api-key')?.dataset.keySet === '1') {
                keyState = t('JBS_WIZARD_AI_REVIEW_KEY_KEPT', 'Already saved');
            }

            html += `<tr><th>${esc(t('JBS_ADM_AI_PROVIDER', 'AI Provider'))}</th><td>${esc(providerLabel)}</td></tr>`;
            html += `<tr><th>${esc(t('JBS_ADM_AI_API_KEY', 'AI API Key'))}</th><td>${esc(keyState)}</td></tr>`;

            if (data.ai_tradition) {
                html += `<tr><th>${esc(t('JBS_ADM_AI_TRADITION', 'Faith tradition'))}</th><td>${esc(data.ai_tradition)}</td></tr>`;
            }

            if (data.ai_sources) {
                html += `<tr><th>${esc(t('JBS_ADM_AI_SOURCES', 'Other sources it may cite'))}</th><td>${esc(data.ai_sources)}</td></tr>`;
            }
        }

        if (data.gdpr_mode) {
            html += `<tr><th>GDPR Privacy Mode</th><td>Enabled</td></tr>`;
        }

        html += '</table>';

        reviewSummary.innerHTML = html;
    }

    /**
   * Send the wizard data to the server.
   */
    async function applyWizard() {
        const data = collectData();
        applyBtn.disabled = true;
        applyBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> Applying...';

        const formData = new FormData();
        formData.append(token, '1');
        formData.append('wizard_data', JSON.stringify(data));

        try {
            const response = await fetch(
                `${baseUrl}?option=com_proclaim&task=cwmsetupwizard.apply&format=json`,
                { method: 'POST', body: formData }
            );

            const result = await response.json();

            if (result.success) {
                const messages = { message: [result.message || 'Setup complete!'] };

                if (result.data?.warning) {
                    messages.warning = [result.data.warning];
                }

                Joomla.renderMessages(messages);

                if (result.data?.redirect) {
                    setTimeout(() => {
                        window.location.href = result.data.redirect;
                    }, 1500);
                }
            } else {
                Joomla.renderMessages({ error: [result.message || 'An error occurred.'] });
                applyBtn.disabled = false;
                applyBtn.innerHTML = '<i class="fa-solid fa-check me-1"></i> Apply';
            }
        } catch (err) {
            Joomla.renderMessages({ error: [err.message || 'Network error.'] });
            applyBtn.disabled = false;
            applyBtn.innerHTML = '<i class="fa-solid fa-check me-1"></i> Apply';
        }
    }

    /**
   * Dismiss the wizard without applying.
   */
    async function dismissWizard() {
        if (!await window.cwmConfirm(t('JBS_WIZARD_CONFIRM_DISMISS', 'Skip the setup wizard?'))) {
            return;
        }

        const formData = new FormData();
        formData.append(token, '1');

        try {
            await fetch(
                `${baseUrl}?option=com_proclaim&task=cwmsetupwizard.dismiss&format=json`,
                { method: 'POST', body: formData }
            );
        } catch { /* ignore */ }

        window.location.href = `${baseUrl}?option=com_proclaim&view=cwmcpanel`;
    }

    // --- Event Listeners ---

    // Style card selection (Step 1)
    document.querySelectorAll('.style-card').forEach(card => {
        card.addEventListener('click', () => {
            document.querySelectorAll('.style-card').forEach(c => c.classList.remove('border-primary', 'shadow'));
            card.classList.add('border-primary', 'shadow');
            document.getElementById('wizard-ministry-style').value = card.dataset.style;
            applyPresetDefaults(card.dataset.style);
            updateNextButton();
        });

        card.addEventListener('keydown', (e) => {
            if (e.key === 'Enter' || e.key === ' ') {
                e.preventDefault();
                card.click();
            }
        });
    });

    // Org name validation (Step 2)
    document.getElementById('wizard-org-name')?.addEventListener('input', updateNextButton);

    // Bible provider radio — show/hide API.Bible key field (Step 2)
    document.querySelectorAll('input[name="wizard-bible-provider"]').forEach(radio => {
        radio.addEventListener('change', () => {
            const apiConfig = document.getElementById('wizard-apibible-config');
            if (apiConfig) {
                apiConfig.classList.toggle('d-none', radio.value !== 'apibible' || !radio.checked);
            }
        });
    });

    // Media source radio — show/hide platform config panels (Step 4)
    document.querySelectorAll('input[name="wizard-media"]').forEach(radio => {
        radio.addEventListener('change', updateMediaConfig);
    });

    // Podcast toggle — show/hide podcast details (Step 4)
    document.getElementById('wizard-enable-podcast')?.addEventListener('change', (e) => {
        const podcastConfig = document.getElementById('wizard-podcast-config');
        if (podcastConfig) podcastConfig.classList.toggle('d-none', !e.target.checked);
    });

    // AI toggle — show/hide AI Assist's settings (Step 4)
    document.getElementById('wizard-enable-ai')?.addEventListener('change', (e) => {
        const aiSection = document.getElementById('wizard-ai-section');
        if (aiSection) aiSection.classList.toggle('d-none', !e.target.checked);
    });

    // Navigation
    nextBtn.addEventListener('click', () => goToStep(currentStep + 1));
    prevBtn.addEventListener('click', () => goToStep(currentStep - 1));
    applyBtn.addEventListener('click', applyWizard);
    dismissBtn.addEventListener('click', dismissWizard);

    // Initialize
    goToStep(1);
})();
