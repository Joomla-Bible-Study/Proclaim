<?php

/**
 * Unit tests for the API's add and delete permissions
 *
 * @package    Proclaim.UnitTest
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 */

namespace CWM\Component\Proclaim\Tests\Admin\Api\Controller;

use CWM\Component\Proclaim\Api\Controller\SeriesController;
use CWM\Component\Proclaim\Api\Controller\SermonsController;
use CWM\Component\Proclaim\Tests\ProclaimTestCase;
use Joomla\CMS\Access\Exception\NotAllowed;
use Joomla\CMS\Application\CMSApplicationInterface;
use Joomla\CMS\User\User;
use Joomla\Input\Input;

/**
 * Creating, deleting and publishing over the API follow the resource's section.
 *
 * @since  __DEPLOY_VERSION__
 */
class WritableAddDeleteTest extends ProclaimTestCase
{
    /**
     * Build a sermons controller for a user, with the visibility check answered.
     *
     * @param   User  $user     The authenticated user.
     * @param   bool  $visible  Whether the resource's list would show the record.
     *
     * @return  object  The controller
     *
     * @since   __DEPLOY_VERSION__
     */
    private function makeController(User $user, bool $visible = true): object
    {
        $controller = $this->getMockBuilder(SermonsController::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['itemVisible'])
            ->getMock();
        $controller->method('itemVisible')->willReturn($visible);

        $app = $this->createStub(CMSApplicationInterface::class);
        $app->method('getIdentity')->willReturn($user);

        foreach (['app' => $app, 'option' => 'com_proclaim', 'input' => new Input(['id' => 9])] as $name => $value) {
            $property = new \ReflectionProperty(SermonsController::class, $name);
            $property->setValue($controller, $value);
        }

        $title = new \ReflectionProperty(SermonsController::class, 'logTitleField');
        $title->setValue($controller, '');

        return $controller;
    }

    /**
     * A user who holds the listed permissions on the listed assets only.
     *
     * @param   array<string, string[]>  $grants  Asset name to permitted actions.
     *
     * @return  User  The user
     *
     * @since   __DEPLOY_VERSION__
     */
    private function userWith(array $grants): User
    {
        $user     = $this->createStub(User::class);
        $user->id = 5;
        $user->method('authorise')->willReturnCallback(
            static fn (string $action, ?string $asset = null): bool => \in_array($action, $grants[$asset] ?? [], true)
        );

        return $user;
    }

    /**
     * Call a protected method.
     *
     * @param   object  $controller  The controller.
     * @param   string  $method      The method name.
     * @param   mixed   ...$args     The arguments.
     *
     * @return  mixed  The method's result
     *
     * @since   __DEPLOY_VERSION__
     */
    private function call(object $controller, string $method, mixed ...$args): mixed
    {
        return (new \ReflectionMethod($controller, $method))->invoke($controller, ...$args);
    }

    /**
     * Adding needs the API permission and create on the section.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testAddNeedsApiAndSectionCreate(): void
    {
        $ok = $this->userWith(['com_proclaim' => ['core.api'], 'com_proclaim.message' => ['core.create']]);
        $this->assertTrue($this->call($this->makeController($ok), 'allowAdd', []));

        $noApi = $this->userWith(['com_proclaim.message' => ['core.create']]);
        $this->assertFalse($this->call($this->makeController($noApi), 'allowAdd', []));

        $rootOnly = $this->userWith(['com_proclaim' => ['core.api', 'core.create']]);
        $this->assertFalse($this->call($this->makeController($rootOnly), 'allowAdd', []));
    }

    /**
     * Deleting needs the API permission and delete on the section and the record.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testDeleteNeedsApiSectionAndRecord(): void
    {
        $grants = [
            'com_proclaim'           => ['core.api'],
            'com_proclaim.message'   => ['core.delete'],
            'com_proclaim.message.9' => ['core.delete'],
        ];

        $this->assertTrue($this->call($this->makeController($this->userWith($grants)), 'allowDelete', ['id' => 9], 'id'));

        $noApi = $grants;
        unset($noApi['com_proclaim']);
        $this->assertFalse($this->call($this->makeController($this->userWith($noApi)), 'allowDelete', ['id' => 9], 'id'));

        $noSection = $grants;
        unset($noSection['com_proclaim.message']);
        $this->assertFalse($this->call($this->makeController($this->userWith($noSection)), 'allowDelete', ['id' => 9], 'id'));

        $noRecord = $grants;
        unset($noRecord['com_proclaim.message.9']);
        $this->assertFalse($this->call($this->makeController($this->userWith($noRecord)), 'allowDelete', ['id' => 9], 'id'));
    }

    /**
     * A record the caller's view levels do not reach cannot be deleted.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testDeleteRefusesARecordTheListHides(): void
    {
        $user = $this->userWith([
            'com_proclaim'           => ['core.api', 'core.manage', 'core.delete'],
            'com_proclaim.message'   => ['core.delete'],
            'com_proclaim.message.9' => ['core.delete'],
        ]);

        $this->assertFalse($this->call($this->makeController($user, false), 'allowDelete', ['id' => 9], 'id'));
    }

    /**
     * A delete request is refused before core runs when the caller lacks the API permission.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testDeleteRequestIsRefusedWithoutApiPermission(): void
    {
        $user = $this->userWith([
            'com_proclaim'           => ['core.manage', 'core.delete'],
            'com_proclaim.message'   => ['core.delete'],
            'com_proclaim.message.9' => ['core.delete'],
        ]);

        $this->expectException(NotAllowed::class);

        $this->makeController($user)->delete(9);
    }

    /**
     * Publishing follows the section's edit-state permission.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testPublishedIsDroppedWithASectionDeny(): void
    {
        $input = ['title' => 'T', 'published' => 1];

        $rootOnly = $this->userWith(['com_proclaim' => ['core.api', 'core.edit.state']]);
        $section  = $this->userWith(['com_proclaim.message' => ['core.edit.state']]);

        $this->assertSame(0, $this->call($this->makeController($rootOnly), 'stripProtectedFields', $input)['published']);
        $this->assertSame(1, $this->call($this->makeController($section), 'stripProtectedFields', $input)['published']);
    }

    /**
     * The access level follows edit on the section.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testAccessFollowsSectionEdit(): void
    {
        $input = ['title' => 'T', 'access' => 3];

        $rootOnly = $this->userWith(['com_proclaim' => ['core.edit']]);
        $section  = $this->userWith(['com_proclaim.message' => ['core.edit']]);

        $this->assertArrayNotHasKey('access', $this->call($this->makeController($rootOnly), 'stripProtectedFields', $input));
        $this->assertSame(3, $this->call($this->makeController($section), 'stripProtectedFields', $input)['access']);
    }

    /**
     * Renumbering is refused without the API permission.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testRenumberNeedsApiPermission(): void
    {
        $controller = (new \ReflectionClass(SeriesController::class))->newInstanceWithoutConstructor();

        $app = $this->createStub(CMSApplicationInterface::class);
        $app->method('getIdentity')->willReturn($this->userWith(['com_proclaim.message' => ['core.edit']]));

        foreach (['app' => $app, 'option' => 'com_proclaim'] as $name => $value) {
            (new \ReflectionProperty(SeriesController::class, $name))->setValue($controller, $value);
        }

        $this->expectException(NotAllowed::class);

        $controller->renumber();
    }
}
