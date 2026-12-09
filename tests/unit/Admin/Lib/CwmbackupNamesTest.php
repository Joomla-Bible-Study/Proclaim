<?php

/**
 * Unit tests for the names Cwmbackup gives backups
 *
 * @package    Proclaim.UnitTest
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

namespace CWM\Component\Proclaim\Tests\Admin\Lib;

use CWM\Component\Proclaim\Administrator\Lib\Cwmbackup;
use CWM\Component\Proclaim\Tests\ProclaimTestCase;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * A backup's name can't be guessed: a new one carries a random part, and an
 * update gives one to every backup already in the backup folder.
 *
 * The rename tests work in a folder of their own under the system's temp
 * directory, which tearDown() removes.
 *
 * @since  10.7.10
 */
class CwmbackupNamesTest extends ProclaimTestCase
{
    /**
     * A name that already has its random part.
     *
     * @var    string
     * @since  10.7.10
     */
    private const string RANDOM_NAME = 'proclaim-backup_site_2026-12-01_v10.7.10_0123456789abcdef.sql.zip';

    /**
     * The test's own folder, holding a backup folder and a tmp folder.
     *
     * @var    string
     * @since  10.7.10
     */
    private string $root = '';

    /**
     * Make the backup and tmp folders.
     *
     * @return  void
     *
     * @since   10.7.10
     * @throws  \Random\RandomException
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->root = sys_get_temp_dir() . '/proclaim-backup-names-' . bin2hex(random_bytes(4));

        mkdir($this->root . '/backup', 0o700, true);
        mkdir($this->root . '/tmp', 0o700, true);
    }

    /**
     * Remove the test's own folder and everything in it.
     *
     * @return  void
     *
     * @since   10.7.10
     */
    protected function tearDown(): void
    {
        if ($this->root !== '' && is_dir($this->root)) {
            $items = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST
            );

            foreach ($items as $item) {
                $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
            }

            rmdir($this->root);
        }

        parent::tearDown();
    }

    /**
     * A new backup name keeps its readable part and ends in a random one, and
     * no two names are alike.
     *
     * @return  void
     *
     * @since   10.7.10
     * @throws  \Exception
     */
    #[TestDox('a new backup name ends in a random part')]
    public function testANewBackupNameEndsInARandomPart(): void
    {
        $name = Cwmbackup::generateBackupFilename();

        $this->assertMatchesRegularExpression('/^proclaim-backup_[a-z0-9-]*_\d{4}-\d{2}-\d{2}_v[^_]+_[0-9a-f]{16}\.sql$/', $name);
        $this->assertNotSame($name, Cwmbackup::generateBackupFilename(), 'Two backups made the same day get different names.');
    }

    /**
     * Every dump in the backup folder whose name has no random part gets one,
     * after its old name and before its extension, with its content kept.
     * Anything else in the folder is left alone.
     *
     * @return  void
     *
     * @since   10.7.10
     * @throws  \Random\RandomException
     */
    #[TestDox('every guessable backup gets a random part, and nothing else changes')]
    public function testEveryGuessableBackupGetsARandomPartAndNothingElseChanges(): void
    {
        $guessable = [
            'proclaim-backup_site_2026-11-30_v10.7.9.sql'     => '.sql',
            'proclaim-backup_site_2026-11-29_v10.7.9.sql.zip' => '.sql.zip',
            'Manual.ZIP'                                      => '.ZIP',
        ];
        $untouched = [self::RANDOM_NAME, '.htaccess', 'web.config', 'notes.txt'];

        foreach (array_merge(array_keys($guessable), $untouched) as $name) {
            file_put_contents($this->root . '/backup/' . $name, 'content of ' . $name);
        }

        $renamed = Cwmbackup::renameGuessableBackups($this->root . '/backup', $this->root . '/tmp');
        $files   = array_values(array_diff(scandir($this->root . '/backup'), ['.', '..']));

        $this->assertSame(\count($guessable), $renamed);

        foreach ($guessable as $old => $extension) {
            $stem    = substr($old, 0, -\strlen($extension));
            $matches = preg_grep('/^' . preg_quote($stem, '/') . '_[0-9a-f]{16}' . preg_quote($extension, '/') . '$/', $files);

            $this->assertCount(1, $matches, $old . ' was not given a random part.');
            $this->assertSame('content of ' . $old, file_get_contents($this->root . '/backup/' . reset($matches)));
            $this->assertNotContains($old, $files, $old . ' is still there under its old name.');
        }

        foreach ($untouched as $name) {
            $this->assertSame('content of ' . $name, file_get_contents($this->root . '/backup/' . $name), $name . ' was changed.');
        }

        $this->assertCount(\count($guessable) + \count($untouched), $files, 'A file was added or lost.');
    }

    /**
     * A second run finds nothing left to rename.
     *
     * @return  void
     *
     * @since   10.7.10
     * @throws  \Random\RandomException
     */
    #[TestDox('running it again renames nothing')]
    public function testRunningItAgainRenamesNothing(): void
    {
        file_put_contents($this->root . '/backup/proclaim-backup_site_2026-11-30_v10.7.9.sql', 'dump');

        Cwmbackup::renameGuessableBackups($this->root . '/backup', $this->root . '/tmp');
        $after = scandir($this->root . '/backup');

        $this->assertSame(0, Cwmbackup::renameGuessableBackups($this->root . '/backup', $this->root . '/tmp'));
        $this->assertSame($after, scandir($this->root . '/backup'));
    }

    /**
     * Download copies in tmp older than an hour are removed, whichever way they
     * are named. A recent copy and other files in tmp are kept.
     *
     * @return  void
     *
     * @since   10.7.10
     * @throws  \Random\RandomException
     */
    #[TestDox('stale download copies in tmp are removed, and nothing else there')]
    public function testStaleDownloadCopiesInTmpAreRemovedAndNothingElseThere(): void
    {
        $stale       = ['proclaim-backup_site_2026-11-28_v10.7.9.sql.zip', 'proclaim-backup_site_2026-11-28_v10.7.9_aaaaaaaaaaaaaaaa.sql'];
        $kept        = ['proclaim-backup_site_2026-12-03_v10.7.10_bbbbbbbbbbbbbbbb.sql', 'other.sql'];
        $twoHoursAgo = time() - 7200;

        foreach (array_merge($stale, $kept) as $name) {
            file_put_contents($this->root . '/tmp/' . $name, 'dump');
        }

        foreach ([...$stale, 'other.sql'] as $name) {
            touch($this->root . '/tmp/' . $name, $twoHoursAgo);
        }

        Cwmbackup::renameGuessableBackups($this->root . '/backup', $this->root . '/tmp');

        foreach ($stale as $name) {
            $this->assertFileDoesNotExist($this->root . '/tmp/' . $name);
        }

        foreach ($kept as $name) {
            $this->assertFileExists($this->root . '/tmp/' . $name);
        }
    }

    /**
     * An update runs the rename on the site's backup folder and tmp folder.
     * Read from the install script, which a unit test can't run.
     *
     * @return  void
     *
     * @since   10.7.10
     */
    #[TestDox('an update renames the site\'s guessable backups')]
    public function testAnUpdateRenamesTheSitesGuessableBackups(): void
    {
        $script     = (string) file_get_contents(\dirname(__DIR__, 4) . '/proclaim.script.php');
        $postflight = strpos($script, 'public function postflight(');

        $this->assertNotFalse($postflight, 'postflight() was not found.');

        $update = strpos($script, "if (\$type === 'update') {", $postflight);

        $this->assertNotFalse($update, "postflight()'s update-only block was not found.");

        $block = substr($script, $update, (int) strpos($script, "\n        }\n", $update) - $update);

        $this->assertStringContainsString('Cwmbackup::renameGuessableBackups(', $block);
        $this->assertStringContainsString("JPATH_SITE . '/media/com_proclaim/backup'", $block);
        $this->assertStringContainsString("get('tmp_path')", $block);
    }

    /**
     * The seed backup that releases shipped, and each renamed copy of it, are
     * deleted. A site's own backups, names that only look like it, and the
     * files that keep the folder off the web all stay.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('the shipped seed backup and its renamed copies are deleted, and nothing else')]
    public function testTheShippedSeedBackupAndItsCopiesAreDeletedAndNothingElse(): void
    {
        $shipped = [
            'proclaim-backup_seed-j6_2026-10-02_v10.7.2.sql.zip',
            'proclaim-backup_seed-j6_2026-10-02_v10.7.2_0123456789abcdef.sql.zip',
            'proclaim-backup_seed-j6_2026-10-02_v10.7.2_fedcba9876543210.sql.zip',
        ];
        $kept = [
            self::RANDOM_NAME,
            'proclaim-backup_seed-j6_2026-10-03_v10.7.2.sql.zip',
            'proclaim-backup_seed-j6_2026-10-02_v10.7.2_0123.sql.zip',
            'proclaim-backup_seed-j6_2026-10-02_v10.7.2.sql',
            '.htaccess',
            'web.config',
        ];

        foreach ([...$shipped, ...$kept] as $name) {
            file_put_contents($this->root . '/backup/' . $name, 'x');
        }

        $this->assertSame(3, Cwmbackup::removeShippedSeedBackups($this->root . '/backup'));

        foreach ($shipped as $name) {
            $this->assertFileDoesNotExist($this->root . '/backup/' . $name);
        }

        foreach ($kept as $name) {
            $this->assertFileExists($this->root . '/backup/' . $name);
        }
    }

    /**
     * An update deletes the shipped seed backup from the site's backup folder,
     * before the rename gives it a new name. Read from the install script,
     * which a unit test can't run.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('an update deletes the shipped seed backup before renaming backups')]
    public function testAnUpdateDeletesTheShippedSeedBackupBeforeRenaming(): void
    {
        $script     = (string) file_get_contents(\dirname(__DIR__, 4) . '/proclaim.script.php');
        $postflight = strpos($script, 'public function postflight(');

        $this->assertNotFalse($postflight, 'postflight() was not found.');

        $update = strpos($script, "if (\$type === 'update') {", $postflight);

        $this->assertNotFalse($update, "postflight()'s update-only block was not found.");

        $block  = substr($script, $update, (int) strpos($script, "\n        }\n", $update) - $update);
        $remove = strpos($block, 'Cwmbackup::removeShippedSeedBackups(');
        $rename = strpos($block, 'Cwmbackup::renameGuessableBackups(');

        $this->assertNotFalse($remove, 'The update does not delete the shipped seed backup.');
        $this->assertNotFalse($rename, 'The update no longer renames backups.');
        $this->assertLessThan($rename, $remove, 'The seed backup is deleted before the rename.');
        $this->assertStringContainsString("removeShippedSeedBackups(\n                JPATH_SITE . '/media/com_proclaim/backup'", $block);
    }
}
