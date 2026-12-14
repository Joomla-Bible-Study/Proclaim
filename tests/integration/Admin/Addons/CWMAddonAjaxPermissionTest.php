<?php

/**
 * Integration tests for the permission each add-on AJAX action needs.
 *
 * @package    Proclaim.Tests
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

declare(strict_types=1);

namespace CWM\Component\Proclaim\Tests\Integration\Admin\Addons;

use CWM\Component\Proclaim\Administrator\Addons\CWMAddon;
use CWM\Component\Proclaim\Administrator\Addons\Servers\Youtube\CWMAddonYoutube;
use CWM\Component\Proclaim\Tests\Integration\IntegrationTestCase;
use Joomla\CMS\Access\Access;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\User\UserFactoryInterface;
use Joomla\Database\DatabaseDriver;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;

/**
 * An add-on AJAX action runs only for a user with the permission its scope
 * names: edit on the server or media file it works on, create or edit on
 * Proclaim content, or Super User for the rest.
 *
 * Each test seeds rows inside a transaction it rolls back. The handlers are
 * replaced by a double, so nothing reaches YouTube and nothing is written.
 *
 * @since  __DEPLOY_VERSION__
 */
#[CoversClass(CWMAddon::class)]
class CWMAddonAjaxPermissionTest extends IntegrationTestCase
{
    /**
     * The scopes an action may declare.
     *
     * @var    string[]
     * @since  __DEPLOY_VERSION__
     */
    private const array SCOPES = ['server', 'media', 'content', 'admin'];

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
     * Begin the transaction, keep the identity and forget cached permissions.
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
    }

    /**
     * Roll the seeded rows back, restore the identity and clear the ids and
     * cached permissions the tests set.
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

            foreach (['server_id', 'media_id'] as $key) {
                Factory::getApplication()->getInput()->set($key, null);
            }

            Access::clearStatics();
        }

        parent::tearDown();
    }

    /**
     * Every action each server add-on offers declares one of the scopes, and
     * no scope names an action the add-on doesn't offer.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[Test]
    public function everyAjaxActionDeclaresAScope(): void
    {
        $problems = [];
        $checked  = 0;

        foreach (glob(\dirname(__DIR__, 4) . '/admin/src/Addons/Servers/*', GLOB_ONLYDIR) as $dir) {
            $addon   = CWMAddon::getInstance(basename($dir));
            $actions = $addon->getAjaxActions();
            $scopes  = $addon->getAjaxActionScopes();

            foreach ($actions as $action) {
                $checked++;

                if (!\in_array($scopes[$action] ?? null, self::SCOPES, true)) {
                    $problems[] = basename($dir) . "::{$action} has no valid scope";
                }
            }

            foreach (array_diff(array_keys($scopes), $actions) as $stray) {
                $problems[] = basename($dir) . "::{$stray} has a scope but is not an action";
            }
        }

        $this->assertGreaterThan(20, $checked, 'The add-ons offer their actions');
        $this->assertSame([], $problems);
    }

    /**
     * A Super User runs every scope, a Registered user none, and a Manager
     * with Joomla's default permissions everything but the Super User only
     * action. The denial says the user isn't allowed.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    #[Test]
    public function eachScopeRunsForTheUsersItNames(): void
    {
        $server = $this->server();
        $media  = $this->media($server, 1);
        $cases  = [
            'testApi'            => ['server_id' => $server],
            'disconnectOAuth'    => ['server_id' => $server],
            'importChapters'     => ['media_id' => $media],
            'fetchChannelVideos' => ['server_id' => $server],
            'fetchStats'         => ['server_id' => $server],
            'getVideoStatus'     => [],
        ];

        foreach ([8 => array_keys($cases), 6 => array_diff(array_keys($cases), ['getVideoStatus']), 2 => []] as $group => $allowed) {
            $this->actAs($group);

            foreach ($cases as $action => $input) {
                $this->assertSame(\in_array($action, $allowed, true), $this->runs($action, $input), "group {$group}, {$action}");
            }
        }

        $this->actAs(2);
        $this->setInput(['server_id' => $server]);

        $this->assertSame(
            ['success' => false, 'error' => Text::_('JERROR_ALERTNOAUTHOR')],
            $this->addon()->handleAjaxAction('disconnectOAuth')
        );
    }

    /**
     * A group denied the Servers section can't test or disconnect a server,
     * existing or new, but still browses and works on media files, which
     * other permissions decide.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    #[Test]
    public function aSectionDenyOnServersBlocksOnlyServerActions(): void
    {
        $server = $this->server();
        $media  = $this->media($server, 1);
        $rules  = '{"core.edit":{"6":0},"core.create":{"6":0}}';
        $query  = $this->db->createQuery()
            ->update($this->db->quoteName('#__assets'))
            ->set($this->db->quoteName('rules') . ' = :rules')
            ->where($this->db->quoteName('name') . ' = ' . $this->db->quote('com_proclaim.server'))
            ->bind(':rules', $rules);
        $this->db->setQuery($query)->execute();

        if ($this->db->getAffectedRows() < 1) {
            $this->markTestSkipped('This database has no com_proclaim.server asset to deny');
        }

        Access::clearStatics();
        $this->actAs(6);

        $this->assertFalse($this->runs('disconnectOAuth', ['server_id' => $server]));
        $this->assertFalse($this->runs('testApi', ['server_id' => $server]));
        $this->assertFalse($this->runs('testApi', []), 'A new server needs create on the section');
        $this->assertTrue($this->runs('fetchChannelVideos', ['server_id' => $server]));
        $this->assertTrue($this->runs('fetchStats', ['server_id' => $server]));
        $this->assertTrue($this->runs('importChapters', ['media_id' => $media]));
    }

    /**
     * A media file whose view level the user doesn't have is refused to
     * anyone but a Super User, and so is a media file that doesn't exist.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    #[Test]
    public function aMediaFileOutsideTheUsersViewLevelsIsRefused(): void
    {
        $server  = $this->server();
        $visible = $this->media($server, 1);
        $hidden  = $this->media($server, 6);

        $this->actAs(6);

        $this->assertTrue($this->runs('importChapters', ['media_id' => $visible]));
        $this->assertFalse($this->runs('importChapters', ['media_id' => $hidden]), 'Level 6 is Super Users only');
        $this->assertFalse($this->runs('importChapters', ['media_id' => $hidden + 1000000]), 'No such media file');

        $this->actAs(8);

        $this->assertTrue($this->runs('importChapters', ['media_id' => $hidden]));
    }

    /**
     * An action that declares no scope runs for Super Users only, though a
     * Manager may run it when it declares one.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    #[Test]
    public function anActionWithoutAScopeIsForSuperUsersOnly(): void
    {
        $server = $this->server();

        $this->actAs(6);
        $this->setInput(['server_id' => $server]);

        $this->assertSame('fetchChannelVideos', $this->addon()->handleAjaxAction('fetchChannelVideos')['ran'] ?? '');
        $this->assertFalse($this->addon(['fetchChannelVideos'])->handleAjaxAction('fetchChannelVideos')['success']);

        $this->actAs(8);

        $this->assertSame('fetchChannelVideos', $this->addon(['fetchChannelVideos'])->handleAjaxAction('fetchChannelVideos')['ran'] ?? '');
    }

    /**
     * Whether the action ran, given the request ids.
     *
     * @param   string  $action  The action name.
     * @param   array   $input   The ids to send, such as ['server_id' => 3].
     *
     * @return  bool  True when the handler ran
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    private function runs(string $action, array $input): bool
    {
        $this->setInput($input);

        return ($this->addon()->handleAjaxAction($action)['ran'] ?? '') === $action;
    }

    /**
     * Put the given ids in the request, clearing the others.
     *
     * @param   array  $input  The ids to send.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    private function setInput(array $input): void
    {
        foreach (['server_id', 'media_id'] as $key) {
            Factory::getApplication()->getInput()->set($key, $input[$key] ?? null);
        }
    }

    /**
     * The YouTube add-on with its handlers and statistics sync replaced, each
     * reporting that it ran.
     *
     * @param   string[]  $undeclared  Actions whose scope the double leaves out.
     *
     * @return  CWMAddonYoutube  The add-on double
     *
     * @since   __DEPLOY_VERSION__
     */
    private function addon(array $undeclared = []): CWMAddonYoutube
    {
        return new class ($undeclared) extends CWMAddonYoutube {
            /**
             * Keep the actions to leave undeclared, and set the type, since an
             * anonymous class's name can't be read as one.
             *
             * @param   string[]  $undeclared  Actions whose scope is left out.
             *
             * @since   __DEPLOY_VERSION__
             */
            public function __construct(private readonly array $undeclared)
            {
                parent::__construct(['type' => 'youtube']);
            }

            /**
             * The real scopes, less the undeclared actions.
             *
             * @return  array<string, string>  Scope by action name
             *
             * @since   __DEPLOY_VERSION__
             */
            public function getAjaxActionScopes(): array
            {
                return array_diff_key(parent::getAjaxActionScopes(), array_flip($this->undeclared));
            }

            /**
             * Report the run.
             *
             * @return  array  The result
             *
             * @since   __DEPLOY_VERSION__
             */
            protected function handleTestApiAction(): array
            {
                return ['success' => true, 'ran' => 'testApi'];
            }

            /**
             * Report the run instead of removing the tokens.
             *
             * @return  array  The result
             *
             * @since   __DEPLOY_VERSION__
             */
            protected function handleDisconnectOAuthAction(): array
            {
                return ['success' => true, 'ran' => 'disconnectOAuth'];
            }

            /**
             * Report the run.
             *
             * @return  array  The result
             *
             * @since   __DEPLOY_VERSION__
             */
            protected function handleImportChaptersAction(): array
            {
                return ['success' => true, 'ran' => 'importChapters'];
            }

            /**
             * Report the run.
             *
             * @return  array  The result
             *
             * @since   __DEPLOY_VERSION__
             */
            protected function handleFetchChannelVideosAction(): array
            {
                return ['success' => true, 'ran' => 'fetchChannelVideos'];
            }

            /**
             * Report the run.
             *
             * @return  array  The result
             *
             * @since   __DEPLOY_VERSION__
             */
            protected function handleGetVideoStatusAction(): array
            {
                return ['success' => true, 'ran' => 'getVideoStatus'];
            }

            /**
             * Report the run instead of syncing.
             *
             * @param   int  $serverId    Unused.
             * @param   int  $batchLimit  Unused.
             *
             * @return  array  The result
             *
             * @since   __DEPLOY_VERSION__
             */
            public function fetchPlatformStats(int $serverId, int $batchLimit = 0): array
            {
                return ['success' => true, 'ran' => 'fetchStats'];
            }
        };
    }

    /**
     * Make a temporary user in the given group the application's identity.
     *
     * @param   int  $group  The user group: 8 Super Users, 6 Manager, 2 Registered.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    private function actAs(int $group): void
    {
        $email = 'ajax-scope-' . bin2hex(random_bytes(4)) . '@example.invalid';
        $row   = (object) [
            'name'         => 'Ajax Scope Test',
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
     * A published YouTube server with no asset of its own.
     *
     * @return  int  The server id
     *
     * @since   __DEPLOY_VERSION__
     */
    private function server(): int
    {
        $row = (object) [
            'server_name' => 'Ajax Scope Test',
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
     * A media file on a server with the given view level and no asset of its
     * own.
     *
     * @param   int  $serverId  The server.
     * @param   int  $access    The view level.
     *
     * @return  int  The media file id
     *
     * @since   __DEPLOY_VERSION__
     */
    private function media(int $serverId, int $access): int
    {
        $row = (object) [
            'server_id' => $serverId,
            'params'    => '{}',
            'metadata'  => '{}',
            'published' => 1,
            'access'    => $access,
        ];

        $this->db->insertObject('#__bsms_mediafiles', $row);

        return (int) $this->db->insertid();
    }
}
