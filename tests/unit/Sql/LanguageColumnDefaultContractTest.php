<?php

/**
 * Part of Proclaim Package
 * @package    Proclaim.UnitTest
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 */

namespace CWM\Component\Proclaim\Tests\Sql;

use CWM\Component\Proclaim\Tests\ProclaimTestCase;
use Joomla\Database\DatabaseDriver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * language has a default on the six tables that had none, and a new install and
 * an updated site end up with the same column.
 *
 * @since  __DEPLOY_VERSION__
 */
class LanguageColumnDefaultContractTest extends ProclaimTestCase
{
    /**
     * The update file that adds the defaults, relative to the repository root.
     *
     * @var    string
     * @since  __DEPLOY_VERSION__
     */
    private const string UPDATE_SQL = 'admin/sql/updates/mysql/10.7.10-20261203.sql';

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
     * The install schema gives the column a default of '*', and the update file
     * sets it to exactly the same definition, comment included.
     *
     * @param   string  $table  The table, without the prefix.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[DataProvider('tableProvider')]
    #[TestDox('$table: install and update give language the same default')]
    public function testInstallAndUpdateGiveLanguageTheSameDefault(string $table): void
    {
        $root    = \dirname(__DIR__, 3);
        $install = (string) file_get_contents($root . '/admin/sql/install.mysql.utf8.sql');

        $this->assertMatchesRegularExpression(
            '/CREATE TABLE IF NOT EXISTS `#__' . $table . '`\s*\((.*?)\)\s*ENGINE/s',
            $install,
            'The install schema no longer creates #__' . $table . '.'
        );
        preg_match('/CREATE TABLE IF NOT EXISTS `#__' . $table . '`\s*\((.*?)\)\s*ENGINE/s', $install, $block);
        preg_match('/^\s*`language`\s+(.+?),?\s*$/m', $block[1], $column);

        $installed = preg_replace('/\s+/', ' ', trim($column[1] ?? ''));
        $updated   = null;

        foreach (DatabaseDriver::splitSql((string) file_get_contents($root . '/' . self::UPDATE_SQL)) as $statement) {
            $statement = preg_replace('/\s+/', ' ', trim(preg_replace('/^--.*$/m', '', $statement)));

            if (preg_match('/^ALTER TABLE `#__' . $table . '` MODIFY `language` (.+?);?$/', $statement, $match)) {
                $updated = $match[1];
            }
        }

        $this->assertStringStartsWith("CHAR(7) NOT NULL DEFAULT '*'", $installed);
        $this->assertSame($installed, $updated, 'The update file does not leave #__' . $table . '.language as a new install has it.');
    }
}
