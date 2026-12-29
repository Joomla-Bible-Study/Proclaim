<?php

/**
 * Unit tests for the playlist table's title handling
 *
 * @package    Proclaim.UnitTest
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

namespace CWM\Component\Proclaim\Tests\Admin\Table;

use CWM\Component\Proclaim\Administrator\Table\CwmplaylistTable;
use CWM\Component\Proclaim\Tests\ProclaimTestCase;
use Joomla\Event\Dispatcher;

/**
 * A playlist title is plain text, whether it came from the form or a remote platform.
 *
 * @since  __DEPLOY_VERSION__
 */
class CwmplaylistTableTitleTest extends ProclaimTestCase
{
    /**
     * Markup in a title is removed on check.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \ReflectionException
     */
    public function testCheckRemovesMarkupFromTheTitle(): void
    {
        $table = (new \ReflectionClass(CwmplaylistTable::class))->newInstanceWithoutConstructor();

        $table->setDispatcher(new Dispatcher());

        $table->title  = ' Grace <script>alert(1)</script>Alone <3 ';
        $table->alias  = 'grace';
        $table->params = '{}';

        $table->check();

        $this->assertSame('Grace alert(1)Alone <3', $table->title);
    }

    /**
     * A title that is only markup counts as empty.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \ReflectionException
     */
    public function testCheckRejectsATitleThatIsOnlyMarkup(): void
    {
        $table = (new \ReflectionClass(CwmplaylistTable::class))->newInstanceWithoutConstructor();

        $table->title = '<img src=x onerror=alert(1)>';

        $this->expectException(\UnexpectedValueException::class);

        $table->check();
    }
}
