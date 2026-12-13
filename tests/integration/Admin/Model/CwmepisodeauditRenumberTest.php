<?php

/**
 * Integration tests for renumbering a series' episodes.
 *
 * @package    Proclaim.Tests
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

declare(strict_types=1);

namespace CWM\Component\Proclaim\Tests\Integration\Admin\Model;

use CWM\Component\Proclaim\Administrator\Helper\CwmepisodenumberHelper;
use CWM\Component\Proclaim\Administrator\Model\CwmepisodeauditModel;
use CWM\Component\Proclaim\Tests\Integration\IntegrationTestCase;
use Joomla\CMS\Factory;
use Joomla\CMS\User\User;
use Joomla\CMS\User\UserFactoryInterface;
use Joomla\Database\DatabaseDriver;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;

/**
 * Renumbering writes what the preview showed and nothing else.
 *
 * Each test seeds a series inside a transaction it rolls back, and renumbers
 * it as a temporary Super User unless it says otherwise. The model writes
 * each series inside a savepoint, so the test's own transaction is never
 * committed.
 *
 * @since  __DEPLOY_VERSION__
 */
#[CoversClass(CwmepisodeauditModel::class)]
class CwmepisodeauditRenumberTest extends IntegrationTestCase
{
    /**
     * The database, inside a transaction each test rolls back.
     *
     * @var    DatabaseDriver
     * @since  __DEPLOY_VERSION__
     */
    private DatabaseDriver $db;

    /**
     * The application identity setUp() replaced.
     *
     * @var    mixed
     * @since  __DEPLOY_VERSION__
     */
    private mixed $savedIdentity = null;

    /**
     * Begin the transaction, keep the identity the tests replace, and give the
     * language a tag.
     *
     * A renumber stamps rows with Factory::getDate(), which reads the language
     * tag. This harness's language has no metadata, so the warning it prints
     * would mark every test that writes as risky, and CI fails risky tests.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \ReflectionException
     */
    protected function setUp(): void
    {
        parent::setUp();

        if (!\defined('PROCLAIM_TEST_DB_AVAILABLE') || !PROCLAIM_TEST_DB_AVAILABLE) {
            $this->markTestSkipped('Database not available for integration tests');
        }

        $language = Factory::getApplication()->getLanguage();
        $metadata = new \ReflectionProperty($language, 'metadata');
        $current  = $metadata->getValue($language);

        if (!\is_array($current) || ($current['tag'] ?? null) === null) {
            $metadata->setValue($language, array_merge(\is_array($current) ? $current : [], ['tag' => 'en-GB']));
        }

        Factory::$language = $language;

        $this->db            = Factory::getContainer()->get(DatabaseDriver::class);
        $this->savedIdentity = Factory::getApplication()->getIdentity();
        $this->db->transactionStart();
    }

    /**
     * Roll the seeded rows back and restore the identity.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    protected function tearDown(): void
    {
        if (isset($this->db)) {
            $this->db->transactionRollback();
            Factory::getApplication()->loadIdentity($this->savedIdentity);
        }

        parent::tearDown();
    }

    /**
     * Numbers that form a cycle are reassigned without the series' unique key
     * refusing a write partway through, and the result is the preview's plan.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    #[Test]
    public function aCycleOfNumbersIsReassignedAsPreviewed(): void
    {
        $series = $this->series('Cycle');
        $first  = $this->message($series, '2026-01-01 09:00:00', '2');
        $second = $this->message($series, '2026-01-08 09:00:00', '3');
        $third  = $this->message($series, '2026-01-15 09:00:00', '1');
        $model  = $this->model($this->user(8));

        $preview = $model->getRenumberPreview([$series], []);
        $result  = $model->renumber([$series], [], [$series => $preview[$series]['fingerprint']]);

        $this->assertSame([$series => 3], $result['renumbered']);
        $this->assertSame([], $result['refused']);
        $this->assertSame([$first => '1', $second => '2', $third => '3'], $this->numbers($series));
        $this->assertSame(
            array_column($preview[$series]['plan'], 'new', 'id'),
            $this->numbers($series),
            'What is written is what the preview showed'
        );
        $this->assertTrue($model->cacheCleaned);
    }

    /**
     * Only the episode number and the modified date change, and only on the
     * messages whose number changes.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    #[Test]
    public function onlyTheNumberAndModifiedDateChange(): void
    {
        $series = $this->series('Untouched fields');
        $moved  = $this->message($series, '2026-02-01 09:00:00', '5');
        $kept   = $this->message($series, '2026-02-08 09:00:00', '2');
        $model  = $this->model($this->user(8));
        $before = $this->rows($series);

        $preview = $model->getRenumberPreview([$series], []);
        $model->renumber([$series], [], [$series => $preview[$series]['fingerprint']]);
        $after = $this->rows($series);

        foreach (['alias', 'publish_up', 'modified_by', 'studytitle', 'published'] as $column) {
            $this->assertSame($before[$moved][$column], $after[$moved][$column], $column);
        }

        $this->assertSame('1', $after[$moved]['studynumber']);
        $this->assertNotSame($before[$moved]['modified'], $after[$moved]['modified'], 'A changed message records the change');
        $this->assertSame($before[$kept], $after[$kept], 'A message whose number stays is not written at all');
    }

    /**
     * A message in a state left out has its number cleared.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    #[Test]
    public function aLeftOutMessageIsCleared(): void
    {
        $series      = $this->series('Left out');
        $published   = $this->message($series, '2026-03-01 09:00:00', '3');
        $unpublished = $this->message($series, '2026-03-08 09:00:00', '1', 0);
        $options     = CwmepisodenumberHelper::renumberOptions('date', 1, [1]);
        $model       = $this->model($this->user(8));

        $preview = $model->getRenumberPreview([$series], $options);
        $model->renumber([$series], $options, [$series => $preview[$series]['fingerprint']]);

        $this->assertSame([$published => '1', $unpublished => ''], $this->numbers($series));
    }

    /**
     * A combined number stays a range and shifts the numbers after it.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    #[Test]
    public function aCombinedNumberStaysARange(): void
    {
        $series   = $this->series('Range');
        $opening  = $this->message($series, '2026-04-01 09:00:00', '7');
        $combined = $this->message($series, '2026-04-08 09:00:00', '2+3');
        $closing  = $this->message($series, '2026-04-15 09:00:00', '1');
        $model    = $this->model($this->user(8));

        $preview = $model->getRenumberPreview([$series], []);
        $model->renumber([$series], [], [$series => $preview[$series]['fingerprint']]);

        $this->assertSame([$opening => '1', $combined => '2+3', $closing => '4'], $this->numbers($series));
    }

    /**
     * A series that changed after its preview is refused and left alone.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    #[Test]
    public function aSeriesChangedAfterThePreviewIsRefused(): void
    {
        $series = $this->series('Stale preview');
        $early  = $this->message($series, '2026-05-01 09:00:00', '2');
        $late   = $this->message($series, '2026-05-08 09:00:00', '1');
        $model  = $this->model($this->user(8));

        $preview = $model->getRenumberPreview([$series], []);

        // Someone moves the early message to the end between preview and apply.
        $this->db->setQuery(
            $this->db->createQuery()
                ->update($this->db->quoteName('#__bsms_studies'))
                ->set($this->db->quoteName('studydate') . ' = ' . $this->db->quote('2026-06-01 09:00:00'))
                ->where($this->db->quoteName('id') . ' = ' . $early)
        )->execute();

        $result = $model->renumber([$series], [], [$series => $preview[$series]['fingerprint']]);

        $this->assertSame([], $result['renumbered']);
        $this->assertCount(1, $result['refused']);
        $this->assertSame([$early => '2', $late => '1'], $this->numbers($series), 'Nothing is written');
        $this->assertFalse($model->cacheCleaned);
    }

    /**
     * A checked-out message whose number would change blocks the series.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    #[Test]
    public function aCheckedOutMessageBlocksTheSeries(): void
    {
        $series = $this->series('Checked out');
        $open   = $this->message($series, '2026-07-01 09:00:00', '2', 1, 99);
        $other  = $this->message($series, '2026-07-08 09:00:00', '1');
        $model  = $this->model($this->user(8));

        $preview = $model->getRenumberPreview([$series], []);
        $result  = $model->renumber([$series], [], [$series => $preview[$series]['fingerprint']]);

        $this->assertNotSame([], $preview[$series]['blockers'], 'The preview says why it can\'t be applied');

        $messages = $model->getSeriesMessages($series);
        $this->assertSame(
            ['checkedout'],
            array_keys($model->getRenumberBlockers($series, $messages, CwmepisodenumberHelper::planRenumber($messages, []))),
            'Refused for the checkout alone'
        );
        $this->assertSame([], $result['renumbered']);
        $this->assertSame([$open => '2', $other => '1'], $this->numbers($series));
    }

    /**
     * A user who can't edit the messages can't renumber them.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    #[Test]
    public function aUserWhoCantEditIsRefused(): void
    {
        $series = $this->series('No permission');
        $first  = $this->message($series, '2026-08-01 09:00:00', '2');
        $second = $this->message($series, '2026-08-08 09:00:00', '1');
        $model  = $this->model($this->user(2));

        $messages = $model->getSeriesMessages($series);
        $plan     = CwmepisodenumberHelper::planRenumber($messages, []);
        $this->assertSame(
            ['edit'],
            array_keys($model->getRenumberBlockers($series, $messages, $plan)),
            'Refused for the edit permission alone, not for access or a checkout'
        );

        $preview = $model->getRenumberPreview([$series], []);
        $result  = $model->renumber([$series], [], [$series => $preview[$series]['fingerprint']]);

        $this->assertSame([], $result['renumbered']);
        $this->assertCount(1, $result['refused']);
        $this->assertSame([$first => '2', $second => '1'], $this->numbers($series));
    }

    /**
     * A write that fails rolls back its own series and leaves the others
     * renumbered.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    #[Test]
    public function aFailedSeriesRollsBackAlone(): void
    {
        $good      = $this->series('A good series');
        $goodFirst = $this->message($good, '2026-09-01 09:00:00', '2');
        $goodLast  = $this->message($good, '2026-09-08 09:00:00', '1');
        $bad       = $this->series('B failing series');
        $badFirst  = $this->message($bad, '2026-09-01 09:00:00', '2');
        $badLast   = $this->message($bad, '2026-09-08 09:00:00', '1');
        $model     = $this->model($this->user(8), $bad);

        $preview      = $model->getRenumberPreview([$good, $bad], []);
        $fingerprints = [$good => $preview[$good]['fingerprint'], $bad => $preview[$bad]['fingerprint']];
        $result       = $model->renumber([$good, $bad], [], $fingerprints);

        $this->assertSame([$good => 2], $result['renumbered']);
        $this->assertCount(1, $result['refused']);
        $this->assertSame([$goodFirst => '1', $goodLast => '2'], $this->numbers($good));
        $this->assertSame([$badFirst => '2', $badLast => '1'], $this->numbers($bad), 'The failed series is rolled back whole');
    }

    /**
     * A series already numbered this way changes nothing, and no cache is
     * cleared.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    #[Test]
    public function anAlreadyNumberedSeriesChangesNothing(): void
    {
        $series = $this->series('Already numbered');
        $this->message($series, '2026-10-01 09:00:00', '1');
        $this->message($series, '2026-10-08 09:00:00', '2');
        $model = $this->model($this->user(8));

        $preview = $model->getRenumberPreview([$series], []);
        $result  = $model->renumber([$series], [], [$series => $preview[$series]['fingerprint']]);

        $this->assertSame(0, $preview[$series]['changes']);
        $this->assertSame([], $result['renumbered']);
        $this->assertSame(['Renumber Test Already numbered'], $result['unchanged']);
        $this->assertFalse($model->cacheCleaned);
    }

    /**
     * renumberSeries() writes the previewed plan, reports the plan it decided
     * on, and asks for the caches to be cleaned.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    #[Test]
    public function renumberSeriesReportsARenumber(): void
    {
        $series = $this->series('Single');
        $first  = $this->message($series, '2026-11-01 09:00:00', '3');
        $second = $this->message($series, '2026-11-08 09:00:00', '1');
        $model  = $this->model($this->user(8));

        $preview = $model->getRenumberPreview([$series], []);
        $outcome = $model->renumberSeries($series, [], $preview[$series]['fingerprint']);

        $this->assertSame(CwmepisodeauditModel::RENUMBERED, $outcome['status']);
        $this->assertSame(2, $outcome['count']);
        $this->assertSame('Renumber Test Single', $outcome['title']);
        $this->assertSame([], $outcome['blockers']);
        $this->assertSame($preview[$series]['plan'], $outcome['plan'], 'Decided on the plan the preview showed');
        $this->assertSame([$first => '1', $second => '2'], $this->numbers($series));
        $this->assertTrue($model->cacheCleaned);
    }

    /**
     * renumberSeries() gives each refusal its own status and writes nothing:
     * a stale fingerprint, a series that doesn't exist, and a blocker, which
     * it reports by kind.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    #[Test]
    public function renumberSeriesReportsEachRefusal(): void
    {
        $series = $this->series('Refusals');
        $open   = $this->message($series, '2026-12-01 09:00:00', '2', 1, 99);
        $other  = $this->message($series, '2026-12-08 09:00:00', '1');
        $model  = $this->model($this->user(8));

        $fingerprint = $model->getRenumberPreview([$series], [])[$series]['fingerprint'];
        $blocked     = $model->renumberSeries($series, [], $fingerprint);

        $this->assertSame(CwmepisodeauditModel::CHANGED, $model->renumberSeries($series, [], str_repeat('0', 64))['status']);
        $this->assertSame(CwmepisodeauditModel::MISSING, $model->renumberSeries(2147483647, [], $fingerprint)['status']);
        $this->assertSame(CwmepisodeauditModel::BLOCKED, $blocked['status']);
        $this->assertSame(['checkedout'], array_keys($blocked['blockers']));
        $this->assertSame([$open => '2', $other => '1'], $this->numbers($series), 'Nothing was written');
        $this->assertFalse($model->cacheCleaned);
    }

    /**
     * renumberSeries() reports a series already numbered this way as
     * unchanged, and a write that fails as failed, rolled back whole. Neither
     * asks for the caches to be cleaned.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    #[Test]
    public function renumberSeriesReportsAnUnchangedOrFailedSeries(): void
    {
        $done = $this->series('Done');
        $this->message($done, '2027-01-01 09:00:00', '1');
        $failing = $this->series('Failing');
        $first   = $this->message($failing, '2027-01-01 09:00:00', '2');
        $last    = $this->message($failing, '2027-01-08 09:00:00', '1');
        $model   = $this->model($this->user(8), $failing);

        $preview   = $model->getRenumberPreview([$done, $failing], []);
        $unchanged = $model->renumberSeries($done, [], $preview[$done]['fingerprint']);
        $failed    = $model->renumberSeries($failing, [], $preview[$failing]['fingerprint']);

        $this->assertSame([CwmepisodeauditModel::UNCHANGED, 0], [$unchanged['status'], $unchanged['count']]);
        $this->assertSame(CwmepisodeauditModel::FAILED, $failed['status']);
        $this->assertSame([$first => '2', $last => '1'], $this->numbers($failing), 'The failed series is rolled back whole');
        $this->assertFalse($model->cacheCleaned);
    }

    /**
     * A preview for a user who can't see every message in a series lists none
     * of them and gives no plan or fingerprint, only the reason.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    #[Test]
    public function aPreviewHidesASeriesTheUserCantFullySee(): void
    {
        $user   = $this->user(2);
        $series = $this->series('Hidden');
        $this->message($series, '2027-02-01 09:00:00', '2');
        $this->message($series, '2027-02-08 09:00:00', '1', 1, 0, $this->viewLevelOutside($user));
        $model = $this->model($user);

        $preview = $model->getRenumberPreview([$series], [])[$series];

        $this->assertSame(['access'], array_keys($preview['blockers']));
        $this->assertSame([], $preview['messages']);
        $this->assertSame([], $preview['plan']);
        $this->assertSame('', $preview['fingerprint'], 'No fingerprint of a plan the user may not see');
        $this->assertSame(0, $preview['changes']);
    }

    /**
     * A series the user can't see in the Series list doesn't exist for them:
     * no title, no preview, nothing renumbered. A Super User still sees it.
     *
     * Hidden by view level and by location, so it stays hidden whether or not
     * the location system is on.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    #[Test]
    public function aSeriesTheUserCantSeeDoesNotExistForThem(): void
    {
        $user   = $this->user(2);
        $series = $this->series('Invisible', $this->viewLevelOutside($user), 2147483647);
        $first  = $this->message($series, '2027-03-01 09:00:00', '2');
        $second = $this->message($series, '2027-03-08 09:00:00', '1');
        $model  = $this->model($user);

        $this->assertSame([], $model->getSeriesTitles([$series]));
        $this->assertSame([], $model->getRenumberPreview([$series], []));
        $this->assertSame(CwmepisodeauditModel::MISSING, $model->renumberSeries($series, [], str_repeat('0', 64))['status']);
        $this->assertSame([], $model->renumber([$series], [], [])['renumbered']);
        $this->assertSame([$first => '2', $second => '1'], $this->numbers($series));
        $this->assertSame(
            [$series => 'Renumber Test Invisible'],
            $this->model($this->user(8))->getSeriesTitles([$series]),
            'The series exists, so only the visibility rule hid it'
        );
    }

    /**
     * The model under test, as the given user. It records cache clearing
     * instead of clearing, and can fail the writes of one series after its
     * first number is set.
     *
     * @param   User  $user        The user to renumber as.
     * @param   int   $failSeries  A series whose writes fail, or 0 for none.
     *
     * @return  CwmepisodeauditModel  The model, with a cacheCleaned flag
     *
     * @since   __DEPLOY_VERSION__
     */
    private function model(User $user, int $failSeries = 0): CwmepisodeauditModel
    {
        $model = new class (['ignore_request' => true], $failSeries) extends CwmepisodeauditModel {
            /**
             * Whether the model asked to clear the caches.
             *
             * @var    bool
             * @since  __DEPLOY_VERSION__
             */
            public bool $cacheCleaned = false;

            /**
             * Keep the series whose writes fail.
             *
             * @param   array  $config      The model configuration.
             * @param   int    $failSeries  A series whose writes fail, or 0 for none.
             *
             * @since   __DEPLOY_VERSION__
             */
            public function __construct(array $config, private readonly int $failSeries)
            {
                parent::__construct($config);
            }

            /**
             * Record the request instead of clearing the site's caches.
             *
             * @param   string  $group  Unused.
             *
             * @return  void
             *
             * @since   __DEPLOY_VERSION__
             */
            protected function cleanCache($group = null): void
            {
                $this->cacheCleaned = true;
            }

            /**
             * Write as the model does, then fail if this is the failing series,
             * so a number has already been set when the failure comes.
             *
             * @param   int     $seriesId   The series.
             * @param   int     $messageId  The message.
             * @param   string  $number     Its new episode number.
             *
             * @return  void
             *
             * @since   __DEPLOY_VERSION__
             * @throws  \RuntimeException  For the failing series
             */
            protected function writeNumber(int $seriesId, int $messageId, string $number): void
            {
                parent::writeNumber($seriesId, $messageId, $number);

                if ($seriesId === $this->failSeries) {
                    throw new \RuntimeException('Forced failure after a write');
                }
            }
        };

        $model->setDatabase($this->db);
        $model->setCurrentUser($user);

        return $model;
    }

    /**
     * A temporary user in the given group, made the application's identity.
     *
     * @param   int  $group  The user group: 8 for Super Users, 2 for Registered.
     *
     * @return  User  The loaded user
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    private function user(int $group): User
    {
        $email = 'renumber-' . bin2hex(random_bytes(4)) . '@example.invalid';

        $row = (object) [
            'name'         => 'Renumber Test',
            'username'     => $email,
            'email'        => $email,
            'password'     => '',
            'block'        => 0,
            'sendEmail'    => 0,
            'registerDate' => '2026-01-01 00:00:00',
            'params'       => '',
        ];

        $this->db->insertObject('#__users', $row);

        $id  = (int) $this->db->insertid();
        $row = (object) ['user_id' => $id, 'group_id' => $group];

        $this->db->insertObject('#__user_usergroup_map', $row);

        $user = Factory::getContainer()->get(UserFactoryInterface::class)->loadUserById($id);
        Factory::getApplication()->loadIdentity($user);

        return $user;
    }

    /**
     * A published series with the given title.
     *
     * @param   string    $title       The title, after a "Renumber Test" prefix.
     * @param   int       $access      Its view level.
     * @param   int|null  $locationId  Its location, or null for none.
     *
     * @return  int  The series id
     *
     * @since   __DEPLOY_VERSION__
     */
    private function series(string $title, int $access = 1, ?int $locationId = null): int
    {
        $row = (object) [
            'series_text' => 'Renumber Test ' . $title,
            'alias'       => 'renumber-test-' . bin2hex(random_bytes(6)),
            'published'   => 1,
            'access'      => $access,
            'location_id' => $locationId,
        ];

        $this->db->insertObject('#__bsms_series', $row);

        return (int) $this->db->insertid();
    }

    /**
     * A view level the given user doesn't have, read from the site's own
     * levels, since their ids differ from site to site.
     *
     * @param   User  $user  The user.
     *
     * @return  int  The view level id
     *
     * @since   __DEPLOY_VERSION__
     */
    private function viewLevelOutside(User $user): int
    {
        $query = $this->db->createQuery()
            ->select($this->db->quoteName('id'))
            ->from($this->db->quoteName('#__viewlevels'))
            ->whereNotIn($this->db->quoteName('id'), $user->getAuthorisedViewLevels())
            ->order($this->db->quoteName('id') . ' ASC')
            ->setLimit(1);

        $level = (int) $this->db->setQuery($query)->loadResult();

        if ($level === 0) {
            $this->markTestSkipped('Every view level is open to a Registered user on this site, so nothing can be hidden.');
        }

        return $level;
    }

    /**
     * A message in a series.
     *
     * @param   int     $seriesId    The series.
     * @param   string  $date        The message date.
     * @param   string  $number      The episode number.
     * @param   int     $published   The state.
     * @param   int     $checkedOut  The user who has it checked out, or 0.
     * @param   int     $access      Its view level.
     *
     * @return  int  The message id
     *
     * @since   __DEPLOY_VERSION__
     */
    private function message(int $seriesId, string $date, string $number, int $published = 1, int $checkedOut = 0, int $access = 1): int
    {
        $row = (object) [
            'studytitle'  => 'Renumber Test ' . $date,
            'alias'       => 'renumber-test-' . bin2hex(random_bytes(6)),
            'studydate'   => $date,
            'series_id'   => $seriesId,
            'studynumber' => $number,
            'published'   => $published,
            'access'      => $access,
            'checked_out' => $checkedOut,
            'publish_up'  => '2026-01-02 03:04:05',
            'modified'    => '2026-01-02 03:04:05',
            'modified_by' => 42,
        ];

        $this->db->insertObject('#__bsms_studies', $row);

        return (int) $this->db->insertid();
    }

    /**
     * Each message's episode number in a series.
     *
     * @param   int  $seriesId  The series.
     *
     * @return  array<int, string>  Episode number by message id, in id order
     *
     * @since   __DEPLOY_VERSION__
     */
    private function numbers(int $seriesId): array
    {
        return array_map('strval', array_column($this->rows($seriesId), 'studynumber', 'id'));
    }

    /**
     * Every message row of a series.
     *
     * @param   int  $seriesId  The series.
     *
     * @return  array<int, array<string, mixed>>  Rows by message id, in id order
     *
     * @since   __DEPLOY_VERSION__
     */
    private function rows(int $seriesId): array
    {
        $query = $this->db->createQuery()
            ->select($this->db->quoteName([
                'id', 'studytitle', 'alias', 'studynumber', 'published', 'publish_up', 'modified', 'modified_by',
            ]))
            ->from($this->db->quoteName('#__bsms_studies'))
            ->where($this->db->quoteName('series_id') . ' = ' . $seriesId)
            ->order($this->db->quoteName('id') . ' ASC');

        return $this->db->setQuery($query)->loadAssocList('id') ?: [];
    }
}
