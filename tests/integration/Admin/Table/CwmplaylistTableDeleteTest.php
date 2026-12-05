<?php

/**
 * Integration tests for deleting a playlist.
 *
 * @package    Proclaim.IntegrationTest
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

namespace CWM\Component\Proclaim\Tests\Integration\Admin\Table;

use CWM\Component\Proclaim\Administrator\Table\CwmplaylistTable;
use CWM\Component\Proclaim\Tests\Integration\IntegrationTestCase;
use Joomla\CMS\Factory;
use Joomla\Database\DatabaseDriver;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * Deleting a playlist deletes its items, the rows that list its videos, and
 * leaves every other playlist's items alone.
 *
 * The playlists are inserted directly, without the asset store() would create,
 * so deleting one doesn't lock the asset table, which would commit an open
 * transaction. tearDown() deletes every row a test made, by ID.
 *
 * @since  __DEPLOY_VERSION__
 */
#[CoversClass(CwmplaylistTable::class)]
class CwmplaylistTableDeleteTest extends IntegrationTestCase
{
    /**
     * The database the playlists are written to.
     *
     * @var    DatabaseDriver|null
     * @since  __DEPLOY_VERSION__
     */
    private ?DatabaseDriver $db = null;

    /**
     * The playlists a test made, for tearDown() to delete with their items.
     *
     * @var    int[]
     * @since  __DEPLOY_VERSION__
     */
    private array $playlistIds = [];

    /**
     * Skip without a test database.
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

        $this->db = Factory::getContainer()->get(DatabaseInterface::class);
    }

    /**
     * Delete the playlists a test made, and their items.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    protected function tearDown(): void
    {
        if ($this->db !== null && $this->playlistIds !== []) {
            $this->db->setQuery(
                $this->db->createQuery()
                    ->delete($this->db->quoteName('#__bsms_playlist_items'))
                    ->whereIn($this->db->quoteName('playlist_id'), $this->playlistIds)
            )->execute();
            $this->db->setQuery(
                $this->db->createQuery()
                    ->delete($this->db->quoteName('#__bsms_playlists'))
                    ->whereIn($this->db->quoteName('id'), $this->playlistIds)
            )->execute();
        }

        parent::tearDown();
    }

    /**
     * Deleting a playlist by its ID deletes its items, and leaves another
     * playlist's items alone.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox("deleting a playlist by its ID deletes its items, and no other playlist's")]
    public function testDeletingAPlaylistDeletesItsItemsAndNoOthers(): void
    {
        $deleted = $this->playlist(['video-a', 'video-b']);
        $kept    = $this->playlist(['video-c']);

        $this->assertTrue($this->table()->delete($deleted));

        $this->assertSame(0, $this->rows('#__bsms_playlists', 'id', $deleted));
        $this->assertSame(0, $this->rows('#__bsms_playlist_items', 'playlist_id', $deleted));
        $this->assertSame(1, $this->rows('#__bsms_playlist_items', 'playlist_id', $kept));
    }

    /**
     * Deleting a playlist named in a key array deletes its items too.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('deleting a playlist named in a key array deletes its items')]
    public function testDeletingAPlaylistNamedInAKeyArrayDeletesItsItems(): void
    {
        $id = $this->playlist(['video-a']);

        $this->assertTrue($this->table()->delete(['id' => $id]));

        $this->assertSame(0, $this->rows('#__bsms_playlist_items', 'playlist_id', $id));
    }

    /**
     * Deleting the loaded playlist, with no ID passed, deletes its items too.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('deleting the loaded playlist deletes its items')]
    public function testDeletingTheLoadedPlaylistDeletesItsItems(): void
    {
        $id    = $this->playlist(['video-a']);
        $table = $this->table();

        $this->assertTrue($table->load($id));
        $this->assertTrue($table->delete());

        $this->assertSame(0, $this->rows('#__bsms_playlist_items', 'playlist_id', $id));
    }

    /**
     * A playlist table on the test database.
     *
     * @return  CwmplaylistTable  The table
     *
     * @since   __DEPLOY_VERSION__
     */
    private function table(): CwmplaylistTable
    {
        $db = $this->db;

        return new CwmplaylistTable($db);
    }

    /**
     * Insert a playlist, without an asset, and an item for each video.
     *
     * @param   string[]  $videos  The remote video IDs to list on it
     *
     * @return  int  The playlist's ID
     *
     * @since   __DEPLOY_VERSION__
     */
    private function playlist(array $videos): int
    {
        $playlist = (object) [
            'title'     => 'Delete test playlist',
            'alias'     => $this->uniqueAlias('playlist'),
            'params'    => '{}',
            'published' => 1,
            'access'    => 1,
        ];

        $this->db->insertObject('#__bsms_playlists', $playlist);

        $id                  = (int) $this->db->insertid();
        $this->playlistIds[] = $id;

        foreach ($videos as $position => $video) {
            $item = (object) [
                'playlist_id'     => $id,
                'remote_video_id' => $video,
                'title'           => 'Video ' . $video,
                'position'        => $position,
                'source'          => 'remote',
            ];

            $this->db->insertObject('#__bsms_playlist_items', $item);
        }

        return $id;
    }

    /**
     * How many rows of a table have a column equal to an ID.
     *
     * @param   string  $table   The table
     * @param   string  $column  The column to match
     * @param   int     $id      The ID it must equal
     *
     * @return  int  The number of rows
     *
     * @since   __DEPLOY_VERSION__
     */
    private function rows(string $table, string $column, int $id): int
    {
        return (int) $this->db->setQuery(
            $this->db->createQuery()
                ->select('COUNT(*)')
                ->from($this->db->quoteName($table))
                ->where($this->db->quoteName($column) . ' = :id')
                ->bind(':id', $id, ParameterType::INTEGER)
        )->loadResult();
    }
}
