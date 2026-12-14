<?php

/**
 * Integration tests for CwmImageTypeRepair
 *
 * @package    Proclaim.IntegrationTest
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

namespace CWM\Component\Proclaim\Tests\Integration\Admin\Helper;

use CWM\Component\Proclaim\Administrator\Helper\CwmImageTypeRepair;
use CWM\Component\Proclaim\Tests\Integration\IntegrationTestCase;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\Database\DatabaseDriver;
use Joomla\Database\ParameterType;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * The repair finds the images records use whose name doesn't match their type,
 * renames each to its real type, and points every column that holds it at the new
 * name, in whatever form the column stored it. A file whose new name is taken, or
 * that lies outside Proclaim's image folders, is left alone. When a column can't be
 * updated, the file gets its old name back.
 *
 * Every scan here is limited to the test's own folder, so it never touches another
 * record or file. The files live in that folder, which tearDown() removes with any
 * folder above it that setUp() created, and the records are rolled back.
 *
 * @since  __DEPLOY_VERSION__
 */
#[CoversClass(CwmImageTypeRepair::class)]
class CwmImageTypeRepairTest extends IntegrationTestCase
{
    /**
     * The database, inside a transaction tearDown() rolls back.
     *
     * @var    DatabaseDriver|null
     * @since  __DEPLOY_VERSION__
     */
    private ?DatabaseDriver $db = null;

    /**
     * The test's folder, relative to the harness root.
     *
     * @var    string
     * @since  __DEPLOY_VERSION__
     */
    private string $folder = '';

    /**
     * A second folder of the test's, whose mislabeled image a scan limited to the
     * first must not list.
     *
     * @var    string
     * @since  __DEPLOY_VERSION__
     */
    private string $otherFolder = '';

    /**
     * The highest folder setUp() created on the way to the test's folder, if any.
     *
     * @var    ?string
     * @since  __DEPLOY_VERSION__
     */
    private ?string $createdRoot = null;

    /**
     * Skip without a test database. Otherwise open a transaction, and make the test's
     * two folders under images/biblestudy/studies.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Random\RandomException
     */
    protected function setUp(): void
    {
        parent::setUp();

        if (!\defined('PROCLAIM_TEST_DB_AVAILABLE') || !PROCLAIM_TEST_DB_AVAILABLE) {
            $this->markTestSkipped('Database not available for integration tests');
        }

        $this->db = Factory::getContainer()->get(DatabaseDriver::class);
        $this->db->transactionStart(true);

        foreach (['images', 'images/biblestudy', 'images/biblestudy/studies'] as $parent) {
            if (!is_dir(JPATH_ROOT . '/' . $parent)) {
                $this->createdRoot ??= JPATH_ROOT . '/' . $parent;
            }
        }

        $this->folder      = 'images/biblestudy/studies/cwm_test_image_types_' . bin2hex(random_bytes(4));
        $this->otherFolder = $this->folder . '_other';
        mkdir(JPATH_ROOT . '/' . $this->folder, 0777, true);
        mkdir(JPATH_ROOT . '/' . $this->otherFolder, 0777, true);
    }

    /**
     * Roll back the records, delete the test's folders and their files, and remove any
     * empty folder setUp() created above them.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    protected function tearDown(): void
    {
        if ($this->db !== null) {
            try {
                $this->db->transactionRollback(true);
            } catch (\Throwable) {
                // Connection lost; nothing to roll back.
            }
        }

        foreach ([$this->folder, $this->otherFolder] as $relative) {
            $folder = JPATH_ROOT . '/' . $relative;

            if ($relative === '' || !is_dir($folder)) {
                continue;
            }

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

        parent::tearDown();
    }

    /**
     * find() lists the files whose name doesn't fit their content, in path order, with
     * the extension each calls for and every column that holds it, whether the column
     * stored a media marker or an escaped space.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Random\RandomException
     */
    #[TestDox('find() lists mislabeled images with every column that holds them')]
    public function testFindListsMislabeledImages(): void
    {
        $this->seed();

        $found = CwmImageTypeRepair::find($this->db, $this->folder);

        $this->assertSame(
            [$this->folder . '/gap.png', $this->folder . '/shared.png', $this->folder . '/taken.png', $this->folder . '/two words.png'],
            array_keys($found)
        );
        $this->assertSame(['jpg'], array_unique(array_column($found, 'extension')));
        $this->assertArrayHasKey($this->otherFolder . '/other.png', CwmImageTypeRepair::find($this->db, $this->otherFolder));
        $this->assertSame(
            [['#__bsms_teachers', 'image'], ['#__bsms_teachers', 'teacher_image'], ['#__bsms_podcast', 'image']],
            array_map(static fn (array $ref): array => [$ref['table'], $ref['column']], $found[$this->folder . '/shared.png']['refs'])
        );
    }

    /**
     * repairBatch() renames each image it can to its real type and updates every column
     * that holds it, to the plain new path. A file whose new name is taken is reported
     * and left alone, with its record.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Random\RandomException
     */
    #[TestDox('repairBatch() renames images and updates the records that use them')]
    public function testRepairBatchRenamesAndUpdates(): void
    {
        $ids = $this->seed();

        $result = CwmImageTypeRepair::repairBatch($this->db, '', 25, $this->folder);

        $this->assertSame(3, $result['renamed']);
        $this->assertSame(
            [['path' => $this->folder . '/taken.png', 'reason' => Text::_('JBS_ADM_IMAGE_TYPES_NAME_TAKEN')]],
            $result['failed']
        );
        $this->assertSame(0, $result['remaining']);
        $this->assertSame($this->folder . '/two words.png', $result['last']);

        foreach (['gap', 'shared', 'two words'] as $name) {
            $this->assertFileExists(JPATH_ROOT . '/' . $this->folder . '/' . $name . '.jpg');
            $this->assertFileDoesNotExist(JPATH_ROOT . '/' . $this->folder . '/' . $name . '.png');
        }

        $this->assertFileExists(JPATH_ROOT . '/' . $this->folder . '/taken.png', 'A file whose new name is taken keeps its name.');

        $this->assertSame($this->folder . '/gap.jpg', $this->value('#__bsms_studies', 'image', $ids['gap']));
        $this->assertSame($this->folder . '/taken.png', $this->value('#__bsms_studies', 'image', $ids['taken']));
        $this->assertSame($this->folder . '/fine.png', $this->value('#__bsms_studies', 'image', $ids['fine']));
        $this->assertSame($this->folder . '/shared.jpg', $this->value('#__bsms_teachers', 'image', $ids['teacher']));
        $this->assertSame($this->folder . '/shared.jpg', $this->value('#__bsms_teachers', 'teacher_image', $ids['teacher']));
        $this->assertSame($this->folder . '/shared.jpg', $this->value('#__bsms_podcast', 'image', $ids['podcast']));
        $this->assertSame($this->folder . '/two words.jpg', $this->value('#__bsms_series', 'image', $ids['series']));
        $this->assertSame($this->otherFolder . '/other.png', $this->value('#__bsms_studies', 'image', $ids['other']), 'A file outside the folder asked for was touched.');
        $this->assertFileExists(JPATH_ROOT . '/' . $this->otherFolder . '/other.png');
    }

    /**
     * A batch of one at a time moves past a file it can't rename, so the batches end:
     * four calls cover the four files, and the last one reports nothing remaining.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Random\RandomException
     */
    #[TestDox('repairBatch() moves past a file it cannot rename')]
    public function testRepairBatchMovesPastAFailure(): void
    {
        $this->seed();

        $after   = '';
        $renamed = 0;
        $failed  = 0;
        $calls   = 0;

        do {
            $result = CwmImageTypeRepair::repairBatch($this->db, $after, 1, $this->folder);
            $after  = $result['last'];
            $renamed += $result['renamed'];
            $failed += \count($result['failed']);
            $calls++;
        } while ($result['remaining'] > 0 && $calls < 10);

        $this->assertSame(4, $calls);
        $this->assertSame(3, $renamed);
        $this->assertSame(1, $failed);
    }

    /**
     * When a column no longer holds the value the scan read, the update is rolled back
     * and the file gets its old name back.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Random\RandomException
     */
    #[TestDox('repair() puts the old name back when a record cannot be updated')]
    public function testRepairPutsTheNameBackWhenARecordCannotBeUpdated(): void
    {
        $ids   = $this->seed();
        $path  = $this->folder . '/gap.png';
        $stale = [['table' => '#__bsms_studies', 'column' => 'image', 'id' => $ids['gap'], 'value' => $this->folder . '/elsewhere.png']];

        $this->assertSame(Text::_('JBS_ADM_IMAGE_TYPES_UPDATE_FAILED'), CwmImageTypeRepair::repair($this->db, $path, 'jpg', $stale));
        $this->assertFileExists(JPATH_ROOT . '/' . $path);
        $this->assertFileDoesNotExist(JPATH_ROOT . '/' . $this->folder . '/gap.jpg');
        $this->assertSame($path, $this->value('#__bsms_studies', 'image', $ids['gap']));
    }

    /**
     * A file outside Proclaim's image folders, including one reached through "..", is
     * never renamed.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('repair() leaves a file outside the image folders alone')]
    public function testRepairLeavesFilesOutsideTheImageFoldersAlone(): void
    {
        $outside = Text::_('JBS_ADM_IMAGE_TYPES_OUTSIDE');

        $this->assertSame($outside, CwmImageTypeRepair::repair($this->db, 'images/elsewhere/photo.png', 'jpg', []));
        $this->assertSame($outside, CwmImageTypeRepair::repair($this->db, 'images/biblestudy/studies/../../photo.png', 'jpg', []));
        $this->assertSame($outside, CwmImageTypeRepair::repair($this->db, $this->folder . '/script.php', 'jpg', []));
    }

    /**
     * blocker() names why an image can't be renamed: "taken" when another file has the
     * new name, "outside" for a file outside the image folders or not named as an image,
     * and null when it can be renamed.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Random\RandomException
     */
    #[TestDox('blocker() names why an image cannot be renamed')]
    public function testBlocker(): void
    {
        $this->seed();

        $this->assertNull(CwmImageTypeRepair::blocker($this->folder . '/gap.png', 'jpg'));
        $this->assertSame('taken', CwmImageTypeRepair::blocker($this->folder . '/taken.png', 'jpg'));
        $this->assertSame('outside', CwmImageTypeRepair::blocker('images/elsewhere/photo.png', 'jpg'));
        $this->assertSame('outside', CwmImageTypeRepair::blocker($this->folder . '/script.php', 'jpg'));
        $this->assertSame('outside', CwmImageTypeRepair::blocker($this->folder . '/gap.png', 'php'));
    }

    /**
     * Write the test's images and the records that use them: JPEG data named ".png"
     * for a message, a teacher and a podcast sharing one file, and a series storing an
     * escaped space; a correctly named PNG; and a mislabeled file whose ".jpg" name is
     * already taken. A message in the second folder uses one more mislabeled file.
     *
     * @return  array<string, int>  The ids of the records, by name
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Random\RandomException
     */
    private function seed(): array
    {
        foreach (['gap.png', 'shared.png', 'two words.png', 'taken.png', 'taken.jpg'] as $name) {
            imagejpeg(imagecreatetruecolor(8, 8), JPATH_ROOT . '/' . $this->folder . '/' . $name);
        }

        imagejpeg(imagecreatetruecolor(8, 8), JPATH_ROOT . '/' . $this->otherFolder . '/other.png');

        imagepng(imagecreatetruecolor(8, 8), JPATH_ROOT . '/' . $this->folder . '/fine.png');

        $marker = '#joomlaImage://local-images/' . substr($this->folder, 7) . '/shared.png?width=8&height=8';

        return [
            'gap'     => $this->insert('#__bsms_studies', ['studytitle' => 'Gap', 'studydate' => '2030-01-01 00:00:00', 'image' => $this->folder . '/gap.png']),
            'fine'    => $this->insert('#__bsms_studies', ['studytitle' => 'Fine', 'studydate' => '2030-01-01 00:00:00', 'image' => $this->folder . '/fine.png']),
            'taken'   => $this->insert('#__bsms_studies', ['studytitle' => 'Taken', 'studydate' => '2030-01-01 00:00:00', 'image' => $this->folder . '/taken.png']),
            'teacher' => $this->insert('#__bsms_teachers', [
                'teachername'   => 'Shared',
                'address'       => '',
                'image'         => $this->folder . '/shared.png',
                'teacher_image' => $this->folder . '/shared.png',
            ]),
            'podcast' => $this->insert('#__bsms_podcast', ['title' => 'Shared', 'podcastlink' => '', 'image' => $this->folder . '/shared.png' . $marker]),
            'series'  => $this->insert('#__bsms_series', ['series_text' => 'Two words', 'image' => $this->folder . '/two%20words.png']),
            'other'   => $this->insert('#__bsms_studies', ['studytitle' => 'Other', 'studydate' => '2030-01-01 00:00:00', 'image' => $this->otherFolder . '/other.png']),
        ];
    }

    /**
     * Insert an unpublished record with the given columns, and a unique alias where the
     * table has one.
     *
     * @param   string                 $table    The table
     * @param   array<string, string>  $columns  Its columns
     *
     * @return  int  Its id
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Random\RandomException
     */
    private function insert(string $table, array $columns): int
    {
        $row = (object) array_merge(
            ['published' => 0, 'access' => 1, 'language' => '*'],
            $table === '#__bsms_podcast' ? [] : ['alias' => 'cwm-test-image-types-' . bin2hex(random_bytes(4))],
            $columns
        );

        $this->db->insertObject($table, $row);

        return (int) $this->db->insertid();
    }

    /**
     * One column of one record, as stored.
     *
     * @param   string  $table   The table
     * @param   string  $column  The column
     * @param   int     $id      The record's id
     *
     * @return  string  The stored value
     *
     * @since   __DEPLOY_VERSION__
     */
    private function value(string $table, string $column, int $id): string
    {
        return (string) $this->db->setQuery(
            $this->db->createQuery()
                ->select($this->db->quoteName($column))
                ->from($this->db->quoteName($table))
                ->where($this->db->quoteName('id') . ' = :id')
                ->bind(':id', $id, ParameterType::INTEGER)
        )->loadResult();
    }
}
