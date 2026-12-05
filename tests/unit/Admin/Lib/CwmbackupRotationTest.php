<?php

/**
 * Unit tests for how many backups Cwmbackup keeps
 *
 * @package    Proclaim.UnitTest
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

namespace CWM\Component\Proclaim\Tests\Admin\Lib;

use CWM\Component\Proclaim\Administrator\Lib\Cwmbackup;
use CWM\Component\Proclaim\Tests\ProclaimTestCase;
use Joomla\Registry\Registry;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * The backup folder keeps as many backups as "files to keep" says, newest
 * first. Only backups count: the .htaccess and web.config that keep the folder
 * off the web, an index.html, any other file and anything in a subfolder are
 * neither counted nor deleted.
 *
 * The tests work in a folder of their own under the system's temp directory,
 * which tearDown() removes.
 *
 * @since  __DEPLOY_VERSION__
 */
class CwmbackupRotationTest extends ProclaimTestCase
{
    /**
     * The files that sit in the backup folder and are not backups.
     *
     * @var    string[]
     * @since  __DEPLOY_VERSION__
     */
    private const array NOT_BACKUPS = ['.htaccess', 'web.config', 'index.html', 'notes.txt'];

    /**
     * The test's own backup folder.
     *
     * @var    string
     * @since  __DEPLOY_VERSION__
     */
    private string $folder = '';

    /**
     * Make the backup folder, with a subfolder, and the files that are not
     * backups, all older than any backup a test writes.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Random\RandomException
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->folder = sys_get_temp_dir() . '/proclaim-backup-rotation-' . bin2hex(random_bytes(4));

        mkdir($this->folder . '/older', 0o700, true);

        foreach (self::NOT_BACKUPS as $name) {
            $this->write($name, 1000);
        }

        $this->write('older/a-backup-kept-elsewhere.sql', 1000);
    }

    /**
     * Remove the test's own folder and everything in it.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    protected function tearDown(): void
    {
        if ($this->folder !== '' && is_dir($this->folder)) {
            $items = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($this->folder, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST
            );

            foreach ($items as $item) {
                $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
            }

            rmdir($this->folder);
        }

        parent::tearDown();
    }

    /**
     * Six backups and five to keep: only the oldest goes. Counting the files
     * that aren't backups would make two go.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('only backups count towards the number kept')]
    public function testOnlyBackupsCountTowardsTheNumberKept(): void
    {
        $backups = $this->backups(6);

        $this->assertSame([$backups[0]], Cwmbackup::backupsBeyond($this->folder, 5));
    }

    /**
     * Backups from one day carry random parts, so their names say nothing about
     * their age. The oldest by modification time goes, whatever its name.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('the oldest backup goes, whatever its name')]
    public function testTheOldestBackupGoesWhateverItsName(): void
    {
        $oldest = $this->write('proclaim-backup_site_2026-12-04_v10.7.10_ffffffffffffffff.sql', 3);
        $middle = $this->write('proclaim-backup_site_2026-12-04_v10.7.10_8888888888888888.sql', 2);
        $newest = $this->write('proclaim-backup_site_2026-12-04_v10.7.10_0000000000000000.sql', 1);

        $this->assertSame([$middle, $oldest], Cwmbackup::backupsBeyond($this->folder, 1));
        $this->assertNotContains($newest, Cwmbackup::backupsBeyond($this->folder, 1));
    }

    /**
     * A zipped backup counts, in either form a backup takes when zipped.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('zipped backups count')]
    public function testZippedBackupsCount(): void
    {
        $sqlZip = $this->write('proclaim-backup_site_2026-12-01_v10.7.10_0123456789abcdef.sql.zip', 3);
        $zip    = $this->write('proclaim-backup_site_2026-12-02_v10.7.10_0123456789abcdef.zip', 2);
        $this->write('proclaim-backup_site_2026-12-03_v10.7.10_0123456789abcdef.sql', 1);

        $this->assertSame([$zip, $sqlZip], Cwmbackup::backupsBeyond($this->folder, 1));
    }

    /**
     * Keeping more backups than there are deletes none.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('keeping more backups than there are deletes none')]
    public function testKeepingMoreBackupsThanThereAreDeletesNone(): void
    {
        $this->backups(3);

        $this->assertSame([], Cwmbackup::backupsBeyond($this->folder, 5));
    }

    /**
     * The clean-up after a backup deletes the oldest backups past "files to
     * keep", and leaves every file that is not a backup where it was.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \ReflectionException
     */
    #[TestDox('the clean-up deletes the oldest backups and nothing else')]
    public function testTheCleanUpDeletesTheOldestBackupsAndNothingElse(): void
    {
        $backups   = $this->backups(4);
        $cwmbackup = (new \ReflectionClass(Cwmbackup::class))->newInstanceWithoutConstructor();

        $cwmbackup->updatefiles(new Registry(['filestokeep' => 2]), $this->folder);

        $this->assertFileDoesNotExist($backups[0]);
        $this->assertFileDoesNotExist($backups[1]);
        $this->assertFileExists($backups[2]);
        $this->assertFileExists($backups[3]);

        foreach ([...self::NOT_BACKUPS, 'older/a-backup-kept-elsewhere.sql'] as $name) {
            $this->assertFileExists($this->folder . '/' . $name, $name . ' was deleted.');
        }
    }

    /**
     * Write backups, oldest first, one a day.
     *
     * @param   int  $count  How many backups to write
     *
     * @return  string[]  Their paths, oldest first
     *
     * @since   __DEPLOY_VERSION__
     */
    private function backups(int $count): array
    {
        $paths = [];

        for ($i = 1; $i <= $count; $i++) {
            $paths[] = $this->write(\sprintf('proclaim-backup_site_2026-11-%02d_v10.7.10_%016x.sql', $i, $i), $count - $i + 1);
        }

        return $paths;
    }

    /**
     * Write a file in the backup folder, last modified some hours ago.
     *
     * @param   string  $name      The file's name within the folder
     * @param   int     $hoursAgo  How long ago it was last modified
     *
     * @return  string  The file's path
     *
     * @since   __DEPLOY_VERSION__
     */
    private function write(string $name, int $hoursAgo): string
    {
        $path = $this->folder . '/' . $name;

        file_put_contents($path, 'x');
        touch($path, time() - $hoursAgo * 3600);

        return $path;
    }
}
