<?php

/**
 * Integration tests for a migration step that fails.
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
use Joomla\CMS\Log\Log;
use Joomla\CMS\Log\LogEntry;
use Joomla\CMS\MVC\Factory\MVCFactory;
use Joomla\Database\DatabaseInterface;
use Joomla\Event\DispatcherInterface;
use Joomla\Session\SessionInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * A migration step that fails stops the migration, and resets nothing but the
 * migration's own progress.
 *
 * The failing step reads a table that doesn't exist, and the step queued after
 * it only sets a connection variable, so the test changes nothing in the
 * database it runs against: on a developer's machine, that is a dev site's. For
 * the same reason it can't see the Proclaim tables being reset; the Repo test
 * NoDatabaseResetTest guards against the code that would do that.
 *
 * @since  __DEPLOY_VERSION__
 */
#[CoversClass(CwminstallModel::class)]
class CwminstallFailedStepTest extends IntegrationTestCase
{
    /**
     * The version the steps belong to. No real update file has this name.
     *
     * @var    string
     * @since  __DEPLOY_VERSION__
     */
    private const string VERSION = '99.0.0-failing-step';

    /**
     * A step that fails without changing anything: its table doesn't exist.
     *
     * @var    string
     * @since  __DEPLOY_VERSION__
     */
    private const string FAILING_STEP = 'SELECT 1 FROM #__bsms_migration_step_that_fails';

    /**
     * A step that, if it runs, leaves a trace on the connection and nothing in
     * the database.
     *
     * @var    string
     * @since  __DEPLOY_VERSION__
     */
    private const string NEXT_STEP = 'SET @proclaim_step_after_the_failure = 1';

    /**
     * Each entry the capturing logger received, as [priority, category].
     *
     * @var    list<array{0: int, 1: string}>
     * @since  __DEPLOY_VERSION__
     */
    private static array $logged = [];

    /**
     * Skip without a test database. Otherwise replace the logger with one that
     * records each entry for the test to read.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    protected function setUp(): void
    {
        parent::setUp();

        if (!\defined('PROCLAIM_TEST_DB_AVAILABLE') || !PROCLAIM_TEST_DB_AVAILABLE) {
            $this->markTestSkipped('Database not available for integration tests');
        }

        self::$logged = [];

        Log::setInstance(new class () extends Log {
            /**
             * Log's own constructor is protected, and it wires up the
             * configured loggers, neither of which is wanted here. Widened and
             * deliberately empty; there is no parent state to initialise.
             *
             * @since  __DEPLOY_VERSION__
             */
            public function __construct()
            {
            }

            /**
             * Record the entry for the test instead of writing it anywhere.
             *
             * @param   LogEntry  $entry  The entry to record
             *
             * @return  bool  True, so the entry counts as logged
             *
             * @since   __DEPLOY_VERSION__
             */
            #[\Override]
            protected function addLogEntry(LogEntry $entry): bool
            {
                CwminstallFailedStepTest::record($entry->priority, $entry->category);

                return true;
            }
        });
    }

    /**
     * Put Joomla's own logger back.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    protected function tearDown(): void
    {
        // Joomla's own reset: setInstance() is untyped and branches on null.
        Log::setInstance(null);

        parent::tearDown();
    }

    /**
     * Called by the capturing logger installed in setUp().
     *
     * @param   int     $priority  The entry's priority
     * @param   string  $category  The entry's category
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function record(int $priority, string $category): void
    {
        self::$logged[] = [$priority, $category];
    }

    /**
     * The migration stops at the failed step with a warning and a log entry,
     * clears its saved progress, and leaves the next step unrun.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \ReflectionException
     * @throws  \Exception
     */
    #[TestDox('a failed step stops the migration with a warning, and resets only its progress')]
    public function testAFailedStepStopsTheMigrationAndResetsOnlyItsProgress(): void
    {
        $db = Factory::getContainer()->get(DatabaseInterface::class);
        $db->setQuery('SET @proclaim_step_after_the_failure = NULL')->execute();

        $model          = $this->installModel();
        $model->running = '';
        (new \ReflectionProperty($model, 'allupdates'))
            ->setValue($model, [self::VERSION => [self::FAILING_STEP, self::NEXT_STEP]]);

        $messages      = [];
        $sessionWrites = [];

        $session = $this->createStub(SessionInterface::class);
        $session->method('set')->willReturnCallback(
            static function (mixed ...$arguments) use (&$sessionWrites): null {
                $sessionWrites[] = $arguments;

                return null;
            }
        );

        $app = $this->createStub(CMSWebApplicationInterface::class);
        $app->method('getSession')->willReturn($session);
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

        $this->assertFalse($result, 'A failed step ends the run.');
        $this->assertSame([[$notMigrated, 'warning']], $messages);
        $this->assertContains(
            ['migration_stack', '', 'CWM'],
            $sessionWrites,
            'The saved migration progress is cleared.'
        );
        $this->assertSame(
            [],
            (new \ReflectionProperty($model, 'allupdates'))->getValue($model),
            'No step is left queued.'
        );
        $this->assertNull(
            $db->setQuery('SELECT @proclaim_step_after_the_failure')->loadResult(),
            'The step after the failed one never ran.'
        );
        $this->assertContains(
            [Log::WARNING, 'com_proclaim'],
            self::$logged,
            "The failure is in Proclaim's log."
        );
    }

    /**
     * The installer model, built the way the component builds it.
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

        return $model;
    }
}
