<?php

/**
 * Integration tests for the playlist push preview
 *
 * @package    Proclaim.IntegrationTest
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

namespace CWM\Component\Proclaim\Tests\Integration\Admin\Helper;

use CWM\Component\Proclaim\Administrator\Addons\CWMAddon;
use CWM\Component\Proclaim\Administrator\Addons\Servers\Youtube\CWMAddonYoutube;
use CWM\Component\Proclaim\Administrator\Helper\CwmplaylistSyncHelper;
use CWM\Component\Proclaim\Tests\Integration\IntegrationTestCase;
use Joomla\CMS\Factory;
use Joomla\Database\DatabaseDriver;
use Joomla\Database\ParameterType;
use Joomla\Input\Input;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Runs the push preview and the push itself through CwmplaylistSyncHelper::import(),
 * against a stand-in platform.
 *
 * The preview must leave every local row as it found it and still list exactly
 * what the push then does. The push stores playlists, and Table::store() commits
 * the open transaction when it writes the #__assets row, so tearDown() deletes
 * what each test made.
 *
 * @since  __DEPLOY_VERSION__
 */
#[CoversClass(CwmplaylistSyncHelper::class)]
class CwmplaylistPushPreviewTest extends IntegrationTestCase
{
    /**
     * The server type the stand-in platform is registered under.
     *
     * @var    string
     * @since  __DEPLOY_VERSION__
     */
    public const string STUB_TYPE = 'pushpreviewstub';

    /**
     * The class name CWMAddon::getInstance() builds for STUB_TYPE.
     *
     * @var    string
     * @since  __DEPLOY_VERSION__
     */
    private const string STUB_CLASS = 'CWM\\Component\\Proclaim\\Administrator\\Addons\\Servers\\Pushpreviewstub\\CWMAddonPushpreviewstub';

    /**
     * A video on the platform playlist and in the junction.
     *
     * @var    string
     * @since  __DEPLOY_VERSION__
     */
    private const string KEPT = 'keepVideo01';

    /**
     * A video added to the platform playlist since the last sync.
     *
     * @var    string
     * @since  __DEPLOY_VERSION__
     */
    private const string ADDED = 'newVideo001';

    /**
     * A video taken off the platform playlist since the last sync, still in the linked series.
     *
     * @var    string
     * @since  __DEPLOY_VERSION__
     */
    private const string DROPPED = 'goneVideo01';

    /**
     * A video in the linked series that the playlist has never held.
     *
     * @var    string
     * @since  __DEPLOY_VERSION__
     */
    private const string MISSING = 'missVideo01';

    /**
     * A video assigned to the playlist by hand and not pushed yet.
     *
     * @var    string
     * @since  __DEPLOY_VERSION__
     */
    private const string ASSIGNED = 'manuVideo01';

    /**
     * A video queued for removal from the platform playlist.
     *
     * @var    string
     * @since  __DEPLOY_VERSION__
     */
    private const string UNASSIGNED = 'remvVideo01';

    /**
     * The playlists the stand-in platform lists.
     *
     * @var    array<int,array{playlistId:string,title:string,description:string}>
     * @since  __DEPLOY_VERSION__
     */
    public static array $remotePlaylists = [];

    /**
     * The videos each stand-in playlist holds, by platform playlist ID.
     *
     * @var    array<string,string[]>
     * @since  __DEPLOY_VERSION__
     */
    public static array $remoteVideos = [];

    /**
     * Every write the stand-in platform received, in order.
     *
     * @var    array<int,array{call:string,playlist:string,value:string}>
     * @since  __DEPLOY_VERSION__
     */
    public static array $platformWrites = [];

    /**
     * The database; setUp() opens a transaction on it.
     *
     * @var    DatabaseDriver|null
     * @since  __DEPLOY_VERSION__
     */
    private ?DatabaseDriver $db = null;

    /**
     * Factory::$language as it was before silenceDateLanguageWarnings() replaced it.
     *
     * @var    mixed
     * @since  __DEPLOY_VERSION__
     */
    private mixed $previousFactoryLanguage = null;

    /**
     * The stand-in platform's server.
     *
     * @var    int
     * @since  __DEPLOY_VERSION__
     */
    private int $serverId = 0;

    /**
     * The series the sermons playlist is linked to.
     *
     * @var    int
     * @since  __DEPLOY_VERSION__
     */
    private int $seriesId = 0;

    /**
     * The studies the fixture made, one per series video.
     *
     * @var    int[]
     * @since  __DEPLOY_VERSION__
     */
    private array $studyIds = [];

    /**
     * A playlist linked to the series and not edited since its last sync.
     *
     * @var    int
     * @since  __DEPLOY_VERSION__
     */
    private int $sermonsId = 0;

    /**
     * A playlist edited since its last sync, with no series.
     *
     * @var    int
     * @since  __DEPLOY_VERSION__
     */
    private int $youthId = 0;

    /**
     * Register the stand-in platform, set what it holds, open a transaction and
     * build the fixture.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    protected function setUp(): void
    {
        parent::setUp();

        if (!\defined('PROCLAIM_TEST_DB_AVAILABLE') || !PROCLAIM_TEST_DB_AVAILABLE) {
            $this->markTestSkipped('Database not available for integration tests');
        }

        // import() stamps last_sync via Factory::getDate().
        $this->previousFactoryLanguage = $this->silenceDateLanguageWarnings();

        self::registerPlatform();

        self::$remotePlaylists = [
            ['playlistId' => 'PL_PREVIEW_SERMONS', 'title' => 'Sunday sermons (2026)', 'description' => 'Every Sunday'],
            ['playlistId' => 'PL_PREVIEW_YOUTH', 'title' => 'Youth Night', 'description' => 'Remote words'],
        ];
        self::$remoteVideos = [
            'PL_PREVIEW_SERMONS' => [self::KEPT, self::ADDED],
            'PL_PREVIEW_YOUTH'   => [],
        ];
        self::$platformWrites = [];

        $this->db = Factory::getContainer()->get(DatabaseDriver::class);
        $this->db->transactionStart(true);

        $this->seedFixture();
    }

    /**
     * Roll back, delete what the test made, and put Factory's language back.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    protected function tearDown(): void
    {
        if ($this->db !== null) {
            try {
                $this->db->transactionRollback(true);
            } catch (\Throwable) {
                // The connection may have gone; the purge below still runs.
            }

            try {
                $this->purgeCreatedRows();
            } finally {
                Factory::$language = $this->previousFactoryLanguage;
            }
        }

        self::$remotePlaylists = [];
        self::$remoteVideos    = [];
        self::$platformWrites  = [];

        parent::tearDown();
    }

    /**
     * The preview reads the platform and reports, but leaves the playlists, their
     * junction rows and their asset entries as they were, and sends the platform
     * nothing.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    public function testPreviewChangesNothing(): void
    {
        $before = $this->localRows();
        $stats  = $this->preview();

        $this->assertSame([], $stats['errors']);
        $this->assertSame(1, $stats['servers']);
        $this->assertSame(2, $stats['playlistsUpdated']);
        $this->assertNotSame([], $stats['membershipsWouldPush'], 'The preview reported nothing, so the fixture never reached the push.');
        $this->assertSame($before, $this->localRows());
        $this->assertSame([], self::$platformWrites);
    }

    /**
     * A read-only run holds back the writes to the platform even when the caller
     * does not also ask for a dry run.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    public function testReadOnlyAloneSendsThePlatformNothing(): void
    {
        $before = $this->localRows();
        $stats  = CwmplaylistSyncHelper::import($this->serverId, false, true, readOnly: true);

        $this->assertSame([], $stats['errors']);
        $this->assertSame([], self::$platformWrites);
        $this->assertSame($before, $this->localRows());
        $this->assertCount(1, $stats['titlesWouldPush']);
    }

    /**
     * What the preview lists is what the push then does. The push also changes
     * the local rows, so the test above has something to catch.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    public function testPreviewListsWhatThePushDoes(): void
    {
        $before  = $this->localRows();
        $preview = $this->preview();
        $pushed  = CwmplaylistSyncHelper::import($this->serverId, false, true);

        $this->assertSame([], $pushed['errors']);
        $this->assertSame([], $pushed['pushErrors']);

        // Pinned, so a preview and a push that are wrong in the same way still fail.
        $added = [self::DROPPED, self::ASSIGNED, self::MISSING];
        sort($added);

        $this->assertSame($added, $this->written('addPlaylistMembership'));
        $this->assertSame([self::UNASSIGNED], $this->written('removePlaylistMembership'));
        $this->assertSame(['PL_PREVIEW_YOUTH'], $this->written('pushPlaylistTitle', 'playlist'));
        $this->assertSame(['PL_PREVIEW_YOUTH'], $this->written('pushPlaylistDescription', 'playlist'));

        $this->assertSame($this->written('addPlaylistMembership'), self::videoIds($preview['membershipsWouldPush']));
        $this->assertSame($this->written('removePlaylistMembership'), self::videoIds($preview['membershipsWouldRemove']));
        $this->assertCount(1, $preview['titlesWouldPush']);
        $this->assertStringContainsString('(#' . $this->youthId . ')', $preview['titlesWouldPush'][0]);
        $this->assertCount(1, $preview['descriptionsWouldPush']);
        $this->assertStringContainsString('(#' . $this->youthId . ')', $preview['descriptionsWouldPush'][0]);

        $this->assertNotSame($before, $this->localRows(), 'The push changed nothing, so the preview test proves nothing.');
    }

    /**
     * A dry run that is not read-only, as the scheduled task's Dry Run setting
     * makes, still syncs the local rows; only the writes to the platform are held.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    public function testDryRunStillSyncsLocally(): void
    {
        $stats = CwmplaylistSyncHelper::import($this->serverId, false, true, true);
        $rows  = $this->localRows();
        $title = array_column($rows['playlists'], 'title', 'id')[$this->sermonsId] ?? null;
        $held  = array_column(
            array_filter($rows['items'], fn (array $item): bool => (int) $item['playlist_id'] === $this->sermonsId),
            'remote_video_id'
        );

        $this->assertSame([], $stats['errors']);
        $this->assertSame([], self::$platformWrites);
        $this->assertSame('Sunday sermons (2026)', $title);
        $this->assertContains(self::ADDED, $held);
        $this->assertNotContains(self::DROPPED, $held);
    }

    /**
     * Record one write to the stand-in platform.
     *
     * @param   string  $call      The addon method that was called.
     * @param   string  $playlist  The platform playlist ID it was called for.
     * @param   string  $value     The title, description or video ID it was given.
     *
     * @return  array{success: bool}  Always a success.
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function recordWrite(string $call, string $playlist, string $value): array
    {
        self::$platformWrites[] = ['call' => $call, 'playlist' => $playlist, 'value' => $value];

        return ['success' => true];
    }

    /**
     * Run import() the way the Preview Push toolbar button does.
     *
     * @return  array  import()'s statistics.
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    private function preview(): array
    {
        return CwmplaylistSyncHelper::import($this->serverId, false, true, true, readOnly: true);
    }

    /**
     * The local rows a push can change: the fixture's playlists, their junction
     * rows, and their #__assets entries.
     *
     * @return  array{playlists: array, items: array, assets: array}  The rows, in id order.
     *
     * @since   __DEPLOY_VERSION__
     */
    private function localRows(): array
    {
        $db     = $this->db;
        $ids    = [$this->sermonsId, $this->youthId];
        $assets = array_map(static fn (int $id): string => 'com_proclaim.playlist.' . $id, $ids);

        return [
            'playlists' => $db->setQuery(
                $db->createQuery()
                    ->select($db->quoteName(['id', 'title', 'description', 'last_sync', 'modified', 'asset_id']))
                    ->from($db->quoteName('#__bsms_playlists'))
                    ->whereIn($db->quoteName('id'), $ids)
                    ->order($db->quoteName('id'))
            )->loadAssocList(),
            'items' => $db->setQuery(
                $db->createQuery()
                    ->select('*')
                    ->from($db->quoteName('#__bsms_playlist_items'))
                    ->whereIn($db->quoteName('playlist_id'), $ids)
                    ->order($db->quoteName('id'))
            )->loadAssocList(),
            'assets' => $db->setQuery(
                $db->createQuery()
                    ->select($db->quoteName('name'))
                    ->from($db->quoteName('#__assets'))
                    ->whereIn($db->quoteName('name'), $assets, ParameterType::STRING)
                    ->order($db->quoteName('name'))
            )->loadColumn(),
        ];
    }

    /**
     * The values the stand-in platform received through one write method, sorted.
     *
     * @param   string  $call   The addon method, such as addPlaylistMembership.
     * @param   string  $field  The part of each write to return: value or playlist.
     *
     * @return  string[]  The written values, sorted.
     *
     * @since   __DEPLOY_VERSION__
     */
    private function written(string $call, string $field = 'value'): array
    {
        $values = array_column(
            array_filter(self::$platformWrites, static fn (array $write): bool => $write['call'] === $call),
            $field
        );
        sort($values);

        return $values;
    }

    /**
     * The video ID each preview line names, sorted; a line that names none is kept whole.
     *
     * @param   string[]  $lines  Would-push or would-remove lines from import().
     *
     * @return  string[]  One entry per line, sorted.
     *
     * @since   __DEPLOY_VERSION__
     */
    private static function videoIds(array $lines): array
    {
        $ids = [];

        foreach ($lines as $line) {
            $ids[] = preg_match('/\bvideo ([A-Za-z0-9_-]{11})\b/', $line, $match) ? $match[1] : $line;
        }

        sort($ids);

        return $ids;
    }

    /**
     * Build the fixture: the stand-in's server, a series of six videos, a playlist
     * linked to the series with its junction as the last sync left it plus the
     * rows queued since, and an edited playlist with no series.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    private function seedFixture(): void
    {
        $this->serverId = $this->insertRow('#__bsms_servers', [
            'server_name' => 'Push preview platform',
            'published'   => 1,
            'access'      => 1,
            'type'        => self::STUB_TYPE,
            'params'      => '{}',
            'media'       => '{}',
        ]);

        $this->seriesId = $this->insertRow('#__bsms_series', [
            'series_text' => 'Push preview series',
            'alias'       => $this->uniqueAlias('pushpreview-series'),
            'published'   => 1,
            'access'      => 1,
            'language'    => '*',
            'ordering'    => 0,
        ]);

        $media = [];

        foreach ([self::KEPT, self::ADDED, self::DROPPED, self::MISSING, self::ASSIGNED, self::UNASSIGNED] as $videoId) {
            $media[$videoId] = $this->insertSeriesMedia($videoId);
        }

        $this->sermonsId = $this->insertPlaylist('Sunday sermons', 'Every Sunday', 'PL_PREVIEW_SERMONS', $this->seriesId, '2025-12-31 00:00:00');
        $this->youthId   = $this->insertPlaylist('Youth night', 'Local words', 'PL_PREVIEW_YOUTH', null, '2026-02-01 00:00:00');

        $this->insertJunction(self::KEPT, $media[self::KEPT], 'remote', 0);
        $this->insertJunction(self::DROPPED, $media[self::DROPPED], 'remote', 1);
        $this->insertJunction(self::ASSIGNED, $media[self::ASSIGNED], 'manual', 2);
        $this->insertJunction(self::UNASSIGNED, $media[self::UNASSIGNED], 'remove_pending', 3);
        $this->insertJunction('', null, 'remove_pending', 4);
    }

    /**
     * Insert a study in the series, with one published media file on the
     * stand-in's server that points at the video.
     *
     * @param   string  $videoId  The video the media file points at.
     *
     * @return  int  The media file ID.
     *
     * @since   __DEPLOY_VERSION__
     */
    private function insertSeriesMedia(string $videoId): int
    {
        $studyId = $this->insertRow('#__bsms_studies', [
            'studytitle'  => 'Sermon ' . $videoId,
            'alias'       => $this->uniqueAlias('pushpreview-study'),
            'studydate'   => '2026-01-15 10:00:00',
            'series_id'   => $this->seriesId,
            'messagetype' => 1,
            'booknumber'  => 101,
            'published'   => 1,
            'access'      => 1,
            'language'    => '*',
            'ordering'    => 0,
        ]);

        $this->studyIds[] = $studyId;

        return $this->insertRow('#__bsms_mediafiles', [
            'study_id'  => $studyId,
            'server_id' => $this->serverId,
            'metadata'  => '',
            'params'    => json_encode(['filename' => 'https://youtu.be/' . $videoId]),
            'published' => 1,
            'access'    => 1,
            'language'  => '*',
        ]);
    }

    /**
     * Insert a synced playlist on the stand-in's server, with write-back on and
     * a last sync of 1 January 2026.
     *
     * @param   string    $title        The local title.
     * @param   string    $description  The local description.
     * @param   string    $remoteId     The platform playlist ID.
     * @param   int|null  $seriesId     The linked series, or null for none.
     * @param   string    $modified     When the row was last edited; after the last sync means a local edit.
     *
     * @return  int  The playlist ID.
     *
     * @since   __DEPLOY_VERSION__
     */
    private function insertPlaylist(string $title, string $description, string $remoteId, ?int $seriesId, string $modified): int
    {
        return $this->insertRow('#__bsms_playlists', [
            'title'              => $title,
            'alias'              => $this->uniqueAlias('pushpreview-playlist'),
            'description'        => $description,
            'remote_playlist_id' => $remoteId,
            'server_id'          => $this->serverId,
            'series_id'          => $seriesId,
            'sync_enabled'       => 1,
            'writeback_enabled'  => 1,
            'last_sync'          => '2026-01-01 00:00:00',
            'modified'           => $modified,
            'params'             => '{}',
            'language'           => '*',
            'published'          => 1,
            'access'             => 1,
        ]);
    }

    /**
     * Insert a junction row on the sermons playlist.
     *
     * @param   string    $videoId      The platform video ID; empty for a row with no video.
     * @param   int|null  $mediafileId  The linked media file, or null for none.
     * @param   string    $source       remote, manual or remove_pending.
     * @param   int       $position     The row's position in the playlist.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    private function insertJunction(string $videoId, ?int $mediafileId, string $source, int $position): void
    {
        $this->insertRow('#__bsms_playlist_items', [
            'playlist_id'     => $this->sermonsId,
            'mediafile_id'    => $mediafileId,
            'remote_video_id' => $videoId,
            'title'           => '',
            'position'        => $position,
            'source'          => $source,
        ]);
    }

    /**
     * Insert a row; a null value leaves the column at its default.
     *
     * @param   string               $table  The table, with the #__ prefix.
     * @param   array<string,mixed>  $row    Column values.
     *
     * @return  int  The new row's ID.
     *
     * @since   __DEPLOY_VERSION__
     */
    private function insertRow(string $table, array $row): int
    {
        $object = (object) $row;

        $this->db->insertObject($table, $object);

        return (int) $this->db->insertid();
    }

    /**
     * Delete everything the test made, by the IDs it tracked.
     *
     * The rollback is not enough on its own: the push's Table::store() writes
     * the playlist's #__assets row, and the LOCK TABLES there commits the open
     * transaction, so the rows written before that point are already durable.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    private function purgeCreatedRows(): void
    {
        if ($this->serverId === 0) {
            return;
        }

        $db          = $this->db;
        $playlistIds = array_map('intval', $db->setQuery(
            $db->createQuery()
                ->select($db->quoteName('id'))
                ->from($db->quoteName('#__bsms_playlists'))
                ->where($db->quoteName('server_id') . ' = :sid')
                ->bind(':sid', $this->serverId, ParameterType::INTEGER)
        )->loadColumn() ?: []);

        if ($playlistIds !== []) {
            $assets = array_map(static fn (int $id): string => 'com_proclaim.playlist.' . $id, $playlistIds);

            $db->setQuery(
                $db->createQuery()
                    ->delete($db->quoteName('#__bsms_playlist_items'))
                    ->whereIn($db->quoteName('playlist_id'), $playlistIds)
            )->execute();
            $db->setQuery(
                $db->createQuery()
                    ->delete($db->quoteName('#__assets'))
                    ->whereIn($db->quoteName('name'), $assets, ParameterType::STRING)
            )->execute();
            $db->setQuery(
                $db->createQuery()
                    ->delete($db->quoteName('#__bsms_playlists'))
                    ->whereIn($db->quoteName('id'), $playlistIds)
            )->execute();
        }

        $db->setQuery(
            $db->createQuery()
                ->delete($db->quoteName('#__bsms_mediafiles'))
                ->where($db->quoteName('server_id') . ' = :sid')
                ->bind(':sid', $this->serverId, ParameterType::INTEGER)
        )->execute();

        if ($this->studyIds !== []) {
            $db->setQuery(
                $db->createQuery()
                    ->delete($db->quoteName('#__bsms_studies'))
                    ->whereIn($db->quoteName('id'), $this->studyIds)
            )->execute();
        }

        if ($this->seriesId !== 0) {
            $db->setQuery(
                $db->createQuery()
                    ->delete($db->quoteName('#__bsms_series'))
                    ->where($db->quoteName('id') . ' = :id')
                    ->bind(':id', $this->seriesId, ParameterType::INTEGER)
            )->execute();
        }

        $db->setQuery(
            $db->createQuery()
                ->delete($db->quoteName('#__bsms_servers'))
                ->where($db->quoteName('id') . ' = :id')
                ->bind(':id', $this->serverId, ParameterType::INTEGER)
        )->execute();

        $this->serverId = 0;
        $this->seriesId = 0;
        $this->studyIds = [];
    }

    /**
     * Register the stand-in platform under the class name CWMAddon::getInstance()
     * builds for STUB_TYPE. An alias lasts for the whole process, so it is made once.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    private static function registerPlatform(): void
    {
        if (class_exists(self::STUB_CLASS, false)) {
            return;
        }

        $platform = new class () extends CWMAddon {
            /**
             * Name the stand-in's type. The parent constructor is skipped because it
             * throws without an addon manifest, which the stand-in does not have.
             *
             * @param   array  $config  Unused; CWMAddon::getInstance() passes it.
             *
             * @since   __DEPLOY_VERSION__
             */
            public function __construct(array $config = [])
            {
                $this->type = CwmplaylistPushPreviewTest::STUB_TYPE;
            }

            /**
             * Report that the stand-in hosts playlists.
             *
             * @return  bool  Always true.
             *
             * @since   __DEPLOY_VERSION__
             */
            public function supportsPlaylists(): bool
            {
                return true;
            }

            /**
             * Report that the stand-in takes playlist writes.
             *
             * @return  bool  Always true.
             *
             * @since   __DEPLOY_VERSION__
             */
            public function supportsPlaylistWriteback(): bool
            {
                return true;
            }

            /**
             * Read a video ID the way the YouTube addon does.
             *
             * @param   string  $text  A media URL or bare video ID.
             *
             * @return  string|null  The video ID, or null when there is none.
             *
             * @since   __DEPLOY_VERSION__
             */
            public function extractRemoteMediaId(string $text): ?string
            {
                return CWMAddonYoutube::extractMediaId($text);
            }

            /**
             * List the stand-in's playlists.
             *
             * @param   Input  $input  The request; the stand-in has one server, so it is not read.
             *
             * @return  array{success: bool, playlists: array}  The playlists the test set up.
             *
             * @since   __DEPLOY_VERSION__
             */
            public function fetchRemotePlaylists(Input $input): array
            {
                return ['success' => true, 'playlists' => CwmplaylistPushPreviewTest::$remotePlaylists];
            }

            /**
             * List the videos in one of the stand-in's playlists, all on one page.
             *
             * @param   Input  $input  The request, carrying playlist_id.
             *
             * @return  array{success: bool, videos: array, nextPageToken: string}  The playlist's videos.
             *
             * @since   __DEPLOY_VERSION__
             */
            public function fetchRemotePlaylistItems(Input $input): array
            {
                $videos = CwmplaylistPushPreviewTest::$remoteVideos[$input->get('playlist_id', '', 'string')] ?? [];

                return [
                    'success'       => true,
                    'videos'        => array_map(static fn (string $id): array => ['videoId' => $id, 'title' => 'Clip ' . $id], $videos),
                    'nextPageToken' => '',
                ];
            }

            /**
             * Record a title write.
             *
             * @param   int     $serverId          The server record ID.
             * @param   string  $remotePlaylistId  The platform playlist ID.
             * @param   string  $title             The title to write.
             *
             * @return  array{success: bool}  Always a success.
             *
             * @since   __DEPLOY_VERSION__
             */
            public function pushPlaylistTitle(int $serverId, string $remotePlaylistId, string $title): array
            {
                return CwmplaylistPushPreviewTest::recordWrite('pushPlaylistTitle', $remotePlaylistId, $title);
            }

            /**
             * Record a description write.
             *
             * @param   int     $serverId          The server record ID.
             * @param   string  $remotePlaylistId  The platform playlist ID.
             * @param   string  $description       The description to write.
             *
             * @return  array{success: bool}  Always a success.
             *
             * @since   __DEPLOY_VERSION__
             */
            public function pushPlaylistDescription(int $serverId, string $remotePlaylistId, string $description): array
            {
                return CwmplaylistPushPreviewTest::recordWrite('pushPlaylistDescription', $remotePlaylistId, $description);
            }

            /**
             * Record a video added to a playlist.
             *
             * @param   int     $serverId          The server record ID.
             * @param   string  $remotePlaylistId  The platform playlist ID.
             * @param   string  $remoteVideoId     The video to add.
             *
             * @return  array{success: bool}  Always a success.
             *
             * @since   __DEPLOY_VERSION__
             */
            public function addPlaylistMembership(int $serverId, string $remotePlaylistId, string $remoteVideoId): array
            {
                return CwmplaylistPushPreviewTest::recordWrite('addPlaylistMembership', $remotePlaylistId, $remoteVideoId);
            }

            /**
             * Record a video removed from a playlist.
             *
             * @param   int     $serverId          The server record ID.
             * @param   string  $remotePlaylistId  The platform playlist ID.
             * @param   string  $remoteVideoId     The video to remove.
             *
             * @return  array{success: bool}  Always a success.
             *
             * @since   __DEPLOY_VERSION__
             */
            public function removePlaylistMembership(int $serverId, string $remotePlaylistId, string $remoteVideoId): array
            {
                return CwmplaylistPushPreviewTest::recordWrite('removePlaylistMembership', $remotePlaylistId, $remoteVideoId);
            }

            /**
             * Render no general form.
             *
             * @param   object  $media_form  Media files form.
             * @param   bool    $new         If media is new.
             *
             * @return  string  An empty string.
             *
             * @since   __DEPLOY_VERSION__
             */
            public function renderGeneral(object $media_form, bool $new): string
            {
                return '';
            }

            /**
             * Render no form.
             *
             * @param   object  $media_form  Media files form.
             * @param   bool    $new         If media is new.
             *
             * @return  string  An empty string.
             *
             * @since   __DEPLOY_VERSION__
             */
            public function render(object $media_form, bool $new): string
            {
                return '';
            }

            /**
             * Upload nothing.
             *
             * @param   Input  $data  Data to upload, unused.
             *
             * @return  mixed  Always null.
             *
             * @since   __DEPLOY_VERSION__
             */
            protected function upload(Input $data): mixed
            {
                return null;
            }
        };

        class_alias($platform::class, self::STUB_CLASS);
    }
}
