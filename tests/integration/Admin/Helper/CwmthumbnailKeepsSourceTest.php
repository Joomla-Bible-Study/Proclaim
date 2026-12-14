<?php

/**
 * Integration tests for which source files Cwmthumbnail::create() keeps
 *
 * @package    Proclaim.IntegrationTest
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

namespace CWM\Component\Proclaim\Tests\Integration\Admin\Helper;

use CWM\Component\Proclaim\Administrator\Helper\Cwmthumbnail;
use CWM\Component\Proclaim\Tests\Integration\IntegrationTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * create() copies an image into its record's folder. It moves an upload, a file sitting
 * directly in a folder the image fields upload into, and leaves any other file where it
 * is: another record's image, as Save as Copy submits, or a file from elsewhere in the
 * media library.
 *
 * The files live under the harness root in folders of the test's own, which tearDown()
 * removes with any folder above them that setUp() had to create.
 *
 * @since  __DEPLOY_VERSION__
 */
#[CoversClass(Cwmthumbnail::class)]
class CwmthumbnailKeepsSourceTest extends IntegrationTestCase
{
    /**
     * A token unique to this test, in every file and folder name it makes.
     *
     * @var    string
     * @since  __DEPLOY_VERSION__
     */
    private string $token = '';

    /**
     * The folders setUp() created on the way to the test's folders, deepest last.
     *
     * @var    string[]
     * @since  __DEPLOY_VERSION__
     */
    private array $createdParents = [];

    /**
     * Make sure the folders the test writes under exist, noting which it created.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Random\RandomException
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->token = bin2hex(random_bytes(4));

        foreach (['images', 'images/biblestudy', 'images/biblestudy/studies'] as $parent) {
            if (!is_dir(JPATH_ROOT . '/' . $parent)) {
                mkdir(JPATH_ROOT . '/' . $parent);
                $this->createdParents[] = JPATH_ROOT . '/' . $parent;
            }
        }
    }

    /**
     * Delete every file and folder carrying the test's token, then the folders setUp()
     * created, deepest first, when empty.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    protected function tearDown(): void
    {
        $patterns = [
            JPATH_ROOT . '/images/biblestudy/studies/*' . $this->token . '*',
            JPATH_ROOT . '/images/*' . $this->token . '*',
        ];

        foreach ($patterns as $pattern) {
            foreach (glob($pattern) ?: [] as $path) {
                if (is_dir($path)) {
                    foreach (glob($path . '/*') ?: [] as $file) {
                        unlink($file);
                    }

                    rmdir($path);
                } elseif ($this->token !== '' && str_contains(basename($path), $this->token)) {
                    unlink($path);
                }
            }
        }

        foreach (array_reverse($this->createdParents) as $dir) {
            if (is_dir($dir) && \count(scandir($dir)) === 2) {
                rmdir($dir);
            }
        }

        parent::tearDown();
    }

    /**
     * Where an image comes from, and whether create() moves it.
     *
     * @return  array<string, array{string, bool}>  The source's folder, with {t} for the token, and whether it moves, by case
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function sourceProvider(): array
    {
        return [
            'another record\'s image'     => ['images/biblestudy/studies/cwm-original-{t}', false],
            'a file in the media library' => ['images/cwm-library-{t}', false],
            'an upload to the messages'   => ['images/biblestudy/studies', true],
        ];
    }

    /**
     * create() makes the copy in every case, and deletes the source only for an upload.
     *
     * @param   string  $folder  The source's folder, with {t} for the token
     * @param   bool    $moves   Whether the source is deleted after the copy
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[DataProvider('sourceProvider')]
    #[TestDox('create() from $_dataName')]
    public function testCreateKeepsOrMovesTheSource(string $folder, bool $moves): void
    {
        $folder = str_replace('{t}', $this->token, $folder);
        $source = $folder . '/photo-' . $this->token . '.jpg';

        if (!is_dir(JPATH_ROOT . '/' . $folder)) {
            mkdir(JPATH_ROOT . '/' . $folder, 0777, true);
        }

        imagejpeg(imagecreatetruecolor(40, 30), JPATH_ROOT . '/' . $source);

        $result = Cwmthumbnail::create($source, 'images/biblestudy/studies/cwm-copy-' . $this->token, 20, 'Copy ' . $this->token);

        $this->assertIsArray($result);
        $this->assertFileExists(JPATH_ROOT . '/' . $result['image'], 'The copy was not made.');
        $this->assertSame(!$moves, is_file(JPATH_ROOT . '/' . $source), $moves ? 'The upload was not moved.' : 'The source was deleted.');
    }

    /**
     * Paths, and whether each is an upload.
     *
     * @return  array<string, array{string, bool}>  The path and the expected answer, by case
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function isUploadProvider(): array
    {
        return [
            'the series upload folder'   => ['images/biblestudy/a.jpg', true],
            'the messages upload folder' => ['images/biblestudy/studies/a.jpg', true],
            'the series folder'          => ['images/biblestudy/series/a.jpg', true],
            'the teachers folder'        => ['images/biblestudy/teachers/a.jpg', true],
            'a record\'s folder'         => ['images/biblestudy/studies/talk-12/a.jpg', false],
            'the media library'          => ['images/sermons/a.jpg', false],
            'a folder with the prefix'   => ['images/biblestudy/studiesX/a.jpg', false],
            'the images folder'          => ['images/a.jpg', false],
        ];
    }

    /**
     * isUpload() is true only for a file directly in a folder the image fields upload into.
     *
     * @param   string  $path      The file, relative to the site root
     * @param   bool    $expected  Whether it is an upload
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[DataProvider('isUploadProvider')]
    #[TestDox('isUpload(): $_dataName')]
    public function testIsUpload(string $path, bool $expected): void
    {
        $this->assertSame($expected, Cwmthumbnail::isUpload($path));
    }
}
