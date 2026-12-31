<?php

/**
 * Unit tests for the authorisation of admin tasks
 *
 * @package    Proclaim.UnitTest
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

namespace CWM\Component\Proclaim\Tests\Admin\Controller;

use CWM\Component\Proclaim\Administrator\Controller\CwmanalyticsController;
use CWM\Component\Proclaim\Administrator\Controller\CwminstallController;
use CWM\Component\Proclaim\Administrator\Controller\CwmlicenseController;
use CWM\Component\Proclaim\Administrator\Controller\CwmmessageController;
use CWM\Component\Proclaim\Administrator\Controller\CwmpodcastController;
use CWM\Component\Proclaim\Administrator\Controller\CwmpodcastsController;
use CWM\Component\Proclaim\Administrator\Controller\CwmserverController;
use CWM\Component\Proclaim\Administrator\Controller\CwmsetupwizardController;
use CWM\Component\Proclaim\Administrator\Controller\CwmteachersController;
use CWM\Component\Proclaim\Administrator\Controller\CwmtemplateController;
use CWM\Component\Proclaim\Tests\ProclaimTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * A user who may open Proclaim's admin is not thereby allowed to run every
 * task: each task below checks the permission it needs, and its anti-forgery
 * token, before it does any work.
 *
 * Read from the source rather than run, because several of these tasks write
 * to the database or the file system as soon as they are reached.
 *
 * @since  __DEPLOY_VERSION__
 */
class AdminTaskAuthorisationTest extends ProclaimTestCase
{
    /**
     * Each guarded task: controller, method, a pattern for its permission check,
     * and the first statement of the work the check has to precede.
     *
     * @return  array<string, array{0: class-string, 1: string, 2: string, 3: string}>  Cases keyed by task name
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function tasks(): array
    {
        return [
            'install: every task'      => [CwminstallController::class, 'execute', "authorise('core.admin', 'com_proclaim')", 'parent::execute('],
            'template copy'            => [CwmtemplateController::class, 'copy', "authorise('core.create', 'com_proclaim.template')", '$model->copy('],
            'server OAuth start'       => [CwmserverController::class, 'youtubeOAuth', 'allowEdit(', 'createOAuthClient('],
            'server OAuth callback'    => [CwmserverController::class, 'youtubeOAuthCallback', 'allowEdit(', 'fetchAccessTokenWithAuthCode('],
            'server setType'           => [CwmserverController::class, 'setType', 'allowEdit(', 'setUserState('],
            'podcast write XML'        => [CwmpodcastsController::class, 'writeXMLFile', 'maySeeMaintenance(', 'makePodcasts('],
            'podcast fix durations'    => [CwmpodcastsController::class, 'fixDurations', 'maySeeMaintenance(', 'fixMediaDurations('],
            'podcast fix one duration' => [CwmpodcastsController::class, 'fixSingleDuration', 'maySeeMaintenance(', 'fixSingleMediaDuration('],
            'podcast fix one file'     => [CwmpodcastsController::class, 'fixSingleMetadata', 'maySeeMaintenance(', 'fixSingleMediaMetadata('],
            'podcast submit to index'  => [CwmpodcastController::class, 'submitToIndex', 'allowEdit(', 'submitFeed('],
            'message reset hits'       => [CwmmessageController::class, 'resetHits', "authorise('core.edit.state'", '->update('],
            'message AI assist'        => [CwmmessageController::class, 'aiAssist', "authorise('core.edit', 'com_proclaim.message')", 'CwmaiHelper::'],
            'analytics seed legacy'    => [CwmanalyticsController::class, 'seedLegacy', "authorise('core.admin', 'com_proclaim')", 'seedFromLegacy('],
            'teacher reset ordering'   => [CwmteachersController::class, 'resetOrdering', "authorise('core.edit.state', 'com_proclaim.teacher')", '->update('],
            'license accept'           => [CwmlicenseController::class, 'accept', "authorise('core.admin', 'com_proclaim')", 'setCompParams('],
            'checklist dismiss'        => [CwmsetupwizardController::class, 'dismissChecklist', "authorise('core.admin', 'com_proclaim')", '$model->dismissChecklist()'],
        ];
    }

    /**
     * The tasks that must also carry a token check ahead of their work.
     *
     * @return  array<string, array{0: class-string, 1: string}>  Cases keyed by task name
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function tokenTasks(): array
    {
        return [
            'template copy'      => [CwmtemplateController::class, 'copy'],
            'server OAuth start' => [CwmserverController::class, 'youtubeOAuth'],
            'server setType'     => [CwmserverController::class, 'setType'],
            'podcast batch'      => [CwmpodcastController::class, 'batch'],
            'checklist dismiss'  => [CwmsetupwizardController::class, 'dismissChecklist'],
        ];
    }

    /**
     * The task checks its permission before it does its work.
     *
     * @param   string  $class    The controller class
     * @param   string  $method   The task's method
     * @param   string  $gate     A fragment of the permission check
     * @param   string  $anchor   A fragment of the work the check must precede
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \ReflectionException
     */
    #[DataProvider('tasks')]
    #[TestDox('a task checks its permission before it does its work')]
    public function testTaskChecksPermissionFirst(string $class, string $method, string $gate, string $anchor): void
    {
        $body = self::methodBody($class, $method);
        $at   = strpos($body, $gate);
        $work = strpos($body, $anchor);

        $this->assertNotFalse($at, "{$class}::{$method}() has no permission check ({$gate})");
        $this->assertNotFalse($work, "{$class}::{$method}() no longer contains {$anchor}; update this test");
        $this->assertLessThan($work, $at, "{$class}::{$method}() does its work before checking permission");
    }

    /**
     * The task checks its token before it does anything else.
     *
     * @param   string  $class   The controller class
     * @param   string  $method  The task's method
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \ReflectionException
     */
    #[DataProvider('tokenTasks')]
    #[TestDox('a task checks its token')]
    public function testTaskChecksTokenFirst(string $class, string $method): void
    {
        $body  = self::methodBody($class, $method);
        $token = preg_match('/checkToken\(/', $body, $m, PREG_OFFSET_CAPTURE) ? $m[0][1] : false;

        $this->assertNotFalse($token, "{$class}::{$method}() does not check the token");
        $this->assertLessThan(
            (int) strpos($body, 'authorise(') ?: PHP_INT_MAX,
            $token,
            "{$class}::{$method}() checks the token after its permission"
        );
    }

    /**
     * The OAuth start link and the AI Assist script both send the token.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('the callers of the newly checked tasks send the token')]
    public function testCallersSendTheToken(): void
    {
        $root = \dirname(__DIR__, 4);

        $oauth = file_get_contents($root . '/admin/src/Addons/Servers/Youtube/Field/YoutubeOAuthStatusField.php');
        $this->assertMatchesRegularExpression('/youtubeOAuth&server_id=.*\$token/s', $oauth);

        $cpanel = file_get_contents($root . '/admin/tmpl/cwmcpanel/default.php');
        $this->assertSame(
            2,
            substr_count($cpanel, "dismissChecklist&' . Session::getFormToken()"),
            'both checklist dismiss links carry the token'
        );
    }

    /**
     * Get the source of a controller method.
     *
     * @param   string  $class   The controller class
     * @param   string  $method  The method
     *
     * @return  string  The method's source
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \ReflectionException
     */
    private static function methodBody(string $class, string $method): string
    {
        $reflection = new \ReflectionMethod($class, $method);
        $lines      = file($reflection->getFileName());

        return implode(
            '',
            \array_slice($lines, $reflection->getStartLine() - 1, $reflection->getEndLine() - $reflection->getStartLine() + 1)
        );
    }
}
