<?php

/**
 * Integration tests for Cwmthumbnail::deleteFolder()
 *
 * @package    Proclaim.IntegrationTest
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 */

namespace CWM\Component\Proclaim\Tests\Integration\Admin\Helper;

use CWM\Component\Proclaim\Administrator\Helper\Cwmthumbnail;
use CWM\Component\Proclaim\Tests\Integration\IntegrationTestCase;
use Joomla\Filesystem\Folder;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * deleteFolder() refuses an empty path and paths outside the studies, teachers and series
 * image folders. It accepts a path in each of them, and a studies path that starts with a
 * slash.
 *
 * @since  10.1.0
 */
#[CoversClass(Cwmthumbnail::class)]
class CwmthumbnailDeleteFolderTest extends IntegrationTestCase
{
    /**
     * deleteFolder() refuses etc/passwd, a path outside the image folders.
     *
     * @return  void
     *
     * @since   10.1.0
     */
    public function testRejectsPathOutsideAllowedScope(): void
    {
        $this->assertFalse(Cwmthumbnail::deleteFolder('etc/passwd'));
    }

    /**
     * deleteFolder() refuses an empty path.
     *
     * @return  void
     *
     * @since   10.1.0
     */
    public function testRejectsEmptyPath(): void
    {
        $this->assertFalse(Cwmthumbnail::deleteFolder(''));
    }

    /**
     * deleteFolder() refuses a path under images that is outside the three thumbnail folders.
     *
     * @return  void
     *
     * @since   10.1.0
     */
    public function testRejectsArbitraryImagesPath(): void
    {
        $this->assertFalse(Cwmthumbnail::deleteFolder('images/other/evil'));
    }

    /**
     * deleteFolder() accepts a path in the studies image folder, returning true though the
     * folder doesn't exist.
     *
     * @return  void
     *
     * @since   10.1.0
     */
    public function testAcceptsStudiesPath(): void
    {
        // Folder doesn't exist on disk, so deleteFolder returns true (idempotent)
        $this->assertTrue(
            Cwmthumbnail::deleteFolder('images/biblestudy/studies/test-alias-123', 123)
        );
    }

    /**
     * deleteFolder() accepts a path in the teachers image folder.
     *
     * @return  void
     *
     * @since   10.1.0
     */
    public function testAcceptsTeachersPath(): void
    {
        $this->assertTrue(
            Cwmthumbnail::deleteFolder('images/biblestudy/teachers/pastor-john-7', 7)
        );
    }

    /**
     * deleteFolder() accepts a path in the series image folder.
     *
     * @return  void
     *
     * @since   10.1.0
     */
    public function testAcceptsSeriesPath(): void
    {
        $this->assertTrue(
            Cwmthumbnail::deleteFolder('images/biblestudy/series/romans-study-4', 4)
        );
    }

    /**
     * deleteFolder() accepts a studies path that starts with a slash.
     *
     * @return  void
     *
     * @since   10.1.0
     */
    public function testNormalizesLeadingSlash(): void
    {
        // Leading slash is trimmed, then path matches allowed prefix
        $this->assertTrue(
            Cwmthumbnail::deleteFolder('/images/biblestudy/studies/test-5', 5)
        );
    }

    /**
     * deleteFolder() refuses an allowed base folder itself, whatever the id.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testRefusesABaseFolder(): void
    {
        $this->assertFalse(Cwmthumbnail::deleteFolder('images/biblestudy/studies', 1));
        $this->assertFalse(Cwmthumbnail::deleteFolder('images/biblestudy/teachers/', 1));
    }

    /**
     * deleteFolder() refuses a folder two levels below a base, a folder that is another
     * record's, a path that climbs out with dots, and any folder without a record id.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testRefusesFoldersThatAreNotTheRecordsOwn(): void
    {
        $this->assertFalse(Cwmthumbnail::deleteFolder('images/biblestudy/studies/a/b-5', 5));
        $this->assertFalse(Cwmthumbnail::deleteFolder('images/biblestudy/studies/other-9', 5));
        $this->assertFalse(Cwmthumbnail::deleteFolder('images/biblestudy/studies/other-15', 5));
        $this->assertFalse(Cwmthumbnail::deleteFolder('images/biblestudy/studies/../../../administrator', 5));
        $this->assertFalse(Cwmthumbnail::deleteFolder('images/biblestudy/studies/x-5', 0));
    }

    /**
     * deleteFolderBelow() deletes the record's own folder, named by its id or ending in
     * a dash and its id, with everything in it.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testDeletesTheRecordsOwnFolder(): void
    {
        $base = $this->makeBase();

        foreach (['sermon-12', '12'] as $name) {
            mkdir($base . '/' . $name . '/nested', 0777, true);
            file_put_contents($base . '/' . $name . '/nested/thumb.jpg', 'x');

            $this->assertTrue(Cwmthumbnail::deleteFolderBelow($base, $base . '/' . $name, 12));
            $this->assertDirectoryDoesNotExist($base . '/' . $name);
        }

        $this->assertDirectoryExists($base);
    }

    /**
     * deleteFolderBelow() leaves the base, a deeper folder and another record's folder
     * in place.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testLeavesTheBaseAndOtherFoldersAlone(): void
    {
        $base = $this->makeBase();
        mkdir($base . '/sermon-12/deeper-12', 0777, true);
        mkdir($base . '/sermon-13');
        file_put_contents($base . '/keep.jpg', 'x');

        $this->assertFalse(Cwmthumbnail::deleteFolderBelow($base, $base, 12));
        $this->assertFalse(Cwmthumbnail::deleteFolderBelow($base, $base . '/sermon-12/deeper-12', 12));
        $this->assertFalse(Cwmthumbnail::deleteFolderBelow($base, $base . '/sermon-13', 12));
        $this->assertFalse(Cwmthumbnail::deleteFolderBelow($base, $base . '/sermon-12/../sermon-13', 12));

        $this->assertDirectoryExists($base . '/sermon-12/deeper-12');
        $this->assertDirectoryExists($base . '/sermon-13');
        $this->assertFileExists($base . '/keep.jpg');
    }

    /**
     * deleteFolderBelow() refuses a link named for the record, and leaves what it points
     * at alone.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testRefusesALinkToAnotherFolder(): void
    {
        $base   = $this->makeBase();
        $target = $this->makeBase();
        file_put_contents($target . '/precious.txt', 'x');
        symlink($target, $base . '/sermon-12');

        $this->assertFalse(Cwmthumbnail::deleteFolderBelow($base, $base . '/sermon-12', 12));
        $this->assertFileExists($target . '/precious.txt');
    }

    /**
     * Folders the test made, removed in tearDown().
     *
     * @var    string[]
     * @since  __DEPLOY_VERSION__
     */
    private array $tempDirs = [];

    /**
     * Make an empty base folder under the system temporary folder, removed after the test.
     *
     * @return  string  The folder's real path
     *
     * @since   __DEPLOY_VERSION__
     */
    private function makeBase(): string
    {
        $dir = sys_get_temp_dir() . '/cwm-thumb-' . bin2hex(random_bytes(6));
        mkdir($dir, 0777, true);
        $this->tempDirs[] = (string) realpath($dir);

        return (string) realpath($dir);
    }

    /**
     * Remove the temporary folders, unlinking any symbolic link in them first.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    protected function tearDown(): void
    {
        foreach ($this->tempDirs as $dir) {
            foreach (glob($dir . '/*') ?: [] as $entry) {
                if (is_link($entry)) {
                    unlink($entry);
                }
            }

            Folder::delete($dir);
        }

        $this->tempDirs = [];

        parent::tearDown();
    }
}
