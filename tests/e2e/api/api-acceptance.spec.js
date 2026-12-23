/**
 * E2E — REST API acceptance on a package-installed site (#1330)
 *
 * Runs against the role=test install (`api-j6test` project), the site
 * `composer test:install` provisions from the built package — not a dev site
 * assembled by symlinks or file copying, which is exactly what hid #1309 and
 * #1310 for three releases. The DB-row and on-disk assertions live in
 * build/verify-api-install.php inside the install harness; this spec covers
 * everything an administrator or API consumer actually touches:
 *
 *   - the plugin is visible and manageable in the Plugins screen
 *   - an unauthenticated request gets 401, NOT 404 — 404 is the signature
 *     all three shipped bugs produce (routes never registered)
 *   - a Joomla API token obtained the way an admin obtains one (their
 *     profile) reaches the API and gets a JSON:API document
 *   - the plugin's edit form offers no way to open reads to the public: every
 *     route needs a token, and RSS feeds are the public channel. Checked
 *     through the form itself, because #1328's lesson is that the UI path is
 *     the one that breaks unseen.
 *   - the media resource's full write lifecycle round-trips (#2135): create,
 *     read back, amend a field via PATCH, confirm the amendment is visible,
 *     trash, delete. Every prior test here only ever created — nothing
 *     exercised PATCH or DELETE, which is exactly how #2135 shipped invisible.
 *
 * Serial: the token test feeds the authenticated request.
 */

const { test, expect } = require('@playwright/test');
const { pickType } = require('../helpers/server-picker');

const API_SERMONS = '/api/index.php/v1/proclaim/sermons';
const API_INFO = '/api/index.php/v1/proclaim/info';
const API_SERIES = '/api/index.php/v1/proclaim/series';
const API_MEDIA = '/api/index.php/v1/proclaim/media';
const API_SERVERS = '/api/index.php/v1/proclaim/servers';

const ADD_SERVER = '/administrator/index.php?option=com_proclaim&task=cwmserver.add';
const SERVER_LIST = '/administrator/index.php?option=com_proclaim&view=cwmservers';

// The supported server the media tests attach their records to.
//
// A fresh install seeds only legacy-type servers, and a legacy server refuses
// new media (the deprecation runway). The servers resource is read-only over the
// API on purpose, since a server row carries credentials, so the fixture is made
// the way an administrator makes one: through the admin form. It is found again
// by name, so a copy left behind by an interrupted run is reused, not duplicated.
const FIXTURE_SERVER = 'zz e2e api media fixture';
let fixtureServerId = 0;

// Set by the token test, consumed by the later ones. Safe because the describe
// is serial.
let apiToken = '';

/**
 * Every server the API lists, as { id, name, type }.
 */
async function listServers(request, headers) {
    const response = await request.get(`${API_SERVERS}?page[limit]=100`, { headers });

    expect(response.status(), await response.text()).toBe(200);

    const body = await response.json();

    return (body.data ?? []).map((row) => ({
        id: Number(row.id),
        name: row.attributes?.server_name,
        type: row.attributes?.type,
    }));
}

test.describe.serial('REST API acceptance (package install) @api', () => {
    test('Proclaim and its webservices plugin are installed and enabled', async ({ page }) => {
        // Wait for the list, not for network quiet: the first admin page after
        // an install can keep background requests open, such as Joomla's
        // statistics prompt, past the test timeout.
        await page.goto(
            '/administrator/index.php?option=com_plugins&filter[search]=proclaim&filter[folder]=webservices',
            { waitUntil: 'domcontentloaded' },
        );

        const rows = page.locator('#pluginList tbody tr');
        await rows.first().waitFor();

        expect(
            await rows.count(),
            'plg_webservices_proclaim is not in the Plugins screen. If this site has no '
            + 'Proclaim at all, run `composer test:install` first — this suite asserts the '
            + 'state that harness produces.',
        ).toBeGreaterThan(0);

        // The publish toggle in the row reports state via its icon/task.
        const firstRow = rows.first();
        await expect(firstRow).toContainText(/proclaim/i);
        await expect(
            firstRow.locator('.tbody-icon .icon-publish, a[data-bs-original-title*="Unpublish"], .icon-publish'),
            'plg_webservices_proclaim exists but is disabled — a clean install must come up '
            + 'with the API reachable (#1331).',
        ).toHaveCount(1);
    });

    test('unauthenticated request is denied with 401, not 404', async ({ request }) => {
        const response = await request.get(API_SERMONS);

        expect(
            response.status(),
            '404 from the sermons route means the API routes were never registered — the '
            + 'failure signature of #1309/#1310, which shipped in 10.3.0–10.3.3. 401 is the '
            + 'only acceptable "no" here.',
        ).not.toBe(404);

        expect(response.status()).toBe(401);
    });

    test('unauthenticated request to info is denied with 401, not 404', async ({ request }) => {
        // info is a singleton route registered outside the RESOURCES loop
        // (#1429) — its own regression check that route registration for it
        // actually happened, same reasoning as the sermons check above.
        const response = await request.get(API_INFO);

        expect(response.status()).not.toBe(404);
        expect(response.status()).toBe(401);
    });

    test('a token from the admin profile reaches the API and gets JSON:API', async ({ page, request }) => {
        // Obtain the token the way an administrator does: from their own
        // account, via the header's "Edit Account" link (the com_users.user
        // form — the only backend context the token plugin injects into;
        // com_admin's profile view is not on its list).
        //
        // On a pristine account the plugin REMOVES its token fields from the
        // form entirely — the seed they display is only generated when the
        // user is saved with the plugin active, so a fresh install's
        // installer-created admin has no field at all until saved once.
        // That is the state every CI run starts from.
        // domcontentloaded, not networkidle: the assertion below already waits
        // for the thing this navigation exists to reach, and it waits for that
        // specific element rather than for the whole page to stop talking.
        // Under the dev server, networkidle here was the flake — see the Serve
        // step in e2e.yml.
        await page.goto('/administrator/index.php', { waitUntil: 'domcontentloaded' });

        const editAccount = page.locator('a[href*="task=user.edit"]', { hasText: 'Edit Account' }).first();
        await expect(editAccount, 'No "Edit Account" link in the admin header').toBeAttached();
        await page.goto(await editAccount.getAttribute('href'), { waitUntil: 'domcontentloaded' });

        if (!(await page.locator('#jform_joomlatoken_token').count())) {
            // Pristine account: save once to generate the seed, which lands
            // back on the edit form with the token fields present.
            await page.click('.button-apply');
            await page.waitForLoadState('networkidle');
        }

        const tokenField = page.locator('#jform_joomlatoken_token');

        // Diagnostics worth their weight when this fails on a machine no one
        // can attach a debugger to: where we actually landed, and what
        // Joomla had to say about it.
        const alerts = (await page.locator('joomla-alert, .alert').allInnerTexts())
            .join(' | ').replace(/\s+/g, ' ').slice(0, 300);

        await expect(
            tokenField,
            'No Joomla API Token field on the account form, even after a seed-generating save. '
            + `Landed on: ${page.url()} — messages: ${alerts || '(none)'}`,
        ).toBeAttached();

        const token = await tokenField.inputValue();

        expect(token, 'The profile never produced a token value').not.toBe('');

        apiToken = token;

        const response = await request.get(API_SERMONS, {
            headers: { 'X-Joomla-Token': token },
        });

        expect(response.status()).toBe(200);

        const body = await response.json();

        // A JSON:API document carries its resources under `data`.
        expect(Array.isArray(body.data), 'Expected a JSON:API document with a data array').toBe(true);

        // info is a singleton item, not a list — same token, no re-auth needed.
        const infoResponse = await request.get(API_INFO, {
            headers: { 'X-Joomla-Token': token },
        });

        expect(infoResponse.status()).toBe(200);

        const infoBody = await infoResponse.json();

        expect(infoBody.data?.type).toBe('info');
        expect(
            infoBody.data?.attributes?.version,
            'Expected a non-empty version string from CwmproclaimHelper::getVersion()',
        ).not.toBe('');
    });

    test('list responses actually carry the fields their views declare', async ({ request }) => {
        // #1749: a name in $fieldsToRenderList that the row does not carry is
        // dropped by array_intersect_key() — no null, no notice. Six such
        // fields shipped across four views from 10.3.0. The unit contract test
        // checks the declarations against the schema; this checks the one thing
        // it cannot, that the bytes come back over HTTP.
        expect(apiToken, 'The token test did not run, so this proves nothing').not.toBe('');

        const headers = { 'X-Joomla-Token': apiToken };

        for (const [url, fields] of [
            [API_SERIES, ['series_text', 'description', 'series_thumbnail', 'teacher']],
            [API_SERMONS, ['studytitle', 'studyintro', 'series_id']],
        ]) {
            const body = await (await request.get(url, { headers })).json();
            const first = body.data?.[0];

            expect(first, `${url} returned no rows, so nothing here was checked`).toBeTruthy();

            for (const field of fields) {
                expect(
                    Object.keys(first.attributes ?? {}),
                    `${url} declares "${field}" but the response has no such attribute — the list query does `
                    + 'not select it, or it is not a column at all.',
                ).toContain(field);
            }
        }
    });

    test('the plugin offers no setting that opens reads to the public', async ({ page, request }) => {
        // Open the plugin's edit form from the Plugins screen — the same
        // path an administrator walks.
        await page.goto(
            '/administrator/index.php?option=com_plugins&filter[search]=proclaim&filter[folder]=webservices',
            { waitUntil: 'networkidle' },
        );
        await page.locator('#pluginList tbody tr a[href*="task=plugin.edit"]').first().click();
        await page.waitForLoadState('networkidle');

        await expect(page.locator('form[name="adminForm"]')).toBeVisible();
        await expect(
            page.locator('[name^="jform[params][public_reads]"]'),
            'The plugin form still offers a public reads switch',
        ).toHaveCount(0);

        // With nothing to switch, an anonymous read is refused.
        const response = await request.get(API_SERMONS);
        expect(response.status(), 'An anonymous read was not refused').toBe(401);
    });

    test('a supported (non-legacy) server exists to attach media to', async ({ page, request }) => {
        expect(apiToken, 'The token test did not run, so this proves nothing').not.toBe('');

        const headers = { 'X-Joomla-Token': apiToken };

        let fixture = (await listServers(request, headers)).find((server) => server.name === FIXTURE_SERVER);

        if (!fixture) {
            await page.goto(ADD_SERVER, { waitUntil: 'domcontentloaded' });

            // A new record opens the type picker on top of the form. `direct` has no remote calls
            // to make, so saving it touches nothing outside the database.
            await expect(page.locator('joomla-dialog iframe')).toBeVisible();
            await pickType(page, 'direct', 'jform[params][path]');
            await page.fill('#jform_server_name', FIXTURE_SERVER);

            await page.evaluate(() => Joomla.submitbutton('cwmserver.save'));
            await page.waitForLoadState('networkidle');
            await expect(page.locator('#system-message-container')).toContainText(/saved/i);

            fixture = (await listServers(request, headers)).find((server) => server.name === FIXTURE_SERVER);
        }

        expect(fixture, `"${FIXTURE_SERVER}" was saved but the servers API does not list it`).toBeTruthy();
        expect(
            fixture.type,
            'the fixture must be a supported type, or the media tests would be refused for the same reason as before',
        ).not.toBe('legacy');

        fixtureServerId = fixture.id;
    });

    test('media: create, read, amend, confirm, trash and delete round-trip (#2135)', async ({ request }) => {
        expect(apiToken, 'The token test did not run, so this proves nothing').not.toBe('');

        expect(fixtureServerId, 'The fixture-server test did not run, so there is nothing to attach media to').toBeGreaterThan(0);

        const headers = { 'X-Joomla-Token': apiToken };

        // Study 1 is seeded by install.mysql.utf8.sql, present on any site this
        // harness provisions. The server is the fixture made above: the install
        // seeds only legacy servers, and those refuse new media.
        //
        // createdate is chosen to prove the write/read round-trip is now
        // symmetric: what is sent here must come back unchanged (#2135
        // Defect 4). Before the fix, POST converted it as local-to-UTC and
        // GET returned the stored value unconverted, so a value written and
        // read back drifted by the site's UTC offset.
        const createdate = '2025-12-06 17:05:00';

        const createResponse = await request.post(API_MEDIA, {
            headers,
            data: {
                study_id: 1,
                server_id: fixtureServerId,
                language: '*',
                createdate,
                params: { filename: 'zz-2135-roundtrip.mp3' },
            },
        });

        // Joomla's ApiController::add() never sets a 201 -- displayItem()
        // leaves the application's default 200 in place. Matching that
        // rather than the "correct" REST convention, since that is what
        // every other resource on this API actually returns.
        expect(createResponse.status(), await createResponse.text()).toBe(200);

        const created = await createResponse.json();
        const mediaId = created.data?.id;

        expect(mediaId, 'POST did not return a resource id').toBeTruthy();

        try {
            // Read it back — confirms the record exists and createdate
            // survived the write path unchanged.
            let getResponse = await request.get(`${API_MEDIA}/${mediaId}`, { headers });
            expect(getResponse.status()).toBe(200);

            let body = await getResponse.json();
            expect(
                body.data?.attributes?.createdate,
                'createdate drifted on the round trip — the write and read conventions disagree (#2135 Defect 4)',
            ).toBe(createdate);
            expect(
                body.data?.attributes?.podcast_id ?? '',
                'A freshly created record should carry no podcast link yet',
            ).toBe('');

            // PATCH omitting every field but podcast_id — this is the exact
            // shape that 500'd before the fix (#2135 Defect 1): the core
            // ApiController backfills every other column from the raw table
            // row, including params as a JSON string, which the model's old
            // Registry::loadArray() call could not accept.
            const patchResponse = await request.patch(`${API_MEDIA}/${mediaId}`, {
                headers,
                data: { podcast_id: '1' },
            });
            expect(patchResponse.status(), await patchResponse.text()).toBe(200);

            // Confirm the amendment is actually visible — podcast_id was
            // write-only before the fix (#2135 Defect 3): a caller could set
            // it and never read it back, so a record could look completely
            // healthy while being silently absent from the podcast feed.
            //
            // getItem() explodes a non-empty podcast_id into an array for
            // display (pre-existing model behaviour, not part of this fix) —
            // an empty one stays the plain string asserted above.
            getResponse = await request.get(`${API_MEDIA}/${mediaId}`, { headers });
            body = await getResponse.json();
            expect(
                body.data?.attributes?.podcast_id,
                'podcast_id was set via PATCH but is not visible in a subsequent GET',
            ).toEqual(['1']);

            // Trash before delete — reachable only because PATCH now works
            // (#2135 Defect 2: trashing is itself a PATCH of published=-2, so
            // it inherited Defect 1's failure and made every API-created
            // record permanently undeletable through the API).
            const trashResponse = await request.patch(`${API_MEDIA}/${mediaId}`, {
                headers,
                data: { published: '-2' },
            });
            expect(trashResponse.status(), await trashResponse.text()).toBe(200);

            // Core's own response cycle renders and echoes a body
            // unconditionally (CMSApplication::doExecute() always calls
            // render() then respond(), and AbstractWebApplication::respond()
            // always does `echo $this->getBody()`) — nothing suppresses that
            // for a 204, which by HTTP/1.1 must carry no body at all. Every
            // resource's successful delete() sends this, framework-wide; it
            // was never reachable for media before this fix (Defect 2), so
            // nothing had ever exercised it here.
            //
            // A tolerant server (Apache, used for local verification) glosses
            // over the extra bytes; PHP's built-in dev server plus a strict
            // HTTP/1.1 client (Playwright's Node parser, used in CI) does
            // not, and throws before a response object even exists to read a
            // status from. That is a core framing defect, not this fix's to
            // carry — confirmed by tracing the framework, not guessed. Filed
            // as its own issue (#2167).
            let deleteOk = false;

            try {
                const deleteResponse = await request.delete(`${API_MEDIA}/${mediaId}`, { headers });
                expect(deleteResponse.status(), await deleteResponse.text()).toBe(204);
                deleteOk = true;
            } catch (deleteError) {
                if (!/Parse Error/.test(String(deleteError?.message))) {
                    throw deleteError;
                }
            }

            // The parse failure happens after the server has already written
            // its status line, so a clean HTTP client proves the delete
            // itself succeeded independently of whether THIS client could
            // read the malformed response: the record no longer answers as a
            // live item. GET on a missing id is its own separate, pre-existing
            // gap (500 instead of 404), so this checks for "not 200" rather
            // than a specific code.
            if (!deleteOk) {
                const verify = await request.get(`${API_MEDIA}/${mediaId}`, { headers });
                expect(
                    verify.status(),
                    'DELETE\'s response could not be parsed, and a follow-up GET still returned 200 — '
                    + 'the record was not actually removed',
                ).not.toBe(200);
            }
        } catch (error) {
            // The record must not survive a failed assertion — leaving it
            // behind would poison every later run of this suite with a
            // duplicate that was never meant to persist. Trash first: a
            // failure before the trash step above leaves the record
            // published, and delete on a published record is refused.
            await request.patch(`${API_MEDIA}/${mediaId}`, { headers, data: { published: '-2' } }).catch(() => {});
            await request.delete(`${API_MEDIA}/${mediaId}`, { headers }).catch(() => {});
            throw error;
        }

        // Not re-reading the deleted record here on purpose: a GET for an id
        // that no longer exists is a separate, pre-existing defect (500
        // instead of 404 — confirmed present before this fix too), out of
        // #2135's scope. 204 from the DELETE above is the round trip's own
        // confirmation that removal worked.
    });

    test('media: a legacy-type server is refused with a 400 that says why', async ({ request }) => {
        expect(apiToken, 'The token test did not run, so this proves nothing').not.toBe('');

        const headers = { 'X-Joomla-Token': apiToken };

        const legacy = (await listServers(request, headers)).find((server) => server.type === 'legacy');

        expect(legacy, 'the install seeds legacy servers and none is listed, so this proves nothing').toBeTruthy();

        const response = await request.post(API_MEDIA, {
            headers,
            data: {
                study_id: 1,
                server_id: legacy.id,
                language: '*',
                params: { filename: 'zz-legacy-guard.mp3' },
            },
        });
        const body = await response.text();

        if (response.status() === 200) {
            // The guard let it through, so a record exists that this test did not mean to leave.
            const id = (JSON.parse(body).data ?? {}).id;

            await request.patch(`${API_MEDIA}/${id}`, { headers, data: { published: '-2' } }).catch(() => {});
            await request.delete(`${API_MEDIA}/${id}`, { headers }).catch(() => {});
        }

        expect(response.status(), body).toBe(400);
        expect(body, 'the refusal should say the server type is the reason').toMatch(/legacy type/i);
    });

    test('series renumber: preview, refusals, apply and confirm (#2572)', async ({ request }) => {
        expect(apiToken, 'The token test did not run, so this proves nothing').not.toBe('');

        const headers = { 'X-Joomla-Token': apiToken };
        const stamp = Date.now();
        const messageIds = [];
        let seriesId = 0;

        const missing = await request.post(`${API_SERIES}/2147483647/renumber`, { headers, data: { preview: true } });
        expect(missing.status(), await missing.text()).toBe(404);

        try {
            const seriesResponse = await request.post(API_SERIES, {
                headers,
                data: { series_text: `zz e2e renumber ${stamp}`, published: 1, language: '*', access: 1 },
            });
            expect(seriesResponse.status(), await seriesResponse.text()).toBe(200);
            seriesId = Number((await seriesResponse.json()).data?.id);
            expect(seriesId, 'POST series did not return an id').toBeGreaterThan(0);

            // Numbered out of step with their dates: by date they read 1, 2, 3.
            for (const [day, number] of [['04', 3], ['11', 1], ['18', 2]]) {
                const response = await request.post(API_SERMONS, {
                    headers,
                    data: {
                        studytitle: `zz e2e renumber ${stamp} ${day}`,
                        studydate: `2026-01-${day} 10:00:00`,
                        series_id: seriesId,
                        studynumber: number,
                        published: 1,
                        language: '*',
                        access: 1,
                    },
                });
                expect(response.status(), await response.text()).toBe(200);
                messageIds.push(Number((await response.json()).data?.id));
            }

            const url = `${API_SERIES}/${seriesId}/renumber`;
            const renumber = (data) => request.post(url, { headers, data });
            const numbers = (body) => Object.fromEntries(
                (body.data?.attributes?.messages ?? []).map((row) => [row.id, [row.old, row.new]]),
            );
            const [first, second, third] = messageIds;

            const anonymous = await request.post(url, { data: { preview: true } });
            expect(anonymous.status(), 'The renumber route must need a token').toBe(401);

            const bare = await request.post(url, { headers });
            expect(bare.status(), 'A POST with no body must not renumber with the defaults').toBe(400);

            const misspelled = await renumber({ preveiw: true });
            expect(misspelled.status(), await misspelled.text()).toBe(400);

            const previewResponse = await renumber({ preview: true });
            const previewText = await previewResponse.text();
            expect(previewResponse.status(), previewText).toBe(200);
            expect(previewText, 'An untranslated language key reached the response').not.toMatch(/JBS_/);

            const preview = JSON.parse(previewText);
            const planned = preview.data?.attributes ?? {};
            expect(planned).toMatchObject({ preview: true, changes: 3, renumbered: 0 });
            expect(planned.fingerprint).toMatch(/^[0-9a-f]{64}$/);
            expect(numbers(preview)).toEqual({ [first]: ['3', '1'], [second]: ['1', '2'], [third]: ['2', '3'] });

            const previewedAgain = await (await renumber({ preview: true })).json();
            expect(previewedAgain.data?.attributes?.fingerprint, 'A preview must write nothing').toBe(planned.fingerprint);

            const stale = await renumber({ fingerprint: '0'.repeat(64) });
            expect(stale.status(), await stale.text()).toBe(409);

            const applied = await renumber({ fingerprint: planned.fingerprint });
            const appliedText = await applied.text();
            expect(applied.status(), appliedText).toBe(200);
            expect(JSON.parse(appliedText).data?.attributes).toMatchObject({ preview: false, renumbered: 3 });

            // Read back through a fresh preview: the numbers now follow the dates.
            const after = await (await renumber({ preview: true })).json();
            expect(after.data?.attributes?.changes).toBe(0);
            expect(numbers(after)).toEqual({ [first]: ['1', '1'], [second]: ['2', '2'], [third]: ['3', '3'] });

            const repeated = await renumber({});
            expect(repeated.status(), 'Applying again with no fingerprint').toBe(200);
            expect((await repeated.json()).data?.attributes?.renumbered).toBe(0);
        } finally {
            // Trash, then delete. A successful delete's 204 can carry a body a
            // strict client fails to parse (#2167), so its outcome is ignored.
            for (const id of messageIds) {
                await request.patch(`${API_SERMONS}/${id}`, { headers, data: { published: '-2' } }).catch(() => {});
                await request.delete(`${API_SERMONS}/${id}`, { headers }).catch(() => {});
            }

            if (seriesId > 0) {
                await request.patch(`${API_SERIES}/${seriesId}`, { headers, data: { published: '-2' } }).catch(() => {});
                await request.delete(`${API_SERIES}/${seriesId}`, { headers }).catch(() => {});
            }
        }
    });

    test('the fixture server is removed', async ({ page }) => {
        const find = encodeURIComponent(FIXTURE_SERVER);

        // A form POST (trash, delete) navigates on its own, and a goto fired into that in-flight
        // navigation aborts, so each goto is retried until it settles.
        const gotoList = async (published) => {
            for (let attempt = 0; attempt < 3; attempt++) {
                try {
                    await page.goto(`${SERVER_LIST}&filter[published]=${published}&filter[search]=${find}`, { waitUntil: 'domcontentloaded' });

                    return;
                } catch (error) {
                    if (attempt === 2) {
                        throw error;
                    }

                    await page.waitForTimeout(500);
                }
            }
        };

        await gotoList('');
        await page.locator('tbody tr', { hasText: FIXTURE_SERVER }).locator('input[name="cid[]"]').check();
        await page.evaluate(() => Joomla.submitform('cwmservers.trash', document.getElementById('adminForm')));
        await page.waitForLoadState('networkidle');

        await gotoList('-2');
        await page.locator('tbody tr', { hasText: FIXTURE_SERVER }).locator('input[name="cid[]"]').check();
        page.once('dialog', (dialog) => dialog.accept());
        await page.evaluate(() => Joomla.submitform('cwmservers.delete', document.getElementById('adminForm')));
        await page.waitForLoadState('networkidle');

        await gotoList('-2');
        await expect(
            page.locator('tbody tr', { hasText: FIXTURE_SERVER }),
            'the fixture server must not outlive the suite',
        ).toHaveCount(0);
    });
});
