<?php

/**
 * Unit tests for where Cwmuploadscript lets an uploaded file land.
 *
 * @package    Proclaim.UnitTest
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

namespace CWM\Component\Proclaim\Tests\Admin\Helper;

use CWM\Component\Proclaim\Administrator\Controller\CwmmediafileController;
use CWM\Component\Proclaim\Administrator\Helper\Cwmuploadscript;
use CWM\Component\Proclaim\Tests\ProclaimTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * An upload is written inside the chosen server's upload folder and nowhere
 * else, and never over a file that is already there. Every test builds its
 * own site root under the system temp folder.
 *
 * @since  __DEPLOY_VERSION__
 */
class CwmuploadscriptContainmentTest extends ProclaimTestCase
{
    /**
     * The temporary folder holding the fake site and a sibling outside it.
     *
     * @var    string
     * @since  __DEPLOY_VERSION__
     */
    private string $base = '';

    /**
     * The fake site root.
     *
     * @var    string
     * @since  __DEPLOY_VERSION__
     */
    private string $site = '';

    /**
     * Build a fake site with a media folder and a folder outside the site.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->base = (string) realpath(sys_get_temp_dir()) . '/proclaim-upload-' . bin2hex(random_bytes(6));
        $this->site = $this->base . '/site';

        mkdir($this->site . '/images/media', 0o700, true);
        mkdir($this->base . '/outside', 0o700, true);
    }

    /**
     * Remove the test's own folders and everything in them.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    protected function tearDown(): void
    {
        if (str_contains($this->base, 'proclaim-upload-') && is_dir($this->base)) {
            $items = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($this->base, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST
            );

            foreach ($items as $item) {
                $item->isDir() && !$item->isLink() ? rmdir($item->getPathname()) : unlink($item->getPathname());
            }

            rmdir($this->base);
        }

        parent::tearDown();
    }

    /**
     * Subfolders that try to leave the upload folder.
     *
     * @return  array<string, array{0: string}>  The subfolder as a request would carry it
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function escapingSubfolders(): array
    {
        return [
            'parent'           => ['..'],
            'parent then name' => ['/../x'],
            'relative parent'  => ['../x'],
            'nested parent'    => ['a/../../x'],
            'backslash parent' => ['..\\x'],
            'absolute'         => ['/etc'],
            'null byte'        => ["a\0b"],
            'drive letter'     => ['C:/x'],
        ];
    }

    /**
     * A subfolder that walks out of the upload folder is refused, and nothing
     * is created outside it.
     *
     * @param   string  $subfolder  The subfolder from the request
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[DataProvider('escapingSubfolders')]
    public function testEscapingSubfolderIsRefused(string $subfolder): void
    {
        $this->expectException(\InvalidArgumentException::class);

        try {
            Cwmuploadscript::resolveTarget($this->site, '/images/media/', $subfolder, 'sermon.mp3');
        } finally {
            $this->assertDirectoryDoesNotExist($this->site . '/x');
            $this->assertDirectoryDoesNotExist($this->base . '/x');
        }
    }

    /**
     * An empty upload folder would mean the site root, so there is nowhere to write.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testEmptyUploadFolderIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        Cwmuploadscript::resolveTarget($this->site, '', '', 'sermon.mp3');
    }

    /**
     * An upload folder that itself walks upward is refused.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testUploadFolderWithParentSegmentIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        Cwmuploadscript::resolveTarget($this->site, '/images/../../outside', '', 'sermon.mp3');
    }

    /**
     * With no subfolder the file goes straight into the upload folder.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testFileLandsInTheUploadFolder(): void
    {
        $target = Cwmuploadscript::resolveTarget($this->site, '/images/media/', '', 'sermon.mp3');

        $this->assertSame(realpath($this->site . '/images/media') . '/sermon.mp3', $target);
    }

    /**
     * A missing subfolder is created, inside the upload folder.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testMissingSubfolderIsCreatedInsideTheUploadFolder(): void
    {
        $target = Cwmuploadscript::resolveTarget($this->site, 'images/media', '2026/spring', 'sermon.mp3');

        $this->assertSame(realpath($this->site . '/images/media') . '/2026/spring/sermon.mp3', $target);
        $this->assertDirectoryExists($this->site . '/images/media/2026/spring');
    }

    /**
     * A file already there is never the target: the new one gets a numbered name.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testExistingFileIsNotOverwritten(): void
    {
        file_put_contents($this->site . '/images/media/sermon.mp3', 'original');
        file_put_contents($this->site . '/images/media/sermon-1.mp3', 'second');

        $target = Cwmuploadscript::resolveTarget($this->site, '/images/media/', '', 'sermon.mp3');

        $this->assertSame(realpath($this->site . '/images/media') . '/sermon-2.mp3', $target);
        $this->assertSame('original', file_get_contents($this->site . '/images/media/sermon.mp3'));
    }

    /**
     * A link in the folder counts as taken, even when it points nowhere.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testDanglingLinkIsNotFollowed(): void
    {
        symlink($this->base . '/outside/nothing.mp3', $this->site . '/images/media/sermon.mp3');

        $target = Cwmuploadscript::resolveTarget($this->site, '/images/media/', '', 'sermon.mp3');

        $this->assertSame(realpath($this->site . '/images/media') . '/sermon-1.mp3', $target);
    }

    /**
     * A subfolder that is a link out of the upload folder is refused.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testSubfolderLinkedOutsideIsRefused(): void
    {
        symlink($this->base . '/outside', $this->site . '/images/media/shared');

        $this->expectException(\InvalidArgumentException::class);

        Cwmuploadscript::resolveTarget($this->site, '/images/media/', 'shared', 'sermon.mp3');
    }

    /**
     * An upload folder that is a link out of the site is refused.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testUploadFolderLinkedOutsideTheSiteIsRefused(): void
    {
        symlink($this->base . '/outside', $this->site . '/images/elsewhere');

        $this->expectException(\InvalidArgumentException::class);

        Cwmuploadscript::resolveTarget($this->site, '/images/elsewhere', '', 'sermon.mp3');
    }

    /**
     * A file that would be code, or that belongs to a private folder, is refused.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testCodeAndPrivateFoldersAreRefused(): void
    {
        foreach ([['/images/media/', 'shell.php'], ['/images/media/', 'db.sql.zip'], ['/tmp/uploads', 'sermon.mp3']] as [$folder, $name]) {
            try {
                Cwmuploadscript::resolveTarget($this->site, $folder, '', $name);
                $this->fail($folder . $name . ' should have been refused');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /**
     * A file name carrying folders is cut down to its own name.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testFileNameCannotCarryAFolder(): void
    {
        $target = Cwmuploadscript::resolveTarget($this->site, '/images/media/', '', '../../x/sermon.mp3');

        $this->assertSame(realpath($this->site . '/images/media') . '/sermon.mp3', $target);
    }

    /**
     * A request that names no server has nowhere to write.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testNoServerIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        Cwmuploadscript::serverUploadPath(0);
    }

    /**
     * The upload folder comes from the server record's media settings, then
     * its server settings, and is empty when neither sets one.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testUploadFolderIsReadFromTheServerRecord(): void
    {
        $this->assertSame('/images/a/', Cwmuploadscript::uploadPathFromServerRow('{"uploadpath":"/images/a/"}', '{}'));
        $this->assertSame('/images/b/', Cwmuploadscript::uploadPathFromServerRow('{}', '{"uploadpath":" /images/b/ "}'));
        $this->assertSame('', Cwmuploadscript::uploadPathFromServerRow('', 'not json'));
    }

    /**
     * The upload endpoint asks for the media file permission, not just the
     * component's root one, before it dispatches to the handler.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testUploadHandlerRequiresTheMediaFilePermission(): void
    {
        $ref   = new \ReflectionMethod(CwmmediafileController::class, 'xhr');
        $lines = file((string) $ref->getFileName());
        $body  = implode('', \array_slice($lines, $ref->getStartLine() - 1, $ref->getEndLine() - $ref->getStartLine() + 1));

        $this->assertStringContainsString("authorise('core.create', 'com_proclaim.mediafile')", $body);
        $this->assertStringContainsString("authorise('core.edit', 'com_proclaim.mediafile')", $body);
        $this->assertLessThan(
            strpos($body, '$addon->$handler('),
            strpos($body, "'com_proclaim.mediafile'"),
            'The media file permission check must precede dispatch'
        );
    }
}
