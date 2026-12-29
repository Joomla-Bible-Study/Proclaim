'use strict';

/**
 * Tests for addon-youtube-browser.es6.js
 * YouTube Video Browser functionality
 */

require('./setup');

const assert = require('node:assert/strict');
const { describe, test, beforeEach, afterEach } = require('node:test');
const { resetModules } = require('./helpers/mocks');
const { calledWith } = require('./helpers/assert');

describe('addon-youtube-browser.es6.js', () => {
    describe('YoutubeBrowser Module', () => {
        beforeEach(() => {
            // Set up DOM
            document.body.innerHTML = `
                <input name="jform[server_id]" value="123" />
                <!-- What Joomla 5 ModalSelectField actually renders: the readable
                     title on the field id, the value on the id suffixed _id. The
                     _name element that stood here is the Joomla 3/4 convention and
                     never appears on a real page - a fixture matching the code
                     rather than the CMS, which is how the empty-search bug
                     survived. See tests/js/modal-title-prefill.test.js -->
                <input class="js-input-title" id="jform_study_id" value="" />
                <input type="hidden" id="jform_study_id_id" value="" />
                <input name="jform[params][filename]" value="" />
            `;

            // Load the module
            require('../../build/media_source/js/addon-youtube-browser.es6.js');
        });

        afterEach(() => {
            // Clean up
            delete window.Proclaim;
            resetModules();
        });

        test('should create Proclaim.YoutubeBrowser object', () => {
            assert.notStrictEqual(window.Proclaim, undefined);
            assert.notStrictEqual(window.Proclaim.YoutubeBrowser, undefined);
        });

        test('should have required methods', () => {
            const browser = window.Proclaim.YoutubeBrowser;
            assert.strictEqual(typeof browser.init, 'function');
            assert.strictEqual(typeof browser.createModal, 'function');
            assert.strictEqual(typeof browser.bindEvents, 'function');
            assert.strictEqual(typeof browser.open, 'function');
            assert.strictEqual(typeof browser.loadVideos, 'function');
            assert.strictEqual(typeof browser.selectVideo, 'function');
        });

        test('should escape HTML properly', () => {
            const browser = window.Proclaim.YoutubeBrowser;
            assert.strictEqual(
                browser.escapeHtml('<script>alert("xss")</script>'),
                '&lt;script&gt;alert("xss")&lt;/script&gt;'
            );
        });

        test('should format dates', () => {
            const browser = window.Proclaim.YoutubeBrowser;
            assert.strictEqual(browser.formatDate(''), '');
            assert.strictEqual(browser.formatDate(null), '');
            // Valid date should return formatted string
            const result = browser.formatDate('2024-01-15T10:30:00Z');
            assert.ok(result);
        });

        /**
         * A video title built to break out of an attribute must stay text.
         *
         * @since __DEPLOY_VERSION__
         */
        test('renders a hostile video title as text, not markup', () => {
            const browser = window.Proclaim.YoutubeBrowser;
            const title = '"><img src=x onerror=alert(1)>';
            document.body.insertAdjacentHTML('beforeend', '<div id="youtubeVideoGrid"></div>');

            browser.renderVideos([{
                videoId: 'abc123',
                title,
                thumbnail: 'https://i.ytimg.com/vi/abc123/hqdefault.jpg',
                publishedAt: '2024-01-15T10:30:00Z',
                liveBadge: '<b onmouseover=alert(1)>LIVE</b>',
            }]);

            const grid = document.getElementById('youtubeVideoGrid');
            assert.strictEqual(grid.querySelectorAll('img').length, 1);
            assert.strictEqual(grid.querySelectorAll('[onerror], [onmouseover]').length, 0);
            assert.strictEqual(grid.querySelector('img').getAttribute('alt'), title);
            assert.strictEqual(grid.querySelector('.card-title').textContent, title);
            assert.strictEqual(grid.querySelector('.youtube-video-card').dataset.title, title);
        });

        /**
         * Only http(s) thumbnails reach the image source.
         *
         * @since __DEPLOY_VERSION__
         */
        test('drops a thumbnail that is not an http(s) URL', () => {
            const browser = window.Proclaim.YoutubeBrowser;
            assert.strictEqual(browser.safeUrl('javascript:alert(1)'), '');
            assert.strictEqual(browser.safeUrl('https://i.ytimg.com/a.jpg'), 'https://i.ytimg.com/a.jpg');
        });

        test('should alert if no server selected when opening', () => {
            document.querySelector('[name="jform[server_id]"]').value = '';
            const browser = window.Proclaim.YoutubeBrowser;
            browser.open();
            calledWith(window.cwmAlert, 'Please select a server first.');
        });
    });
});
