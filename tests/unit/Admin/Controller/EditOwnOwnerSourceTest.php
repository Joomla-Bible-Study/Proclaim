<?php

/**
 * Contract test: who owns a message is read from the stored record
 *
 * @package    Proclaim.UnitTest
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

namespace CWM\Component\Proclaim\Tests\Admin\Controller;

use CWM\Component\Proclaim\Administrator\Controller\CwmmessageController;
use CWM\Component\Proclaim\Site\Controller\CwmsermonController;
use CWM\Component\Proclaim\Tests\ProclaimTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * `core.edit.own` lets a user edit their own messages. The owner of an
 * existing message is whoever the database says, never a value posted with the
 * form, and the stored id and the user's id are compared as integers because
 * the database hands ids back as strings.
 *
 * @since  __DEPLOY_VERSION__
 */
class EditOwnOwnerSourceTest extends ProclaimTestCase
{
    /**
     * The controllers that decide edit.own for messages.
     *
     * @return  array<string, array{0: class-string}>  Controller class, keyed by side
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function controllerProvider(): array
    {
        return [
            'admin' => [CwmmessageController::class],
            'site'  => [CwmsermonController::class],
        ];
    }

    /**
     * The source of the controller's allowEdit().
     *
     * @param   class-string  $class  The controller class.
     *
     * @return  string  The method's source
     *
     * @since   __DEPLOY_VERSION__
     */
    private static function allowEditBody(string $class): string
    {
        $method = new \ReflectionMethod($class, 'allowEdit');
        $lines  = file($method->getFileName());

        return implode('', \array_slice($lines, $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1));
    }

    /**
     * The submitted form is not consulted for the owner.
     *
     * @param   class-string  $class  The controller class.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[DataProvider('controllerProvider')]
    public function testPostedOwnerIsNotTrusted(string $class): void
    {
        $this->assertStringNotContainsString("\$data['created_by']", self::allowEditBody($class));
    }

    /**
     * The stored owner and the user are compared as integers.
     *
     * @param   class-string  $class  The controller class.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[DataProvider('controllerProvider')]
    public function testOwnerComparisonIsNumeric(string $class): void
    {
        $body = self::allowEditBody($class);

        $this->assertStringContainsString('$ownerId = (int) $record->created_by;', $body);
        $this->assertMatchesRegularExpression('/\$ownerId === \(int\) \$(user->id|userId)/', $body);
    }
}
