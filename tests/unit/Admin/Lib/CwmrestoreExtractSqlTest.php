<?php

/**
 * Unit tests for Cwmrestore::extractSqlFromZip()
 *
 * @package    Proclaim.UnitTest
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

namespace CWM\Component\Proclaim\Tests\Admin\Lib;

use CWM\Component\Proclaim\Administrator\Lib\Cwmrestore;
use CWM\Component\Proclaim\Tests\ProclaimTestCase;
use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * Only a backup archive's SQL dump comes out of it, under a name Cwmrestore
 * makes up, whatever else the archive holds and however its entries are named.
 *
 * Each test works in a folder of its own under the system's temp directory,
 * which tearDown() removes. The dump is written two levels below it, so an
 * entry name that climbed out of the target would still land inside the
 * test's folder, where the test can see it.
 *
 * @since  __DEPLOY_VERSION__
 */
#[CoversMethod(Cwmrestore::class, 'extractSqlFromZip')]
class CwmrestoreExtractSqlTest extends ProclaimTestCase
{
    /**
     * The test's own folder.
     *
     * @var    string
     * @since  __DEPLOY_VERSION__
     */
    private string $root = '';

    /**
     * The folder the dump is written into, two levels below the test's folder.
     *
     * @var    string
     * @since  __DEPLOY_VERSION__
     */
    private string $target = '';

    /**
     * Skip without the zip extension. Otherwise make the test's folders.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Random\RandomException
     */
    protected function setUp(): void
    {
        parent::setUp();

        if (!class_exists(\ZipArchive::class)) {
            $this->markTestSkipped('The zip extension is not installed.');
        }

        $this->root   = sys_get_temp_dir() . '/proclaim-extract-sql-' . bin2hex(random_bytes(4));
        $this->target = $this->root . '/a/b/out';

        mkdir($this->target, 0o700, true);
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
     * Of an archive holding a dump, a PHP file and a note, only the dump is
     * written, under a made-up name, with its content intact.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('only the dump comes out, under a name of its own')]
    public function testOnlyTheDumpComesOutUnderANameOfItsOwn(): void
    {
        $archive = $this->archive([
            'notes.txt' => 'notes',
            'dump.sql'  => 'INSERT INTO `#__bsms_studies` VALUES (1);',
            'shell.php' => '<?php echo 1;',
        ]);

        $path = Cwmrestore::extractSqlFromZip($archive, $this->target);

        $this->assertSame(realpath($this->target), realpath(\dirname($path)));
        $this->assertMatchesRegularExpression('/^proclaim_restore_[0-9a-f]{16}\.sql$/', basename($path));
        $this->assertSame('INSERT INTO `#__bsms_studies` VALUES (1);', file_get_contents($path));
        $this->assertTheTestsFolderHolds($archive, $path);
    }

    /**
     * An entry named to climb out of the target is still written inside it,
     * under the made-up name.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('an entry name cannot place the dump outside the folder')]
    public function testAnEntryNameCannotPlaceTheDumpOutsideTheFolder(): void
    {
        $archive = $this->archive(['../../escape.sql' => 'escaped']);

        $zip = new \ZipArchive();
        $zip->open($archive);
        $this->assertSame('../../escape.sql', $zip->getNameIndex(0), 'Precondition: the archive keeps the climbing name.');
        $zip->close();

        $path = Cwmrestore::extractSqlFromZip($archive, $this->target);

        $this->assertSame(realpath($this->target), realpath(\dirname($path)));
        $this->assertSame('escaped', file_get_contents($path));
        $this->assertTheTestsFolderHolds($archive, $path);
    }

    /**
     * A backup zipped again in macOS's Finder carries a __MACOSX resource fork
     * and can carry hidden files, all ending in .sql and listed first. The
     * real dump is the one written.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('a resource fork or hidden file listed first is passed over for the dump')]
    public function testAResourceForkOrHiddenFileListedFirstIsPassedOverForTheDump(): void
    {
        $archive = $this->archive([
            '__MACOSX/._dump.sql' => "\x00\x05\x16\x07AppleDouble",
            'backup/.dump.sql'    => 'hidden',
            'backup/dump.sql'     => 'INSERT INTO `#__bsms_studies` VALUES (1);',
        ]);

        $path = Cwmrestore::extractSqlFromZip($archive, $this->target);

        $this->assertSame('INSERT INTO `#__bsms_studies` VALUES (1);', file_get_contents($path));
        $this->assertTheTestsFolderHolds($archive, $path);
    }

    /**
     * An archive with no dump in it is refused, and nothing is written.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('an archive without a dump is refused')]
    public function testAnArchiveWithoutADumpIsRefused(): void
    {
        $archive = $this->archive(['notes.txt' => 'notes', 'shell.php' => '<?php echo 1;']);

        try {
            Cwmrestore::extractSqlFromZip($archive, $this->target);
            $this->fail('An archive without a dump was accepted.');
        } catch (\RuntimeException $e) {
            $this->assertSame('No SQL file found in archive', $e->getMessage());
        }

        $this->assertTheTestsFolderHolds($archive);
    }

    /**
     * A file that is not an archive is refused.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('a file that is not an archive is refused')]
    public function testAFileThatIsNotAnArchiveIsRefused(): void
    {
        $file = $this->root . '/not-an-archive.zip';
        file_put_contents($file, 'INSERT INTO `#__bsms_studies` VALUES (1);');

        $this->expectException(\RuntimeException::class);

        Cwmrestore::extractSqlFromZip($file, $this->target);
    }

    /**
     * Build an archive in the test's folder.
     *
     * @param   array<string, string>  $entries  Each entry's name and content
     *
     * @return  string  The archive's path
     *
     * @since   __DEPLOY_VERSION__
     */
    private function archive(array $entries): string
    {
        $path = $this->root . '/archive.zip';
        $zip  = new \ZipArchive();

        $this->assertTrue($zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE));

        foreach ($entries as $name => $content) {
            $zip->addFromString($name, $content);
        }

        $zip->close();

        return $path;
    }

    /**
     * Assert that the test's folder holds exactly these files, anywhere below
     * it, and nothing else.
     *
     * @param   string  ...$expected  The files
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    private function assertTheTestsFolderHolds(string ...$expected): void
    {
        $actual = [];
        $items  = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS));

        foreach ($items as $item) {
            if ($item->isFile()) {
                $actual[] = (string) realpath($item->getPathname());
            }
        }

        $expected = array_map(static fn (string $file): string => (string) realpath($file), $expected);

        sort($actual);
        sort($expected);

        $this->assertSame($expected, $actual, 'Something else was written, or something is missing.');
    }
}
