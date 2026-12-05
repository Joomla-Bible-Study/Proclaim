<?php

/**
 * Integration tests for an update file with no statements.
 *
 * @package    Proclaim.IntegrationTest
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

namespace CWM\Component\Proclaim\Tests\Integration\Admin\Model;

use CWM\Component\Proclaim\Administrator\Model\CwminstallModel;
use CWM\Component\Proclaim\Tests\Integration\IntegrationTestCase;
use Joomla\CMS\Application\CMSWebApplicationInterface;
use Joomla\CMS\Factory;
use Joomla\CMS\Form\FormFactoryInterface;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\Factory\MVCFactory;
use Joomla\Database\DatabaseInterface;
use Joomla\Event\DispatcherInterface;
use Joomla\Session\SessionInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * An update file whose statements all moved elsewhere holds only comments. It is
 * nothing to run, not a failed version.
 *
 * The file is written to a temp directory that the model's update path is
 * pointed at, so no real update file is read or changed. The migration run ends
 * on a step that fails without changing anything, before the post-migration
 * work, which would otherwise change the database the test runs against.
 *
 * @since  __DEPLOY_VERSION__
 */
#[CoversClass(CwminstallModel::class)]
class CwminstallEmptyUpdateFileTest extends IntegrationTestCase
{
    /**
     * The version whose update file holds only comments. No real update file has
     * this name.
     *
     * @var    string
     * @since  __DEPLOY_VERSION__
     */
    private const string EMPTY_VERSION = '99.0.0-comments-only';

    /**
     * A version queued after the empty one, whose step fails and ends the run.
     *
     * @var    string
     * @since  __DEPLOY_VERSION__
     */
    private const string FAILING_VERSION = '99.0.0-failing-step';

    /**
     * A step that fails without changing anything: its table doesn't exist.
     *
     * @var    string
     * @since  __DEPLOY_VERSION__
     */
    private const string FAILING_STEP = 'SELECT 1 FROM #__bsms_migration_step_that_fails';

    /**
     * The temp directory holding the update file.
     *
     * @var    string
     * @since  __DEPLOY_VERSION__
     */
    private string $dir = '';

    /**
     * Skip without a test database. Otherwise write the comment-only update file.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Random\RandomException
     */
    protected function setUp(): void
    {
        parent::setUp();

        if (!\defined('PROCLAIM_TEST_DB_AVAILABLE') || !PROCLAIM_TEST_DB_AVAILABLE) {
            $this->markTestSkipped('Database not available for integration tests');
        }

        $this->assertDirectoryExists(JPATH_ADMINISTRATOR, 'The update path is built from JPATH_ADMINISTRATOR.');

        $this->dir = sys_get_temp_dir() . '/proclaim-empty-update-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
        file_put_contents(
            $this->dir . '/' . self::EMPTY_VERSION . '.sql',
            "-- Its statements moved to another file.\n/* Nothing is left to run. */\n"
        );
    }

    /**
     * Delete the temp directory and its update file.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    protected function tearDown(): void
    {
        if ($this->dir !== '' && is_dir($this->dir)) {
            array_map('unlink', glob($this->dir . '/*') ?: []);
            rmdir($this->dir);
        }

        parent::tearDown();
    }

    /**
     * The version is queued with nothing to run, adds no steps, and counts as
     * updated.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    #[TestDox('a file with no statements is queued with nothing to run')]
    public function testAFileWithNoStatementsIsQueuedWithNothingToRun(): void
    {
        $model = $this->installModel();
        $steps = $model->totalSteps;

        $this->assertTrue((new \ReflectionMethod($model, 'allUpdate'))->invoke($model, self::EMPTY_VERSION));
        $this->assertSame([self::EMPTY_VERSION => []], (new \ReflectionProperty($model, 'allupdates'))->getValue($model));
        $this->assertSame($steps, $model->totalSteps);
    }

    /**
     * A migration through the file shows no error for it. The only message is
     * the warning from the failing step queued after it.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    #[TestDox('the migration shows no error for a file with no statements')]
    public function testTheMigrationShowsNoErrorForAFileWithNoStatements(): void
    {
        $model          = $this->installModel();
        $model->running = '';
        (new \ReflectionProperty($model, 'versionStack'))->setValue($model, [self::EMPTY_VERSION]);
        (new \ReflectionProperty($model, 'allupdates'))->setValue($model, [self::FAILING_VERSION => [self::FAILING_STEP]]);

        $messages = [];

        $app = $this->createStub(CMSWebApplicationInterface::class);
        $app->method('getSession')->willReturn($this->createStub(SessionInterface::class));
        $app->method('enqueueMessage')->willReturnCallback(
            static function (string $message, string $type = 'message') use (&$messages): void {
                $messages[] = [$message, $type];
            }
        );

        [$result, $notMigrated] = $this->withApplication(
            $app,
            static function () use ($model): array {
                (new \ReflectionMethod($model, 'resetTimer'))->invoke($model);

                return [
                    (new \ReflectionMethod($model, 'realRun'))->invoke($model),
                    Text::_('JBS_CMN_DATABASE_NOT_MIGRATED'),
                ];
            }
        );

        $this->assertFalse($result, 'The failing step queued after the file ends the run.');
        $this->assertSame([[$notMigrated, 'warning']], $messages, 'The file with no statements was reported.');
    }

    /**
     * The installer model, built the way the component builds it, reading its
     * update files from the test's temp directory.
     *
     * @return  CwminstallModel  A model with no request state
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    private function installModel(): CwminstallModel
    {
        $container = Factory::getContainer();

        $factory = new MVCFactory('CWM\\Component\\Proclaim');
        $factory->setDatabase($container->get(DatabaseInterface::class));
        $factory->setDispatcher($container->get(DispatcherInterface::class));
        $factory->setFormFactory($container->get(FormFactoryInterface::class));

        $model = $factory->createModel('Cwminstall', 'Administrator', ['ignore_request' => true]);

        $this->assertInstanceOf(CwminstallModel::class, $model);

        // The model reads JPATH_ADMINISTRATOR . filePath, so climb to the root and
        // come back down to the temp directory.
        $depth = substr_count(rtrim((string) realpath(JPATH_ADMINISTRATOR), '/'), '/');
        (new \ReflectionProperty($model, 'filePath'))->setValue($model, str_repeat('/..', $depth) . realpath($this->dir) . '/');

        return $model;
    }
}
