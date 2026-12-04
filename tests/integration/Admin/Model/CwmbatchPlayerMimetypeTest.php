<?php

/**
 * Integration tests for the media files Player and MIME type batch actions.
 *
 * @package    Proclaim.IntegrationTest
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

namespace CWM\Component\Proclaim\Tests\Integration\Admin\Model;

use CWM\Component\Proclaim\Administrator\Model\CwmmediafileModel;
use CWM\Component\Proclaim\Tests\Integration\IntegrationTestCase;
use Joomla\CMS\Factory;
use Joomla\CMS\Form\FormFactoryInterface;
use Joomla\CMS\MVC\Factory\MVCFactory;
use Joomla\CMS\User\User;
use Joomla\Database\DatabaseDriver;
use Joomla\Database\DatabaseInterface;
use Joomla\Event\DispatcherInterface;
use Joomla\Registry\Registry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * The media files Player and MIME type batches write the media file's params:
 * the player as a whole number, Direct link's 0 included, and the MIME type as
 * the text it is. A value that is neither is refused, and nothing is written.
 *
 * AdminModel::batch() loads content plugins, which this harness cannot, so the
 * batch methods run through reflection, the player first through the same
 * Direct link marking batch() applies.
 *
 * @since  __DEPLOY_VERSION__
 */
class CwmbatchPlayerMimetypeTest extends IntegrationTestCase
{
    /**
     * The database. Tests run inside a transaction, and tearDown also deletes
     * the media files they created.
     *
     * @var    DatabaseDriver|null
     * @since  __DEPLOY_VERSION__
     */
    private ?DatabaseDriver $db = null;

    /**
     * Factory's language before the test replaced it to silence date warnings.
     *
     * @var    mixed
     * @since  __DEPLOY_VERSION__
     */
    private mixed $previousFactoryLanguage = null;

    /**
     * The media files a test created, deleted afterwards.
     *
     * @var    int[]
     * @since  __DEPLOY_VERSION__
     */
    private array $created = [];

    /**
     * The identity before the test switched to a Super User.
     *
     * @var    mixed
     * @since  __DEPLOY_VERSION__
     */
    private mixed $savedIdentity = null;

    /**
     * Skip without a test database or a Super User. Otherwise silence date
     * language warnings, act as that Super User so each row's core.edit check
     * passes, and open a transaction.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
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
            $this->markTestSkipped('No Super User available to authorise the batch');
        }

        $app->loadIdentity(User::getInstance($superUser));

        $this->db = $db;
        $this->db->transactionStart(true);
    }

    /**
     * Roll back, delete the media files the test created, and restore the
     * identity and language.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    protected function tearDown(): void
    {
        if ($this->db !== null) {
            try {
                $this->db->transactionRollback(true);
            } catch (\Throwable) {
                // Nothing to roll back
            }

            try {
                foreach ($this->created as $id) {
                    $this->db->setQuery(
                        'DELETE FROM ' . $this->db->quoteName('#__bsms_mediafiles')
                        . ' WHERE ' . $this->db->quoteName('id') . ' = ' . $id
                    )->execute();
                }
            } catch (\Throwable) {
                // Best effort; the assertions have already run
            }

            $this->created = [];
            Factory::getApplication()->loadIdentity($this->savedIdentity);
            Factory::$language = $this->previousFactoryLanguage;
        }

        parent::tearDown();
    }

    /**
     * The players the batch offers, with the number each stores.
     *
     * @return  array<string, array{string, int}>  Batch value, stored player
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function players(): array
    {
        return [
            'the internal player' => ['1', 1],
            'embed code'          => ['8', 8],
            'direct link'         => ['0', 0],
        ];
    }

    /**
     * The Player batch sets params.player on the selected media files, keeps
     * their other params, and leaves the rest alone.
     *
     * @param   string  $value     The batch value
     * @param   int     $expected  The player that should be stored
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \ReflectionException
     * @throws  \Exception
     */
    #[DataProvider('players')]
    #[TestDox('the Player batch stores $_dataName')]
    public function testThePlayerBatchStoresThePlayer(string $value, int $expected): void
    {
        $selected = $this->insertMediafile(['player' => '3', 'popup' => '2']);
        $other    = $this->insertMediafile(['player' => '3']);

        $this->assertTrue($this->runPlayerBatch($value, [$selected]));

        $params = $this->loadParams($selected);

        $this->assertSame($expected, $params->get('player'));
        $this->assertSame('2', (string) $params->get('popup'));
        $this->assertSame('3', (string) $this->loadParams($other)->get('player'));
    }

    /**
     * A player that is not a whole number is refused, and nothing is written.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \ReflectionException
     * @throws  \Exception
     */
    #[TestDox('a player that is not a whole number is refused')]
    public function testAPlayerThatIsNotAWholeNumberIsRefused(): void
    {
        $id     = $this->insertMediafile(['player' => '3']);
        $before = $this->loadRawParams($id);

        foreach (['abc', '-1', '1.5'] as $value) {
            $this->assertFalse($this->runPlayerBatch($value, [$id]), $value);
        }

        $this->assertSame($before, $this->loadRawParams($id));
    }

    /**
     * The MIME type batch stores the MIME type as text, not as a number.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \ReflectionException
     * @throws  \Exception
     */
    #[TestDox('the MIME type batch stores the MIME type as text')]
    public function testTheMimeTypeBatchStoresTheMimeTypeAsText(): void
    {
        $id = $this->insertMediafile(['mime_type' => 'video/mp4', 'player' => '1']);

        $this->assertTrue($this->runBatch('batchMimetype', ' audio/mpeg ', [$id]));

        $params = $this->loadParams($id);

        $this->assertSame('audio/mpeg', $params->get('mime_type'));
        $this->assertSame('1', (string) $params->get('player'));
    }

    /**
     * MIME type values that are not written type/subtype.
     *
     * @return  array<string, array{string}>  The batch value
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function malformedMimeTypes(): array
    {
        return [
            'no subtype'       => ['audio'],
            'an empty subtype' => ['audio/'],
            'words after it'   => ['audio/mpeg extra'],
            'two slashes'      => ['audio/mpeg/extra'],
            'a number'         => ['7'],
        ];
    }

    /**
     * A MIME type that is not written type/subtype is refused, and nothing is
     * written.
     *
     * @param   string  $value  The batch value
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \ReflectionException
     * @throws  \Exception
     */
    #[DataProvider('malformedMimeTypes')]
    #[TestDox('a MIME type with $_dataName is refused')]
    public function testAMalformedMimeTypeIsRefused(string $value): void
    {
        $id     = $this->insertMediafile(['mime_type' => 'video/mp4']);
        $before = $this->loadRawParams($id);

        $this->assertFalse($this->runBatch('batchMimetype', $value, [$id]));
        $this->assertSame($before, $this->loadRawParams($id));
    }

    /**
     * A player of 0 is marked so AdminModel::batch(), which skips an empty
     * value, still runs it, and the other commands are passed on unchanged.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \ReflectionException
     */
    #[TestDox('Direct link is marked so the batch does not skip it')]
    public function testDirectLinkIsMarkedSoTheBatchDoesNotSkipIt(): void
    {
        $mark = new \ReflectionMethod(CwmmediafileModel::class, 'markDirectLinkPlayer');

        $marked = $mark->invoke(null, ['player' => '0', 'popup' => '2']);

        $this->assertNotEmpty($marked['player']);
        $this->assertSame('2', $marked['popup']);
        $this->assertSame(['player' => '8'], $mark->invoke(null, ['player' => '8']));
        $this->assertSame(['player' => ''], $mark->invoke(null, ['player' => '']));
    }

    /**
     * Run the Player batch on these media files as batch() would: the value
     * marked first, then batchPlayer().
     *
     * @param   string  $value  The batch value
     * @param   int[]   $ids    Media file IDs
     *
     * @return  bool  Whether the batch succeeded
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \ReflectionException
     * @throws  \Exception
     */
    private function runPlayerBatch(string $value, array $ids): bool
    {
        $commands = (new \ReflectionMethod(CwmmediafileModel::class, 'markDirectLinkPlayer'))->invoke(null, ['player' => $value]);

        return $this->runBatch('batchPlayer', (string) $commands['player'], $ids);
    }

    /**
     * Run one of the model's protected batch methods on these media files.
     *
     * @param   string  $method  The batch method
     * @param   string  $value   The batch value
     * @param   int[]   $ids     Media file IDs
     *
     * @return  bool  Whether the batch succeeded
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \ReflectionException
     * @throws  \Exception
     */
    private function runBatch(string $method, string $value, array $ids): bool
    {
        return (bool) (new \ReflectionMethod(CwmmediafileModel::class, $method))
            ->invoke($this->createModel(), $value, $ids, $this->contexts($ids));
    }

    /**
     * The asset context of each media file, as the batch form sends it.
     *
     * @param   int[]  $ids  Media file IDs
     *
     * @return  array<int, string>  Context by ID
     *
     * @since   __DEPLOY_VERSION__
     */
    private function contexts(array $ids): array
    {
        $contexts = [];

        foreach ($ids as $id) {
            $contexts[$id] = 'com_proclaim.mediafile.' . $id;
        }

        return $contexts;
    }

    /**
     * A CwmmediafileModel built through the MVC factory, ignoring the request.
     *
     * @return  CwmmediafileModel  The model under test
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    private function createModel(): CwmmediafileModel
    {
        $container = Factory::getContainer();

        $factory = new MVCFactory('CWM\\Component\\Proclaim');
        $factory->setDatabase($container->get(DatabaseInterface::class));
        $factory->setDispatcher($container->get(DispatcherInterface::class));
        $factory->setFormFactory($container->get(FormFactoryInterface::class));

        /** @var CwmmediafileModel $model */
        $model = $factory->createModel('Cwmmediafile', 'Administrator', ['ignore_request' => true]);

        $this->assertInstanceOf(CwmmediafileModel::class, $model);

        return $model;
    }

    /**
     * A media file's params.
     *
     * @param   int  $id  Media file ID
     *
     * @return  Registry  Its params
     *
     * @since   __DEPLOY_VERSION__
     */
    private function loadParams(int $id): Registry
    {
        $params = new Registry();
        $params->loadString($this->loadRawParams($id));

        return $params;
    }

    /**
     * A media file's params as stored.
     *
     * @param   int  $id  Media file ID
     *
     * @return  string  The raw params JSON
     *
     * @since   __DEPLOY_VERSION__
     */
    private function loadRawParams(int $id): string
    {
        return (string) $this->db->setQuery(
            'SELECT ' . $this->db->quoteName('params') . ' FROM ' . $this->db->quoteName('#__bsms_mediafiles')
            . ' WHERE ' . $this->db->quoteName('id') . ' = ' . $id
        )->loadResult();
    }

    /**
     * Insert a published media file with these params, plus a filename.
     *
     * @param   array<string, string>  $params  Params to seed
     *
     * @return  int  Media file ID
     *
     * @since   __DEPLOY_VERSION__
     */
    private function insertMediafile(array $params): int
    {
        $reg = new Registry();

        foreach ($params + ['filename' => 'https://example.test/fixture.mp3'] as $key => $value) {
            $reg->set($key, $value);
        }

        $row = (object) [
            'study_id'  => 0,
            'server_id' => 0,
            'published' => 1,
            'access'    => 1,
            'language'  => '*',
            'params'    => $reg->toString(),
            'metadata'  => '',
        ];

        $this->db->insertObject('#__bsms_mediafiles', $row);

        $id              = (int) $this->db->insertid();
        $this->created[] = $id;

        return $id;
    }
}
