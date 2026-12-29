<?php

/**
 * Unit tests for the file and folder checks on the legacy restore path
 *
 * @package    Proclaim.UnitTest
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

namespace CWM\Component\Proclaim\Tests\Admin\Lib;

use CWM\Component\Proclaim\Administrator\Lib\Cwmrestore;
use CWM\Component\Proclaim\Tests\ProclaimTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * A restore upload is saved under a name made up here, and only as a dump or a
 * zipped dump. A folder named for a restore must lie inside the tmp folder.
 *
 * @since  __DEPLOY_VERSION__
 */
class CwmrestoreLegacyUploadTest extends ProclaimTestCase
{
    /**
     * The folder the path tests work in.
     *
     * @var    string
     * @since  __DEPLOY_VERSION__
     */
    private string $root = '';

    /**
     * Make a tmp folder, a folder beside it whose name starts the same, and one outside.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Random\RandomException
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->root = sys_get_temp_dir() . '/proclaim-legacy-' . bin2hex(random_bytes(4));

        foreach (['tmp/inner', 'tmp-sibling', 'outside'] as $folder) {
            mkdir($this->root . '/' . $folder, 0o700, true);
        }
    }

    /**
     * Remove the folders.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    protected function tearDown(): void
    {
        foreach (['tmp/inner', 'tmp', 'tmp-sibling', 'outside'] as $folder) {
            rmdir($this->root . '/' . $folder);
        }

        rmdir($this->root);

        parent::tearDown();
    }

    /**
     * Names the browser might send that must not be kept.
     *
     * @return  array<string, array{0: string}>  A refused name per label
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function refusedNames(): array
    {
        return [
            'php'        => ['shell.php'],
            'double ext' => ['dump.sql.php'],
            'htaccess'   => ['.htaccess'],
            'none'       => ['dump'],
            'phar'       => ['x.phar'],
        ];
    }

    /**
     * Anything but a dump or a zip is refused.
     *
     * @param   string  $name  The uploaded name
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[DataProvider('refusedNames')]
    public function testOtherFilesAreRefused(string $name): void
    {
        $this->assertNull(Cwmrestore::uploadScratchName($name));
    }

    /**
     * A dump or zip is kept under a generated name, not the uploaded one.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testAcceptedUploadsGetAGeneratedName(): void
    {
        $this->assertMatchesRegularExpression('/^proclaim_upload_[0-9a-f]{16}\.sql$/', (string) Cwmrestore::uploadScratchName('../../x/Backup.SQL'));
        $this->assertMatchesRegularExpression('/^proclaim_upload_[0-9a-f]{16}\.zip$/', (string) Cwmrestore::uploadScratchName('backup.sql.zip'));
    }

    /**
     * A folder inside tmp passes, tmp itself passes, and the rest do not.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testFolderMustLieInsideTmp(): void
    {
        $tmp = $this->root . '/tmp';

        $this->assertTrue(Cwmrestore::isInsideFolder($tmp . '/inner', $tmp));
        $this->assertTrue(Cwmrestore::isInsideFolder($tmp, $tmp));
        $this->assertFalse(Cwmrestore::isInsideFolder($this->root . '/tmp-sibling', $tmp));
        $this->assertFalse(Cwmrestore::isInsideFolder($this->root . '/outside', $tmp));
        $this->assertFalse(Cwmrestore::isInsideFolder($tmp . '/inner/../../outside', $tmp));
        $this->assertFalse(Cwmrestore::isInsideFolder($tmp . '/missing', $tmp));
    }
}
