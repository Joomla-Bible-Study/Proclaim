<?php

/**
 * Integration tests for saving a playlist without params.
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
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * A playlist saved from the edit form, which has no params field, still
 * inserts: check() gives it an empty params object.
 *
 * The params column is NOT NULL with no default, and Joomla's MySQL drivers put
 * every connection in strict mode, so a row without params fails to insert on
 * any site. The insert test runs the INSERT that Table::store() would run, in a
 * transaction it rolls back. It leaves store() itself out: store() also creates
 * an asset, and locking the asset table commits any open transaction.
 *
 * @since  __DEPLOY_VERSION__
 */
#[CoversClass(CwmplaylistTable::class)]
class CwmplaylistTableParamsTest extends IntegrationTestCase
{
    /**
     * What the edit form posts for a new playlist. It never includes params.
     *
     * @var    array<string, mixed>
     * @since  __DEPLOY_VERSION__
     */
    private const array FORM_DATA = [
        'id'                 => '0',
        'title'              => 'Params test playlist',
        'alias'              => '',
        'description'        => '',
        'server_id'          => '0',
        'remote_playlist_id' => '',
        'series_id'          => '',
        'sync_enabled'       => '0',
        'writeback_enabled'  => '0',
        'last_sync'          => '',
        'default_settings'   => ['default_published' => '1', 'default_teacher_id' => '', 'default_description' => ''],
        'language'           => '*',
        'access'             => '1',
        'published'          => '1',
        'ordering'           => '0',
        'created'            => '',
        'created_by'         => '',
        'created_by_alias'   => '',
        'modified'           => '',
        'modified_by'        => '',
    ];

    /**
     * The database the playlist is checked and inserted against.
     *
     * @var    DatabaseDriver|null
     * @since  __DEPLOY_VERSION__
     */
    private ?DatabaseDriver $db = null;

    /**
     * Whether a test opened a transaction that tearDown() must roll back.
     *
     * @var    bool
     * @since  __DEPLOY_VERSION__
     */
    private bool $inTransaction = false;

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
     * Roll back the transaction a test opened.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    protected function tearDown(): void
    {
        if ($this->inTransaction) {
            $this->inTransaction = false;
            $this->db->transactionRollback(true);
        }

        parent::tearDown();
    }

    /**
     * A new playlist from the edit form leaves check() with params set to an
     * empty JSON object.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('a playlist from the edit form gets an empty params object')]
    public function testAPlaylistFromTheEditFormGetsAnEmptyParamsObject(): void
    {
        $table = $this->tableFromTheForm();

        $this->assertNull($table->params, 'Precondition: the form sends no params.');
        $this->assertTrue($table->check());
        $this->assertSame('{}', $table->params);
    }

    /**
     * Params the playlist already has come through check() unchanged.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('params the playlist already has are kept')]
    public function testParamsThePlaylistAlreadyHasAreKept(): void
    {
        $table = $this->tableFromTheForm(['params' => ['shown' => '1']]);

        $this->assertTrue($table->check());
        $this->assertSame('{"shown":"1"}', $table->params);
    }

    /**
     * After check(), the row Table::store() would write for a new playlist
     * from the edit form inserts on Joomla's strict connection.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('a playlist from the edit form inserts on a strict connection')]
    public function testAPlaylistFromTheEditFormInsertsOnAStrictConnection(): void
    {
        $this->assertStringContainsString(
            'STRICT_TRANS_TABLES',
            (string) $this->db->setQuery('SELECT @@SESSION.sql_mode')->loadResult(),
            "Precondition: Joomla's driver puts the connection in strict mode."
        );

        $table = $this->tableFromTheForm();
        $this->assertTrue($table->check());

        $this->db->transactionStart(true);
        $this->inTransaction = true;

        // The table's column values, which is what store() writes. The
        // database computes remote_playlist_uk, so store() leaves it out too.
        $row = (object) array_intersect_key(get_object_vars($table), $this->db->getTableColumns('#__bsms_playlists'));
        unset($row->remote_playlist_uk);

        $this->db->insertObject('#__bsms_playlists', $row, 'id');

        $this->assertGreaterThan(0, (int) $row->id);
    }

    /**
     * A playlist table bound to the edit form's data for a new playlist.
     *
     * @param   array<string, mixed>  $extra  Data to add to the form's, or to replace it with
     *
     * @return  CwmplaylistTable  The bound table, not yet checked
     *
     * @since   __DEPLOY_VERSION__
     */
    private function tableFromTheForm(array $extra = []): CwmplaylistTable
    {
        $table = new CwmplaylistTable($this->db);

        $this->assertTrue($table->bind(array_merge(self::FORM_DATA, $extra)));

        return $table;
    }
}
