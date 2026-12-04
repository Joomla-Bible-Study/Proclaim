<?php

/**
 * Unit tests for who can reach the Admin Center's tools
 *
 * @package    Proclaim.UnitTest
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

namespace CWM\Component\Proclaim\Tests\Admin\Controller;

use CWM\Component\Proclaim\Administrator\Controller\CwmadminController;
use CWM\Component\Proclaim\Administrator\Controller\CwmassetsController;
use CWM\Component\Proclaim\Administrator\Controller\CwmbackupController;
use CWM\Component\Proclaim\Administrator\View\Cwmadmin\HtmlView as AdminCenterView;
use CWM\Component\Proclaim\Administrator\View\Cwmassets\HtmlView as AssetRepairView;
use CWM\Component\Proclaim\Administrator\View\Cwmbackup\HtmlView as BackupView;
use CWM\Component\Proclaim\Tests\ProclaimTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * Only a user with core.admin reaches the Admin Center's tools: its own page
 * and tasks, and the backup and asset-repair pages and tasks.
 *
 * Read from the source rather than run. If a gate were gone, a test that ran a
 * task to see it turned away would run the tool itself, and a restore starts by
 * dropping every Proclaim table.
 *
 * @since  __DEPLOY_VERSION__
 */
class AdminCenterAccessTest extends ProclaimTestCase
{
    /**
     * The controllers whose tasks need core.admin.
     *
     * @var    string[]
     * @since  __DEPLOY_VERSION__
     */
    private const array CONTROLLERS = [CwmadminController::class, CwmbackupController::class, CwmassetsController::class];

    /**
     * The tools' pages, and the scripts the backup and asset-repair pages load,
     * relative to the repository root. Each script must name at least one task.
     *
     * @var    array<string, bool>
     * @since  __DEPLOY_VERSION__
     */
    private const array PAGES = [
        'admin/tmpl/cwmadmin'                         => false,
        'admin/tmpl/cwmbackup'                        => false,
        'admin/tmpl/cwmassets'                        => false,
        'build/media_source/js/backup-restore.es6.js' => true,
        'build/media_source/js/asset-fix.es6.js'      => true,
    ];

    /**
     * The controllers whose tasks need core.admin.
     *
     * @return  array<string, array{0: string}>  The controller class
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function controllers(): array
    {
        return [
            'the Admin Center'   => [CwmadminController::class],
            'backup and restore' => [CwmbackupController::class],
            'asset repair'       => [CwmassetsController::class],
        ];
    }

    /**
     * The views of the tools' pages.
     *
     * @return  array<string, array{0: string}>  The view class
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function views(): array
    {
        return [
            'the Admin Center'   => [AdminCenterView::class],
            'backup and restore' => [BackupView::class],
            'asset repair'       => [AssetRepairView::class],
        ];
    }

    /**
     * The controller's own execute() checks core.admin before it runs any task.
     *
     * @param   string  $controller  The controller class
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \ReflectionException
     */
    #[DataProvider('controllers')]
    #[TestDox('each tool turns away a user without core.admin before any task runs')]
    public function testEachToolTurnsAwayAUserWithoutCoreAdminBeforeAnyTaskRuns(string $controller): void
    {
        $this->assertGateComesFirst(new \ReflectionMethod($controller, 'execute'), 'parent::execute(');
    }

    /**
     * The view's own display() checks core.admin before it renders the page.
     *
     * @param   string  $view  The view class
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \ReflectionException
     */
    #[DataProvider('views')]
    #[TestDox('each tool page turns away a user without core.admin before it renders')]
    public function testEachToolPageTurnsAwayAUserWithoutCoreAdminBeforeItRenders(string $view): void
    {
        $this->assertGateComesFirst(new \ReflectionMethod($view, 'display'), 'parent::display(');
    }

    /**
     * Every task the tools' pages and scripts call belongs to one of the gated
     * controllers, so a task added to them later can't skip the check.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('the tools call tasks of gated controllers only')]
    public function testTheToolsCallTasksOfGatedControllersOnly(): void
    {
        $root   = \dirname(__DIR__, 4);
        $called = [];

        foreach (self::PAGES as $page => $mustNameATask) {
            $files = is_dir($root . '/' . $page) ? glob($root . '/' . $page . '/*.php') : [$root . '/' . $page];
            $named = 0;

            foreach ($files as $file) {
                // task=cwmbackup.prepareImportXHR, and `cwmassets.${task}`
                preg_match_all('/\bcwm([a-z]+)\.(?:[A-Za-z]|\$\{)/', (string) file_get_contents($file), $matches);

                foreach ($matches[1] as $name) {
                    $called['Cwm' . $name . 'Controller'] = $page;
                    $named++;
                }
            }

            if ($mustNameATask) {
                $this->assertGreaterThan(0, $named, $page . ' names no task, so the scan read nothing there.');
            }
        }

        $gated = array_map(static fn (string $class): string => substr($class, strrpos($class, '\\') + 1), self::CONTROLLERS);

        $this->assertSame(
            [],
            array_diff_key($called, array_flip($gated)),
            'These controllers are called from a tool but do not check core.admin.'
        );
    }

    /**
     * Assert that the method is the class's own and checks core.admin before
     * the call that does the work.
     *
     * @param   \ReflectionMethod  $method  The method
     * @param   string             $work    The call that does the work
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    private function assertGateComesFirst(\ReflectionMethod $method, string $work): void
    {
        $class = $method->getDeclaringClass();
        $lines = file((string) $class->getFileName());
        $body  = implode('', \array_slice($lines, $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1));
        $gate  = strpos($body, "authorise('core.admin')");
        $call  = strpos($body, $work);

        $this->assertSame($method->class, $class->getName(), 'The method is inherited, so nothing of the class checks access.');
        $this->assertNotFalse($gate, $class->getName() . '::' . $method->getName() . '() does not check core.admin.');
        $this->assertNotFalse($call, $class->getName() . '::' . $method->getName() . '() no longer makes the call this test expects.');
        $this->assertLessThan($call, $gate, 'The check comes after the work starts.');
    }
}
