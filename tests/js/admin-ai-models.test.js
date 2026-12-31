'use strict';

/**
 * Tests for admin-ai-models.es6.js — the AI provider model fetcher.
 *
 * The API key must never travel in the request URL. It used to be appended as
 * `&api_key=…` on a GET, which wrote the key verbatim into the web server's
 * access log on every call — a file that is read by more people, retained
 * longer, and shipped further than the component parameter the key is stored
 * in, and which is not what anyone auditing "who can see this key" would think
 * to look at. It reached browser history and any intermediate proxy too.
 *
 * ⚠️ Asserted on the request the module actually makes, not on the source text.
 * A test that greps the file for `api_key=` passes the moment the string moves
 * behind a variable, whether or not it still ends up in the URL.
 *
 * @package  Proclaim.Tests
 * @since    10.7.1
 */

require('./setup');

const assert = require('node:assert/strict');
const { describe, test, beforeEach } = require('node:test');
const { fn, resolving, resetModules, isolateModules } = require('./helpers/mocks');
const { includes, excludes } = require('./helpers/assert');

describe('admin-ai-models', () => {
    const API_KEY = 'AIzaSyTESTKEY_must_never_reach_a_url';

    let fetchJson;

    /**
     * Build the DOM the module binds to and load it.
     *
     * @param   {string}  savedModel  A previously saved model id, or ''
     *
     * @returns {void}
     */
    function loadModule(savedModel = '') {
        document.body.innerHTML = `
            <div id="ai-models-config" data-token="csrf123" data-saved-model="${savedModel}"></div>
            <select id="jform_params_ai_provider"><option value="claude" selected>Claude</option></select>
            <select id="jform_params_ai_model"><option value="">Provider Default</option></select>
            <input id="jform_params_ai_api_key" type="password" value="${API_KEY}">
            <button id="btn-fetch-ai-models">Fetch</button>
            <span id="ai-models-status"></span>
        `;

        isolateModules(() => {
            require('../../build/media_source/js/admin-ai-models.es6.js');
        });
    }

    beforeEach(() => {
        resetModules();

        // ⚠️ Cleared, not ignored. The module serves a cached model list from
        // localStorage without making any request, so a leftover entry would
        // let a test that is supposed to observe a request pass having
        // observed nothing.
        localStorage.clear();

        fetchJson = fn(resolving({
            success: true,
            models: [{ id: 'claude-opus-5', name: 'Claude Opus 5' }],
        }));

        global.window.ProclaimFetch = { fetchJson };
        global.Joomla = { Text: { _: (k) => k } };
    });

    /**
     * Press the fetch button and wait for the request to settle.
     *
     * @returns {Promise<void>}
     */
    async function clickFetch() {
        document.getElementById('btn-fetch-ai-models').click();
        await new Promise((resolve) => { setTimeout(resolve, 0); });
    }

    test('the API key is not in the request URL', async () => {
        loadModule();
        await clickFetch();

        assert.ok(fetchJson.mock.callCount() > 0);

        const [url] = fetchJson.mock.calls[0].arguments;

        excludes(url, API_KEY);
        excludes(url, encodeURIComponent(API_KEY));
        assert.doesNotMatch(url, /api_key/i);
    });

    test('the request is a POST carrying the key in its body', async () => {
        loadModule();
        await clickFetch();

        const [, options] = fetchJson.mock.calls[0].arguments;

        assert.strictEqual(options.method, 'POST');
        assert.ok(options.body instanceof URLSearchParams);
        assert.strictEqual(options.body.get('api_key'), API_KEY);
        assert.strictEqual(options.body.get('provider'), 'claude');
    });

    /**
     * ⚠️ Not vacuous. A module that stopped sending the key at all would pass
     * both assertions above while breaking the feature, so the response has to
     * be shown to arrive and be used.
     */
    test('the fetched models still populate the dropdown', async () => {
        loadModule();
        await clickFetch();

        const options = Array.from(document.getElementById('jform_params_ai_model').options)
            .map((o) => o.value);

        includes(options, 'claude-opus-5');
    });

    test('the task is still addressed in the URL, only the secret is not', async () => {
        loadModule();
        await clickFetch();

        const [url] = fetchJson.mock.calls[0].arguments;

        includes(url, 'task=cwmadmin.fetchAiModelsXHR');
    });

    test('with Provider Default saved, the cached list is restored on load without a request', async () => {
        localStorage.setItem('cwm_ai_models_claude', JSON.stringify({
            ts: Date.now(),
            models: [{ id: 'claude-cached', name: 'Claude Cached' }],
        }));

        loadModule('');
        await new Promise((resolve) => { setTimeout(resolve, 0); });

        const options = Array.from(document.getElementById('jform_params_ai_model').options)
            .map((o) => o.value);

        assert.deepStrictEqual(options, ['', 'claude-cached']);
        assert.strictEqual(document.getElementById('jform_params_ai_model').value, '');
        assert.strictEqual(fetchJson.mock.callCount(), 0);
    });

    test('with Provider Default saved and nothing cached, the list is fetched on load', async () => {
        loadModule('');
        await new Promise((resolve) => { setTimeout(resolve, 0); });

        const options = Array.from(document.getElementById('jform_params_ai_model').options)
            .map((o) => o.value);

        assert.strictEqual(fetchJson.mock.callCount(), 1);
        includes(options, 'claude-opus-5');
        assert.strictEqual(document.getElementById('jform_params_ai_model').value, '');
    });

    /**
     * ⚠️ The task checks the token with Session::checkToken('post'), which reads
     * the POST body and the X-CSRF-Token header, never the query string. A
     * token sent only in the URL is refused as invalid, so no models ever load.
     */
    test('the CSRF token travels in the POST body, where the task checks it', async () => {
        loadModule();
        await clickFetch();

        const [url, options] = fetchJson.mock.calls[0].arguments;

        assert.strictEqual(options.body.get('csrf123'), '1');
        excludes(url, 'csrf123');
    });

    describe('a saved key the page does not print', () => {
        /**
         * Build the DOM with an empty key field and the saved-key flag.
         *
         * @param   {string}  saved          '1' when a key is saved, '0' otherwise
         * @param   {string}  provider       The provider selected in the form
         * @param   {string}  savedProvider  The provider the key was saved with
         *
         * @returns {void}
         */
        function loadMasked(saved, provider = 'claude', savedProvider = 'claude') {
            document.body.innerHTML = `
                <div id="ai-models-config" data-token="csrf123" data-saved-model=""
                     data-saved-provider="${savedProvider}"></div>
                <select id="jform_params_ai_provider">
                    <option value="claude"${provider === 'claude' ? ' selected' : ''}>Claude</option>
                    <option value="openai"${provider === 'openai' ? ' selected' : ''}>OpenAI</option>
                </select>
                <select id="jform_params_ai_model"><option value="">Provider Default</option></select>
                <input id="jform_params_ai_api_key" type="password" value="">
                <input id="jform_params_ai_api_key_saved" type="hidden" value="${saved}">
                <button id="btn-fetch-ai-models">Fetch</button>
                <span id="ai-models-status"></span>
            `;

            isolateModules(() => {
                require('../../build/media_source/js/admin-ai-models.es6.js');
            });
        }

        test('the list is fetched on load, posting no key, so the server uses the saved one', async () => {
            loadMasked('1');
            await new Promise((resolve) => { setTimeout(resolve, 0); });

            assert.strictEqual(fetchJson.mock.callCount(), 1);

            const [, options] = fetchJson.mock.calls[0].arguments;

            assert.strictEqual(options.body.get('api_key'), '');
            assert.strictEqual(options.body.get('provider'), 'claude');
        });

        test('nothing is fetched for a provider the key was not saved with', async () => {
            loadMasked('1', 'openai', 'claude');
            await clickFetch();

            assert.strictEqual(fetchJson.mock.callCount(), 0);
        });

        test('nothing is fetched when no key is saved or typed', async () => {
            loadMasked('0');
            await clickFetch();

            assert.strictEqual(fetchJson.mock.callCount(), 0);
        });
    });

    describe('faith tradition suggestions', () => {
        /**
         * Build the tradition and sources fields, with the suggestions the
         * page passes, and load the module.
         *
         * @param   {string}  sources  What the sources box already holds
         *
         * @returns {void}
         */
        function loadTraditions(sources = '') {
            global.Joomla.getOptions = (key) => (key === 'com_proclaim.aiTraditions' ? [
                { name: 'Lutheran', sources: 'the Book of Concord' },
                { name: 'Non-denominational', sources: '' },
            ] : null);

            document.body.innerHTML = `
                <input id="jform_params_ai_tradition" value="">
                <textarea id="jform_params_ai_sources">${sources}</textarea>
            `;

            isolateModules(() => {
                require('../../build/media_source/js/admin-ai-models.es6.js');
            });
        }

        /**
         * Send an input event of the given kind, as the browser does.
         *
         * @param   {HTMLElement}  element    The field
         * @param   {string}       inputType  The input event's inputType
         *
         * @returns {void}
         */
        function input(element, inputType) {
            const event = new Event('input', { bubbles: true });

            Object.defineProperty(event, 'inputType', { value: inputType });
            element.dispatchEvent(event);
        }

        /**
         * Set the tradition and send the events a way of entering it sends.
         *
         * @param   {string}  value  The tradition
         * @param   {string}  how    'pick' for a suggestion, 'type' for keystrokes, 'commit' for leaving the field
         *
         * @returns {string}  What the sources box holds afterwards
         */
        function enter(value, how) {
            const tradition = document.getElementById('jform_params_ai_tradition');

            tradition.value = value;

            if (how === 'commit') {
                tradition.dispatchEvent(new Event('change', { bubbles: true }));
            } else {
                input(tradition, how === 'pick' ? 'insertReplacementText' : 'insertText');
            }

            return document.getElementById('jform_params_ai_sources').value;
        }

        test('picking a suggestion fills an empty sources box with its usual writings', () => {
            loadTraditions();

            assert.strictEqual(enter('Lutheran', 'pick'), 'the Book of Concord');
        });

        test('a tradition typed out in full fills it when the field is left', () => {
            loadTraditions();

            assert.strictEqual(enter(' lutheran ', 'type'), '', 'Not while typing');
            assert.strictEqual(enter(' lutheran ', 'commit'), 'the Book of Concord');
        });

        test('typing past a tradition\'s name fills nothing on the way', () => {
            loadTraditions();

            enter('Lutheran', 'type');
            assert.strictEqual(enter('Lutheran Church', 'type'), '');
            assert.strictEqual(enter('Lutheran Church', 'commit'), '');
        });

        test('sources already filled in are left alone', () => {
            loadTraditions('Our own confession');

            assert.strictEqual(enter('Lutheran', 'pick'), 'Our own confession');
        });

        test('a tradition without usual writings fills nothing', () => {
            loadTraditions();

            assert.strictEqual(enter('Non-denominational', 'pick'), '');
        });

        test('a pasted API key is announced as a change, so showon reacts at once', () => {
            loadTraditions();
            document.body.insertAdjacentHTML('beforeend', '<input id="jform_params_ai_api_key" type="password">');
            resetModules();
            isolateModules(() => {
                require('../../build/media_source/js/admin-ai-models.es6.js');
            });

            const key     = document.getElementById('jform_params_ai_api_key');
            const changes = [];

            key.addEventListener('change', () => changes.push(key.value));
            key.value = 'pasted';
            input(key, 'insertFromPaste');
            input(key, 'insertText');

            assert.deepStrictEqual(changes, ['pasted']);
        });
    });
});
