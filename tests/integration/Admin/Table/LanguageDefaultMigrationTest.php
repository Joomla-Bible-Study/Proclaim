<?php

/**
 * Integration test for the language default migration
 *
 * @package    Proclaim.IntegrationTest
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

namespace CWM\Component\Proclaim\Tests\Integration\Admin\Table;

use CWM\Component\Proclaim\Tests\Integration\IntegrationTestCase;
use Joomla\CMS\Factory;
use Joomla\CMS\Schema\ChangeItem;
use Joomla\Database\DatabaseDriver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * Runs the update file's own statements on a temporary copy of each table's
 * language column.
 *
 * The copy holds only that column, because MySQL can't make a temporary copy
 * of a table with a FULLTEXT index, and it starts as the column stood before
 * the update, with no default. Joomla's schema checker, the one behind Database > Fix, must call
 * the update pending before the statement runs and applied after it, and the
 * column must keep its comment. Temporary tables leave the real ones untouched.
 *
 * @since  __DEPLOY_VERSION__
 */
class LanguageDefaultMigrationTest extends IntegrationTestCase
{
    /**
     * The update file under test, relative to the repository root.
     *
     * @var    string
     * @since  __DEPLOY_VERSION__
     */
    private const string UPDATE_SQL = 'admin/sql/updates/mysql/10.7.10-20261203.sql';

    /**
     * The database.
     *
     * @var    DatabaseDriver|null
     * @since  __DEPLOY_VERSION__
     */
    private ?DatabaseDriver $db = null;

    /**
     * The temporary tables a test made, dropped afterwards.
     *
     * @var    string[]
     * @since  __DEPLOY_VERSION__
     */
    private array $copies = [];

    /**
     * The six tables, one case each.
     *
     * @return  array<string, array{0: string}>  Each table's name, without the prefix.
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function tableProvider(): array
    {
        $cases = [];

        foreach (['bsms_comments', 'bsms_locations', 'bsms_mediafiles', 'bsms_series', 'bsms_studies', 'bsms_teachers'] as $table) {
            $cases[$table] = [$table];
        }

        return $cases;
    }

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

        $this->db = Factory::getContainer()->get(DatabaseDriver::class);
    }

    /**
     * Drop the temporary tables.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    protected function tearDown(): void
    {
        foreach ($this->copies as $copy) {
            $this->db?->setQuery('DROP TEMPORARY TABLE IF EXISTS ' . $this->db->quoteName($copy))->execute();
        }

        $this->copies = [];

        parent::tearDown();
    }

    /**
     * The update's statement gives the copy's language column a default of '*',
     * keeps its comment, and turns Joomla's check for it from pending to applied.
     *
     * @param   string  $table  The table, without the prefix.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[DataProvider('tableProvider')]
    #[TestDox('$table: the update sets the default, and Joomla\'s checker sees it')]
    public function testTheUpdateSetsTheDefaultAndJoomlasCheckerSeesIt(string $table): void
    {
        $file      = \dirname(__DIR__, 4) . '/' . self::UPDATE_SQL;
        $statement = $this->statementFor($file, $table);
        $real      = $this->db->quoteName('#__' . $table);
        $copy      = '#__langdefault_test_' . $table;
        $quoted    = $this->db->quoteName($copy);
        $check     = ChangeItem::getInstance($this->db, basename($file), $statement);

        $this->assertNotSame('', (string) $check->checkQuery, 'Joomla builds no check for this statement, so Database > Fix would skip it.');

        $this->copies[] = $copy;
        $this->db->setQuery('CREATE TEMPORARY TABLE ' . $quoted . ' SELECT `language` FROM ' . $real . ' WHERE 1 = 0')->execute();

        // language as it stood before the update: no default.
        $this->db->setQuery('ALTER TABLE ' . $quoted . ' MODIFY `language` CHAR(7) NOT NULL')->execute();

        $checkCopy = str_replace($real, $quoted, (string) $check->checkQuery);

        $this->assertSame([], $this->db->setQuery($checkCopy)->loadRowList(), 'The checker calls the update applied before it has run.');

        $this->db->setQuery(str_replace($real, $quoted, $statement))->execute();

        $column = $this->db->setQuery('SHOW FULL COLUMNS FROM ' . $quoted . ' LIKE ' . $this->db->quote('language'))->loadAssoc();

        $this->assertNotSame([], $this->db->setQuery($checkCopy)->loadRowList(), 'The checker still calls the update pending after it has run.');
        $this->assertSame('*', $column['Default'] ?? null);
        $this->assertSame('NO', $column['Null'] ?? null);
        $this->assertSame('char(7)', strtolower((string) ($column['Type'] ?? '')));
        $this->assertSame($this->commentIn($statement), (string) ($column['Comment'] ?? ''), 'The update dropped or changed the column\'s comment.');
    }

    /**
     * The update file's statement for one table.
     *
     * @param   string  $file   The update file's path.
     * @param   string  $table  The table, without the prefix.
     *
     * @return  string  The statement, without its comment lines.
     *
     * @since   __DEPLOY_VERSION__
     */
    private function statementFor(string $file, string $table): string
    {
        foreach (DatabaseDriver::splitSql((string) file_get_contents($file)) as $statement) {
            $statement = trim((string) preg_replace('/^--.*$/m', '', $statement));

            if (str_starts_with($statement, 'ALTER TABLE `#__' . $table . '`')) {
                return $statement;
            }
        }

        $this->fail('The update file has no statement for #__' . $table . '.');
    }

    /**
     * The comment a statement gives the column.
     *
     * @param   string  $statement  An ALTER ... MODIFY statement.
     *
     * @return  string  The comment, or an empty string when there is none.
     *
     * @since   __DEPLOY_VERSION__
     */
    private function commentIn(string $statement): string
    {
        return preg_match("/COMMENT '([^']*)'/", $statement, $match) ? $match[1] : '';
    }
}
