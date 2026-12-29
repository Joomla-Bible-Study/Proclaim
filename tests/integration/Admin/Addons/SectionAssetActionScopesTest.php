<?php

/**
 * Integration tests for the section assets that playlist, location-merge and add-on actions check.
 *
 * @package    Proclaim.Tests
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

declare(strict_types=1);

namespace CWM\Component\Proclaim\Tests\Integration\Admin\Addons;

use CWM\Component\Proclaim\Administrator\Addons\Servers\Youtube\CWMAddonYoutube;
use CWM\Component\Proclaim\Administrator\Controller\CwmlocationsController;
use CWM\Component\Proclaim\Administrator\Controller\CwmplaylistsController;
use CWM\Component\Proclaim\Tests\Integration\IntegrationTestCase;
use Joomla\CMS\Application\CMSWebApplicationInterface;
use Joomla\CMS\Factory;
use Joomla\CMS\Form\FormFactoryInterface;
use Joomla\CMS\MVC\Factory\MVCFactory;
use Joomla\CMS\User\User;
use Joomla\Database\DatabaseDriver;
use Joomla\Database\DatabaseInterface;
use Joomla\Event\DispatcherInterface;
use Joomla\Input\Input;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;

/**
 * A user holding rights only on a section works on that section's actions; a
 * user without them is refused, and a content action never reaches a server
 * outside the user's view levels.
 *
 * The users are doubles that answer by asset name, so no asset rows change.
 * The one server row the tests seed lives inside a transaction rolled back
 * afterwards.
 *
 * @since  __DEPLOY_VERSION__
 */
#[CoversClass(CWMAddonYoutube::class)]
#[CoversClass(CwmplaylistsController::class)]
#[CoversClass(CwmlocationsController::class)]
class SectionAssetActionScopesTest extends IntegrationTestCase
{
    /**
     * The database, inside a transaction each test rolls back.
     *
     * @var    DatabaseDriver
     * @since  __DEPLOY_VERSION__
     */
    private DatabaseDriver $db;

    /**
     * Begin the transaction.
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

        $this->db = Factory::getContainer()->get(DatabaseDriver::class);
        $this->db->transactionStart();
    }

    /**
     * Roll the seeded rows back.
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
        }

        parent::tearDown();
    }

    /**
     * A content action needs create or edit in the message, media file or
     * playlist section, so a playlist-only user keeps the playlist picker and
     * a user with no section right is refused.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \ReflectionException
     */
    #[Test]
    public function aContentActionNeedsAContentSection(): void
    {
        $this->assertTrue($this->mayRunContent($this->userWith(['com_proclaim.playlist' => ['core.create']]), 0));
        $this->assertTrue($this->mayRunContent($this->userWith(['com_proclaim.message' => ['core.edit']]), 0));
        $this->assertTrue($this->mayRunContent($this->userWith(['com_proclaim.mediafile' => ['core.create']]), 0));
        $this->assertFalse($this->mayRunContent($this->userWith(['com_proclaim.server' => ['core.edit']]), 0));
        $this->assertFalse($this->mayRunContent($this->userWith([]), 0));
    }

    /**
     * A content action naming a server outside the user's view levels is
     * refused, and one naming a visible server runs.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \ReflectionException
     */
    #[Test]
    public function aContentActionRefusesAServerOutsideTheViewLevels(): void
    {
        $user    = $this->userWith(['com_proclaim.message' => ['core.edit']]);
        $visible = $this->server(1);
        $hidden  = $this->server(6);

        $this->assertTrue($this->mayRunContent($user, $visible));
        $this->assertFalse($this->mayRunContent($user, $hidden));
    }

    /**
     * Playlist import needs create, and push needs edit, on the playlist
     * section; a root-only user is refused.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    #[Test]
    public function playlistActionsCheckThePlaylistSection(): void
    {
        $this->assertSame(403, $this->denialCode('import', $this->userWith(['com_proclaim' => ['core.create', 'core.edit']])));
        $this->assertSame(403, $this->denialCode('push', $this->userWith(['com_proclaim.playlist' => ['core.create']])));
        $this->assertSame(403, $this->denialCode('pushpreview', $this->userWith(['com_proclaim.playlist' => ['core.create']])));

        $this->assertNull($this->denialCode('import', $this->userWith(['com_proclaim.playlist' => ['core.create']])));
        $this->assertNull($this->denialCode('push', $this->userWith(['com_proclaim.playlist' => ['core.edit']])));
    }

    /**
     * Merging locations asks for edit and delete on the location section, not
     * on the component root. The merge reads its token with a static call, so
     * the check is read from the method body.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \ReflectionException
     */
    #[Test]
    public function locationMergeChecksTheLocationSection(): void
    {
        $method = new \ReflectionMethod(CwmlocationsController::class, 'merge');
        $lines  = \array_slice(file((string) $method->getFileName()), $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1);
        $body   = implode('', $lines);

        $this->assertStringContainsString("authorise('core.delete', 'com_proclaim.location')", $body);
        $this->assertStringContainsString("authorise('core.edit', 'com_proclaim.location')", $body);
        $this->assertStringNotContainsString("'com_proclaim')", $body);
    }

    /**
     * Run the add-on's content check.
     *
     * @param   User  $user      The user.
     * @param   int   $serverId  The server in the request.
     *
     * @return  bool  True when the user may
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \ReflectionException
     */
    private function mayRunContent(User $user, int $serverId): bool
    {
        return (bool) (new \ReflectionMethod(CWMAddonYoutube::class, 'mayRunContentAction'))->invoke(null, $user, $serverId);
    }

    /**
     * The error code a playlist action throws for the user, or null when it
     * gets past the permission check.
     *
     * @param   string  $task  The controller method.
     * @param   User    $user  The user.
     *
     * @return  int|null  The code, or null when the check passed
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    private function denialCode(string $task, User $user): ?int
    {
        $input = new Input(['server_id' => 999999999, 'x' => 1]);
        $app   = $this->appFor($user);
        $ctrl  = new class (['base_path' => JPATH_ROOT, 'name' => 'cwmplaylists', 'default_view' => 'cwmplaylists'], $this->factory(), $app, $input) extends CwmplaylistsController {
            /**
             * Accept every request, since the session has no token in a test.
             *
             * @param   string  $method    Unused.
             * @param   bool    $redirect  Unused.
             *
             * @return  bool  Always true
             *
             * @since   __DEPLOY_VERSION__
             */
            public function checkToken($method = 'post', $redirect = true)
            {
                return true;
            }
        };

        try {
            $ctrl->$task();
        } catch (\Throwable $e) {
            return $e->getCode() === 403 ? 403 : null;
        }

        return null;
    }

    /**
     * A web application double whose identity is the given user.
     *
     * @param   User  $user  The user.
     *
     * @return  CMSWebApplicationInterface  The double
     *
     * @since   __DEPLOY_VERSION__
     */
    private function appFor(User $user): CMSWebApplicationInterface
    {
        $app = $this->createMock(CMSWebApplicationInterface::class);
        $app->method('getIdentity')->willReturn($user);

        return $app;
    }

    /**
     * An MVC factory for the controllers.
     *
     * @return  MVCFactory  The factory
     *
     * @since   __DEPLOY_VERSION__
     */
    private function factory(): MVCFactory
    {
        $container = Factory::getContainer();
        $factory   = new MVCFactory('CWM\\Component\\Proclaim');
        $factory->setDatabase($container->get(DatabaseInterface::class));
        $factory->setDispatcher($container->get(DispatcherInterface::class));
        $factory->setFormFactory($container->get(FormFactoryInterface::class));

        return $factory;
    }

    /**
     * A user who holds the given actions on the given assets and view levels 1 and 2.
     *
     * @param   array<string, string[]>  $grants  Actions by asset name.
     *
     * @return  User  The user double
     *
     * @since   __DEPLOY_VERSION__
     */
    private function userWith(array $grants): User
    {
        $user = $this->createStub(User::class);
        $user->method('authorise')->willReturnCallback(
            static fn ($action, $asset = null): bool => \in_array($action, $grants[(string) $asset] ?? [], true)
        );
        $user->method('getAuthorisedViewLevels')->willReturn([1, 2]);

        return $user;
    }

    /**
     * Seed a server at the given view level.
     *
     * @param   int  $access  The view level.
     *
     * @return  int  The server id
     *
     * @since   __DEPLOY_VERSION__
     */
    private function server(int $access): int
    {
        $row = (object) [
            'server_name' => 'Section Scope Test',
            'type'        => 'youtube',
            'params'      => '{}',
            'media'       => '{}',
            'published'   => 1,
            'access'      => $access,
        ];

        $this->db->insertObject('#__bsms_servers', $row);

        return (int) $this->db->insertid();
    }
}
