'use strict';

/**
 * Tests for platform-stats.es6.js
 * The description modal builds its sync checkboxes from server-supplied names.
 *
 * @package  Proclaim.Tests
 * @since    __DEPLOY_VERSION__
 */

require('./setup');

const assert = require('node:assert/strict');
const { describe, test, beforeEach, afterEach } = require('node:test');
const { fn, resetModules } = require('./helpers/mocks');

describe('platform-stats', () => {
    /**
     * Provide the globals the module calls and load it against a fresh page.
     *
     * @since __DEPLOY_VERSION__
     */
    beforeEach(() => {
        resetModules();

        global.Joomla.Text = { _: fn((key) => key) };
        global.Joomla.getOptions = fn(() => ({}));
        global.bootstrap = {
            Modal: fn(function () {
                return { show: fn(), hide: fn(), dispose: fn() };
            }),
        };
        window.ProclaimFetch = {
            fetchJson: fn(() => Promise.resolve({ success: true, description: 'A description' })),
        };

        const media = [{
            mediaId: 7,
            platform: 'vimeo',
            canSync: true,
            serverName: '"><img src=x onerror=alert(1)>',
        }];

        document.body.innerHTML = `
            <div data-sync-media='${JSON.stringify(media).replace(/'/g, '&#39;')}'></div>
            <button data-desc-action="preview" data-study-id="5">Go</button>
        `;

        require('../../build/media_source/js/platform-stats.es6.js');
    });

    /**
     * Remove the modal and the globals added for the test.
     *
     * @since __DEPLOY_VERSION__
     */
    afterEach(() => {
        document.body.innerHTML = '';
        delete global.bootstrap;
        delete window.ProclaimFetch;
    });

    /**
     * A server name containing markup is shown as text in the sync list.
     *
     * @since __DEPLOY_VERSION__
     */
    test('renders a hostile server name as text in the sync list', async () => {
        document.querySelector('[data-desc-action]').click();
        await new Promise((r) => setTimeout(r, 50));

        const modal = document.getElementById('cwm-desc-modal');
        assert.notStrictEqual(modal, null);
        assert.strictEqual(modal.querySelectorAll('img, [onerror]').length, 0);
        assert.ok(modal.querySelector('label.form-check-label').textContent.includes('<img src=x onerror=alert(1)>'));
    });
});
