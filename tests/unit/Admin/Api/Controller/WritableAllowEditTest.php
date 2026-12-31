<?php

/**
 * Unit tests for the API's per-record edit permission
 *
 * @package    Proclaim.UnitTest
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 */

namespace CWM\Component\Proclaim\Tests\Admin\Api\Controller;

use CWM\Component\Proclaim\Api\Controller\MediaController;
use CWM\Component\Proclaim\Api\Controller\SeriesController;
use CWM\Component\Proclaim\Api\Controller\SermonsController;
use CWM\Component\Proclaim\Api\Controller\TeachersController;
use CWM\Component\Proclaim\Tests\ProclaimTestCase;
use Joomla\CMS\Application\CMSApplicationInterface;
use Joomla\CMS\MVC\Factory\MVCFactoryInterface;
use Joomla\CMS\User\User;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * A record's permission is checked on the asset the record really has.
 *
 * Core builds the asset name from the singularised content type, which names
 * `com_proclaim.sermon.N`, `com_proclaim.medium.N` and `com_proclaim.series.N`;
 * the component's assets are `message`, `mediafile` and `serie`.
 *
 * @since  __DEPLOY_VERSION__
 */
class WritableAllowEditTest extends ProclaimTestCase
{
    /**
     * The controllers whose content type differs from their asset section.
     *
     * @return  array<string, array{0: class-string, 1: string}>  Controller class and the asset section it must use
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function controllerProvider(): array
    {
        return [
            'sermons'  => [SermonsController::class, 'message'],
            'media'    => [MediaController::class, 'mediafile'],
            'series'   => [SeriesController::class, 'serie'],
            'teachers' => [TeachersController::class, 'teacher'],
        ];
    }

    /**
     * Build a controller around a user, without running core's constructor.
     *
     * @param   class-string  $class   The controller class.
     * @param   User          $user    The authenticated user.
     * @param   ?int          $ownerId  Stored owner of the record, null for none.
     *
     * @return  object  The controller
     *
     * @since   __DEPLOY_VERSION__
     */
    private function makeController(string $class, User $user, ?int $ownerId = null): object
    {
        $controller = (new \ReflectionClass($class))->newInstanceWithoutConstructor();

        $app = $this->createStub(CMSApplicationInterface::class);
        $app->method('getIdentity')->willReturn($user);

        $row = new class ($ownerId) {
            /**
             * Stored owner.
             *
             * @var    int|null
             * @since  __DEPLOY_VERSION__
             */
            public ?int $created_by;

            /**
             * Remember the owner.
             *
             * @param   int|null  $owner  Stored owner.
             *
             * @return  void
             *
             * @since   __DEPLOY_VERSION__
             */
            public function __construct(?int $owner)
            {
                $this->created_by = $owner;
            }

            /**
             * Table stand-in: the field exists.
             *
             * @return  bool  True, the field exists
             *
             * @since   __DEPLOY_VERSION__
             */
            public function hasField(): bool
            {
                return true;
            }

            /**
             * Table stand-in: the record loads.
             *
             * @return  bool  True, the record loads
             *
             * @since   __DEPLOY_VERSION__
             */
            public function load(): bool
            {
                return true;
            }
        };

        $factory = $this->createStub(MVCFactoryInterface::class);
        $factory->method('createTable')->willReturn($row);

        foreach (['app' => $app, 'option' => 'com_proclaim', 'factory' => $factory] as $name => $value) {
            $property = new \ReflectionProperty($class, $name);
            $property->setValue($controller, $value);
        }

        return $controller;
    }

    /**
     * A user who holds the listed permissions on the listed assets only.
     *
     * @param   array<string, string[]>  $grants  Asset name to permitted actions.
     * @param   int                      $id      The user's id.
     *
     * @return  User  The user
     *
     * @since   __DEPLOY_VERSION__
     */
    private function userWith(array $grants, int $id = 5): User
    {
        $user     = $this->createStub(User::class);
        $user->id = $id;
        $user->method('authorise')->willReturnCallback(
            static fn (string $action, ?string $asset = null): bool => \in_array($action, $grants[$asset] ?? [], true)
        );

        return $user;
    }

    /**
     * Ask whether the controller allows editing a record.
     *
     * @param   object  $controller  The controller.
     * @param   int     $id          The record id.
     *
     * @return  bool  The answer
     *
     * @since   __DEPLOY_VERSION__
     */
    private function allowEdit(object $controller, int $id): bool
    {
        $method = new \ReflectionMethod($controller, 'allowEdit');

        return $method->invoke($controller, ['id' => $id], 'id');
    }

    /**
     * A grant on the record's real asset allows the edit.
     *
     * @param   class-string  $class    The controller class.
     * @param   string        $section  The asset section.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[DataProvider('controllerProvider')]
    public function testGrantOnTheRecordAssetAllowsEdit(string $class, string $section): void
    {
        $user = $this->userWith([
            'com_proclaim'                    => ['core.api'],
            'com_proclaim.' . $section . '.9' => ['core.edit'],
        ]);

        $this->assertTrue($this->allowEdit($this->makeController($class, $user), 9));
    }

    /**
     * A grant on the asset core would have guessed does not allow the edit.
     *
     * @param   class-string  $class    The controller class.
     * @param   string        $section  The asset section.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[DataProvider('controllerProvider')]
    public function testGrantOnTheGuessedAssetIsIgnored(string $class, string $section): void
    {
        $guessed = ['message' => 'sermon', 'mediafile' => 'medium', 'serie' => 'series', 'teacher' => 'teacher'][$section];
        $user    = $this->userWith([
            'com_proclaim'                    => ['core.api'],
            'com_proclaim.' . $guessed . '.9' => ['core.edit'],
        ]);

        $this->assertSame(
            $guessed === $section,
            $this->allowEdit($this->makeController($class, $user), 9)
        );
    }

    /**
     * Edit-own on the record asset allows the owner and nobody else.
     *
     * @param   class-string  $class    The controller class.
     * @param   string        $section  The asset section.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[DataProvider('controllerProvider')]
    public function testEditOwnAllowsOnlyTheOwner(string $class, string $section): void
    {
        $grants = [
            'com_proclaim'                    => ['core.api'],
            'com_proclaim.' . $section . '.9' => ['core.edit.own'],
        ];

        $this->assertTrue($this->allowEdit($this->makeController($class, $this->userWith($grants, 5), 5), 9));
        $this->assertFalse($this->allowEdit($this->makeController($class, $this->userWith($grants, 5), 6), 9));
    }

    /**
     * The access level in a request is kept only for those who may edit.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testAccessLevelNeedsEditPermission(): void
    {
        $strip = new \ReflectionMethod(SermonsController::class, 'stripProtectedFields');
        $input = ['title' => 'T', 'access' => 3];

        $plain  = $this->makeController(SermonsController::class, $this->userWith(['com_proclaim' => ['core.api', 'core.create']]));
        $editor = $this->makeController(SermonsController::class, $this->userWith(['com_proclaim' => ['core.api'], 'com_proclaim.message' => ['core.edit']]));

        $this->assertArrayNotHasKey('access', $strip->invoke($plain, $input));
        $this->assertSame(3, $strip->invoke($editor, $input)['access']);
    }

    /**
     * Without the API permission nothing is allowed.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testApiPermissionIsRequired(): void
    {
        $user = $this->userWith(['com_proclaim.message.9' => ['core.edit']]);

        $this->assertFalse($this->allowEdit($this->makeController(SermonsController::class, $user), 9));
    }
}
