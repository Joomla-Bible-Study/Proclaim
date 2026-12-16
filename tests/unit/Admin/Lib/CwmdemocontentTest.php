<?php

/**
 * Unit tests for Cwmdemocontent
 *
 * @package    Proclaim.UnitTest
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

namespace CWM\Component\Proclaim\Tests\Admin\Lib;

use CWM\Component\Proclaim\Administrator\Lib\Cwmdemocontent;
use CWM\Component\Proclaim\Tests\ProclaimTestCase;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * What the control panel shows of a removal plan: counts of what goes, and
 * each thing that stays with its reason.
 *
 * @since  __DEPLOY_VERSION__
 */
#[CoversClass(Cwmdemocontent::class)]
class CwmdemocontentTest extends ProclaimTestCase
{
    /**
     * Deletions are counted by table, files under `files`, and a kept file is
     * named by its path with its reason.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testDescribeCountsDeletionsAndNamesWhatIsKept(): void
    {
        $plan = [
            ['table' => '#__bsms_teachers', 'id' => 1, 'file' => null, 'action' => 'delete', 'reason' => null],
            ['table' => '#__bsms_teachers', 'id' => 2, 'file' => null, 'action' => 'delete', 'reason' => null],
            ['table' => '#__bsms_studies', 'id' => 3, 'file' => null, 'action' => 'delete', 'reason' => null],
            ['table' => null, 'id' => null, 'file' => 'images/a.png', 'action' => 'delete', 'reason' => null],
            ['table' => null, 'id' => null, 'file' => 'images/b.png', 'action' => 'keep', 'reason' => 'used by teacher #9'],
        ];

        $this->assertSame(
            [
                'delete' => ['#__bsms_teachers' => 2, '#__bsms_studies' => 1, 'files' => 1],
                'keep'   => [['type' => 'files', 'name' => 'images/b.png', 'reason' => 'used by teacher #9']],
            ],
            Cwmdemocontent::describe($plan)
        );
    }

    /**
     * The setup wizard records the demo content under this tag.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testTheTagIsTheWizards(): void
    {
        $this->assertSame('wizard-remote-demo-content', Cwmdemocontent::TAG);
    }
}
