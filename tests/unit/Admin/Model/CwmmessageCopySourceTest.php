<?php

/**
 * Part of Proclaim Package
 *
 * @package    Proclaim.UnitTest
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

namespace CWM\Component\Proclaim\Tests\Admin\Model;

use CWM\Component\Proclaim\Administrator\Controller\CwmmessageController;
use CWM\Component\Proclaim\Administrator\Model\CwmmessageModel;
use CWM\Component\Proclaim\Tests\ProclaimTestCase;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * Save as Copy reads the original's references only when this session holds the
 * original for editing.
 *
 * The original's id comes from the request, and core's FormController checks
 * only that the editor may create a message. So the copy uses the original's
 * stored references only when the id is among those FormController held after
 * allowEdit() passed.
 *
 * @since  __DEPLOY_VERSION__
 */
class CwmmessageCopySourceTest extends ProclaimTestCase
{
    /**
     * Call the model's private gate.
     *
     * @param   int    $originalId  The loaded original's id
     * @param   array  $heldIds     The ids held for editing
     *
     * @return  int  What the gate returns
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \ReflectionException
     */
    private static function gate(int $originalId, array $heldIds): int
    {
        return (new \ReflectionMethod(CwmmessageModel::class, 'heldCopySource'))->invoke(null, $originalId, $heldIds);
    }

    /**
     * A held original is the copy's source, whether its id is stored as an int or a string.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \ReflectionException
     */
    #[TestDox('A held original is the source')]
    public function testAHeldOriginalIsTheSource(): void
    {
        $this->assertSame(42, self::gate(42, [7, 42]));
        $this->assertSame(42, self::gate(42, ['42']));
    }

    /**
     * An original this session doesn't hold is not the source.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \ReflectionException
     */
    #[TestDox('An original that is not held is not the source')]
    public function testAnOriginalThatIsNotHeldIsNotTheSource(): void
    {
        $this->assertSame(0, self::gate(42, [7]));
        $this->assertSame(0, self::gate(42, []));
    }

    /**
     * An original that didn't load is not the source, even if 0 is somehow among the held ids.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \ReflectionException
     */
    #[TestDox('An original that did not load is not the source')]
    public function testAnOriginalThatDidNotLoadIsNotTheSource(): void
    {
        $this->assertSame(0, self::gate(0, [0, 7]));
    }

    /**
     * The context the model reads is the one the message controller holds ids in.
     *
     * Neither side would notice a mismatch: the gate would just find nothing, and
     * copies would quietly drop books again. FormController derives the context
     * from the controller's class name unless the controller declares one.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \ReflectionException
     */
    #[TestDox('The model reads the context the message controller holds ids in')]
    public function testTheHeldContextIsTheMessageControllers(): void
    {
        foreach (['context', 'option'] as $name) {
            $this->assertNotSame(
                CwmmessageController::class,
                (new \ReflectionProperty(CwmmessageController::class, $name))->getDeclaringClass()->getName(),
                "CwmmessageController declares its own \$$name, so the derivation below no longer applies."
            );
        }

        // FormController's own derivation: the class name after "Controller\", lower-cased, without "controller".
        preg_match('/(.*)Controller\\\\(.*)/i', CwmmessageController::class, $match);
        $context = str_replace(['\\', 'controller'], '', strtolower($match[2]));

        $this->assertSame('cwmmessage', $context);
        $this->assertSame(
            'com_proclaim.edit.' . $context,
            (new \ReflectionClassConstant(CwmmessageModel::class, 'HELD_EDIT_CONTEXT'))->getValue()
        );
    }
}
