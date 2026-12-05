'use strict';

/**
 * The CSV import's column auto-mapping. A header that is a field's alias maps
 * to that field, and an alias inside a longer matching alias doesn't decide:
 * "Message Type" is the Type column, not Title for the "message" in it.
 *
 * These call the shipped autoDetectMappings(), which the script exposes on
 * window.ProclaimCsvImport, rather than a copy of its rules.
 *
 * @package  Proclaim.Tests
 * @since    __DEPLOY_VERSION__
 */

require('./setup');

const assert = require('node:assert/strict');
const { describe, it, beforeEach } = require('node:test');
const { isolateModules } = require('./helpers/mocks');

/**
 * Load the script and hand back its matcher.
 *
 * @returns {Function} The script's autoDetectMappings().
 */
function loadMatcher() {
    document.body.innerHTML = '';

    isolateModules(() => {
        require('../../build/media_source/js/csv-import.es6.js');
    });

    return window.ProclaimCsvImport.autoDetectMappings;
}

describe('CSV import column mapping', () => {
    let autoDetectMappings;

    beforeEach(() => {
        autoDetectMappings = loadMatcher();
    });

    it('maps headers that start with "Message" to their own fields', () => {
        assert.deepEqual(
            autoDetectMappings(['Title', 'Message Date', 'Message Type', 'Message Series', 'Message Notes']),
            ['studytitle', 'studydate', 'messagetype', 'series', 'studytext'],
        );
    });

    it('reads underscores and hyphens as spaces', () => {
        assert.deepEqual(
            autoDetectMappings(['message_type', 'Sermon-Date', 'Study_Number']),
            ['messagetype', 'studydate', 'studynumber'],
        );
    });

    it('lets a longer alias in a header outrank one inside it', () => {
        assert.deepEqual(
            autoDetectMappings(['Message Type (category)', 'Sermon Date YYYY-MM-DD']),
            ['messagetype', 'studydate'],
        );
    });

    it('keeps the field order for aliases that are separate words', () => {
        // "published" is longer than "date", but a date that mentions publishing is still a date.
        assert.deepEqual(autoDetectMappings(['Date Published']), ['studydate']);
    });

    it('maps every column of the downloadable template to its own field', () => {
        assert.deepEqual(
            autoDetectMappings([
                'Title', 'Date', 'Teacher', 'Series', 'Location', 'Type',
                'Scripture', 'Topics', 'Introduction', 'Body', 'Number', 'Published',
            ]),
            [
                'studytitle', 'studydate', 'teacher', 'series', 'location', 'messagetype',
                'scripture', 'topics', 'studyintro', 'studytext', 'studynumber', 'published',
            ],
        );
    });

    it('ignores a header that names no field', () => {
        assert.deepEqual(autoDetectMappings(['Duration', '']), ['ignore', 'ignore']);
    });
});
