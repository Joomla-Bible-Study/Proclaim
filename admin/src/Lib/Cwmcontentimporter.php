<?php

/**
 * Part of Proclaim Package
 *
 * @package    Proclaim.Admin
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 * */

namespace CWM\Component\Proclaim\Administrator\Lib;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;

// phpcs:enable PSR1.Files.SideEffects

use CWM\Component\Proclaim\Administrator\Addons\CWMAddon;
use CWM\Component\Proclaim\Administrator\Helper\CwmmediaCredit;
use CWM\Component\Proclaim\Administrator\Helper\CwmstudytopicHelper;
use CWM\Component\Proclaim\Administrator\Helper\Cwmthumbnail;
use CWM\Component\Proclaim\Administrator\Model\CwmmediafileModel;
use Joomla\CMS\Factory;
use Joomla\CMS\MVC\Factory\MVCFactoryInterface;
use Joomla\CMS\MVC\Model\AdminModel;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;

/**
 * Additive, tracked import of structured content.
 *
 * Reads a JSON payload — never SQL — and inserts through the same
 * `AdminModel::save()` path the admin UI uses, so validation, junction
 * tables (teachers/scriptures) and `#__assets` all stay consistent without
 * hand-rolled insert logic. Every row and file created is recorded in the
 * import-set manifest ({@see Cwmimportmanifest}) as it is created, so
 * a later import can be found again and cleanly removed.
 *
 * Deliberately narrow: only the sections in {@see ALLOWED_SECTIONS} are
 * recognised, and `#__bsms_templatecode` is not one of them. Template code
 * is PHP that Proclaim writes into the site and the front end executes —
 * demo content has no reason to carry it, and refusing the
 * section outright removes that surface rather than depending on
 * validation to catch a bad payload.
 *
 * What "clean refusal" actually means here, precisely: every predictable
 * problem with the payload itself (bad shape, an unresolved reference, a
 * name collision, a bad file path) is checked in one pre-flight pass before
 * anything is created, so a bad *payload* is refused as a whole. What it
 * does not mean is a transaction — content plugins fire on every save
 * (Smart Search reindexing, schemaorg, the action log), and this project has
 * learned the hard way that a wrapping DB transaction does not reliably
 * survive that. So an *unpredictable* failure (a plugin throwing, a DB error
 * mid-run) can still leave a partially-created set behind — but every row
 * created before the failure is guaranteed to be in the manifest under this
 * tag (see the try/catch in each `import*()` method), so the tag stays a
 * complete, accurate description of what exists and a manifest-driven
 * remover can always clear it.
 *
 * @package  Proclaim.Admin
 * @since    __DEPLOY_VERSION__
 */
class Cwmcontentimporter
{
    /**
     * The only top-level payload keys this importer understands. Anything
     * else is refused rather than silently ignored or blindly trusted.
     *
     * @var string[]
     * @since  __DEPLOY_VERSION__
     */
    private const array ALLOWED_SECTIONS = ['servers', 'teachers', 'series', 'locations', 'messages', 'mediafiles', 'files'];

    /**
     * The only `#__bsms_servers.type` a `servers[]` entry may create.
     *
     * An import brings its own servers and never attaches media to one the
     * site already has. Both types here are inert on save and on removal:
     * neither overrides `CWMAddon::deleteFile()`, a no-op, so removing the
     * import never reaches the `unlink()` `CWMAddonLocal` can do; YouTube's
     * `detectMetadata()` stops at `needsDetection()` (see
     * `MEDIA_PARAM_ALLOWLIST`), and Direct's detects nothing. A server is
     * created with no params, so it carries no API key, token or path.
     *
     * @var string[]
     * @since  __DEPLOY_VERSION__
     */
    private const array ALLOWED_SERVER_TYPES = ['youtube', 'direct'];

    /**
     * The keys a `servers[]` entry may have. Anything else, `params` above
     * all, is refused.
     *
     * @var string[]
     * @since  __DEPLOY_VERSION__
     */
    private const array SERVER_KEYS = ['id', 'server_name', 'type'];

    /**
     * `mediafiles[].params` keys this importer will forward to
     * `CwmmediafileModel::save()`. Positive allowlist, not a denylist — a key
     * this list omits is refused outright by {@see validateMediaParams()},
     * not merely dropped, so a payload cannot reach anything the
     * list-writer did not explicitly consider. In particular
     * `create_live_broadcast` and every `live_*` key are absent on purpose:
     * {@see CwmmediafileModel::save()} treats those as a live command to call
     * a real platform API and create a real broadcast, which demo/import
     * content must never trigger.
     *
     * @var string[]
     * @since  __DEPLOY_VERSION__
     */
    private const array MEDIA_PARAM_ALLOWLIST = [
        'filename', 'size', 'mime_type', 'media_hours', 'media_minutes', 'media_seconds',
        'link_type', 'player', 'popup', 'media_image', 'mediacode', 'playerwidth', 'playerheight',
        'autostart', 'special', 'credit', 'credit_url',
    ];

    /**
     * Extensions a `files` entry's destination may use. No `.php`, no
     * executables — this is a filesystem write from data that arrived over
     * the network (or, for now, from a local fixture).
     *
     * @var string[]
     * @since  __DEPLOY_VERSION__
     */
    private const array IMAGE_EXTENSIONS = ['jpg', 'jpeg', 'png', 'webp', 'gif'];

    /**
     * The columns a saved record keeps its image and thumbnail in, by table.
     * Their files are recorded in the manifest after each save, so removing
     * the import deletes them.
     *
     * @var array<string, string[]>
     * @since  __DEPLOY_VERSION__
     */
    private const array IMAGE_COLUMNS = [
        '#__bsms_teachers' => ['image', 'teacher_image', 'teacher_thumbnail'],
        '#__bsms_series'   => ['image', 'series_thumbnail'],
        '#__bsms_studies'  => ['image', 'thumbnailm'],
    ];

    /**
     * Every alias this importer creates must already look like one —
     * lowercase, hyphen-separated segments. Required (not derived via
     * `ApplicationHelper::stringURLSafe()`) for two reasons: it gives the
     * orphan-row lookup in {@see recordIfOrphaned()} a stable, unambiguous
     * key, and `stringURLSafe()` transliterates through
     * `Factory::getLanguage()`, which needs a fully-booted application this
     * class is written to run without.
     *
     * @since  __DEPLOY_VERSION__
     */
    private const string ALIAS_PATTERN = '/^[a-z0-9]+(?:-[a-z0-9]+)*$/';

    /**
     * Matches the `import_tag` column's `VARCHAR(64)`.
     *
     * @since  __DEPLOY_VERSION__
     */
    private const string TAG_PATTERN = '/^[a-z0-9][a-z0-9._-]{0,63}$/';

    /**
     * Overrides `bootComponent('com_proclaim')->getMVCFactory()`. Exists so
     * tests can hand in a factory wired from the real service provider —
     * `Factory::getApplication()->bootComponent()` falls back to a
     * `LegacyComponent` outside a real Joomla site (JPATH_ROOT not pointing
     * at one, as in this repository's own PHPUnit harness), and that stub
     * cannot resolve namespaced models.
     *
     * @since  __DEPLOY_VERSION__
     */
    private ?MVCFactoryInterface $factory;

    /**
     * @param   ?MVCFactoryInterface  $factory  See {@see $factory}. Null uses the real component in production.
     *
     * @since  __DEPLOY_VERSION__
     */
    public function __construct(?MVCFactoryInterface $factory = null)
    {
        $this->factory = $factory;
    }

    /**
     * Import a tagged content set.
     *
     * @param   string  $tag        Identifies this import, e.g. `demo-v1`. Refused if already used.
     * @param   array   $payload    Decoded JSON: `servers`, `teachers`, `series`, `locations`, `messages`,
     *                              `mediafiles`, `files` — see ALLOWED_SECTIONS.
     * @param   string  $sourceDir  Directory the payload's `files[].source` paths are relative to.
     *
     * @return  array{servers: int, teachers: int, series: int, locations: int, messages: int, mediafiles: int, files: int}
     *          Counts of what was created.
     *
     * @since  __DEPLOY_VERSION__
     */
    public function import(string $tag, array $payload, string $sourceDir): array
    {
        if (preg_match(self::TAG_PATTERN, $tag) !== 1) {
            throw new \InvalidArgumentException(\sprintf(
                'Import tag "%s" must match %s.',
                $tag,
                self::TAG_PATTERN
            ));
        }

        if (Cwmimportmanifest::exists($tag)) {
            throw new \RuntimeException(\sprintf(
                'An import tagged "%s" already exists; refusing to run it again.',
                $tag
            ));
        }

        $plan = $this->validate($payload, $sourceDir);

        $summary = [
            'servers'    => 0,
            'teachers'   => 0,
            'series'     => 0,
            'locations'  => 0,
            'messages'   => 0,
            'mediafiles' => 0,
            'files'      => 0,
        ];

        // Source-id => newly assigned target id. Every foreign key below is
        // resolved through this map, never trusted as a target-site id
        // directly — a fixture's ids are only meaningful within itself.
        // validate() already confirmed every reference resolves, so a
        // lookup miss here would be this importer's own bug, not bad input.
        $serverIds   = [];
        $teacherIds  = [];
        $serieIds    = [];
        $locationIds = [];
        $messageIds  = [];

        // Files first: a record's image is copied into its own folder when it
        // is saved, so the file has to be in place by then.
        foreach ($plan['files'] as $file) {
            $this->importFile($tag, $file, $summary);
        }

        foreach ($payload['servers'] ?? [] as $server) {
            $serverIds[(int) $server['id']] = $this->importServer($tag, $server, $summary);
        }

        foreach ($payload['teachers'] ?? [] as $teacher) {
            $teacherIds[(int) $teacher['id']] = $this->importTeacher($tag, $teacher, $summary);
        }

        foreach ($payload['series'] ?? [] as $serie) {
            $teacherId = !empty($serie['teacher_id']) ? $teacherIds[(int) $serie['teacher_id']] : 0;

            $serieIds[(int) $serie['id']] = $this->importSerie($tag, $serie, $teacherId, $summary);
        }

        foreach ($payload['locations'] ?? [] as $location) {
            $locationIds[(int) $location['id']] = $this->importLocation($tag, $location, $summary);
        }

        foreach ($payload['messages'] ?? [] as $message) {
            $messageIds[(int) $message['id']] = $this->importMessage(
                $tag,
                $message,
                $teacherIds,
                $serieIds,
                $locationIds,
                $plan['topics'],
                $summary
            );
        }

        // Ids this run has itself recorded in the manifest so far — passed by
        // reference into importMediaFile() so a failed save's orphan-recovery
        // query (see recordOrphanedMediaFiles()) can tell "the row this call
        // just orphaned" from "a sibling media file on the same study an
        // earlier, successful call in this loop already recorded".
        $recordedMediaFileIds = [];

        foreach ($payload['mediafiles'] ?? [] as $mediafile) {
            $this->importMediaFile($tag, $mediafile, $messageIds, $serverIds, $recordedMediaFileIds, $summary);
        }

        return $summary;
    }

    /**
     * Check the whole payload before anything is created.
     *
     * @param   array   $payload    See {@see import()}.
     * @param   string  $sourceDir  See {@see import()}.
     *
     * @return  array{topics: array<string, int>, files: list<array{source: string, dest: string}>}
     *          Work already done during validation, reused instead of repeated during import.
     *
     * @since  __DEPLOY_VERSION__
     */
    private function validate(array $payload, string $sourceDir): array
    {
        $unknown = array_diff(array_keys($payload), self::ALLOWED_SECTIONS);

        if ($unknown !== []) {
            throw new \RuntimeException(
                'Unrecognised import section(s): ' . implode(', ', $unknown)
                . '. Refusing rather than importing content this importer does not explicitly understand.'
            );
        }

        $this->validateShape($payload);

        $serverIds  = $this->validateServers($payload['servers'] ?? []);
        $teacherIds = $this->validateEntries($payload['teachers'] ?? [], '#__bsms_teachers', 'teachername', 'teachers');
        $serieIds   = $this->validateEntries($payload['series'] ?? [], '#__bsms_series', 'series_text', 'series');

        foreach ($payload['series'] ?? [] as $i => $serie) {
            if (!empty($serie['teacher_id']) && !isset($teacherIds[(int) $serie['teacher_id']])) {
                throw new \RuntimeException(\sprintf(
                    'series[%d].teacher_id %s does not match any teachers[].id.',
                    $i,
                    $serie['teacher_id']
                ));
            }
        }

        $locationIds = $this->validateLocations($payload['locations'] ?? []);

        $messageIds = $this->validateEntries($payload['messages'] ?? [], '#__bsms_studies', 'studytitle', 'messages');

        $topicMap = [];

        foreach ($payload['messages'] ?? [] as $i => $message) {
            $seriesId = (int) ($message['series_id'] ?? 0);

            if ($seriesId > 0 && !isset($serieIds[$seriesId])) {
                throw new \RuntimeException(\sprintf(
                    'messages[%d].series_id %d does not match any series[].id.',
                    $i,
                    $seriesId
                ));
            }

            $locationId = (int) ($message['location_id'] ?? 0);

            if ($locationId > 0 && !isset($locationIds[$locationId])) {
                throw new \RuntimeException(\sprintf(
                    'messages[%d].location_id %d does not match any locations[].id.',
                    $i,
                    $locationId
                ));
            }

            foreach ((array) ($message['teacher_ids'] ?? []) as $teacherId) {
                if (!isset($teacherIds[(int) $teacherId])) {
                    throw new \RuntimeException(\sprintf(
                        'messages[%d].teacher_ids references unknown teacher id %s.',
                        $i,
                        $teacherId
                    ));
                }
            }

            // Demo content references topics already in use, it does not
            // mint new ones. Built once here and reused by importMessage()
            // rather than re-queried, so a topic resolved during validation
            // cannot vanish by the time it's needed (see recordIfOrphaned()
            // for how the rest of this class treats that kind of gap).
            foreach ((array) ($message['topics'] ?? []) as $topicText) {
                $topicText = (string) $topicText;

                if (!isset($topicMap[$topicText])) {
                    $topicId = CwmstudytopicHelper::findTopicIdByText($topicText);

                    if ($topicId === 0) {
                        throw new \RuntimeException(\sprintf(
                            'messages[%d] references topic "%s", which does not exist on this site.',
                            $i,
                            $topicText
                        ));
                    }

                    $topicMap[$topicText] = $topicId;
                }
            }
        }

        $this->validateMediaFiles($payload['mediafiles'] ?? [], $messageIds, $serverIds);

        $files = $this->validateFiles($payload['files'] ?? [], $sourceDir);

        $this->validateImages($payload);

        return ['topics' => $topicMap, 'files' => $files];
    }

    /**
     * A teacher's, series' or message's `image`, when given, must be the
     * `dest` of one of the payload's own `files[]`: the only images an import
     * may point a record at are the ones it places itself.
     *
     * @param   array  $payload  See {@see import()}.
     *
     * @return  void
     *
     * @since  __DEPLOY_VERSION__
     */
    private function validateImages(array $payload): void
    {
        $dests = [];

        foreach ($payload['files'] ?? [] as $file) {
            $dests[(string) ($file['dest'] ?? '')] = true;
        }

        foreach (['teachers', 'series', 'messages'] as $section) {
            foreach ($payload[$section] ?? [] as $i => $entry) {
                if (!\array_key_exists('image', $entry) || $entry['image'] === '' || $entry['image'] === null) {
                    continue;
                }

                if (!\is_string($entry['image']) || !isset($dests[$entry['image']])) {
                    throw new \RuntimeException(\sprintf(
                        '%s[%d].image must be the dest of one of this payload\'s files[].',
                        $section,
                        $i
                    ));
                }
            }
        }
    }

    /**
     * Structural checks that have nothing to do with what the ids reference —
     * every section is a list of arrays, and every field this importer
     * iterates over is the type it's about to be used as. Catching this here
     * turns a malformed payload into one clean refusal instead of a
     * TypeError escaping from inside the create loop after earlier entries
     * already exist.
     *
     * @param   array  $payload  See {@see import()}.
     *
     * @return  void
     *
     * @since  __DEPLOY_VERSION__
     */
    private function validateShape(array $payload): void
    {
        foreach (self::ALLOWED_SECTIONS as $section) {
            if (!isset($payload[$section])) {
                continue;
            }

            if (!array_is_list($payload[$section])) {
                throw new \RuntimeException(\sprintf('"%s" must be a list.', $section));
            }

            foreach ($payload[$section] as $i => $entry) {
                if (!\is_array($entry)) {
                    throw new \RuntimeException(\sprintf('%s[%d] must be an object.', $section, $i));
                }
            }
        }

        foreach ($payload['series'] ?? [] as $i => $serie) {
            if (isset($serie['teacher_id']) && !\is_int($serie['teacher_id'])) {
                throw new \RuntimeException(\sprintf('series[%d].teacher_id must be an integer.', $i));
            }
        }

        foreach ($payload['messages'] ?? [] as $i => $message) {
            if (isset($message['series_id']) && !\is_int($message['series_id'])) {
                throw new \RuntimeException(\sprintf('messages[%d].series_id must be an integer.', $i));
            }

            if (isset($message['location_id']) && !\is_int($message['location_id'])) {
                throw new \RuntimeException(\sprintf('messages[%d].location_id must be an integer.', $i));
            }

            foreach (['teacher_ids', 'topics', 'scriptures'] as $listField) {
                if (isset($message[$listField]) && !array_is_list($message[$listField])) {
                    throw new \RuntimeException(\sprintf('messages[%d].%s must be a list.', $i, $listField));
                }
            }
        }

        foreach ($payload['mediafiles'] ?? [] as $i => $mediafile) {
            if (!isset($mediafile['study_id']) || !\is_int($mediafile['study_id'])) {
                throw new \RuntimeException(\sprintf('mediafiles[%d].study_id must be an integer.', $i));
            }

            if (!isset($mediafile['server_id']) || !\is_int($mediafile['server_id'])) {
                throw new \RuntimeException(\sprintf('mediafiles[%d].server_id must be an integer.', $i));
            }

            if (!isset($mediafile['params']) || !\is_array($mediafile['params'])) {
                throw new \RuntimeException(\sprintf('mediafiles[%d].params must be an object.', $i));
            }

            if (isset($mediafile['podcast_id'])) {
                if (!array_is_list($mediafile['podcast_id'])) {
                    throw new \RuntimeException(\sprintf('mediafiles[%d].podcast_id must be a list.', $i));
                }

                foreach ($mediafile['podcast_id'] as $podcastId) {
                    if (!\is_int($podcastId)) {
                        throw new \RuntimeException(\sprintf('mediafiles[%d].podcast_id entries must be integers.', $i));
                    }
                }
            }
        }
    }

    /**
     * Every entry has a positive, unique `id`; a required, non-empty title
     * field that does not collide with an existing row's; and a valid,
     * unique alias that does not collide with an existing row's.
     *
     * Both the title and the alias are checked, not just one — they are
     * two different constraints. `alias` is a real `UNIQUE` column on
     * `#__bsms_teachers` (not on series/studies, but checked uniformly
     * here anyway, since a collision there is still a collision); the
     * title-field check exists because the model's own validation refuses
     * a duplicate *name* independently of the alias (live-tested: an
     * import failed on "A teacher named ... already exists" with a
     * colliding name and a distinct alias).
     *
     * @param   array   $entries  `teachers[]`, `series[]`, or `messages[]`.
     * @param   string  $table    `#__`-prefixed table the entries will be created in.
     * @param   string  $titleKey The required non-empty field (`teachername` / `series_text` / `studytitle`).
     * @param   string  $section  Section name, for error messages.
     *
     * @return  array<int, true>  The valid source ids seen, as lookup keys.
     *
     * @since  __DEPLOY_VERSION__
     */
    private function validateEntries(array $entries, string $table, string $titleKey, string $section): array
    {
        $db = $this->db();

        $seenIds     = [];
        $seenTitles  = [];
        $seenAliases = [];

        foreach ($entries as $i => $entry) {
            $id = $entry['id'] ?? null;

            if (!\is_int($id) || $id <= 0) {
                throw new \RuntimeException(\sprintf('%s[%d] is missing a positive integer id.', $section, $i));
            }

            if (isset($seenIds[$id])) {
                throw new \RuntimeException(\sprintf('%s[%d] reuses source id %d.', $section, $i, $id));
            }

            $seenIds[$id] = true;

            $title = trim((string) ($entry[$titleKey] ?? ''));

            if ($title === '') {
                throw new \RuntimeException(\sprintf('%s[%d] is missing %s.', $section, $i, $titleKey));
            }

            if (isset($seenTitles[$title])) {
                throw new \RuntimeException(\sprintf('%s[%d] reuses %s "%s".', $section, $i, $titleKey, $title));
            }

            $seenTitles[$title] = true;

            $alias = (string) ($entry['alias'] ?? '');

            if (preg_match(self::ALIAS_PATTERN, $alias) !== 1) {
                throw new \RuntimeException(\sprintf(
                    '%s[%d].alias "%s" must match %s.',
                    $section,
                    $i,
                    $alias,
                    self::ALIAS_PATTERN
                ));
            }

            if (isset($seenAliases[$alias])) {
                throw new \RuntimeException(\sprintf('%s[%d] reuses alias "%s".', $section, $i, $alias));
            }

            $seenAliases[$alias] = true;

            $titleCollision = (int) $db->setQuery(
                $db->createQuery()
                    ->select('COUNT(*)')
                    ->from($db->quoteName($table))
                    ->where($db->quoteName($titleKey) . ' = :title')
                    ->bind(':title', $title, ParameterType::STRING)
            )->loadResult() > 0;

            if ($titleCollision) {
                throw new CwmimportConflictException(
                    \sprintf('%s[%d] "%s" already exists on this site.', $section, $i, $title),
                    $section,
                    'title',
                    $title
                );
            }

            $aliasCollision = (int) $db->setQuery(
                $db->createQuery()
                    ->select('COUNT(*)')
                    ->from($db->quoteName($table))
                    ->where($db->quoteName('alias') . ' = :alias')
                    ->bind(':alias', $alias, ParameterType::STRING)
            )->loadResult() > 0;

            if ($aliasCollision) {
                throw new CwmimportConflictException(
                    \sprintf('%s[%d] alias "%s" already exists on this site.', $section, $i, $alias),
                    $section,
                    'alias',
                    $alias
                );
            }
        }

        return $seenIds;
    }

    /**
     * Every `locations[]` entry has a positive, unique `id` and a required,
     * non-empty `location_text` that does not collide with an existing row's.
     *
     * `#__bsms_locations` has no `alias` column, so this cannot reuse
     * {@see validateEntries()} — there is nothing to check an alias against.
     * The collision checks that remain (payload-internal uniqueness, and no
     * collision with an existing row) are exactly what makes
     * `location_text` usable as {@see saveAndRecover()}'s lookup key later,
     * the same guarantee an alias gives every other entity here.
     *
     * @param   array  $locations  The payload's `locations` section.
     *
     * @return  array<int, true>  The valid source ids seen, as lookup keys.
     *
     * @since  __DEPLOY_VERSION__
     */
    private function validateLocations(array $locations): array
    {
        $db = $this->db();

        $seenIds   = [];
        $seenTexts = [];

        foreach ($locations as $i => $location) {
            $id = $location['id'] ?? null;

            if (!\is_int($id) || $id <= 0) {
                throw new \RuntimeException(\sprintf('locations[%d] is missing a positive integer id.', $i));
            }

            if (isset($seenIds[$id])) {
                throw new \RuntimeException(\sprintf('locations[%d] reuses source id %d.', $i, $id));
            }

            $seenIds[$id] = true;

            $locationText = trim((string) ($location['location_text'] ?? ''));

            if ($locationText === '') {
                throw new \RuntimeException(\sprintf('locations[%d] is missing location_text.', $i));
            }

            if (isset($seenTexts[$locationText])) {
                throw new \RuntimeException(\sprintf('locations[%d] reuses location_text "%s".', $i, $locationText));
            }

            $seenTexts[$locationText] = true;

            $collision = (int) $db->setQuery(
                $db->createQuery()
                    ->select('COUNT(*)')
                    ->from($db->quoteName('#__bsms_locations'))
                    ->where($db->quoteName('location_text') . ' = :text')
                    ->bind(':text', $locationText, ParameterType::STRING)
            )->loadResult() > 0;

            if ($collision) {
                throw new CwmimportConflictException(
                    \sprintf('locations[%d] "%s" already exists on this site.', $i, $locationText),
                    'locations',
                    'title',
                    $locationText
                );
            }
        }

        return $seenIds;
    }

    /**
     * Every `servers[]` entry: a positive, unique `id`; a plain-text name no
     * other server here or on the site has; a type from
     * {@see ALLOWED_SERVER_TYPES}; and nothing else.
     *
     * @param   array  $servers  The payload's `servers` section.
     *
     * @return  array<int, true>  The valid source ids seen, as lookup keys.
     *
     * @since  __DEPLOY_VERSION__
     */
    private function validateServers(array $servers): array
    {
        $db = $this->db();

        $seenIds   = [];
        $seenNames = [];

        foreach ($servers as $i => $server) {
            $unknown = array_diff(array_keys($server), self::SERVER_KEYS);

            if ($unknown !== []) {
                throw new \RuntimeException(\sprintf(
                    'servers[%d] has unrecognised key(s): %s. A server is created with no params.',
                    $i,
                    implode(', ', $unknown)
                ));
            }

            $id = $server['id'] ?? null;

            if (!\is_int($id) || $id <= 0) {
                throw new \RuntimeException(\sprintf('servers[%d] is missing a positive integer id.', $i));
            }

            if (isset($seenIds[$id])) {
                throw new \RuntimeException(\sprintf('servers[%d] reuses source id %d.', $i, $id));
            }

            $seenIds[$id] = true;

            $name = $server['server_name'] ?? null;

            // The server model refuses markup and script-like names, and the
            // column holds 250 characters.
            if (!\is_string($name) || $name === '' || CwmmediaCredit::cleanText($name) !== $name
                || mb_strlen($name) > 250 || preg_match('/javascript:|on\w+\s*=/i', $name) === 1
            ) {
                throw new \RuntimeException(\sprintf(
                    'servers[%d].server_name must be non-empty plain text of at most 250 characters.',
                    $i
                ));
            }

            if (isset($seenNames[$name])) {
                throw new \RuntimeException(\sprintf('servers[%d] reuses server_name "%s".', $i, $name));
            }

            $seenNames[$name] = true;

            if (!\in_array($server['type'] ?? null, self::ALLOWED_SERVER_TYPES, true)) {
                throw new \RuntimeException(\sprintf(
                    'servers[%d].type must be one of: %s.',
                    $i,
                    implode(', ', self::ALLOWED_SERVER_TYPES)
                ));
            }

            $collision = (int) $db->setQuery(
                $db->createQuery()
                    ->select('COUNT(*)')
                    ->from($db->quoteName('#__bsms_servers'))
                    ->where($db->quoteName('server_name') . ' = :name')
                    ->bind(':name', $name, ParameterType::STRING)
            )->loadResult() > 0;

            if ($collision) {
                throw new CwmimportConflictException(
                    \sprintf('servers[%d] "%s" already exists on this site.', $i, $name),
                    'servers',
                    'title',
                    $name
                );
            }
        }

        return $seenIds;
    }

    /**
     * Validate every `mediafiles[]` entry.
     *
     * `#__bsms_mediafiles` has no `alias` column, so this cannot reuse
     * {@see validateEntries()} — there is nothing to check for a title/alias
     * collision against. `study_id` and `server_id` are payload-internal
     * references, resolved through `$messageIds` and `$serverIds`: a media
     * file is only ever attached to a server the same import creates. Only
     * `podcast_id` names rows that must already exist on *this* site, since
     * the seeded podcast is configuration this importer does not create.
     *
     * @param   array              $mediafiles  The payload's `mediafiles` section.
     * @param   array<int, true>   $messageIds  Valid source message ids, from {@see validateEntries()}.
     * @param   array<int, true>   $serverIds   Valid source server ids, from {@see validateServers()}.
     *
     * @return  void
     *
     * @since  __DEPLOY_VERSION__
     */
    private function validateMediaFiles(array $mediafiles, array $messageIds, array $serverIds): void
    {
        $db = $this->db();

        foreach ($mediafiles as $i => $mediafile) {
            $studyId = (int) $mediafile['study_id'];

            if (!isset($messageIds[$studyId])) {
                throw new \RuntimeException(\sprintf(
                    'mediafiles[%d].study_id %d does not match any messages[].id.',
                    $i,
                    $studyId
                ));
            }

            if (!isset($serverIds[$mediafile['server_id']])) {
                throw new \RuntimeException(\sprintf(
                    'mediafiles[%d].server_id %d does not match any servers[].id.',
                    $i,
                    $mediafile['server_id']
                ));
            }

            foreach ((array) ($mediafile['podcast_id'] ?? []) as $podcastId) {
                $podcastId = (int) $podcastId;

                $exists = (int) $db->setQuery(
                    $db->createQuery()
                        ->select('COUNT(*)')
                        ->from($db->quoteName('#__bsms_podcast'))
                        ->where($db->quoteName('id') . ' = :podcastId')
                        ->bind(':podcastId', $podcastId, ParameterType::INTEGER)
                )->loadResult() > 0;

                if (!$exists) {
                    throw new \RuntimeException(\sprintf(
                        'mediafiles[%d].podcast_id references podcast #%d, which does not exist on this site.',
                        $i,
                        $podcastId
                    ));
                }
            }

            $this->validateMediaParams((array) $mediafile['params'], $i);
        }
    }

    /**
     * Every `mediafiles[].params` this importer will accept must already
     * satisfy {@see CWMAddon::needsDetection()}'s all-false condition — a
     * non-empty `filename`, `size` of at least 1000, a non-empty `mime_type`,
     * and at least one non-zero duration component. Confirmed live (see the
     * PR) that pre-populating these short-circuits `detectRemoteMetadata()`
     * before any network call, which matters because `CwmmediafileModel`
     * unconditionally runs detection for a new record — an import must never
     * make an outbound HTTP call for content nobody asked it to fetch.
     *
     * Also refuses `create_live_broadcast` and any `live_*` key outright,
     * rather than relying on the model's own gates (opted-in, empty id,
     * addon support, direct stream mode) to keep it inert — a payload should
     * not be able to get close to that trigger at all.
     *
     * @param   array  $params  One `mediafiles[].params` entry.
     * @param   int    $index   Its index in `mediafiles[]`, for the error message.
     *
     * @return  void
     *
     * @since  __DEPLOY_VERSION__
     */
    private function validateMediaParams(array $params, int $index): void
    {
        if (\array_key_exists('create_live_broadcast', $params)) {
            throw new \RuntimeException(\sprintf(
                'mediafiles[%d].params must not include "create_live_broadcast" —'
                . ' import never creates a live broadcast.',
                $index
            ));
        }

        foreach (array_keys($params) as $key) {
            if (\is_string($key) && str_starts_with($key, 'live_')) {
                throw new \RuntimeException(\sprintf(
                    'mediafiles[%d].params must not include "%s" — live-broadcast params are refused.',
                    $index,
                    $key
                ));
            }
        }

        // Refused, not merely dropped — an allowlisted key silently missing
        // is a payload bug that should surface as loudly as an unrecognised
        // section does (see this class's own docblock).
        $unknown = array_diff(array_keys($params), self::MEDIA_PARAM_ALLOWLIST);

        if ($unknown !== []) {
            throw new \RuntimeException(\sprintf(
                'mediafiles[%d].params has unrecognised key(s): %s.',
                $index,
                implode(', ', $unknown)
            ));
        }

        if (\array_key_exists('credit', $params)) {
            $credit = $params['credit'];

            if (!\is_string($credit) || $credit === '' || CwmmediaCredit::cleanText($credit) !== $credit) {
                throw new \RuntimeException(\sprintf(
                    'mediafiles[%d].params.credit must be non-empty plain text of at most %d characters,'
                    . ' with no markup, control characters, runs of whitespace or surrounding spaces.',
                    $index,
                    CwmmediaCredit::MAX_TEXT
                ));
            }
        }

        if (\array_key_exists('credit_url', $params)) {
            if (!\array_key_exists('credit', $params)) {
                throw new \RuntimeException(\sprintf(
                    'mediafiles[%d].params.credit_url needs a credit: the link is shown on the credit text.',
                    $index
                ));
            }

            if (!CwmmediaCredit::isValidUrl($params['credit_url'])) {
                throw new \RuntimeException(\sprintf(
                    'mediafiles[%d].params.credit_url must be an https URL with a host, of at most %d characters.',
                    $index,
                    CwmmediaCredit::MAX_URL
                ));
            }
        }

        if (trim((string) ($params['filename'] ?? '')) === '') {
            throw new \RuntimeException(\sprintf('mediafiles[%d].params.filename is required.', $index));
        }

        $size = $params['size'] ?? null;

        if (!\is_int($size) || $size < 1000) {
            throw new \RuntimeException(\sprintf(
                'mediafiles[%d].params.size must be an integer of at least 1000 — required so the save'
                . ' never triggers remote metadata detection (see CWMAddon::needsDetection()).',
                $index
            ));
        }

        if (trim((string) ($params['mime_type'] ?? '')) === '') {
            throw new \RuntimeException(\sprintf('mediafiles[%d].params.mime_type is required.', $index));
        }

        $hours   = (int) ($params['media_hours'] ?? 0);
        $minutes = (int) ($params['media_minutes'] ?? 0);
        $seconds = (int) ($params['media_seconds'] ?? 0);

        if ($hours === 0 && $minutes === 0 && $seconds === 0) {
            throw new \RuntimeException(\sprintf(
                'mediafiles[%d].params must set a non-zero media_hours, media_minutes or media_seconds —'
                . ' required for the same network-free reason as size/mime_type.',
                $index
            ));
        }
    }

    /**
     * Validate every `files[]` entry and resolve its paths, without writing
     * anything — the resolved pairs are reused by {@see importFile()} rather
     * than re-derived, so there is exactly one place either path is computed.
     *
     * @param   array   $files      The payload's `files` section.
     * @param   string  $sourceDir  Directory `source` paths are relative to.
     *
     * @return  list<array{source: string, dest: string}>  `source` is the real, resolved source path;
     *          `dest` is the real, resolved (but not-yet-existing) destination path.
     *
     * @since  __DEPLOY_VERSION__
     */
    private function validateFiles(array $files, string $sourceDir): array
    {
        if ($files === []) {
            return [];
        }

        $realSourceDir = realpath($sourceDir);

        if ($realSourceDir === false) {
            throw new \RuntimeException(\sprintf('Import source directory "%s" does not exist.', $sourceDir));
        }

        $resolved      = [];
        $seenDestPaths = [];

        foreach ($files as $i => $file) {
            $source = (string) ($file['source'] ?? '');
            $dest   = (string) ($file['dest'] ?? '');

            if ($source === '' || $dest === '') {
                throw new \RuntimeException(\sprintf('files[%d] is missing source or dest.', $i));
            }

            $destExtension = strtolower(pathinfo($dest, \PATHINFO_EXTENSION));

            if (!\in_array($destExtension, self::IMAGE_EXTENSIONS, true)) {
                throw new \RuntimeException(\sprintf('File "%s" has a disallowed extension.', $dest));
            }

            $realSource = realpath($realSourceDir . '/' . $source);

            if ($realSource === false || !str_starts_with($realSource, $realSourceDir . \DIRECTORY_SEPARATOR)) {
                throw new \RuntimeException(\sprintf(
                    'Import file source "%s" was not found in the import package.',
                    $source
                ));
            }

            $sourceExtension = strtolower(pathinfo($source, \PATHINFO_EXTENSION));

            if ($destExtension !== $sourceExtension) {
                throw new \RuntimeException(\sprintf(
                    'files[%d] destination extension ".%s" does not match source extension ".%s".',
                    $i,
                    $destExtension,
                    $sourceExtension
                ));
            }

            // Pure finfo/getimagesize — no application/language dependency,
            // so this is safe to run in a bare (test) harness too.
            $validation = Cwmthumbnail::validate($realSource);

            if (!$validation['valid']) {
                throw new \RuntimeException(\sprintf('files[%d] "%s": %s', $i, $source, $validation['error']));
            }

            $resolvedDest = Cwmthumbnail::resolveWithinAllowedPaths($dest);

            if ($resolvedDest === false) {
                throw new \RuntimeException(\sprintf(
                    'File destination "%s" is outside the allowed image paths.',
                    $dest
                ));
            }

            if (isset($seenDestPaths[$resolvedDest])) {
                throw new \RuntimeException(\sprintf('files[%d] dest "%s" is claimed by more than one entry.', $i, $dest));
            }

            $seenDestPaths[$resolvedDest] = true;

            if (is_file($resolvedDest)) {
                throw new CwmimportConflictException(
                    \sprintf('"%s" already exists; refusing to overwrite it.', $dest),
                    'files',
                    'dest',
                    $dest
                );
            }

            $resolved[] = ['source' => $realSource, 'dest' => $resolvedDest, 'manifestPath' => $dest];
        }

        return $resolved;
    }

    /**
     * Create one `servers[]` entry, with no params: no API key, token or path.
     *
     * Saved through `CwmserverModel`, like a server made in the admin. For a
     * YouTube server that save also makes sure the platform stats task exists;
     * the setup wizard schedules it anyway, and it skips a server with no key.
     *
     * @param   string  $tag      The import tag.
     * @param   array   $server   One `servers[]` entry.
     * @param   array   $summary  Running summary, updated in place.
     *
     * @return  int  The new server's id.
     *
     * @since  __DEPLOY_VERSION__
     */
    private function importServer(string $tag, array $server, array &$summary): int
    {
        $name = (string) $server['server_name'];

        $data = [
            'id'          => 0,
            'server_name' => $name,
            'type'        => (string) $server['type'],
            'published'   => 1,
            'access'      => 1,
            'location_id' => 0,
            'params'      => [],
            'media'       => [],
        ];

        $newId = $this->saveAndRecover('Cwmserver', $data, $tag, '#__bsms_servers', $name, 'server', 'server_name');

        $summary['servers']++;

        return $newId;
    }

    /**
     * @param   string   $tag      The import tag.
     * @param   array    $teacher  One `teachers[]` entry.
     * @param   array    $summary  Running summary, updated in place.
     *
     * @return  int  The new teacher's id.
     *
     * @since  __DEPLOY_VERSION__
     */
    private function importTeacher(string $tag, array $teacher, array &$summary): int
    {
        $alias = (string) $teacher['alias'];

        $data = [
            'id'          => 0,
            'teachername' => trim((string) $teacher['teachername']),
            'alias'       => $alias,
            'title'       => (string) ($teacher['title'] ?? ''),
            'information' => (string) ($teacher['information'] ?? ''),
            'phone'       => (string) ($teacher['phone'] ?? ''),
            'email'       => (string) ($teacher['email'] ?? ''),
            'website'     => (string) ($teacher['website'] ?? ''),
            'short'       => (string) ($teacher['short'] ?? ''),
            // One of this import's own files, placed by importFile(); the
            // model copies it into the teacher's folder and makes its thumbnail.
            'image'        => (string) ($teacher['image'] ?? ''),
            'published'    => (int) ($teacher['published'] ?? 1),
            'access'       => (int) ($teacher['access'] ?? 1),
            'language'     => '*',
            'contact'      => 0,
            'social_links' => '',
            // NOT NULL with no default (verified against a live schema, not
            // just install.mysql.utf8.sql — they've drifted).
            'address' => '',
        ];

        $newId = $this->saveAndRecover('Cwmteacher', $data, $tag, '#__bsms_teachers', $alias, 'teacher');
        $this->recordImages($tag, '#__bsms_teachers', $newId);

        $summary['teachers']++;

        return $newId;
    }

    /**
     * @param   string   $tag        The import tag.
     * @param   array    $serie      One `series[]` entry.
     * @param   int      $teacherId  The remapped id of the series' primary teacher, or 0.
     * @param   array    $summary    Running summary, updated in place.
     *
     * @return  int  The new series' id.
     *
     * @since  __DEPLOY_VERSION__
     */
    private function importSerie(string $tag, array $serie, int $teacherId, array &$summary): int
    {
        $alias = (string) $serie['alias'];

        $data = [
            'id'          => 0,
            'series_text' => trim((string) $serie['series_text']),
            'alias'       => $alias,
            'teacher'     => $teacherId,
            'description' => (string) ($serie['description'] ?? ''),
            'image'       => (string) ($serie['image'] ?? ''),
            'published'   => (int) ($serie['published'] ?? 1),
            'access'      => (int) ($serie['access'] ?? 1),
            'language'    => '*',
        ];

        $newId = $this->saveAndRecover('Cwmserie', $data, $tag, '#__bsms_series', $alias, 'series');
        $this->recordImages($tag, '#__bsms_series', $newId);

        $summary['series']++;

        return $newId;
    }

    /**
     * `#__bsms_locations` has no `alias` column, so `saveAndRecover()` is
     * called with `location_text` as the lookup key instead — unambiguous
     * because {@see validateLocations()} already confirmed it collides with
     * nothing on this table before any creation began, the same guarantee
     * `validateEntries()` gives every alias-keyed entity.
     *
     * Every column below with no schema default is set explicitly, mirroring
     * {@see \CWM\Component\Proclaim\Administrator\Model\CwmsetupwizardModel}'s
     * own raw-SQL location insert — the only other place in this codebase
     * that creates a location outside the admin form, and so the closest
     * thing to a verified-safe field list.
     *
     * @param   string  $tag       The import tag.
     * @param   array   $location  One `locations[]` entry.
     * @param   array   $summary   Running summary, updated in place.
     *
     * @return  int  The new location's id.
     *
     * @since  __DEPLOY_VERSION__
     */
    private function importLocation(string $tag, array $location, array &$summary): int
    {
        $locationText = trim((string) $location['location_text']);

        $data = [
            'id'            => 0,
            'location_text' => $locationText,
            'address'       => (string) ($location['address'] ?? ''),
            'suburb'        => (string) ($location['suburb'] ?? ''),
            'state'         => (string) ($location['state'] ?? ''),
            'country'       => (string) ($location['country'] ?? ''),
            'postcode'      => (string) ($location['postcode'] ?? ''),
            'telephone'     => (string) ($location['telephone'] ?? ''),
            'published'     => (int) ($location['published'] ?? 1),
            'access'        => (int) ($location['access'] ?? 1),
            'language'      => '*',
            'mobile'        => '',
            'webpage'       => '',
            'sortname1'     => '',
            'sortname2'     => '',
            'sortname3'     => '',
            'params'        => '',
            'metakey'       => '',
            'metadesc'      => '',
            'metadata'      => '',
            'xreference'    => '',
        ];

        $newId = $this->saveAndRecover(
            'Cwmlocation',
            $data,
            $tag,
            '#__bsms_locations',
            $locationText,
            'location',
            'location_text'
        );

        $summary['locations']++;

        return $newId;
    }

    /**
     * @param   string             $tag         The import tag.
     * @param   array              $message     One `messages[]` entry.
     * @param   int[]              $teacherIds  Source teacher id => new teacher id.
     * @param   int[]              $serieIds    Source series id => new series id.
     * @param   int[]              $locationIds Source location id => new location id.
     * @param   array<string, int> $topicMap    Topic text => id, built once by {@see validate()}.
     * @param   array              $summary     Running summary, updated in place.
     *
     * @return  int  The new message's id — collected by {@see import()} into `$messageIds` so
     *          {@see importMediaFile()} can resolve `mediafiles[].study_id` the same way every
     *          other cross-section reference in this class is resolved.
     *
     * @since  __DEPLOY_VERSION__
     */
    private function importMessage(
        string $tag,
        array $message,
        array $teacherIds,
        array $serieIds,
        array $locationIds,
        array $topicMap,
        array &$summary
    ): int {
        $alias    = (string) $message['alias'];
        $teachers = [];

        foreach ((array) ($message['teacher_ids'] ?? []) as $sourceTeacherId) {
            $teachers[] = ['teacher_id' => $teacherIds[(int) $sourceTeacherId]];
        }

        $sourceSerieId = (int) ($message['series_id'] ?? 0);
        $seriesId      = $sourceSerieId > 0 ? $serieIds[$sourceSerieId] : 0;

        $sourceLocationId = (int) ($message['location_id'] ?? 0);
        $locationId       = $sourceLocationId > 0 ? $locationIds[$sourceLocationId] : 0;

        $data = [
            'id'          => 0,
            'studytitle'  => trim((string) $message['studytitle']),
            'alias'       => $alias,
            'studydate'   => (string) ($message['studydate'] ?? Factory::getDate()->toSql()),
            'studyintro'  => (string) ($message['studyintro'] ?? ''),
            'studytext'   => (string) ($message['studytext'] ?? ''),
            'series_id'   => $seriesId,
            'location_id' => $locationId,
            'messagetype' => (string) ($message['messagetype'] ?? '1'),
            'published'   => (int) ($message['published'] ?? 1),
            'access'      => (int) ($message['access'] ?? 1),
            'language'    => '*',
            'image'       => (string) ($message['image'] ?? ''),
            // The column allows NULL and Table::bind() leaves it there when
            // omitted, but CwmsermonModel::getItem() unconditionally does
            // `(new Registry())->loadString($data->params)` on the site side,
            // which throws on null (a strict `string` parameter) — found by
            // rendering an imported study's detail page, which 500'd.
            'params' => '',
        ];

        // Each of these is only sent when the fixture actually provided it —
        // CwmmessageModel::save() treats "not submitted" (null/absent) and
        // "submitted empty" differently, replacing every existing row for
        // the study only when the key is present at all.
        if ($teachers !== []) {
            $data['teachers'] = $teachers;
        }

        if (!empty($message['scriptures'])) {
            $data['scriptures'] = $message['scriptures'];
        }

        if (!empty($message['topics'])) {
            $data['topics'] = array_map(
                static fn (string $text): int => $topicMap[$text],
                $message['topics']
            );
        }

        $newId = $this->saveAndRecover('Cwmmessage', $data, $tag, '#__bsms_studies', $alias, 'message');
        $this->recordImages($tag, '#__bsms_studies', $newId);

        $summary['messages']++;

        return $newId;
    }

    /**
     * Save through a model, recording the new row in the manifest — even on
     * failure, if the row exists anyway.
     *
     * `AdminModel::save()` runs `Table::store()` *before* dispatching
     * `onContentAfterSave`, and only catches `\Exception`, not every
     * `\Throwable`. So a save can write the row and then still report
     * failure (a plugin threw and save() returns false) or let an `Error`
     * escape entirely — either way, the ordinary "record after a successful
     * save" path below never runs, and the row would exist as an untracked
     * orphan a manifest-driven remover could never find. Guarding against
     * that here, rather than wrapping the whole import in a transaction, is
     * a deliberate choice — see this class's own docblock for why a
     * transaction does not actually protect against this class of failure.
     *
     * The lookup-by-key this relies on is unambiguous because
     * {@see validateEntries()} (or, for a table with no `alias` column,
     * {@see validateLocations()}) already confirmed the key collides with
     * nothing on this table before any creation began.
     *
     * @param   string  $modelName    Model name, e.g. `Cwmteacher`.
     * @param   array   $data         The data to save, with `id => 0` for a new row.
     * @param   string  $tag          The import tag.
     * @param   string  $table        `#__`-prefixed table the row belongs to.
     * @param   string  $key          The row's lookup key value, already validated unique.
     * @param   string  $entityLabel  Singular noun for the failure message (e.g. `teacher`).
     * @param   string  $keyColumn    Column the key is unique on. Defaults to `alias`;
     *                                pass e.g. `location_text` for a table with no alias column.
     *
     * @return  int  The new row's id.
     *
     * @since  __DEPLOY_VERSION__
     */
    private function saveAndRecover(
        string $modelName,
        array $data,
        string $tag,
        string $table,
        string $key,
        string $entityLabel,
        string $keyColumn = 'alias'
    ): int {
        $model = $this->model($modelName);

        try {
            $ok = $model->save($data);
        } catch (\Throwable $e) {
            $this->recordIfOrphaned($tag, $table, $key, $keyColumn);

            throw $e;
        }

        if (!$ok) {
            $error = $model->getError() ?: 'unknown error';

            $this->recordIfOrphaned($tag, $table, $key, $keyColumn);

            throw new \RuntimeException(\sprintf('Failed to import %s "%s": %s', $entityLabel, $key, $error));
        }

        $newId = (int) $model->getState($model->getName() . '.id');

        Cwmimportmanifest::recordRow($tag, $table, $newId);

        return $newId;
    }

    /**
     * @param   string  $tag        The import tag.
     * @param   string  $table      `#__`-prefixed table to check.
     * @param   string  $key        The key value to look up.
     * @param   string  $keyColumn  Column the key is unique on. Defaults to `alias`.
     *
     * @return  void
     *
     * @since  __DEPLOY_VERSION__
     */
    private function recordIfOrphaned(string $tag, string $table, string $key, string $keyColumn = 'alias'): void
    {
        $db = $this->db();

        $id = $db->setQuery(
            $db->createQuery()
                ->select($db->quoteName('id'))
                ->from($db->quoteName($table))
                ->where($db->quoteName($keyColumn) . ' = :key')
                ->bind(':key', $key, ParameterType::STRING)
        )->loadResult();

        if ($id !== null) {
            Cwmimportmanifest::recordRow($tag, $table, (int) $id);
        }
    }

    /**
     * Save one `mediafiles[]` entry through `CwmmediafileModel`, recording it
     * in the manifest.
     *
     * Cannot reuse {@see saveAndRecover()}/{@see recordIfOrphaned()} — both
     * assume an `alias` column, and `#__bsms_mediafiles` has none. Orphan
     * recovery here instead looks at everything currently on the study and
     * subtracts what `$recordedMediaFileIds` already accounts for — see
     * {@see recordOrphanedMediaFiles()}.
     *
     * @param   string             $tag                    The import tag.
     * @param   array              $mediafile              One `mediafiles[]` entry.
     * @param   int[]              $messageIds             Source message id => new study id.
     * @param   int[]              $serverIds              Source server id => new server id.
     * @param   array<int, true>   $recordedMediaFileIds   Ids this import has already recorded, by reference —
     *                                                      updated here so a later failure's orphan recovery
     *                                                      does not re-record this call's own success.
     * @param   array              $summary                Running summary, updated in place.
     *
     * @return  void
     *
     * @since  __DEPLOY_VERSION__
     */
    private function importMediaFile(
        string $tag,
        array $mediafile,
        array $messageIds,
        array $serverIds,
        array &$recordedMediaFileIds,
        array &$summary
    ): void {
        $studyId  = $messageIds[(int) $mediafile['study_id']];
        $serverId = $serverIds[(int) $mediafile['server_id']];

        $data = [
            'id'         => 0,
            'study_id'   => $studyId,
            'server_id'  => $serverId,
            'podcast_id' => array_map('intval', (array) ($mediafile['podcast_id'] ?? [])),
            'published'  => (int) ($mediafile['published'] ?? 1),
            'access'     => (int) ($mediafile['access'] ?? 1),
            'language'   => '*',
            'params'     => array_intersect_key((array) $mediafile['params'], array_flip(self::MEDIA_PARAM_ALLOWLIST)),
        ];

        /** @var CwmmediafileModel $model */
        $model = $this->model('Cwmmediafile');

        try {
            $ok = $model->save($data);
        } catch (\Throwable $e) {
            $this->recordOrphanedMediaFiles($tag, $studyId, $recordedMediaFileIds);

            throw $e;
        }

        if (!$ok) {
            $error = $model->getError() ?: 'unknown error';

            $this->recordOrphanedMediaFiles($tag, $studyId, $recordedMediaFileIds);

            throw new \RuntimeException(\sprintf('Failed to import media file for study #%d: %s', $studyId, $error));
        }

        $newId = (int) $model->getState($model->getName() . '.id');

        Cwmimportmanifest::recordRow($tag, '#__bsms_mediafiles', $newId);
        $recordedMediaFileIds[$newId] = true;

        $summary['mediafiles']++;
    }

    /**
     * Record every media file on a study that this import has not already
     * recorded — the no-alias equivalent of {@see recordIfOrphaned()}.
     *
     * A study can carry more than one media file, so "everything on the
     * study" is not by itself the orphan: a sibling an earlier, successful
     * call in the same import already recorded must not be re-recorded
     * (harmless, since `Cwmimportmanifest::recordRow()` is idempotent per
     * row, but re-querying it every failure would be wasted work). Excluding
     * `$recordedMediaFileIds` leaves exactly the row this failed call itself
     * created before failing, if any.
     *
     * @param   string           $tag                   The import tag.
     * @param   int              $studyId                The study id to check.
     * @param   array<int, true> $recordedMediaFileIds   Ids already recorded, by reference — updated here.
     *
     * @return  void
     *
     * @since  __DEPLOY_VERSION__
     */
    private function recordOrphanedMediaFiles(string $tag, int $studyId, array &$recordedMediaFileIds): void
    {
        $db = $this->db();

        $ids = $db->setQuery(
            $db->createQuery()
                ->select($db->quoteName('id'))
                ->from($db->quoteName('#__bsms_mediafiles'))
                ->where($db->quoteName('study_id') . ' = :studyId')
                ->bind(':studyId', $studyId, ParameterType::INTEGER)
        )->loadColumn();

        foreach ($ids as $id) {
            $id = (int) $id;

            if (!isset($recordedMediaFileIds[$id])) {
                Cwmimportmanifest::recordRow($tag, '#__bsms_mediafiles', $id);
                $recordedMediaFileIds[$id] = true;
            }
        }
    }

    /**
     * Copy and record one already-validated, already-resolved `files[]` entry.
     *
     * @param   string  $tag      The import tag.
     * @param   array   $file     One entry from {@see validateFiles()}'s return value.
     * @param   array   $summary  Running summary, updated in place.
     *
     * @return  void
     *
     * @since  __DEPLOY_VERSION__
     */
    private function importFile(string $tag, array $file, array &$summary): void
    {
        $destDir = \dirname($file['dest']);

        if (!is_dir($destDir) && !mkdir($destDir, 0755, true) && !is_dir($destDir)) {
            throw new \RuntimeException(\sprintf('Could not create directory for "%s".', $file['manifestPath']));
        }

        if (!copy($file['source'], $file['dest'])) {
            throw new \RuntimeException(\sprintf('Could not copy file to "%s".', $file['manifestPath']));
        }

        Cwmimportmanifest::recordFile($tag, $file['manifestPath']);
        $summary['files']++;
    }

    /**
     * Record in the manifest the image files a record's save made: its image
     * and thumbnail as stored, and the WebP copy of each that exists beside it.
     * Only files inside Proclaim's image folders are recorded, as the remover
     * deletes only those. Also clears the modified_by that the save's second
     * write set, which the remover would otherwise read as an edit.
     *
     * @param   string  $tag    The import tag.
     * @param   string  $table  The record's table, a key of IMAGE_COLUMNS.
     * @param   int     $id     The record's id.
     *
     * @return  void
     *
     * @since  __DEPLOY_VERSION__
     */
    private function recordImages(string $tag, string $table, int $id): void
    {
        $db  = $this->db();
        $row = $db->setQuery(
            $db->createQuery()
                ->select($db->quoteName(self::IMAGE_COLUMNS[$table]))
                ->from($db->quoteName($table))
                ->where($db->quoteName('id') . ' = :id')
                ->bind(':id', $id, ParameterType::INTEGER)
        )->loadAssoc();

        // A new record with an image is saved twice, the second time with its
        // image's paths, and that update sets modified_by. It is still the
        // import's own write, so the record must not read as edited since.
        $db->setQuery(
            $db->createQuery()
                ->update($db->quoteName($table))
                ->set($db->quoteName('modified_by') . ' = 0')
                ->where($db->quoteName('id') . ' = :id')
                ->bind(':id', $id, ParameterType::INTEGER)
        )->execute();

        $recorded = [];

        foreach ((array) $row as $path) {
            $path = Cwmthumbnail::mediaFieldPath((string) $path);

            if ($path === '') {
                continue;
            }

            $webp = preg_replace('/\.[a-z0-9]+$/i', '.webp', $path);

            foreach (array_unique([$path, (string) $webp]) as $file) {
                if (isset($recorded[$file])) {
                    continue;
                }

                $resolved = Cwmthumbnail::resolveWithinAllowedPaths($file);

                if ($resolved !== false && is_file($resolved)) {
                    Cwmimportmanifest::recordFile($tag, $file);
                    $recorded[$file] = true;
                }
            }
        }
    }

    /**
     * @param   string  $name  Model name, e.g. `Cwmteacher`.
     *
     * @return  AdminModel
     *
     * @since  __DEPLOY_VERSION__
     */
    private function model(string $name): AdminModel
    {
        $factory = $this->factory ?? Factory::getApplication()->bootComponent('com_proclaim')->getMVCFactory();

        $model = $factory->createModel($name, 'Administrator', ['ignore_request' => true]);

        if (!$model instanceof AdminModel) {
            throw new \RuntimeException(\sprintf(
                'Could not create the "%s" model — the component may not be fully booted.',
                $name
            ));
        }

        return $model;
    }

    /**
     * @return  DatabaseInterface
     *
     * @since  __DEPLOY_VERSION__
     */
    private function db(): DatabaseInterface
    {
        return Factory::getContainer()->get(DatabaseInterface::class);
    }
}
