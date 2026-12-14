<?php

/**
 * Integration tests for the name Cwmthumbnail::create() gives a copy, and for
 * Cwmthumbnail::storedImage().
 *
 * @package    Proclaim.IntegrationTest
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

namespace CWM\Component\Proclaim\Tests\Integration\Admin\Helper;

use CWM\Component\Proclaim\Administrator\Helper\Cwmthumbnail;
use CWM\Component\Proclaim\Tests\Integration\IntegrationTestCase;
use Joomla\CMS\Factory;
use Joomla\Database\DatabaseDriver;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * create() names the copy of an image by its content, so a JPEG saved as ".png"
 * becomes ".jpg", while a correctly named image keeps its name's extension.
 * storedImage() reads the image a record has before a save replaces it.
 *
 * The images are written to a folder of their own under the harness root, removed
 * in tearDown() with any folder above it that setUp() had to create.
 *
 * @since  __DEPLOY_VERSION__
 */
#[CoversClass(Cwmthumbnail::class)]
class CwmthumbnailCopyNameTest extends IntegrationTestCase
{
    /**
     * The test's folder, relative to the harness root.
     *
     * @var    string
     * @since  __DEPLOY_VERSION__
     */
    private string $folder = '';

    /**
     * The highest folder setUp() created on the way to the test's folder, if any.
     *
     * @var    ?string
     * @since  __DEPLOY_VERSION__
     */
    private ?string $createdRoot = null;

    /**
     * The database, inside a transaction the storedImage() test rolls back.
     *
     * @var    DatabaseDriver|null
     * @since  __DEPLOY_VERSION__
     */
    private ?DatabaseDriver $db = null;

    /**
     * Make a folder of the test's own under images/biblestudy/studies, noting the
     * highest folder that had to be created for it.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Random\RandomException
     */
    protected function setUp(): void
    {
        parent::setUp();

        foreach (['images', 'images/biblestudy', 'images/biblestudy/studies'] as $parent) {
            if (!is_dir(JPATH_ROOT . '/' . $parent)) {
                $this->createdRoot ??= JPATH_ROOT . '/' . $parent;
            }
        }

        $this->folder = 'images/biblestudy/studies/cwm_test_copy_name_' . bin2hex(random_bytes(4));
        mkdir(JPATH_ROOT . '/' . $this->folder, 0777, true);
    }

    /**
     * Delete the files in the test's folder and the folder, then any empty folder
     * setUp() created above it, and roll back the database.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    protected function tearDown(): void
    {
        $folder = JPATH_ROOT . '/' . $this->folder;

        if ($this->folder !== '' && is_dir($folder)) {
            foreach (glob($folder . '/*') ?: [] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }

            rmdir($folder);
        }

        if ($this->createdRoot !== null) {
            $dir = JPATH_ROOT . '/images/biblestudy/studies';

            while (\strlen($dir) >= \strlen($this->createdRoot) && is_dir($dir) && \count(scandir($dir)) === 2) {
                rmdir($dir);
                $dir = \dirname($dir);
            }
        }

        if ($this->db !== null) {
            try {
                $this->db->transactionRollback(true);
            } catch (\Throwable) {
                // Connection lost; nothing to roll back.
            }
        }

        parent::tearDown();
    }

    /**
     * A JPEG saved under a ".png" name, as thumbnails before 10.1 were, is copied
     * under ".jpg", and the copy passes validation.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('a copy of a JPEG named .png is named .jpg')]
    public function testACopyOfAMislabeledImageTakesItsRealExtension(): void
    {
        $this->writeImage('photo.png', 'jpeg');

        $result = Cwmthumbnail::create($this->folder . '/photo.png', $this->folder, 20, 'Photo');

        $this->assertIsArray($result);
        $this->assertStringEndsWith('.jpg', $result['image']);
        $this->assertSame('image/jpeg', (new \finfo(FILEINFO_MIME_TYPE))->file(JPATH_ROOT . '/' . $result['image']));
        $this->assertTrue(Cwmthumbnail::validate(JPATH_ROOT . '/' . $result['image'])['valid']);
    }

    /**
     * A correctly named image keeps its name's extension, ".jpeg" included.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('a copy of a correctly named image keeps its extension')]
    public function testACopyOfACorrectlyNamedImageKeepsItsExtension(): void
    {
        $this->writeImage('drawing.png', 'png');
        $this->writeImage('picture.jpeg', 'jpeg');

        $png  = Cwmthumbnail::create($this->folder . '/drawing.png', $this->folder, 20, 'Drawing');
        $jpeg = Cwmthumbnail::create($this->folder . '/picture.jpeg', $this->folder, 20, 'Picture');

        $this->assertIsArray($png);
        $this->assertIsArray($jpeg);
        $this->assertStringEndsWith('.png', $png['image']);
        $this->assertStringEndsWith('.jpeg', $jpeg['image']);
    }

    /**
     * storedImage() gives a record's image, '' when it has none, and null for a new
     * record or one that doesn't exist.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('storedImage() reads the image a record has')]
    public function testStoredImageReadsTheRecordsImage(): void
    {
        if (!\defined('PROCLAIM_TEST_DB_AVAILABLE') || !PROCLAIM_TEST_DB_AVAILABLE) {
            $this->markTestSkipped('Database not available for integration tests');
        }

        $this->db = Factory::getContainer()->get(DatabaseDriver::class);
        $this->db->transactionStart(true);

        $withImage    = $this->insertSeries('Stored image series', 'images/biblestudy/series/s-1/s.jpg');
        $withoutImage = $this->insertSeries('No image series', null);

        $this->assertSame('images/biblestudy/series/s-1/s.jpg', Cwmthumbnail::storedImage($this->db, '#__bsms_series', $withImage));
        $this->assertSame('', Cwmthumbnail::storedImage($this->db, '#__bsms_series', $withoutImage));
        $this->assertNull(Cwmthumbnail::storedImage($this->db, '#__bsms_series', 0));
        $this->assertNull(Cwmthumbnail::storedImage($this->db, '#__bsms_series', $withImage + 1000000));
    }

    /**
     * Write a small image of one type into the test's folder.
     *
     * @param   string  $name  The file name, extension included
     * @param   string  $type  The image type: jpeg or png
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    private function writeImage(string $name, string $type): void
    {
        $image = imagecreatetruecolor(40, 30);
        $file  = JPATH_ROOT . '/' . $this->folder . '/' . $name;

        $type === 'png' ? imagepng($image, $file) : imagejpeg($image, $file);
    }

    /**
     * Insert a series with the given image.
     *
     * @param   string   $title  Its title
     * @param   ?string  $image  Its image, or null for none
     *
     * @return  int  Its id
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Random\RandomException
     */
    private function insertSeries(string $title, ?string $image): int
    {
        $row = (object) [
            'series_text' => $title,
            'alias'       => 'cwm-test-stored-image-' . bin2hex(random_bytes(4)),
            'image'       => $image,
            'published'   => 0,
            'access'      => 1,
            'language'    => '*',
        ];

        $this->db->insertObject('#__bsms_series', $row);

        return (int) $this->db->insertid();
    }
}
