<?php

/**
 * Integration tests for reading one record over the REST API.
 *
 * @package    Proclaim.Tests
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

declare(strict_types=1);

namespace CWM\Component\Proclaim\Tests\Integration\Admin\Api\Controller;

use CWM\Component\Proclaim\Administrator\Helper\CwmlocationHelper;
use CWM\Component\Proclaim\Api\Controller\CommentsController;
use CWM\Component\Proclaim\Api\Controller\InfoController;
use CWM\Component\Proclaim\Api\Controller\LocationsController;
use CWM\Component\Proclaim\Api\Controller\MediaController;
use CWM\Component\Proclaim\Api\Controller\MessagetypesController;
use CWM\Component\Proclaim\Api\Controller\PlaylistsController;
use CWM\Component\Proclaim\Api\Controller\PodcastsController;
use CWM\Component\Proclaim\Api\Controller\SeriesController;
use CWM\Component\Proclaim\Api\Controller\SermonsController;
use CWM\Component\Proclaim\Api\Controller\ServersController;
use CWM\Component\Proclaim\Api\Controller\TeachersController;
use CWM\Component\Proclaim\Api\Controller\TemplatesController;
use CWM\Component\Proclaim\Api\Controller\TopicsController;
use CWM\Component\Proclaim\Api\Controller\Trait\ItemVisibilityTrait;
use CWM\Component\Proclaim\Tests\Integration\IntegrationTestCase;
use Joomla\CMS\Access\Access;
use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\MVC\Controller\ApiController;
use Joomla\CMS\MVC\Controller\Exception\ResourceNotFound;
use Joomla\CMS\MVC\Factory\ApiMVCFactory;
use Joomla\CMS\MVC\Model\ListModel;
use Joomla\CMS\User\UserFactoryInterface;
use Joomla\Database\DatabaseDriver;
use Joomla\Input\Input;
use PHPUnit\Framework\Attributes\CoversTrait;
use PHPUnit\Framework\Attributes\Test;

/**
 * A record read by id over the API is shown only when its resource's list
 * would show it to the caller, whatever its publish state.
 *
 * Each test seeds rows inside a transaction it rolls back. The controllers are
 * the real ones, built with the factory the API application uses.
 *
 * @since  __DEPLOY_VERSION__
 */
#[CoversTrait(ItemVisibilityTrait::class)]
class ApiItemVisibilityTest extends IntegrationTestCase
{
    /**
     * Each resource's controller and the list model its list route uses.
     *
     * @var    array<class-string, string>
     * @since  __DEPLOY_VERSION__
     */
    private const array RESOURCES = [
        SermonsController::class      => 'CwmmessagesModel',
        SeriesController::class       => 'CwmseriesModel',
        MediaController::class        => 'CwmmediafilesModel',
        TeachersController::class     => 'CwmteachersModel',
        PodcastsController::class     => 'CwmpodcastsModel',
        TopicsController::class       => 'CwmtopicsModel',
        LocationsController::class    => 'CwmlocationsModel',
        MessagetypesController::class => 'CwmmessagetypesModel',
        PlaylistsController::class    => 'CwmplaylistsModel',
        CommentsController::class     => 'CwmcommentsModel',
        ServersController::class      => 'CwmserversModel',
        TemplatesController::class    => 'CwmtemplatesModel',
    ];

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
     * The location settings setUp() replaced, by name.
     *
     * @var    array<string, mixed>
     * @since  __DEPLOY_VERSION__
     */
    private array $savedLocationSettings = [];

    /**
     * Begin the transaction, keep the identity, forget cached permissions and
     * turn location filtering off.
     *
     * The component's settings are cached for the whole run, and another test
     * can leave location filtering on in them, which hides every message
     * without a location. Each test here starts with it off, and the campus
     * test turns it on for itself.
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

        $this->db            = Factory::getContainer()->get(DatabaseDriver::class);
        $this->savedIdentity = Factory::getApplication()->getIdentity();
        $this->db->transactionStart();
        Access::clearStatics();

        $settings = ComponentHelper::getParams('com_proclaim');

        foreach (['enable_location_filtering', 'location_group_mapping'] as $name) {
            $this->savedLocationSettings[$name] = $settings->get($name);
        }

        $settings->set('enable_location_filtering', 0);
        CwmlocationHelper::resetCache();
    }

    /**
     * Roll the seeded rows back, and restore the identity and the location
     * settings.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    protected function tearDown(): void
    {
        if (isset($this->db)) {
            $this->db->transactionRollback();
            Factory::getApplication()->loadIdentity($this->savedIdentity);
            Access::clearStatics();

            $settings = ComponentHelper::getParams('com_proclaim');

            foreach ($this->savedLocationSettings as $name => $value) {
                $settings->set($name, $value);
            }

            CwmlocationHelper::resetCache();
        }

        parent::tearDown();
    }

    /**
     * Each resource checks a record against the list model its list route
     * uses. A series is checked against the series list even while its
     * controller hands out the item model, as it does when reading an item.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[Test]
    public function eachResourceChecksItsOwnListModel(): void
    {
        $this->actAs(8);

        foreach (self::RESOURCES as $class => $model) {
            $controller = $this->controller($class);

            if ($controller instanceof SeriesController) {
                (new \ReflectionProperty($controller, 'itemModelRequested'))->setValue($controller, true);
            }

            $list = (new \ReflectionMethod($controller, 'visibilityListModel'))->invoke($controller);

            $this->assertInstanceOf(ListModel::class, $list, $class);
            $this->assertSame('CWM\\Component\\Proclaim\\Administrator\\Model\\' . $model, $list::class, $class);
        }
    }

    /**
     * A message outside the caller's view levels reads as not found, and the
     * message beside it reads; a Super User reads both.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    #[Test]
    public function aMessageOutsideTheCallersViewLevelsReadsAsNotFound(): void
    {
        $visible = $this->message(1);
        $hidden  = $this->message(6);

        $this->actAs(6);
        $sermons = $this->controller(SermonsController::class);

        $this->assertTrue($this->visible($sermons, $visible));
        $this->assertFalse($this->visible($sermons, $hidden), 'Level 6 is Super Users only');

        try {
            $sermons->displayItem($hidden);
            $this->fail('A hidden record must read as not found');
        } catch (ResourceNotFound $e) {
            $this->assertSame(404, $e->getCode());
        }

        $this->actAs(8);

        $this->assertTrue($this->visible($this->controller(SermonsController::class), $hidden));
    }

    /**
     * A trashed or unpublished record the caller may see still reads, as the
     * item route never filtered by publish state.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    #[Test]
    public function everyPublishStateStillReads(): void
    {
        $trashed     = $this->message(1, -2);
        $unpublished = $this->message(1, 0);

        $this->actAs(6);
        $sermons = $this->controller(SermonsController::class);

        $this->assertTrue($this->visible($sermons, $trashed));
        $this->assertTrue($this->visible($sermons, $unpublished));
    }

    /**
     * A media file reads only when its own view level and its message's are
     * the caller's, as the media list shows it.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    #[Test]
    public function aMediaFileFollowsItsOwnAndItsMessagesViewLevel(): void
    {
        $server     = $this->server();
        $message    = $this->message(1);
        $restricted = $this->message(6);
        $shown      = $this->media($server, $message, 1);
        $ownLevel   = $this->media($server, $message, 6);
        $viaMessage = $this->media($server, $restricted, 1);

        $this->actAs(6);
        $media = $this->controller(MediaController::class);

        $this->assertTrue($this->visible($media, $shown));
        $this->assertFalse($this->visible($media, $ownLevel), 'Its own level is Super Users only');
        $this->assertFalse($this->visible($media, $viaMessage), "Its message's level is Super Users only");
    }

    /**
     * With location filtering on, a message in a location mapped to another
     * group reads as not found, and one in the caller's location reads.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    #[Test]
    public function aMessageInAnotherCampusReadsAsNotFound(): void
    {
        $mine  = $this->location();
        $other = $this->location();

        $settings = ComponentHelper::getParams('com_proclaim');
        $settings->set('enable_location_filtering', 1);
        $settings->set('location_group_mapping', json_encode([$mine => [6], $other => [999999]], JSON_THROW_ON_ERROR));
        CwmlocationHelper::resetCache();

        $inMine  = $this->message(1, 1, $mine);
        $inOther = $this->message(1, 1, $other);

        $this->actAs(6);
        $sermons = $this->controller(SermonsController::class);

        $this->assertTrue($this->visible($sermons, $inMine));
        $this->assertFalse($this->visible($sermons, $inOther), 'Its location is mapped to another group');
    }

    /**
     * The info route describes the site, so it reads whatever id it is sent.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    #[Test]
    public function theInfoRouteIsNotARecord(): void
    {
        $this->actAs(6);

        $this->assertTrue($this->visible($this->controller(InfoController::class), 123456789));
    }

    /**
     * Whether the controller's item check lets the caller read the record.
     *
     * @param   ApiController  $controller  The resource's controller.
     * @param   int            $id          The record id.
     *
     * @return  bool  True when the record reads
     *
     * @since   __DEPLOY_VERSION__
     */
    private function visible(ApiController $controller, int $id): bool
    {
        return (new \ReflectionMethod($controller, 'itemVisible'))->invoke($controller, $id);
    }

    /**
     * A resource controller built with the factory the API application uses.
     *
     * The base path is given because only the API dispatcher defines
     * JPATH_COMPONENT, the default, and it must sit under JPATH_ROOT to pass
     * the path check.
     *
     * @param   class-string<ApiController>  $class  The controller class.
     *
     * @return  ApiController  The controller
     *
     * @since   __DEPLOY_VERSION__
     */
    private function controller(string $class): ApiController
    {
        $factory = new ApiMVCFactory('CWM\\Component\\Proclaim');
        $factory->setDatabase($this->db);

        return new $class(['base_path' => JPATH_ROOT . '/api'], $factory, null, new Input([]));
    }

    /**
     * Make a temporary user in the given group the application's identity.
     *
     * @param   int  $group  The user group: 8 Super Users, 6 Manager.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    private function actAs(int $group): void
    {
        $email = 'api-item-' . bin2hex(random_bytes(4)) . '@example.invalid';
        $row   = (object) [
            'name'         => 'Api Item Test',
            'username'     => $email,
            'email'        => $email,
            'password'     => '',
            'block'        => 0,
            'sendEmail'    => 0,
            'registerDate' => '2026-01-01 00:00:00',
            'params'       => '',
        ];

        $this->db->insertObject('#__users', $row);

        $id  = (int) $this->db->insertid();
        $map = (object) ['user_id' => $id, 'group_id' => $group];

        $this->db->insertObject('#__user_usergroup_map', $map);

        Factory::getApplication()->loadIdentity(
            Factory::getContainer()->get(UserFactoryInterface::class)->loadUserById($id)
        );
    }

    /**
     * A message with the given view level, state and location.
     *
     * @param   int       $access      The view level.
     * @param   int       $published   The state.
     * @param   int|null  $locationId  The location, or null for none.
     *
     * @return  int  The message id
     *
     * @since   __DEPLOY_VERSION__
     */
    private function message(int $access, int $published = 1, ?int $locationId = null): int
    {
        $row = (object) [
            'studytitle'  => 'Api Item Test',
            'alias'       => $this->uniqueAlias('api-item-message'),
            'studydate'   => '2026-01-01 00:00:00',
            'published'   => $published,
            'access'      => $access,
            'location_id' => $locationId,
        ];

        $this->db->insertObject('#__bsms_studies', $row);

        return (int) $this->db->insertid();
    }

    /**
     * A published location.
     *
     * @return  int  The location id
     *
     * @since   __DEPLOY_VERSION__
     */
    private function location(): int
    {
        $row = (object) [
            'location_text' => 'Api Item Test',
            'params'        => '{}',
            'sortname1'     => '',
            'sortname2'     => '',
            'sortname3'     => '',
            'metakey'       => '',
            'metadesc'      => '',
            'metadata'      => '{}',
            'xreference'    => '',
            'published'     => 1,
            'access'        => 1,
        ];

        $this->db->insertObject('#__bsms_locations', $row);

        return (int) $this->db->insertid();
    }

    /**
     * A published YouTube server.
     *
     * @return  int  The server id
     *
     * @since   __DEPLOY_VERSION__
     */
    private function server(): int
    {
        $row = (object) [
            'server_name' => 'Api Item Test',
            'type'        => 'youtube',
            'params'      => '{}',
            'media'       => '{}',
            'published'   => 1,
            'access'      => 1,
        ];

        $this->db->insertObject('#__bsms_servers', $row);

        return (int) $this->db->insertid();
    }

    /**
     * A media file of a message, on a server, with the given view level.
     *
     * @param   int  $serverId   The server.
     * @param   int  $messageId  The message.
     * @param   int  $access     The view level.
     *
     * @return  int  The media file id
     *
     * @since   __DEPLOY_VERSION__
     */
    private function media(int $serverId, int $messageId, int $access): int
    {
        $row = (object) [
            'server_id' => $serverId,
            'study_id'  => $messageId,
            'params'    => '{}',
            'metadata'  => '{}',
            'published' => 1,
            'access'    => $access,
        ];

        $this->db->insertObject('#__bsms_mediafiles', $row);

        return (int) $this->db->insertid();
    }
}
