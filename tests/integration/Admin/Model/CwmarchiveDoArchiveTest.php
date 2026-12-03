<?php

/**
 * Integration tests for archiving old messages and media files.
 *
 * @package    Proclaim.IntegrationTest
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

namespace CWM\Component\Proclaim\Tests\Integration\Admin\Model;

use CWM\Component\Proclaim\Administrator\Model\CwmarchiveModel;
use CWM\Component\Proclaim\Tests\Integration\IntegrationTestCase;
use Joomla\CMS\Application\CMSApplicationInterface;
use Joomla\CMS\Factory;
use Joomla\CMS\Form\FormFactoryInterface;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\Factory\MVCFactory;
use Joomla\Database\DatabaseDriver;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;
use Joomla\Event\DispatcherInterface;
use Joomla\Input\Input;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * Archiving changes only the published messages and media files older than
 * the time frame.
 *
 * The test's rows are dated 1800 and 1900, and it archives with a 150-year
 * time frame, so the archive can reach only rows dated before 1877. setUp()
 * skips the test when the database holds a row of its own that old, so the
 * archive never changes one, and each test runs in a transaction that
 * tearDown() rolls back and then checks.
 *
 * @since  __DEPLOY_VERSION__
 */
#[CoversClass(CwmarchiveModel::class)]
class CwmarchiveDoArchiveTest extends IntegrationTestCase
{
    /**
     * The time frame, in years.
     *
     * @var    int
     * @since  __DEPLOY_VERSION__
     */
    private const int YEARS = 150;

    /**
     * A date older than the time frame.
     *
     * @var    string
     * @since  __DEPLOY_VERSION__
     */
    private const string OLD = '1800-01-01 00:00:00';

    /**
     * A date newer than the time frame, and still older than any real row.
     *
     * @var    string
     * @since  __DEPLOY_VERSION__
     */
    private const string NEWER = '1900-01-01 00:00:00';

    /**
     * Each table the archive changes, with the date column it compares.
     *
     * @var    array<string, string>
     * @since  __DEPLOY_VERSION__
     */
    private const array TABLES = ['#__bsms_studies' => 'studydate', '#__bsms_mediafiles' => 'createdate'];

    /**
     * The database the archive runs against: the same connection the model
     * gets, so the archive runs inside the test's transaction.
     *
     * @var    DatabaseDriver|null
     * @since  __DEPLOY_VERSION__
     */
    private ?DatabaseDriver $db = null;

    /**
     * Whether setUp() opened a transaction that tearDown() must roll back.
     *
     * @var    bool
     * @since  __DEPLOY_VERSION__
     */
    private bool $inTransaction = false;

    /**
     * Skip without a test database, or when a table either can't roll back or
     * already holds rows the archive could reach. Otherwise load Proclaim's
     * strings and open a transaction.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    protected function setUp(): void
    {
        parent::setUp();

        if (!\defined('PROCLAIM_TEST_DB_AVAILABLE') || !PROCLAIM_TEST_DB_AVAILABLE) {
            $this->markTestSkipped('Database not available for integration tests');
        }

        $this->db = Factory::getContainer()->get(DatabaseInterface::class);

        foreach (self::TABLES as $table => $column) {
            if ($this->engine($table) !== 'InnoDB') {
                $this->markTestSkipped($table . ' cannot roll back, so the test would leave its rows behind.');
            }

            if ($this->rowsInTheTimeFrame($table, $column) !== 0) {
                $this->markTestSkipped($table . ' holds rows older than the time frame, which the archive would change.');
            }
        }

        Factory::getApplication()->getLanguage()->load('com_proclaim', \dirname(__DIR__, 4) . '/admin', 'en-GB', true);

        $this->db->transactionStart(true);
        $this->inTransaction = true;
    }

    /**
     * Roll back the transaction setUp() opened, then check that no row is
     * left in the time frame.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    protected function tearDown(): void
    {
        if ($this->inTransaction) {
            $this->inTransaction = false;
            $this->db->transactionRollback(true);

            foreach (self::TABLES as $table => $column) {
                $this->assertSame(
                    0,
                    $this->rowsInTheTimeFrame($table, $column),
                    'The rollback left rows in ' . $table . '.'
                );
            }
        }

        parent::tearDown();
    }

    /**
     * The two shapes of request the archive reads: the AJAX request's own
     * parameters, and the form's jform array.
     *
     * @return  array<string, array{0: array<string, mixed>}>  The request data
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function requests(): array
    {
        return [
            'the AJAX request' => [['timeframe' => (string) self::YEARS, 'switch' => 'year']],
            'the form post'    => [['jform' => ['timeframe' => (string) self::YEARS, 'switch' => 'year']]],
        ];
    }

    /**
     * Of the rows older than the time frame, only the published ones are
     * archived, and only they are counted. A published row newer than the time
     * frame stays published.
     *
     * @param   array<string, mixed>  $request  The request data
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    #[DataProvider('requests')]
    #[TestDox('only published rows older than the time frame are archived')]
    public function testOnlyPublishedRowsOlderThanTheTimeFrameAreArchived(array $request): void
    {
        $expected = [];

        foreach (array_keys(self::TABLES) as $table) {
            $expected[$table] = [
                'published and old'   => [$this->insertRow($table, 1, self::OLD), 2],
                'unpublished and old' => [$this->insertRow($table, 0, self::OLD), 0],
                'trashed and old'     => [$this->insertRow($table, -2, self::OLD), -2],
                'archived and old'    => [$this->insertRow($table, 2, self::OLD), 2],
                'published and newer' => [$this->insertRow($table, 1, self::NEWER), 1],
            ];
        }

        [$message, $oneOfEach] = $this->withApplication(
            $this->application($request),
            fn (): array => [
                $this->model()->doArchive(),
                Text::sprintf('JBS_ARCHIVE_DB_CHANGE', 1, 1, self::YEARS . ' years'),
            ]
        );

        foreach ($expected as $table => $rows) {
            foreach ($rows as $label => [$id, $state]) {
                $this->assertSame($state, $this->state($table, $id), $table . ', the row that was ' . $label);
            }
        }

        $this->assertStringContainsString(
            self::YEARS . ' years',
            $oneOfEach,
            'The message was not translated, so the counts in it would go unchecked.'
        );
        $this->assertSame($oneOfEach, $message, 'One message and one media file were archived.');
    }

    /**
     * A unit the archive form doesn't offer stops the archive before it changes
     * a row.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    #[TestDox('a unit the form does not offer is refused before any row changes')]
    public function testAUnitTheFormDoesNotOfferIsRefusedBeforeAnyRowChanges(): void
    {
        $id = $this->insertRow('#__bsms_studies', 1, self::OLD);

        // Not a unit MySQL knows either: without the check, the UPDATE would
        // fail on its syntax rather than change a row.
        $request = ['jform' => ['timeframe' => (string) self::YEARS, 'switch' => 'fortnight']];

        try {
            $this->withApplication($this->application($request), fn (): string => $this->model()->doArchive());
            $this->fail('The archive ran with a unit the form does not offer.');
        } catch (\InvalidArgumentException) {
            // Refused before any SQL ran.
        }

        $this->assertSame(1, $this->state('#__bsms_studies', $id));
    }

    /**
     * A stand-in application whose request carries the given data.
     *
     * @param   array<string, mixed>  $request  The request data
     *
     * @return  CMSApplicationInterface  The stand-in
     *
     * @since   __DEPLOY_VERSION__
     */
    private function application(array $request): CMSApplicationInterface
    {
        $app = $this->createStub(CMSApplicationInterface::class);
        $app->method('getInput')->willReturn(new Input($request));

        return $app;
    }

    /**
     * The archive model, built the way the component builds it.
     *
     * @return  CwmarchiveModel  A model with no request state
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    private function model(): CwmarchiveModel
    {
        $container = Factory::getContainer();

        $factory = new MVCFactory('CWM\\Component\\Proclaim');
        $factory->setDatabase($container->get(DatabaseInterface::class));
        $factory->setDispatcher($container->get(DispatcherInterface::class));
        $factory->setFormFactory($container->get(FormFactoryInterface::class));

        $model = $factory->createModel('Cwmarchive', 'Administrator', ['ignore_request' => true]);

        $this->assertInstanceOf(CwmarchiveModel::class, $model);

        return $model;
    }

    /**
     * Add a row with the given state and date.
     *
     * @param   string  $table  The table
     * @param   int     $state  The published state
     * @param   string  $date   The date the archive compares
     *
     * @return  int  The new row's id
     *
     * @since   __DEPLOY_VERSION__
     */
    private function insertRow(string $table, int $state, string $date): int
    {
        $values = $table === '#__bsms_studies'
            ? ['studytitle' => 'Archive test', 'alias' => $this->uniqueAlias('archive'), 'studydate' => $date]
            : ['metadata' => '{}', 'createdate' => $date];

        $row = (object) ($values + ['published' => $state, 'language' => '*']);

        $this->db->insertObject($table, $row, 'id');

        return (int) $row->id;
    }

    /**
     * A row's published state.
     *
     * @param   string  $table  The table
     * @param   int     $id     The row's id
     *
     * @return  int  The published state
     *
     * @since   __DEPLOY_VERSION__
     */
    private function state(string $table, int $id): int
    {
        $query = $this->db->createQuery()
            ->select($this->db->quoteName('published'))
            ->from($this->db->quoteName($table))
            ->where($this->db->quoteName('id') . ' = :id')
            ->bind(':id', $id, ParameterType::INTEGER);

        return (int) $this->db->setQuery($query)->loadResult();
    }

    /**
     * How many rows are older than the time frame.
     *
     * @param   string  $table   The table
     * @param   string  $column  The date column the archive compares
     *
     * @return  int  The number of rows
     *
     * @since   __DEPLOY_VERSION__
     */
    private function rowsInTheTimeFrame(string $table, string $column): int
    {
        $query = $this->db->createQuery()
            ->select('COUNT(*)')
            ->from($this->db->quoteName($table))
            ->where($this->db->quoteName($column) . ' <= NOW() - INTERVAL ' . self::YEARS . ' YEAR');

        return (int) $this->db->setQuery($query)->loadResult();
    }

    /**
     * The storage engine of a table.
     *
     * @param   string  $table  The table, with the #__ prefix
     *
     * @return  string  The engine, such as InnoDB
     *
     * @since   __DEPLOY_VERSION__
     */
    private function engine(string $table): string
    {
        $name  = $this->db->replacePrefix($table);
        $query = $this->db->createQuery()
            ->select($this->db->quoteName('ENGINE'))
            ->from($this->db->quoteName('information_schema.TABLES'))
            ->where($this->db->quoteName('TABLE_SCHEMA') . ' = DATABASE()')
            ->where($this->db->quoteName('TABLE_NAME') . ' = :name')
            ->bind(':name', $name);

        return (string) $this->db->setQuery($query)->loadResult();
    }
}
