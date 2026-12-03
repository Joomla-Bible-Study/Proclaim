<?php

/**
 * Unit tests for the files CwmbackupController accepts for an import
 *
 * @package    Proclaim.UnitTest
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

namespace CWM\Component\Proclaim\Tests\Admin\Controller;

use CWM\Component\Proclaim\Administrator\Controller\CwmbackupController;
use CWM\Component\Proclaim\Tests\ProclaimTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * An import upload is kept only when it is a dump or a zipped dump, under a
 * name the controller makes up, and a file named for an import from the tmp
 * folder must really be inside it.
 *
 * Both helpers are pure. The folder tests work in a folder of their own under
 * the system's temp directory, which tearDown() removes.
 *
 * @since  __DEPLOY_VERSION__
 */
class CwmbackupImportFilesTest extends ProclaimTestCase
{
    /**
     * The test's own folder, holding tmp, a sibling whose name starts the
     * same, and a folder outside both.
     *
     * @var    string
     * @since  __DEPLOY_VERSION__
     */
    private string $root = '';

    /**
     * Make the folders and files the path tests look for.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Random\RandomException
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->root = sys_get_temp_dir() . '/proclaim-import-files-' . bin2hex(random_bytes(4));

        foreach (['tmp', 'tmp-sibling', 'outside'] as $folder) {
            mkdir($this->root . '/' . $folder, 0o700, true);
        }

        file_put_contents($this->root . '/tmp/dump.sql', 'dump');
        file_put_contents($this->root . '/tmp-sibling/dump.sql', 'dump');
        file_put_contents($this->root . '/outside/secret.sql', 'secret');
        symlink($this->root . '/outside/secret.sql', $this->root . '/tmp/link.sql');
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
                $item->isDir() && !$item->isLink() ? rmdir($item->getPathname()) : unlink($item->getPathname());
            }

            rmdir($this->root);
        }

        parent::tearDown();
    }

    /**
     * Upload names that are kept, with the extension they keep.
     *
     * @return  array<string, array{0: string, 1: string}>  The uploaded name and the kept extension
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function keptUploads(): array
    {
        return [
            'a dump'        => ['backup.sql', 'sql'],
            'a zipped dump' => ['backup.sql.zip', 'zip'],
            'upper case'    => ['BACKUP.SQL', 'sql'],
            'a zip'         => ['site.ZIP', 'zip'],
        ];
    }

    /**
     * Upload names that are refused.
     *
     * @return  array<string, array{0: string}>  The uploaded name
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function refusedUploads(): array
    {
        return [
            'PHP'                        => ['shell.php'],
            'PHP after a dump extension' => ['dump.sql.php'],
            'PHP in another spelling'    => ['shell.phtml'],
            'no extension'               => ['dump'],
            'empty'                      => [''],
        ];
    }

    /**
     * Paths, below the test's folder, that name nothing inside tmp.
     *
     * @return  array<string, array{0: string}>  The path, relative to the test's folder
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function pathsOutsideTmp(): array
    {
        return [
            'a path that climbs out'              => ['/tmp/../outside/secret.sql'],
            'a folder whose name starts the same' => ['/tmp-sibling/dump.sql'],
            'a link inside that points outside'   => ['/tmp/link.sql'],
            'the folder itself'                   => ['/tmp'],
            'a file that does not exist'          => ['/tmp/missing.sql'],
        ];
    }

    /**
     * A dump or a zipped dump is kept under a made-up name with its own
     * extension, and no two uploads get the same name.
     *
     * @param   string  $uploaded   The name the browser sent
     * @param   string  $extension  The extension the kept file has
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \ReflectionException
     */
    #[DataProvider('keptUploads')]
    #[TestDox('a dump or a zipped dump is kept under a name of its own')]
    public function testADumpOrAZippedDumpIsKeptUnderANameOfItsOwn(string $uploaded, string $extension): void
    {
        $name = self::importUploadName($uploaded);

        $this->assertMatchesRegularExpression('/^proclaim_upload_[0-9a-f]{16}\.' . $extension . '$/', (string) $name);
        $this->assertNotSame($name, self::importUploadName($uploaded), 'Each upload gets a name of its own.');
    }

    /**
     * Any other upload is refused.
     *
     * @param   string  $uploaded  The name the browser sent
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \ReflectionException
     */
    #[DataProvider('refusedUploads')]
    #[TestDox('any other upload is refused')]
    public function testAnyOtherUploadIsRefused(string $uploaded): void
    {
        $this->assertNull(self::importUploadName($uploaded));
    }

    /**
     * A file inside tmp comes back as its real path.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \ReflectionException
     */
    #[TestDox('a file inside the tmp folder is found')]
    public function testAFileInsideTheTmpFolderIsFound(): void
    {
        $this->assertSame(
            realpath($this->root . '/tmp/dump.sql'),
            self::fileInFolder($this->root . '/tmp/dump.sql', $this->root . '/tmp')
        );
    }

    /**
     * Anything that is not a file inside tmp comes back empty.
     *
     * @param   string  $path  The path, relative to the test's folder
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \ReflectionException
     */
    #[DataProvider('pathsOutsideTmp')]
    #[TestDox('anything that is not a file inside the tmp folder is refused')]
    public function testAnythingThatIsNotAFileInsideTheTmpFolderIsRefused(string $path): void
    {
        $this->assertSame('', self::fileInFolder($this->root . $path, $this->root . '/tmp'));
    }

    /**
     * The upload handler uses these checks: it saves under importUploadName(),
     * keeps Joomla's safe-file check on, and takes only the dump out of a zip.
     * Read from the source, since the handler moves a real upload and answers
     * by closing the application.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \ReflectionException
     */
    #[TestDox('the upload handler uses these checks')]
    public function testTheUploadHandlerUsesTheseChecks(): void
    {
        $body = self::methodBody('uploadImportFileXHR');

        $this->assertStringContainsString('self::importUploadName(', $body);
        $this->assertMatchesRegularExpression('/get\(\'tmp_path\'\)\s*\.\s*\'\/\'\s*\.\s*\$name\)/', $body, 'The file is saved under the made-up name.');
        $this->assertDoesNotMatchRegularExpression('/File::upload\([^;]*,\s*true\b/', $body, "Joomla's safe-file check is turned off.");
        $this->assertStringContainsString('Cwmrestore::extractSqlFromZip(', $body);
        $this->assertStringNotContainsString('InstallerHelper', $body, 'A zip is unpacked whole again.');
    }

    /**
     * An import from the tmp folder goes through fileInFolder(), not the
     * request's path as it came.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \ReflectionException
     */
    #[TestDox('an import from the tmp folder must name a file inside it')]
    public function testAnImportFromTheTmpFolderMustNameAFileInsideIt(): void
    {
        $body = self::methodBody('prepareImportXHR');

        $this->assertStringContainsString('self::fileInFolder($source', $body);
        $this->assertStringNotContainsString('Path::clean($source)', $body);
    }

    /**
     * The source of a CwmbackupController method.
     *
     * @param   string  $method  The method's name
     *
     * @return  string  Its source, from the signature to the closing brace
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \ReflectionException
     */
    private static function methodBody(string $method): string
    {
        $reflection = new \ReflectionMethod(CwmbackupController::class, $method);
        $lines      = file((string) $reflection->getFileName());

        return implode('', \array_slice($lines, $reflection->getStartLine() - 1, $reflection->getEndLine() - $reflection->getStartLine() + 1));
    }

    /**
     * Call the controller's private importUploadName().
     *
     * @param   string  $uploaded  The name the browser sent
     *
     * @return  string|null  What it returned
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \ReflectionException
     */
    private static function importUploadName(string $uploaded): ?string
    {
        return (new \ReflectionMethod(CwmbackupController::class, 'importUploadName'))->invoke(null, $uploaded);
    }

    /**
     * Call the controller's private fileInFolder().
     *
     * @param   string  $path    The file
     * @param   string  $folder  The folder it must be inside
     *
     * @return  string  What it returned
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \ReflectionException
     */
    private static function fileInFolder(string $path, string $folder): string
    {
        return (new \ReflectionMethod(CwmbackupController::class, 'fileInFolder'))->invoke(null, $path, $folder);
    }
}
