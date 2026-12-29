<?php

/**
 * Unit tests for DisplayController's gate on edit-form layouts
 *
 * @package    Proclaim.UnitTest
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

namespace CWM\Component\Proclaim\Tests\Admin\Controller;

use CWM\Component\Proclaim\Administrator\Controller\DisplayController;
use CWM\Component\Proclaim\Tests\ProclaimTestCase;
use Joomla\CMS\Application\CMSApplication;
use Joomla\CMS\MVC\Controller\BaseController;
use Joomla\CMS\User\User;
use Joomla\Input\Input;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Every layout that renders an edit view's form is refused for a user who may
 * not edit the record, not only the `edit` layout.
 *
 * @since  __DEPLOY_VERSION__
 */
class DisplayControllerFormLayoutsTest extends ProclaimTestCase
{
    /**
     * Layouts that render the server form.
     *
     * @return  array<string, array{string}>  The layout names, keyed for the test names
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function formLayouts(): array
    {
        return ['edit' => ['edit'], 'modal' => ['modal'], 'tabs' => ['tabs']];
    }

    /**
     * Build the controller for a request, with a user holding (or not) the right.
     *
     * @param   string  $layout     The requested layout.
     * @param   bool    $authorise  Whether the user passes every authorise() check.
     * @param   mixed   $held       The edit ids the session holds.
     *
     * @return  DisplayController  The controller
     *
     * @since   __DEPLOY_VERSION__
     */
    private function controller(string $layout, bool $authorise, mixed $held = []): DisplayController
    {
        $user = $this->createStub(User::class);
        $user->method('authorise')->willReturn($authorise);

        $app = $this->createStub(CMSApplication::class);
        $app->method('getIdentity')->willReturn($user);
        $app->method('getMessageQueue')->willReturn([]);
        $app->method('getUserState')->willReturn($held);

        $input = new Input(['view' => 'cwmserver', 'layout' => $layout, 'id' => 5]);

        // The constructor wants a full MVC environment; display() only needs the app and input.
        $controller = (new \ReflectionClass(DisplayController::class))->newInstanceWithoutConstructor();
        $base       = new \ReflectionClass(BaseController::class);

        $base->getProperty('app')->setValue($controller, $app);
        $base->getProperty('input')->setValue($controller, $input);

        return $controller;
    }

    /**
     * The type of the refusal message the controller queued for its redirect.
     *
     * @param   DisplayController  $controller  The controller
     *
     * @return  string  The message type, empty when it queued none
     *
     * @since   __DEPLOY_VERSION__
     */
    private function messageTypeOf(DisplayController $controller): string
    {
        return (string) (new \ReflectionProperty(BaseController::class, 'messageType'))->getValue($controller);
    }

    /**
     * A user without core.edit on servers is redirected away.
     *
     * @param   string  $layout  The requested layout.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[DataProvider('formLayouts')]
    public function testUserWithoutEditRightIsRefused(string $layout): void
    {
        $controller = $this->controller($layout, false);

        $this->assertSame($controller, $controller->display());
        $this->assertSame('error', $this->messageTypeOf($controller));
    }

    /**
     * A user who may edit, but whose session holds no edit of that record, is
     * redirected away too.
     *
     * @param   string  $layout  The requested layout.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[DataProvider('formLayouts')]
    public function testRecordNotHeldIsRefused(string $layout): void
    {
        $controller = $this->controller($layout, true, []);

        $this->assertSame($controller, $controller->display());
        $this->assertSame('error', $this->messageTypeOf($controller));
    }
}
