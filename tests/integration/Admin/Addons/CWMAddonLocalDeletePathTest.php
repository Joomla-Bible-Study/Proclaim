<?php

/**
 * Tests for where the Local server addon looks for a file it deletes
 *
 * @package    Proclaim.IntegrationTest
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

namespace CWM\Component\Proclaim\Tests\Integration\Admin\Addons;

use CWM\Component\Proclaim\Administrator\Addons\Servers\Local\CWMAddonLocal;
use CWM\Component\Proclaim\Tests\Integration\IntegrationTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * A stored filename that starts with a slash names the same file as one that
 * doesn't, as it does for playback, so deleting the media file deletes it.
 *
 * deletePath() is pure, so these tests use a made-up site root and touch no
 * file.
 *
 * @since  __DEPLOY_VERSION__
 */
class CWMAddonLocalDeletePathTest extends IntegrationTestCase
{
    /**
     * Stored filenames and the file each names, under a site at /site whose
     * Local server uses images/biblestudy/media.
     *
     * @return  array<string, array{0: string, 1: string}>  The stored filename and the path it names
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function storedFilenames(): array
    {
        return [
            'site-relative'                => ['images/biblestudy/media/test.mp3', '/site/images/biblestudy/media/test.mp3'],
            'site-relative, leading slash' => ['/images/biblestudy/media/test.mp3', '/site/images/biblestudy/media/test.mp3'],
            'site-relative, two slashes'   => ['//media/sermons/test.mp3', '/site/media/sermons/test.mp3'],
            "in the server's folder"       => ['talk.mp3', '/site/images/biblestudy/media/talk.mp3'],
            'sample data, leading slash'   => ['/MediaFiles/2015/2015-008.mp3', '/site/images/biblestudy/media/MediaFiles/2015/2015-008.mp3'],
        ];
    }

    /**
     * Each stored filename names the file playback plays.
     *
     * @param   string  $filename  The stored filename
     * @param   string  $expected  The path it names
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[DataProvider('storedFilenames')]
    #[TestDox('a stored filename names the file playback plays')]
    public function testAStoredFilenameNamesTheFilePlaybackPlays(string $filename, string $expected): void
    {
        $this->assertSame($expected, CWMAddonLocal::deletePath($filename, 'images/biblestudy/media', '/site'));
    }

    /**
     * The server's folder is joined the same way however its slashes are written.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox("the server's folder is used however its slashes are written")]
    public function testTheServersFolderIsUsedHoweverItsSlashesAreWritten(): void
    {
        $this->assertSame('/site/images/sermons/a.mp3', CWMAddonLocal::deletePath('a.mp3', '/images/sermons/', '/site'));
    }

    /**
     * A filename that is only slashes names nothing, so nothing is deleted.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('a filename of only slashes names nothing')]
    public function testAFilenameOfOnlySlashesNamesNothing(): void
    {
        $this->assertSame('', CWMAddonLocal::deletePath('/', 'images/biblestudy/media', '/site'));
    }

    /**
     * deleteFile() finds the file through deletePath(). Read from the source,
     * since it deletes from the real site.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('deleting a media file looks for it through deletePath()')]
    public function testDeletingAMediaFileLooksForItThroughDeletePath(): void
    {
        $method = new \ReflectionMethod(CWMAddonLocal::class, 'deleteFile');
        $lines  = file((string) $method->getFileName());
        $body   = implode('', \array_slice($lines, $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1));

        $this->assertStringContainsString('self::deletePath($filename', $body);
    }
}
