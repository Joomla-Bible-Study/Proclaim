<?php

/**
 * Part of Proclaim Package
 * @package    Proclaim.UnitTest
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 */

namespace CWM\Component\Proclaim\Tests\Repo;

use CWM\Component\Proclaim\Administrator\Helper\CwmdbHelper;
use CWM\Component\Proclaim\Tests\ProclaimTestCase;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * Shipped code never runs the component's install or uninstall SQL.
 *
 * Together those two files drop and recreate every Proclaim table. Only an
 * uninstall may do that, and Joomla's installer runs it through
 * proclaim.script.php, which this scan leaves out. Run from anywhere else, by a
 * request or by a migration step that failed, they would empty the site. The
 * update files under sql/updates are outside the rule: the migration runs them
 * one statement at a time.
 *
 * @since  __DEPLOY_VERSION__
 */
class NoDatabaseResetTest extends ProclaimTestCase
{
    /**
     * The shipped code the scan covers, relative to the repository root.
     *
     * @var    string[]
     * @since  __DEPLOY_VERSION__
     */
    private const array ROOTS = ['admin/src', 'site/src', 'api/src', 'plugins', 'modules'];

    /**
     * A path into the component's sql folder that doesn't go on into sql/updates,
     * so it reaches the folder holding the install and uninstall files.
     *
     * @var    string
     * @since  __DEPLOY_VERSION__
     */
    private const string RESET_PATH = '#components/com_proclaim/sql(?!/updates)#';

    /**
     * No shipped file builds a path to the folder that holds the install and
     * uninstall SQL.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('no shipped code reads the folder that holds the install and uninstall SQL')]
    public function testNoShippedCodeReadsTheInstallAndUninstallSql(): void
    {
        $root  = \dirname(__DIR__, 3);
        $files = $this->sourceFiles($root);
        $hits  = [];

        foreach ($files as $file) {
            foreach (file($file) as $number => $line) {
                if (preg_match(self::RESET_PATH, $line) === 1) {
                    $hits[] = substr($file, \strlen($root) + 1) . ':' . ($number + 1);
                }
            }
        }

        $this->assertGreaterThan(300, \count($files), 'Too few files were scanned for the check to mean anything.');
        $this->assertSame(
            [],
            $hits,
            'Only the installer may run the install and uninstall SQL: ' . implode(', ', $hits)
        );
    }

    /**
     * The database helper offers no way to reset the database.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('the database helper has no method that resets the database')]
    public function testTheDatabaseHelperCannotResetTheDatabase(): void
    {
        $this->assertFalse(method_exists(CwmdbHelper::class, 'resetdb'));
    }

    /**
     * Every PHP file the scan covers.
     *
     * @param   string  $root  The repository root
     *
     * @return  list<string>  Every PHP file under ROOTS, without vendored code
     *
     * @since   __DEPLOY_VERSION__
     */
    private function sourceFiles(string $root): array
    {
        $files = [];

        foreach (self::ROOTS as $path) {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($root . '/' . $path, \FilesystemIterator::SKIP_DOTS)
            );

            foreach ($iterator as $file) {
                $name = $file->getPathname();

                if (str_ends_with($name, '.php') && !str_contains($name, '/vendor/') && !str_contains($name, '/node_modules/')) {
                    $files[] = $name;
                }
            }
        }

        return $files;
    }
}
