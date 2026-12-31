<?php

/**
 * Integration tests for the campus scoping of bulk actions.
 *
 * @package    Proclaim.Tests
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

declare(strict_types=1);

namespace CWM\Component\Proclaim\Tests\Integration\Admin\Model;

use CWM\Component\Proclaim\Administrator\Helper\CwmcampusAccess;
use CWM\Component\Proclaim\Administrator\Model\Trait\CampusScopedModelTrait;
use CWM\Component\Proclaim\Tests\Integration\IntegrationTestCase;
use Joomla\CMS\Access\Access;
use Joomla\CMS\Factory;
use Joomla\CMS\Form\FormFactoryInterface;
use Joomla\CMS\MVC\Factory\MVCFactory;
use Joomla\CMS\MVC\Model\AdminModel;
use Joomla\CMS\Plugin\PluginHelper;
use Joomla\CMS\User\UserFactoryInterface;
use Joomla\Database\DatabaseDriver;
use Joomla\Database\DatabaseInterface;
use Joomla\Event\DispatcherInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversTrait;
use PHPUnit\Framework\Attributes\Test;

/**
 * A user who holds one campus's view level can change that campus's records
 * in bulk and nothing else.
 *
 * Each test seeds two view levels, two records and a Manager inside a
 * transaction it rolls back.
 *
 * @since  __DEPLOY_VERSION__
 */
#[CoversClass(CwmcampusAccess::class)]
#[CoversTrait(CampusScopedModelTrait::class)]
class CampusScopedBulkActionsTest extends IntegrationTestCase
{
    /**
     * The database, inside a transaction each test rolls back.
     *
     * @var    DatabaseDriver
     * @since  __DEPLOY_VERSION__
     */
    private DatabaseDriver $db;

    /**
     * The application identity setUp() replaced.
     *
     * @var    mixed
     * @since  __DEPLOY_VERSION__
     */
    private mixed $savedIdentity = null;

    /**
     * The view level the acting user holds.
     *
     * @var    int
     * @since  __DEPLOY_VERSION__
     */
    private int $levelA = 0;

    /**
     * A view level the acting user does not hold.
     *
     * @var    int
     * @since  __DEPLOY_VERSION__
     */
    private int $levelB = 0;

    /**
     * The plugin list setUp() emptied, so a state change loads no plugins.
     *
     * @var    mixed
     * @since  __DEPLOY_VERSION__
     */
    private mixed $savedPlugins = null;

    /**
     * Begin the transaction, add the two campus view levels and act as a
     * Manager who holds only the first.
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

        $language = Factory::getApplication()->getLanguage();
        $metadata = new \ReflectionProperty($language, 'metadata');
        $current  = $metadata->getValue($language);

        if (!\is_array($current) || ($current['tag'] ?? null) === null) {
            $metadata->setValue($language, array_merge(\is_array($current) ? $current : [], ['tag' => 'en-GB']));
        }

        Factory::$language = $language;

        $this->db            = Factory::getContainer()->get(DatabaseDriver::class);
        $this->savedIdentity = Factory::getApplication()->getIdentity();
        $this->db->transactionStart();

        $plugins            = new \ReflectionProperty(PluginHelper::class, 'plugins');
        $this->savedPlugins = $plugins->getValue();
        $plugins->setValue(null, []);

        $this->levelA = $this->viewLevel('Campus A', '[6]');
        $this->levelB = $this->viewLevel('Campus B', '[999999]');

        Access::clearStatics();
        $this->actAsManager();
    }

    /**
     * Roll the seeded rows back, delete the rows a commit kept, and restore the identity.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    protected function tearDown(): void
    {
        if (isset($this->db)) {
            try {
                $this->db->transactionRollback();
            } finally {
                $this->purgeTrackedRows();
            }

            Factory::getApplication()->loadIdentity($this->savedIdentity);
            Access::clearStatics();
            (new \ReflectionProperty(PluginHelper::class, 'plugins'))->setValue(null, $this->savedPlugins);
        }

        parent::tearDown();
    }

    /**
     * The helper answers from the user's view levels, and filters a list of
     * IDs in one pass.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[Test]
    public function theHelperFiltersIdsByViewLevel(): void
    {
        $own   = $this->message($this->levelA);
        $other = $this->message($this->levelB);

        $this->assertTrue(CwmcampusAccess::userMaySeeLevel($this->levelA));
        $this->assertFalse(CwmcampusAccess::userMaySeeLevel($this->levelB));
        $this->assertTrue(CwmcampusAccess::userMaySeeRecord('#__bsms_studies', $own));
        $this->assertFalse(CwmcampusAccess::userMaySeeRecord('#__bsms_studies', $other));
        $this->assertSame([$own], CwmcampusAccess::filterIdsByViewLevel('#__bsms_studies', [$own, $other]));
    }

    /**
     * Publishing, trashing and archiving refuse a record of another campus,
     * alone or in a mixed selection, and change one of the user's own.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    #[Test]
    public function publishStateChangesRefuseOtherCampusRecords(): void
    {
        foreach (['message' => 'Cwmmessage', 'series' => 'Cwmserie'] as $kind => $name) {
            $own   = $this->record($kind, $this->levelA, 1);
            $other = $this->record($kind, $this->levelB, 1);

            foreach ([-2, 2, 0] as $state) {
                $pks = [$other];

                $this->assertFalse($this->model($name)->publish($pks, $state), "$kind $state: refused");
                $this->assertSame(1, $this->state($kind, $other), "$kind $state: other campus is untouched");

                $pks = [$own, $other];

                $this->assertFalse($this->model($name)->publish($pks, $state), "$kind $state: mixed is refused");
                $this->assertSame(1, $this->state($kind, $own), "$kind $state: a mixed selection changes nothing");

                $pks = [$own];

                $this->assertTrue($this->model($name)->publish($pks, $state), "$kind $state: own campus");
                $this->assertSame($state, $this->state($kind, $own), "$kind $state: own campus changes");

                $pks = [$own];

                $this->model($name)->publish($pks, 1);
            }
        }
    }

    /**
     * Deleting a trashed record refuses one of another campus.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    #[Test]
    public function deleteRefusesOtherCampusRecords(): void
    {
        foreach (['message' => 'Cwmmessage', 'series' => 'Cwmserie'] as $kind => $name) {
            $own   = $this->record($kind, $this->levelA, -2);
            $other = $this->record($kind, $this->levelB, -2);
            $pks   = [$other];

            $this->assertFalse($this->model($name)->delete($pks), "$kind: refused");
            $this->assertTrue($this->exists($kind, $other), "$kind: other campus survives");

            $pks = [$own];

            $this->assertTrue($this->model($name)->delete($pks), "$kind: own campus");
            $this->assertFalse($this->exists($kind, $own), "$kind: own campus is deleted");
        }
    }

    /**
     * A batch command leaves the records of another campus alone, and the
     * selection handed to it holds only the user's own.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    #[Test]
    public function batchSkipsOtherCampusRecords(): void
    {
        $own   = $this->message($this->levelA);
        $other = $this->message($this->levelB);
        $model = $this->model('Cwmmessage');
        $scope = new \ReflectionMethod($model, 'scopePksToUserViewLevel');

        $this->assertSame([$own], $scope->invoke($model, [$own, $other]));

        $result = $model->batch(['access' => 1], [$other], [$other => 'com_proclaim.message.' . $other]);

        $this->assertFalse($result, 'Nothing is left to batch');
        $this->assertSame($this->levelB, $this->access('#__bsms_studies', $other));
    }

    /**
     * A Super User is not scoped.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    #[Test]
    public function aSuperUserIsNotScoped(): void
    {
        $other = $this->message($this->levelB);

        $this->actAsManager(8);

        $this->assertSame([$other], CwmcampusAccess::filterIdsByViewLevel('#__bsms_studies', [$other]));
    }

    /**
     * A model for the entity, built after the identity is set.
     *
     * @param   string  $name  The model name, such as Cwmmessage
     *
     * @return  AdminModel  The named admin model
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    private function model(string $name): AdminModel
    {
        $container = Factory::getContainer();

        $factory = new MVCFactory('CWM\\Component\\Proclaim');
        $factory->setDatabase($container->get(DatabaseInterface::class));
        $factory->setDispatcher($container->get(DispatcherInterface::class));
        $factory->setFormFactory($container->get(FormFactoryInterface::class));

        $model = $factory->createModel($name, 'Administrator', ['ignore_request' => true]);

        $this->assertInstanceOf(AdminModel::class, $model);

        return $model;
    }

    /**
     * Add a view level.
     *
     * @param   string  $title  The title
     * @param   string  $rules  The JSON list of user groups
     *
     * @return  int  The view level id
     *
     * @since   __DEPLOY_VERSION__
     */
    private function viewLevel(string $title, string $rules): int
    {
        return $this->insert('#__viewlevels', [
            'title'    => $title . ' ' . bin2hex(random_bytes(3)),
            'ordering' => 99,
            'rules'    => $rules,
        ]);
    }

    /**
     * Make a temporary user in a group the application's identity.
     *
     * @param   int  $group  The user group: 6 Manager, 8 Super Users
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    private function actAsManager(int $group = 6): void
    {
        $email = 'campus-' . bin2hex(random_bytes(4)) . '@example.invalid';

        $id = $this->insert('#__users', [
            'name'         => 'Campus Test',
            'username'     => $email,
            'email'        => $email,
            'password'     => '',
            'block'        => 0,
            'sendEmail'    => 0,
            'registerDate' => '2026-01-01 00:00:00',
            'params'       => '',
        ]);

        $this->insert('#__user_usergroup_map', ['user_id' => $id, 'group_id' => $group]);
        Access::clearStatics();

        Factory::getApplication()->loadIdentity(
            Factory::getContainer()->get(UserFactoryInterface::class)->loadUserById($id)
        );
    }

    /**
     * Insert a row.
     *
     * @param   string  $table  The table
     * @param   array   $row    The columns and values
     *
     * @return  int  The new row's id
     *
     * @since   __DEPLOY_VERSION__
     */
    private function insert(string $table, array $row): int
    {
        $object = (object) $row;

        $this->db->insertObject($table, $object);

        $id = (int) $this->db->insertid();

        $this->trackRow($table, $id);

        return $id;
    }

    /**
     * Seed a message or a series.
     *
     * @param   string  $kind       message or series
     * @param   int     $access     The view level
     * @param   int     $published  The state
     *
     * @return  int  The id
     *
     * @since   __DEPLOY_VERSION__
     */
    private function record(string $kind, int $access, int $published): int
    {
        if ($kind === 'message') {
            return $this->message($access, $published);
        }

        return $this->insert('#__bsms_series', [
            'series_text' => 'Campus Test',
            'alias'       => $this->uniqueAlias('campus-series'),
            'published'   => $published,
            'access'      => $access,
        ]);
    }

    /**
     * Seed a message.
     *
     * @param   int  $access     The view level
     * @param   int  $published  The state
     *
     * @return  int  The id
     *
     * @since   __DEPLOY_VERSION__
     */
    private function message(int $access, int $published = 1): int
    {
        return $this->insert('#__bsms_studies', [
            'studytitle' => 'Campus Test',
            'alias'      => $this->uniqueAlias('campus-message'),
            'studydate'  => '2026-01-01 00:00:00',
            'published'  => $published,
            'access'     => $access,
        ]);
    }

    /**
     * The table behind a kind of record.
     *
     * @param   string  $kind  message or series
     *
     * @return  string  The table name, with its prefix
     *
     * @since   __DEPLOY_VERSION__
     */
    private function table(string $kind): string
    {
        return $kind === 'message' ? '#__bsms_studies' : '#__bsms_series';
    }

    /**
     * A record's publish state.
     *
     * @param   string  $kind  message or series
     * @param   int     $id    The id
     *
     * @return  int  The record's published state
     *
     * @since   __DEPLOY_VERSION__
     */
    private function state(string $kind, int $id): int
    {
        $query = $this->db->createQuery()
            ->select($this->db->quoteName('published'))
            ->from($this->db->quoteName($this->table($kind)))
            ->where($this->db->quoteName('id') . ' = ' . $id);

        return (int) $this->db->setQuery($query)->loadResult();
    }

    /**
     * Whether a record still exists.
     *
     * @param   string  $kind  message or series
     * @param   int     $id    The id
     *
     * @return  bool  Whether the row still exists
     *
     * @since   __DEPLOY_VERSION__
     */
    private function exists(string $kind, int $id): bool
    {
        $query = $this->db->createQuery()
            ->select('COUNT(*)')
            ->from($this->db->quoteName($this->table($kind)))
            ->where($this->db->quoteName('id') . ' = ' . $id);

        return (int) $this->db->setQuery($query)->loadResult() > 0;
    }

    /**
     * A record's access level.
     *
     * @param   string  $table  The table
     * @param   int     $id     The id
     *
     * @return  int  The record's view level
     *
     * @since   __DEPLOY_VERSION__
     */
    private function access(string $table, int $id): int
    {
        $query = $this->db->createQuery()
            ->select($this->db->quoteName('access'))
            ->from($this->db->quoteName($table))
            ->where($this->db->quoteName('id') . ' = ' . $id);

        return (int) $this->db->setQuery($query)->loadResult();
    }
}
