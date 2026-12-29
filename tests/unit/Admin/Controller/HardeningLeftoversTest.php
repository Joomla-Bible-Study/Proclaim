<?php

/**
 * Unit tests for the hardening of search, asset-repair and AJAX tasks
 *
 * @package    Proclaim.UnitTest
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

namespace CWM\Component\Proclaim\Tests\Admin\Controller;

use CWM\Component\Proclaim\Administrator\Controller\CwmassetsController;
use CWM\Component\Proclaim\Administrator\Controller\CwmmediafilesController;
use CWM\Component\Proclaim\Administrator\Controller\CwmmessageController;
use CWM\Component\Proclaim\Administrator\Controller\CwmmessagesController;
use CWM\Component\Proclaim\Site\Model\CwmseriesdisplaysModel;
use CWM\Component\Proclaim\Site\Model\CwmsermonsModel;
use CWM\Component\Proclaim\Tests\ProclaimTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * Read from the source rather than run, because the tasks write or answer as
 * soon as they are reached.
 *
 * @since  __DEPLOY_VERSION__
 */
class HardeningLeftoversTest extends ProclaimTestCase
{
    /**
     * Each task: controller, method, a fragment of its permission check and the
     * first statement of the work the check has to precede.
     *
     * @return  array<string, array{0: class-string, 1: string, 2: string, 3: string}>  Cases keyed by task name
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function gatedTasks(): array
    {
        return [
            'suggest topics'          => [CwmmessageController::class, 'suggestTopics', "authorise('core.edit', 'com_proclaim.message')", 'matchExistingTopics('],
            'sync from YouTube'       => [CwmmessageController::class, 'syncFromYouTube', 'mayEditMediaFile(', 'CwmaiHelper::syncFromYouTube('],
            'check message delete'    => [CwmmessagesController::class, 'checkDeleteFiles', "deletableIds($" . 'db, $app->getIdentity(), \'message\'', 'findFilesForDelete('],
            'check media file delete' => [CwmmediafilesController::class, 'checkDeleteFiles', "deletableIds($" . 'db, $app->getIdentity(), \'mediafile\'', 'findFilesForDelete('],
            'fix asset batch'         => [CwmassetsController::class, 'fixAssetBatchXHR', 'getAssetObjects()', '->from('],
        ];
    }

    /**
     * The task checks the user's rights before it does its work.
     *
     * @param   string  $class   The controller class
     * @param   string  $method  The task's method
     * @param   string  $gate    A fragment of the permission check
     * @param   string  $anchor  A fragment of the work the check must precede
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \ReflectionException
     */
    #[DataProvider('gatedTasks')]
    #[TestDox('a task checks the user and the record before it does its work')]
    public function testTaskChecksBeforeWork(string $class, string $method, string $gate, string $anchor): void
    {
        $body = self::methodBody($class, $method);
        $at   = strpos($body, $gate);
        $work = strpos($body, $anchor);

        $this->assertNotFalse($at, "{$class}::{$method}() has no check ({$gate})");
        $this->assertNotFalse($work, "{$class}::{$method}() no longer contains {$anchor}; update this test");
        $this->assertLessThan($work, $at, "{$class}::{$method}() does its work before its check");
    }

    /**
     * The repair task takes its asset name from the table map, not the request.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \ReflectionException
     */
    #[TestDox('asset batch repair derives the asset name from the table map')]
    public function testAssetBatchDerivesAssetName(): void
    {
        $body = self::methodBody(CwmassetsController::class, 'fixAssetBatchXHR');

        $this->assertStringContainsString("\$assetName = \$tableInfo['assetname']", $body);
        $this->assertStringContainsString("\$tableInfo['name'] === \$tableName", $body);
    }

    /**
     * The list searches bind the escaped term instead of quoting it into the SQL.
     *
     * @return  array<string, array{0: class-string, 1: string}>  Cases keyed by model
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function searchModels(): array
    {
        return [
            'sermons'        => [CwmsermonsModel::class, 'getListQuery'],
            'series display' => [CwmseriesdisplaysModel::class, 'getListQuery'],
        ];
    }

    /**
     * The search term is bound, and its LIKE wildcards are escaped.
     *
     * @param   string  $class   The model class
     * @param   string  $method  The method that builds the query
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \ReflectionException
     */
    #[DataProvider('searchModels')]
    #[TestDox('a site list search binds the term and escapes LIKE wildcards')]
    public function testSearchIsBoundAndEscaped(string $class, string $method): void
    {
        $body = self::methodBody($class, $method);

        $this->assertStringContainsString("addcslashes(", $body);
        $this->assertStringContainsString("bind(':search'", $body);
        $this->assertStringNotContainsString("quote('%'", $body);
    }

    /**
     * The source of one method.
     *
     * @param   string  $class   The class name
     * @param   string  $method  The method name
     *
     * @return  string  The method's source lines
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
