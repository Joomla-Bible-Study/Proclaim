<?php

/**
 * Integration test for saving a message, series or teacher whose image fails validation
 *
 * @package    Proclaim.IntegrationTest
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

namespace CWM\Component\Proclaim\Tests\Integration\Admin\Model;

use CWM\Component\Proclaim\Administrator\Helper\Cwmthumbnail;
use CWM\Component\Proclaim\Administrator\Model\CwmmessageModel;
use CWM\Component\Proclaim\Administrator\Model\CwmserieModel;
use CWM\Component\Proclaim\Administrator\Model\CwmteacherModel;
use CWM\Component\Proclaim\Tests\Integration\IntegrationTestCase;
use Joomla\CMS\Extension\ComponentInterface;
use Joomla\CMS\Extension\ExtensionHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\Form\FormFactoryInterface;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\Factory\MVCFactory;
use Joomla\CMS\MVC\Model\AdminModel;
use Joomla\CMS\Plugin\PluginHelper;
use Joomla\CMS\Table\Asset;
use Joomla\CMS\User\User;
use Joomla\Database\DatabaseDriver;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;
use Joomla\DI\ServiceProviderInterface;
use Joomla\Event\DispatcherInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * A save whose image fails validation never replaces or clears the image a record
 * already has. The record's own image, submitted unchanged, is kept with a warning.
 * A new or changed image is refused with an error, and the record keeps what it had.
 * A new record is saved without an image.
 *
 * Each image is a path to a file that doesn't exist, which fails validation as a
 * mislabeled file does, so no files are written. The saves write #__assets rows,
 * which commit the open transaction, so tearDown() deletes the records and their
 * assets by hand.
 *
 * @since  10.7.16
 */
#[CoversClass(CwmmessageModel::class)]
#[CoversClass(CwmserieModel::class)]
#[CoversClass(CwmteacherModel::class)]
#[CoversClass(Cwmthumbnail::class)]
class FailedImageSaveTest extends IntegrationTestCase
{
    /**
     * Each record type's model, table, title column, asset name prefix, image columns,
     * image folder, and the image columns its edit form sends as hidden fields.
     *
     * @var    array<string, array<string, mixed>>
     * @since  10.7.16
     */
    private const array TYPES = [
        'message' => [
            'model'   => 'Cwmmessage',
            'table'   => '#__bsms_studies',
            'title'   => 'studytitle',
            'asset'   => 'com_proclaim.message.',
            'columns' => ['image', 'thumbnailm'],
            'folder'  => 'images/biblestudy/studies/',
            'hidden'  => ['thumbnailm'],
        ],
        'series' => [
            'model'   => 'Cwmserie',
            'table'   => '#__bsms_series',
            'title'   => 'series_text',
            'asset'   => 'com_proclaim.serie.',
            'columns' => ['image', 'series_thumbnail'],
            'folder'  => 'images/biblestudy/series/',
            'hidden'  => ['series_thumbnail'],
        ],
        'teacher' => [
            'model'   => 'Cwmteacher',
            'table'   => '#__bsms_teachers',
            'title'   => 'teachername',
            'asset'   => 'com_proclaim.teacher.',
            'columns' => ['image', 'teacher_image', 'teacher_thumbnail'],
            'folder'  => 'images/biblestudy/teachers/',
            'hidden'  => ['teacher_image'],
        ],
    ];

    /**
     * Why each image here fails validation.
     *
     * @var    string
     * @since  10.7.16
     */
    private const string FAILURE = 'File not found or not readable';

    /**
     * The database; setUp() opens a transaction on it.
     *
     * @var    DatabaseDriver|null
     * @since  10.7.16
     */
    private ?DatabaseDriver $db = null;

    /**
     * The identity before the test switched to a Super User.
     *
     * @var    mixed
     * @since  10.7.16
     */
    private mixed $savedIdentity = null;

    /**
     * Factory::$language as it was before silenceDateLanguageWarnings() replaced it.
     *
     * @var    mixed
     * @since  10.7.16
     */
    private mixed $previousFactoryLanguage = null;

    /**
     * PluginHelper's static plugin cache, which setUp() primes empty and tearDown() resets.
     *
     * @var    \ReflectionProperty|null
     * @since  10.7.16
     */
    private ?\ReflectionProperty $pluginCacheProperty = null;

    /**
     * The records the test made, as [type, id], deleted afterwards with their assets.
     *
     * @var    array<int, array{string, int}>
     * @since  10.7.16
     */
    private array $records = [];

    /**
     * The id of the record the last save() wrote.
     *
     * @var    int
     * @since  10.7.16
     */
    private int $lastSavedId = 0;

    /**
     * Skip without a test database or a Super User. Otherwise silence date language
     * warnings, act as that Super User, open a transaction, register the real Proclaim
     * component, and keep content plugins from booting.
     *
     * @return  void
     *
     * @since   10.7.16
     * @throws  \Exception
     */
    protected function setUp(): void
    {
        parent::setUp();

        if (!\defined('PROCLAIM_TEST_DB_AVAILABLE') || !PROCLAIM_TEST_DB_AVAILABLE) {
            $this->markTestSkipped('Database not available for integration tests');
        }

        $this->previousFactoryLanguage = $this->silenceDateLanguageWarnings();

        $app                 = Factory::getApplication();
        $this->savedIdentity = $app->getIdentity();

        $db        = Factory::getContainer()->get(DatabaseDriver::class);
        $superUser = (int) $db->setQuery(
            'SELECT ' . $db->quoteName('user_id') . ' FROM ' . $db->quoteName('#__user_usergroup_map')
            . ' WHERE ' . $db->quoteName('group_id') . ' = 8',
            0,
            1
        )->loadResult();

        if ($superUser === 0) {
            $this->markTestSkipped('No Super User available to authorise the save');
        }

        $app->loadIdentity(User::getInstance($superUser));

        $this->db = $db;
        $this->db->transactionStart(true);

        // save() boots com_proclaim and fires content events, which this harness
        // can't resolve on its own.
        $container = Factory::getContainer()->createChild();
        /** @var ServiceProviderInterface $provider */
        $provider = require \dirname(__DIR__, 4) . '/admin/services/provider.php';
        $provider->register($container);
        ExtensionHelper::$extensions[ComponentInterface::class]['proclaim'] = $container->get(ComponentInterface::class);

        $this->pluginCacheProperty = new \ReflectionProperty(PluginHelper::class, 'plugins');
        $this->pluginCacheProperty->setValue(null, []);
    }

    /**
     * Roll back, delete the records with their asset rows, restore the identity and
     * language, and reset PluginHelper's plugin cache.
     *
     * @return  void
     *
     * @since   10.7.16
     * @throws  \Exception
     */
    protected function tearDown(): void
    {
        if ($this->db !== null) {
            try {
                $this->db->transactionRollback(true);
            } catch (\Throwable) {
                // The connection may have gone; the deletes below still run.
            }

            try {
                foreach ($this->records as [$type, $id]) {
                    $asset = new Asset($this->db);

                    if ($asset->loadByName(self::TYPES[$type]['asset'] . $id)) {
                        $asset->delete();
                    }

                    // A plain DELETE: the tables' delete() also removes the record's image folder.
                    $this->db->setQuery(
                        $this->db->createQuery()
                            ->delete($this->db->quoteName(self::TYPES[$type]['table']))
                            ->where($this->db->quoteName('id') . ' = :id')
                            ->bind(':id', $id, ParameterType::INTEGER)
                    )->execute();
                }
            } finally {
                $this->records = [];
                Factory::getApplication()->loadIdentity($this->savedIdentity);
                Factory::$language = $this->previousFactoryLanguage;
            }
        }

        if ($this->pluginCacheProperty !== null) {
            $this->pluginCacheProperty->setValue(null, null);
            $this->pluginCacheProperty = null;
        }

        parent::tearDown();
    }

    /**
     * The record types.
     *
     * @return  array<string, array{string}>  Each type's key, by name
     *
     * @since   10.7.16
     */
    public static function typeProvider(): array
    {
        return ['a message' => ['message'], 'a series' => ['series'], 'a teacher' => ['teacher']];
    }

    /**
     * Saving a record with the image it already has, which fails validation, keeps
     * the image and its thumbnails, with a warning and no error.
     *
     * @param   string  $type  The record type
     *
     * @return  void
     *
     * @since   10.7.16
     * @throws  \Exception
     */
    #[DataProvider('typeProvider')]
    #[TestDox('$_dataName keeps its own image when that image fails validation')]
    public function testTheRecordsOwnImageIsKept(string $type): void
    {
        $stored = $this->storedColumns($type, 'kept');
        $id     = $this->insertRecord($type, $stored);

        $messages = $this->save($type, $id, $stored['image'], $stored);

        $this->assertSame($stored, $this->columns($type, $id));
        $this->assertContains(Text::sprintf('JBS_STY_IMAGE_KEPT_INVALID', self::FAILURE), $messages['warning'] ?? []);
        $this->assertNotContains(Text::sprintf('JBS_STY_IMAGE_VALIDATION_FAILED', self::FAILURE), $messages['error'] ?? []);
    }

    /**
     * Saving a record with a different image that fails validation refuses it, with
     * an error, and the record keeps the image and thumbnails it had.
     *
     * @param   string  $type  The record type
     *
     * @return  void
     *
     * @since   10.7.16
     * @throws  \Exception
     */
    #[DataProvider('typeProvider')]
    #[TestDox('$_dataName refuses a changed image that fails validation and keeps its own')]
    public function testAChangedImageIsRefused(string $type): void
    {
        $stored = $this->storedColumns($type, 'before');
        $id     = $this->insertRecord($type, $stored);

        $messages = $this->save($type, $id, self::TYPES[$type]['folder'] . 'cwm-test-' . bin2hex(random_bytes(4)) . '/after.png', $stored);

        $this->assertSame($stored, $this->columns($type, $id));
        $this->assertContains(Text::sprintf('JBS_STY_IMAGE_VALIDATION_FAILED', self::FAILURE), $messages['error'] ?? []);
        $this->assertNotContains(Text::sprintf('JBS_STY_IMAGE_KEPT_INVALID', self::FAILURE), $messages['warning'] ?? []);
    }

    /**
     * A new record whose image fails validation is saved without an image, with an error.
     *
     * @param   string  $type  The record type
     *
     * @return  void
     *
     * @since   10.7.16
     * @throws  \Exception
     */
    #[DataProvider('typeProvider')]
    #[TestDox('$_dataName saved new with a failing image is saved without one')]
    public function testANewRecordIsSavedWithoutTheImage(string $type): void
    {
        $messages = $this->save($type, 0, self::TYPES[$type]['folder'] . 'cwm-test-' . bin2hex(random_bytes(4)) . '/new.png');
        $id       = $this->lastSavedId;

        $this->assertGreaterThan(0, $id);
        $this->assertSame(array_fill_keys(self::TYPES[$type]['columns'], ''), $this->columns($type, $id));
        $this->assertContains(Text::sprintf('JBS_STY_IMAGE_VALIDATION_FAILED', self::FAILURE), $messages['error'] ?? []);
    }

    /**
     * A thumbnail path posted with the form is never stored: the record keeps its own
     * thumbnail, or has none, whatever the form sent.
     *
     * @param   string  $type  The record type
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    #[DataProvider('typeProvider')]
    #[TestDox('$_dataName ignores a thumbnail path posted with the form')]
    public function testAPostedThumbnailIsNeverStored(string $type): void
    {
        $stored    = $this->storedColumns($type, 'own');
        $id        = $this->insertRecord($type, $stored);
        $thumbnail = array_values(array_filter(
            self::TYPES[$type]['columns'],
            static fn (string $column): bool => str_contains($column, 'thumbnail')
        ))[0];
        $posted    = self::TYPES[$type]['folder'] . 'planted-thumb.jpg';

        // No image, and a component image: the two saves that store the form's other fields as sent.
        foreach (['', 'media/com_proclaim/images/cwm-test.png'] as $image) {
            $this->save($type, $id, $image, $stored, [$thumbnail => $posted]);

            $this->assertNotSame($posted, $this->columns($type, $id)[$thumbnail]);
        }
    }

    /**
     * Save a record of the given type with an image, through its real model, and
     * return the messages the save added, by type. The hidden image fields carry the
     * record's stored values, as the edit form loads them.
     *
     * @param   string                 $type    The record type
     * @param   int                    $id      The record's id, 0 for a new record
     * @param   string                 $image   The image to submit
     * @param   array<string, string>  $stored  The record's stored image columns, empty for a new record
     * @param   array<string, string>  $extra   Further posted values, which replace the hidden fields'
     *
     * @return  array<string, string[]>  The messages the save added, by message type
     *
     * @since   10.7.16
     * @throws  \Exception
     */
    private function save(string $type, int $id, string $image, array $stored = [], array $extra = []): array
    {
        $title = 'Failed image test ' . bin2hex(random_bytes(4));
        $data  = ['id' => $id, self::TYPES[$type]['title'] => $title, 'image' => $image];

        // The fields the edit form always sends.
        foreach (self::TYPES[$type]['hidden'] as $column) {
            $data[$column] = $stored[$column] ?? '';
        }

        $data = array_merge($data, $extra);

        if ($id === 0) {
            $data['alias'] = '';
        }

        if ($type === 'teacher') {
            $data['contact'] = 0;
            $data['address'] = '';
        }

        $before = self::messagesByType(Factory::getApplication()->getMessageQueue());
        $model  = $this->createModel(self::TYPES[$type]['model']);

        $this->assertTrue($model->save($data), 'The save failed.');

        $this->lastSavedId = (int) $model->getState($model->getName() . '.id');

        if ($id === 0) {
            $this->records[] = [$type, $this->lastSavedId];
        }

        $after = self::messagesByType(Factory::getApplication()->getMessageQueue());
        $added = [];

        foreach ($after as $messageType => $texts) {
            $added[$messageType] = \array_slice($texts, \count($before[$messageType] ?? []));
        }

        return $added;
    }

    /**
     * The application's message queue as lists of texts by message type. The console
     * application keys its queue by type; a web one lists type and message pairs.
     *
     * @param   array  $queue  The queue
     *
     * @return  array<string, string[]>  The texts, by message type
     *
     * @since   10.7.16
     */
    private static function messagesByType(array $queue): array
    {
        $byType = [];

        foreach ($queue as $key => $entry) {
            if (\is_array($entry) && isset($entry['type'], $entry['message'])) {
                $byType[$entry['type']][] = (string) $entry['message'];
            } elseif (\is_array($entry)) {
                foreach ($entry as $text) {
                    $byType[$key][] = (string) $text;
                }
            }
        }

        return $byType;
    }

    /**
     * Image columns for a record, each a path to a file that doesn't exist.
     *
     * @param   string  $type  The record type
     * @param   string  $name  The image's file name, without extension
     *
     * @return  array<string, string>  The values, by column
     *
     * @since   10.7.16
     * @throws  \Random\RandomException
     */
    private function storedColumns(string $type, string $name): array
    {
        $folder = self::TYPES[$type]['folder'] . 'cwm-test-' . bin2hex(random_bytes(4)) . '/';
        $values = [];

        foreach (self::TYPES[$type]['columns'] as $column) {
            $values[$column] = str_ends_with($column, 'thumbnail') || $column === 'thumbnailm'
                ? $folder . 'thumb_' . $name . '.jpg'
                : $folder . $name . '.png';
        }

        return $values;
    }

    /**
     * Insert a record of the given type with the given image columns.
     *
     * @param   string                 $type     The record type
     * @param   array<string, string>  $columns  Its image columns
     *
     * @return  int  Its id
     *
     * @since   10.7.16
     * @throws  \Random\RandomException
     */
    private function insertRecord(string $type, array $columns): int
    {
        $row = (object) array_merge([
            self::TYPES[$type]['title'] => 'Failed image fixture',
            'alias'                     => 'cwm-test-failed-image-' . bin2hex(random_bytes(4)),
            'published'                 => 0,
            'access'                    => 1,
            'language'                  => '*',
        ], match ($type) {
            'message' => ['studydate' => '2030-01-01 00:00:00'],
            'teacher' => ['address' => ''],
            default   => [],
        }, $columns);

        $this->db->insertObject(self::TYPES[$type]['table'], $row);

        $id              = (int) $this->db->insertid();
        $this->records[] = [$type, $id];

        return $id;
    }

    /**
     * A record's image columns, as stored.
     *
     * @param   string  $type  The record type
     * @param   int     $id    The record's id
     *
     * @return  array<string, string>  The values, by column
     *
     * @since   10.7.16
     */
    private function columns(string $type, int $id): array
    {
        $row = $this->db->setQuery(
            $this->db->createQuery()
                ->select($this->db->quoteName(self::TYPES[$type]['columns']))
                ->from($this->db->quoteName(self::TYPES[$type]['table']))
                ->where($this->db->quoteName('id') . ' = :id')
                ->bind(':id', $id, ParameterType::INTEGER)
        )->loadAssoc();

        $this->assertIsArray($row, 'The record is not in its table.');

        return array_map(static fn ($value): string => (string) $value, $row);
    }

    /**
     * Build a Proclaim admin model through the MVC factory, without reading the request.
     *
     * @param   string  $name  The model's name, such as Cwmmessage
     *
     * @return  AdminModel  The model
     *
     * @since   10.7.16
     * @throws  \Exception
     */
    private function createModel(string $name): AdminModel
    {
        $container = Factory::getContainer();
        $factory   = new MVCFactory('CWM\\Component\\Proclaim');
        $factory->setDatabase($container->get(DatabaseInterface::class));
        $factory->setDispatcher($container->get(DispatcherInterface::class));
        $factory->setFormFactory($container->get(FormFactoryInterface::class));

        $model = $factory->createModel($name, 'Administrator', ['ignore_request' => true]);

        $this->assertInstanceOf(AdminModel::class, $model);

        return $model;
    }
}
