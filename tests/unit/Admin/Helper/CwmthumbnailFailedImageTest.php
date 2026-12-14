<?php

/**
 * Part of Proclaim Package
 *
 * @package    Proclaim.Tests
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

namespace CWM\Component\Proclaim\Tests\Admin\Helper;

use CWM\Component\Proclaim\Administrator\Helper\Cwmthumbnail;
use CWM\Component\Proclaim\Tests\ProclaimTestCase;
use Joomla\CMS\Language\Text;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * What a save does with an image that fails validation, which extension a copy of an
 * image file takes, and which paths lie inside Proclaim's image folders.
 *
 * @since  __DEPLOY_VERSION__
 */
#[CoversClass(Cwmthumbnail::class)]
class CwmthumbnailFailedImageTest extends ProclaimTestCase
{
    /**
     * Files the tests wrote, removed in tearDown().
     *
     * @var    string[]
     * @since  __DEPLOY_VERSION__
     */
    private array $files = [];

    /**
     * Remove the files the tests wrote.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }

        $this->files = [];

        parent::tearDown();
    }

    /**
     * A submitted image, a record's stored one, and whether the save keeps the stored one.
     *
     * @return  array<string, array{string, ?string, bool}>  The cases, by name
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function keepsStoredImageProvider(): array
    {
        $path = 'images/biblestudy/studies/a-1/a.png';

        return [
            'the same path'                => [$path, $path, true],
            'stored with the media marker' => [$path, $path . '#joomlaImage://local-images/biblestudy/studies/a-1/a.png?width=300&height=169', true],
            'stored with an escaped space' => ['images/biblestudy/studies/a-1/my photo.png', 'images/biblestudy/studies/a-1/my%20photo.png', true],
            'a different image'            => ['images/biblestudy/studies/a-1/b.png', $path, false],
            'a record with no image'       => [$path, '', false],
            'a new record'                 => [$path, null, false],
            'nothing submitted'            => ['', '', false],
        ];
    }

    /**
     * keepsStoredImage() is true only when the submitted image is the one the record has.
     *
     * @param   string   $submitted  The submitted image, as mediaFieldPath() returns it
     * @param   ?string  $stored     The record's stored image, or null for a new record
     * @param   bool     $expected   Whether the save keeps the stored image
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[DataProvider('keepsStoredImageProvider')]
    #[TestDox('keepsStoredImage(): $_dataName')]
    public function testKeepsStoredImage(string $submitted, ?string $stored, bool $expected): void
    {
        $this->assertSame($expected, Cwmthumbnail::keepsStoredImage($submitted, $stored));
    }

    /**
     * For an existing record, withoutImageChange() drops the image columns, so the save
     * leaves what is stored, and keeps everything else.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('an existing record keeps its stored image columns')]
    public function testAnExistingRecordKeepsItsStoredColumns(): void
    {
        $data = ['id' => 5, 'studytitle' => 'Kept', 'image' => 'b.png', 'thumbnailm' => 'thumb_b.jpg'];

        $this->assertSame(
            ['id' => 5, 'studytitle' => 'Kept'],
            Cwmthumbnail::withoutImageChange($data, ['image', 'thumbnailm'], 'a.png')
        );
        $this->assertSame(
            ['id' => 5, 'studytitle' => 'Kept'],
            Cwmthumbnail::withoutImageChange($data, ['image', 'thumbnailm'], ''),
            'A record without an image keeps having none.'
        );
    }

    /**
     * For a new record, withoutImageChange() empties every image column.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('a new record is saved without an image')]
    public function testANewRecordIsSavedWithoutAnImage(): void
    {
        $this->assertSame(
            ['id' => 0, 'image' => '', 'teacher_image' => '', 'teacher_thumbnail' => ''],
            Cwmthumbnail::withoutImageChange(
                ['id' => 0, 'image' => 'b.png'],
                ['image', 'teacher_image', 'teacher_thumbnail'],
                null
            )
        );
    }

    /**
     * An image of one type under a name with some extension, and the extension a copy takes.
     *
     * @return  array<string, array{string, string, string}>  The content's type, the name's extension and the copy's, by case
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function fittingExtensionProvider(): array
    {
        return [
            'a JPEG named .png'  => ['jpeg', 'png', 'jpg'],
            'a PNG named .jpg'   => ['png', 'jpg', 'png'],
            'a GIF named .png'   => ['gif', 'png', 'gif'],
            'a WebP named .jpg'  => ['webp', 'jpg', 'webp'],
            'a JPEG named .jpeg' => ['jpeg', 'jpeg', 'jpeg'],
            'a JPEG named .JPG'  => ['jpeg', 'JPG', 'jpg'],
            'a PNG named .png'   => ['png', 'png', 'png'],
        ];
    }

    /**
     * fittingExtension() keeps a name's extension when it fits the content and otherwise
     * gives the one for the content's type.
     *
     * @param   string  $type      The image type to write: jpeg, png, gif or webp
     * @param   string  $name      The extension the file is named with
     * @param   string  $expected  The extension a copy takes
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[DataProvider('fittingExtensionProvider')]
    #[TestDox('fittingExtension(): $_dataName')]
    public function testFittingExtension(string $type, string $name, string $expected): void
    {
        $this->assertSame($expected, Cwmthumbnail::fittingExtension($this->imageFile($type, $name)));
    }

    /**
     * A file that isn't an image keeps its own extension, as does one that doesn't exist.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('a file that is not an image keeps its extension')]
    public function testAFileThatIsNotAnImageKeepsItsExtension(): void
    {
        $text = sys_get_temp_dir() . '/proclaim_fitting_' . uniqid('', true) . '.png';
        file_put_contents($text, 'not an image');
        $this->files[] = $text;

        $this->assertSame('png', Cwmthumbnail::fittingExtension($text));
        $this->assertSame('png', Cwmthumbnail::fittingExtension(sys_get_temp_dir() . '/proclaim_missing_' . uniqid('', true) . '.png'));
    }

    /**
     * A refused image gets the validation error. A kept one gets a warning, which names
     * the file's real type when only its name is wrong.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('failedImageMessage() refuses with an error and keeps with a warning')]
    public function testFailedImageMessage(): void
    {
        $mislabeled = $this->imageFile('jpeg', 'png');
        $missing    = sys_get_temp_dir() . '/proclaim_missing_' . uniqid('', true) . '.png';

        $this->assertSame(
            [Text::sprintf('JBS_STY_IMAGE_VALIDATION_FAILED', 'why'), 'error'],
            Cwmthumbnail::failedImageMessage(false, $mislabeled, 'why')
        );
        $this->assertSame(
            [Text::sprintf('JBS_STY_IMAGE_KEPT_MISLABELED', 'JPG', 'png'), 'warning'],
            Cwmthumbnail::failedImageMessage(true, $mislabeled, 'why')
        );
        $this->assertSame(
            [Text::sprintf('JBS_STY_IMAGE_KEPT_INVALID', 'why'), 'warning'],
            Cwmthumbnail::failedImageMessage(true, $missing, 'why')
        );
    }

    /**
     * Paths, and whether each lies inside Proclaim's image folders.
     *
     * @return  array<string, array{string, bool}>  The path and the expected answer, by case
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function withinImageFoldersProvider(): array
    {
        return [
            'a message image'          => ['images/biblestudy/studies/a-1/a.png', true],
            'a series image'           => ['images/biblestudy/series/s-1/s.jpg', true],
            'a teacher image'          => ['images/biblestudy/teachers/t-1/t.jpg', true],
            'another folder'           => ['images/sermons/a.png', false],
            'a folder with the prefix' => ['images/biblestudy/studiesX/a.png', false],
            'climbing out with ..'     => ['images/biblestudy/studies/../../a.png', false],
        ];
    }

    /**
     * withinImageFolders() is true only inside Proclaim's own image folders.
     *
     * @param   string  $path      The path, relative to the site root
     * @param   bool    $expected  Whether it lies inside those folders
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[DataProvider('withinImageFoldersProvider')]
    #[TestDox('withinImageFolders(): $_dataName')]
    public function testWithinImageFolders(string $path, bool $expected): void
    {
        $this->assertSame($expected, Cwmthumbnail::withinImageFolders($path));
    }

    /**
     * Write a small image of one type under a name with the given extension.
     *
     * @param   string  $type       The image type: jpeg, png, gif or webp
     * @param   string  $extension  The extension to name the file with
     *
     * @return  string  The file's path
     *
     * @since   __DEPLOY_VERSION__
     */
    private function imageFile(string $type, string $extension): string
    {
        if ($type === 'webp' && !\function_exists('imagewebp')) {
            $this->markTestSkipped('This GD build cannot write WebP.');
        }

        $file  = sys_get_temp_dir() . '/proclaim_fitting_' . uniqid('', true) . '.' . $extension;
        $image = imagecreatetruecolor(8, 8);

        match ($type) {
            'jpeg' => imagejpeg($image, $file),
            'png'  => imagepng($image, $file),
            'gif'  => imagegif($image, $file),
            'webp' => imagewebp($image, $file),
        };

        $this->files[] = $file;

        return $file;
    }
}
