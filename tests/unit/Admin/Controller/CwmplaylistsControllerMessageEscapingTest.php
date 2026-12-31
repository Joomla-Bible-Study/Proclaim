<?php

/**
 * Unit tests for the playlist list controller's message escaping
 *
 * @package    Proclaim.UnitTest
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

namespace CWM\Component\Proclaim\Tests\Admin\Controller;

use CWM\Component\Proclaim\Administrator\Controller\CwmplaylistsController;
use CWM\Component\Proclaim\Tests\ProclaimTestCase;

/**
 * Remote playlist and video titles reach the system messages the import and
 * write-back tasks print, and Joomla prints message text as markup.
 *
 * @since  __DEPLOY_VERSION__
 */
class CwmplaylistsControllerMessageEscapingTest extends ProclaimTestCase
{
    /**
     * Message text with a remote title in it comes out as text.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \ReflectionException
     */
    public function testRemoteTitlesAreEscapedForMessages(): void
    {
        $method   = new \ReflectionMethod(CwmplaylistsController::class, 'escapeMessage');
        $instance = (new \ReflectionClass(CwmplaylistsController::class))->newInstanceWithoutConstructor();

        $escaped = $method->invoke($instance, 'Playlist "<script>alert(1)</script>" (#3): add video failed');

        $this->assertStringNotContainsString('<script>', $escaped);
        $this->assertStringContainsString('&lt;script&gt;', $escaped);
        $this->assertStringContainsString('&quot;', $escaped);
    }

    /**
     * Every message the controller enqueues passes through the escaping helper.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testNoMessageIsEnqueuedRaw(): void
    {
        $source = (string) file_get_contents((new \ReflectionClass(CwmplaylistsController::class))->getFileName());

        $this->assertSame(0, preg_match('/enqueueMessage\(\s*\$(?:conflict|error|line)\b/', $source));
        $this->assertSame(0, preg_match('/FAILED\',\s*\$e->getMessage\(\)/', $source));
        $this->assertGreaterThanOrEqual(5, substr_count($source, 'escapeMessage('));
    }
}
