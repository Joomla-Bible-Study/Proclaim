<?php

/**
 * Integration tests for the campus scoping of servers, location merge,
 * analytics campus filter, comments and template copies.
 *
 * @package    Proclaim.Tests
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

declare(strict_types=1);

namespace CWM\Component\Proclaim\Tests\Integration\Admin\Model;

use CWM\Component\Proclaim\Administrator\Controller\CwmplaylistsController;
use CWM\Component\Proclaim\Administrator\Field\ServerListField;
use CWM\Component\Proclaim\Administrator\Helper\CwmcampusAccess;
use CWM\Component\Proclaim\Administrator\Model\CwmmediafileModel;
use CWM\Component\Proclaim\Tests\Integration\IntegrationTestCase;
use Joomla\CMS\Access\Access;
use Joomla\CMS\Application\CMSWebApplicationInterface;
use Joomla\CMS\Factory;
use Joomla\CMS\Form\FormFactoryInterface;
use Joomla\CMS\MVC\Factory\MVCFactory;
use Joomla\CMS\MVC\Model\AdminModel;
use Joomla\CMS\Plugin\PluginHelper;
use Joomla\CMS\User\UserFactoryInterface;
use Joomla\Database\DatabaseDriver;
use Joomla\Database\DatabaseInterface;
use Joomla\Event\DispatcherInterface;
use Joomla\Input\Input;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;

/**
 * A user who holds one campus's view level cannot use another campus's
 * servers, locations, comments or templates.
 *
 * Each test seeds two view levels and a Manager inside a transaction it rolls
 * back.
 *
 * @since  __DEPLOY_VERSION__
 */
#[CoversClass(CwmcampusAccess::class)]
class CampusScopedServersMergeCommentsTest extends IntegrationTestCase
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
     * A comment carries access 0, so its message's view level decides.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[Test]
    public function aCommentFollowsItsMessagesViewLevel(): void
    {
        $own   = $this->comment($this->message($this->levelA));
        $other = $this->comment($this->message($this->levelB));

        $this->assertTrue(CwmcampusAccess::userMaySeeLevel(0), 'The helper treats level 0 as public');
        $this->assertSame([$own], CwmcampusAccess::filterCommentIdsByMessageLevel([$own, $other]));
    }

    /**
     * Publishing, trashing and deleting a comment of another campus's message
     * is refused, and one on the user's own message works.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    #[Test]
    public function commentStateChangesRefuseOtherCampusMessages(): void
    {
        $own   = $this->comment($this->message($this->levelA), -2);
        $other = $this->comment($this->message($this->levelB), -2);

        $pks = [$other];

        $this->assertFalse($this->model('Cwmcomment')->publish($pks, 1), 'publish is refused');
        $this->assertSame(-2, $this->commentState($other));

        $pks = [$other];

        $this->assertFalse($this->model('Cwmcomment')->delete($pks), 'delete is refused');
        $this->assertSame(-2, $this->commentState($other));

        $pks = [$own];

        $this->assertTrue($this->model('Cwmcomment')->publish($pks, 1), 'own campus publishes');
        $this->assertSame(1, $this->commentState($own));
    }

    /**
     * A comment cannot be saved onto a message of another campus.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    #[Test]
    public function aCommentCannotBeSavedOntoAnotherCampusMessage(): void
    {
        $other = $this->message($this->levelB);

        $saved = $this->model('Cwmcomment')->save([
            'id'           => 0,
            'study_id'     => $other,
            'full_name'    => 'Test',
            'comment_text' => 'Hello',
            'published'    => 1,
        ]);

        $this->assertFalse($saved);
    }

    /**
     * Merging refuses a source or a target location of another campus.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    #[Test]
    public function mergeRefusesOtherCampusLocations(): void
    {
        $own   = $this->location($this->levelA);
        $other = $this->location($this->levelB);
        $model = $this->model('Cwmlocation');

        foreach ([[$other, $own], [$own, $other]] as [$source, $target]) {
            try {
                $model->merge($source, $target);
                $this->fail('The merge should be refused');
            } catch (\RuntimeException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }

        $this->assertSame(2, $this->rowCount('#__bsms_locations', 'id IN (' . $own . ',' . $other . ')'));
    }

    /**
     * The analytics campus filter accepts only a location the user may see.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[Test]
    public function theAnalyticsCampusMustBeVisible(): void
    {
        $own   = $this->location($this->levelA);
        $other = $this->location($this->levelB);

        $this->assertTrue(CwmcampusAccess::userMaySeeRecord('#__bsms_locations', $own));
        $this->assertFalse(CwmcampusAccess::userMaySeeRecord('#__bsms_locations', $other));
    }

    /**
     * The server field lists the user's own campus servers only, and keeps
     * the server the record already uses.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    #[Test]
    public function theServerFieldHidesOtherCampusServers(): void
    {
        $own   = $this->server($this->levelA);
        $other = $this->server($this->levelB);

        $this->assertSame([$own], $this->serverOptionIds(0, [$own, $other]));
        $this->assertEqualsCanonicalizing([$own, $other], $this->serverOptionIds($other, [$own, $other]));

        $this->actAsManager(8);

        $this->assertEqualsCanonicalizing([$own, $other], $this->serverOptionIds(0, [$own, $other]));
    }

    /**
     * A media file can be pointed only at a server the user may see, or keep
     * the server it already has.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    #[Test]
    public function aMediaFileCannotMoveToAnotherCampusServer(): void
    {
        $own    = $this->server($this->levelA);
        $other  = $this->server($this->levelB);
        $model  = $this->model('Cwmmediafile');
        $mayUse = new \ReflectionMethod($model, 'mayUseServer');

        $this->assertInstanceOf(CwmmediafileModel::class, $model);
        $this->assertTrue($mayUse->invoke($model, 0, $own));
        $this->assertFalse($mayUse->invoke($model, 0, $other), 'a new file cannot use it');

        $media = $this->insert('#__bsms_mediafiles', [
            'study_id'  => $this->message($this->levelA),
            'server_id' => $other,
            'metadata'  => '{}',
            'published' => 1,
            'access'    => $this->levelA,
        ]);

        $this->assertTrue($mayUse->invoke($model, $media, $other), 'an existing file keeps its server');
        $this->assertFalse($mayUse->invoke($model, $media + 1000, $other), 'another file cannot switch to it');
    }

    /**
     * Playlist sync refuses a server of another campus.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    #[Test]
    public function playlistSyncRefusesOtherCampusServers(): void
    {
        $other      = $this->server($this->levelB);
        $app        = $this->createStub(CMSWebApplicationInterface::class);

        $app->method('getIdentity')->willReturn(Factory::getApplication()->getIdentity());

        $container  = Factory::getContainer();
        $factory    = new MVCFactory('CWM\\Component\\Proclaim');
        $factory->setDatabase($container->get(DatabaseInterface::class));
        $factory->setDispatcher($container->get(DispatcherInterface::class));
        $factory->setFormFactory($container->get(FormFactoryInterface::class));

        $controller = new CwmplaylistsController(['base_path' => JPATH_ROOT, 'name' => 'cwmplaylists', 'default_view' => 'cwmplaylists'], $factory, $app, new Input());
        $sync       = new \ReflectionMethod($controller, 'importScoped');

        try {
            $sync->invoke($controller, $other, true, false, false);
            $this->fail('The sync should be refused');
        } catch (\Exception $e) {
            $this->assertSame(403, $e->getCode());
        }
    }

    /**
     * Copying a template of another campus is skipped.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    #[Test]
    public function aTemplateOfAnotherCampusIsNotCopied(): void
    {
        $other = $this->insert('#__bsms_templates', [
            'type'      => 'tmpl',
            'title'     => 'Campus Template',
            'published' => 1,
            'access'    => $this->levelB,
            'params'    => '{}',
        ]);
        $own = $this->insert('#__bsms_templates', [
            'type'      => 'tmpl',
            'title'     => 'Campus Template',
            'published' => 1,
            'access'    => $this->levelA,
            'params'    => '{}',
        ]);

        $before = $this->rowCount('#__bsms_templates', "title LIKE 'Campus Template%'");
        $known  = $this->templateIds();

        $this->model('Cwmtemplate')->copy([$other]);
        $this->trackNewTemplates($known);

        $this->assertSame($before, $this->rowCount('#__bsms_templates', "title LIKE 'Campus Template%'"));

        $this->model('Cwmtemplate')->copy([$own]);
        $this->trackNewTemplates($known);

        $this->assertSame($before + 1, $this->rowCount('#__bsms_templates', "title LIKE 'Campus Template%'"));
    }

    /**
     * The IDs of the campus test templates, copies included.
     *
     * @return  int[]  The template IDs
     *
     * @since   __DEPLOY_VERSION__
     */
    private function templateIds(): array
    {
        $query = $this->db->createQuery()
            ->select($this->db->quoteName('id'))
            ->from($this->db->quoteName('#__bsms_templates'))
            ->where($this->db->quoteName('title') . ' LIKE ' . $this->db->quote('Campus Template%'));

        return array_map('intval', $this->db->setQuery($query)->loadColumn());
    }

    /**
     * Track the campus test templates a copy added since a snapshot.
     *
     * @param   int[]  $known  The template IDs present before the copy
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    private function trackNewTemplates(array $known): void
    {
        foreach (array_diff($this->templateIds(), $known) as $id) {
            $this->trackRow('#__bsms_templates', $id);
        }
    }

    /**
     * The option ids the server field renders.
     *
     * @param   int    $value  The server the record is bound to
     * @param   array  $among  The seeded server ids to report
     *
     * @return  int[]  The seeded server ids the field lists, in order
     *
     * @since   __DEPLOY_VERSION__
     */
    private function serverOptionIds(int $value, array $among): array
    {
        $field = new ServerListField();
        $field->setDatabase($this->db);
        $field->setup(new \SimpleXMLElement('<field name="server_id" type="ServerList"/>'), $value);

        $options = (new \ReflectionMethod($field, 'getOptions'))->invoke($field);
        $ids     = array_map(static fn ($option): int => (int) $option->value, $options);

        return array_values(array_intersect($ids, $among));
    }

    /**
     * A model for the entity, built after the identity is set.
     *
     * @param   string  $name  The model name, such as Cwmcomment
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
     * Seed a message.
     *
     * @param   int  $access  The view level
     *
     * @return  int  The id
     *
     * @since   __DEPLOY_VERSION__
     */
    private function message(int $access): int
    {
        return $this->insert('#__bsms_studies', [
            'studytitle' => 'Campus Test',
            'alias'      => $this->uniqueAlias('campus-message'),
            'studydate'  => '2026-01-01 00:00:00',
            'published'  => 1,
            'access'     => $access,
        ]);
    }

    /**
     * Seed a comment with the default access of 0.
     *
     * @param   int  $messageId  The message the comment belongs to
     * @param   int  $published  The state
     *
     * @return  int  The id
     *
     * @since   __DEPLOY_VERSION__
     */
    private function comment(int $messageId, int $published = 1): int
    {
        return $this->insert('#__bsms_comments', [
            'study_id'     => $messageId,
            'user_id'      => 0,
            'user_email'   => '',
            'comment_date' => '2026-01-01 00:00:00',
            'full_name'    => 'Test',
            'comment_text' => 'Hello',
            'published'    => $published,
            'access'       => 0,
        ]);
    }

    /**
     * Seed a location.
     *
     * @param   int  $access  The view level
     *
     * @return  int  The id
     *
     * @since   __DEPLOY_VERSION__
     */
    private function location(int $access): int
    {
        return $this->insert('#__bsms_locations', [
            'location_text' => 'Campus ' . bin2hex(random_bytes(3)),
            'alias'         => $this->uniqueAlias('campus-location'),
            'published'     => 1,
            'access'        => $access,
            'params'        => '{}',
            'sortname1'     => '',
            'sortname2'     => '',
            'sortname3'     => '',
            'metakey'       => '',
            'metadesc'      => '',
            'metadata'      => '{}',
            'xreference'    => '',
        ]);
    }

    /**
     * Seed a published server.
     *
     * @param   int  $access  The view level
     *
     * @return  int  The id
     *
     * @since   __DEPLOY_VERSION__
     */
    private function server(int $access): int
    {
        return $this->insert('#__bsms_servers', [
            'server_name' => 'Campus Server ' . bin2hex(random_bytes(3)),
            'published'   => 1,
            'access'      => $access,
            'type'        => 'youtube',
            'params'      => '{}',
            'media'       => '{}',
        ]);
    }

    /**
     * A comment's publish state.
     *
     * @param   int  $id  The comment id
     *
     * @return  int  The comment's published state
     *
     * @since   __DEPLOY_VERSION__
     */
    private function commentState(int $id): int
    {
        $query = $this->db->createQuery()
            ->select($this->db->quoteName('published'))
            ->from($this->db->quoteName('#__bsms_comments'))
            ->where($this->db->quoteName('id') . ' = ' . $id);

        return (int) $this->db->setQuery($query)->loadResult();
    }

    /**
     * Count the rows of a table that match a condition.
     *
     * @param   string  $table  The table
     * @param   string  $where  The SQL condition
     *
     * @return  int  The number of matching rows
     *
     * @since   __DEPLOY_VERSION__
     */
    private function rowCount(string $table, string $where): int
    {
        $query = $this->db->createQuery()
            ->select('COUNT(*)')
            ->from($this->db->quoteName($table))
            ->where($where);

        return (int) $this->db->setQuery($query)->loadResult();
    }
}
