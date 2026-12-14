<?php

/**
 * Part of Proclaim Package
 *
 * @package    Proclaim.Tests
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 * */

namespace CWM\Component\Proclaim\Tests\Admin\Helper;

use CWM\Component\Proclaim\Administrator\Helper\CwmepisodenumberHelper;
use CWM\Component\Proclaim\Tests\ProclaimTestCase;
use Joomla\Database\DatabaseDriver;

/**
 * Real DB round-trip tests for #1505 (episode number auto-fill + duplicate
 * detection). Inserts its own series/message fixture in setUp() and rolls
 * back the transaction in tearDown() — earlier revisions of this test
 * hardcoded ids from a specific dev database (j5_dev) and failed on CI's
 * empty proclaim_test database; see PR #1506 review.
 *
 * @since  10.5.6
 */
class CwmepisodenumberHelperTest extends ProclaimTestCase
{
    /**
     * The test database connection, or null when there is none.
     *
     * @var    DatabaseDriver|null
     * @since  10.5.6
     */
    private ?DatabaseDriver $db = null;

    /**
     * The fixture series.
     *
     * @var    int
     * @since  10.5.6
     */
    private int $seriesId = 0;

    /**
     * Message ids in the fixture series, one per episode number.
     *
     * @var    int[]
     * @since  10.5.6
     */
    private array $tiedIds = [];

    /**
     * The fixture message numbered 4.
     *
     * @var    int
     * @since  10.5.6
     */
    private int $uniqueId = 0;

    /**
     * Skip without a test database; otherwise start a transaction and add a series with
     * messages numbered 1, 2 and 4.
     *
     * @return  void
     *
     * @since   10.5.6
     */
    protected function setUp(): void
    {
        parent::setUp();

        if (!\defined('PROCLAIM_TEST_DB_AVAILABLE') || !PROCLAIM_TEST_DB_AVAILABLE) {
            $this->markTestSkipped('Database not available for integration tests');
        }

        $this->db = $GLOBALS['__proclaim_test_db'] ?? null;

        if ($this->db === null) {
            $this->markTestSkipped('Database connection not available');
        }

        $this->db->transactionStart();

        // Distinct numbers only. Since #1579 the database enforces uniqueness
        // on (series_id, studynumber) for numbered messages in a real series,
        // so the tied group this fixture used to build can no longer exist.
        $this->seriesId = $this->insertSeries();
        $this->tiedIds  = [
            $this->insertSermon('Episode 1', $this->seriesId, '1'),
            $this->insertSermon('Episode 2', $this->seriesId, '2'),
        ];
        $this->uniqueId = $this->insertSermon('Episode 4', $this->seriesId, '4');
    }

    /**
     * Roll back the transaction, if there is a connection.
     *
     * @return  void
     *
     * @since   10.5.6
     */
    protected function tearDown(): void
    {
        if ($this->db !== null) {
            try {
                $this->db->transactionRollback();
            } catch (\Throwable) {
                // Connection may have been lost
            }
        }

        parent::tearDown();
    }

    /**
     * Add a published series.
     *
     * @param   string  $title  Its title
     *
     * @return  int  Its id
     *
     * @since   10.5.6
     */
    private function insertSeries(string $title = 'Episode Number Test Series'): int
    {
        $row = (object) [
            'series_text' => $title,
            'alias'       => strtolower(str_replace(' ', '-', $title)) . '-' . uniqid(),
            'published'   => 1,
            'access'      => 1,
            'language'    => '*',
            'ordering'    => 0,
        ];

        $this->db->insertObject('#__bsms_series', $row);

        return (int) $this->db->insertid();
    }

    /**
     * Add a published message to a series.
     *
     * @param   string  $title        Its title
     * @param   int     $seriesId     Its series
     * @param   string  $studynumber  Its episode number
     *
     * @return  int  Its id
     *
     * @since   10.5.6
     */
    private function insertSermon(string $title, int $seriesId, string $studynumber): int
    {
        $row = (object) [
            'studytitle'  => $title,
            'alias'       => strtolower(str_replace(' ', '-', $title)) . '-' . uniqid(),
            'studydate'   => '2026-01-15 10:00:00',
            'teacher_id'  => 0,
            'series_id'   => $seriesId,
            'studynumber' => $studynumber,
            'messagetype' => 1,
            'booknumber'  => 101,
            'published'   => 1,
            'access'      => 1,
            'language'    => '*',
            'ordering'    => 0,
            'hits'        => 0,
            'checked_out' => 0,
            'asset_id'    => 0,
            'created_by'  => 0,
            'modified_by' => 0,
        ];

        $this->db->insertObject('#__bsms_studies', $row);

        return (int) $this->db->insertid();
    }

    /**
     * nextNumber() is one more than the series' highest number.
     *
     * @return  void
     *
     * @since   10.5.6
     */
    public function testNextNumberReturnsHighestPlusOne(): void
    {
        $this->assertSame(5, CwmepisodenumberHelper::nextNumber($this->db, $this->seriesId));
    }

    /**
     * nextNumber() ignores the excluded message: without the 4, the next number is 3.
     *
     * @return  void
     *
     * @since   10.5.6
     */
    public function testNextNumberHonoursExcludeId(): void
    {
        // Excluding the highest-numbered message (4) drops the max back to 2.
        $this->assertSame(3, CwmepisodenumberHelper::nextNumber($this->db, $this->seriesId, $this->uniqueId));
    }

    /**
     * nextNumber() is 1 for a series with no messages.
     *
     * @return  void
     *
     * @since   10.5.6
     */
    public function testNextNumberForSeriesWithNoMessagesReturnsOne(): void
    {
        $this->assertSame(1, CwmepisodenumberHelper::nextNumber($this->db, -999));
    }

    /**
     * findDuplicate() returns the message that already has the number.
     *
     * @return  void
     *
     * @since   10.5.6
     */
    public function testFindDuplicateReturnsAConflictingMessage(): void
    {
        $duplicate = CwmepisodenumberHelper::findDuplicate($this->db, $this->seriesId, '1');

        $this->assertNotNull($duplicate);
        $this->assertContains((int) $duplicate->id, $this->tiedIds);
    }

    /**
     * Editing a message must not report it as clashing with itself, which is
     * what $excludeId is for.
     *
     * @return  void
     *
     * @since   10.5.6
     */
    public function testFindDuplicateExcludesTheRecordBeingSaved(): void
    {
        $this->assertNull(
            CwmepisodenumberHelper::findDuplicate($this->db, $this->seriesId, '1', $this->tiedIds[0])
        );
    }

    /**
     * findDuplicate() returns null for a number no message has.
     *
     * @return  void
     *
     * @since   10.5.6
     */
    public function testFindDuplicateReturnsNullWhenNoConflict(): void
    {
        $this->assertNull(CwmepisodenumberHelper::findDuplicate($this->db, $this->seriesId, '99'));
    }

    /**
     * A number overlapping another in the series conflicts with it: 5 and 6+7
     * with 5+6, and 4+5 with the 4 that comes first. 01 is episode 1.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testFindDuplicateFindsAnOverlappingNumber(): void
    {
        $combined = $this->insertSermon('Episodes 5 and 6', $this->seriesId, '5+6');

        foreach (['5', '6', '6+7', ' 5 + 6 '] as $number) {
            $conflict = CwmepisodenumberHelper::findDuplicate($this->db, $this->seriesId, $number);

            $this->assertNotNull($conflict, $number);
            $this->assertSame($combined, (int) $conflict->id, $number);
            $this->assertSame('5+6', $conflict->studynumber, $number);
        }

        $this->assertSame($this->uniqueId, (int) CwmepisodenumberHelper::findDuplicate($this->db, $this->seriesId, '4+5')->id);
        $this->assertSame($this->tiedIds[0], (int) CwmepisodenumberHelper::findDuplicate($this->db, $this->seriesId, '01')->id);
        $this->assertNull(CwmepisodenumberHelper::findDuplicate($this->db, $this->seriesId, '7'));
        $this->assertNull(CwmepisodenumberHelper::findDuplicate($this->db, $this->seriesId, '5', $combined), 'Itself');
    }

    /**
     * A number that covers no episode conflicts only with the same number as
     * written, never with a numbered one.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testAnUnnumberedNumberConflictsOnlyAsWritten(): void
    {
        $intro = $this->insertSermon('Series introduction', $this->seriesId, 'Intro');

        $this->assertSame($intro, (int) CwmepisodenumberHelper::findDuplicate($this->db, $this->seriesId, 'Intro')->id);
        $this->assertNull(CwmepisodenumberHelper::findDuplicate($this->db, $this->seriesId, 'Intro 2'));
        $this->assertNull(CwmepisodenumberHelper::findDuplicate($this->db, $this->seriesId, '3'));
    }

    /**
     * Two numbers are the same when they cover the same episodes, or, when
     * they cover none, read the same apart from case and spaces.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testSameNumberComparesTheEpisodesCovered(): void
    {
        $this->assertTrue(CwmepisodenumberHelper::sameNumber('5+6', ' 6 + 5'));
        $this->assertTrue(CwmepisodenumberHelper::sameNumber('05', '5'));
        $this->assertTrue(CwmepisodenumberHelper::sameNumber('Intro', ' intro '));
        $this->assertFalse(CwmepisodenumberHelper::sameNumber('5', '5+6'));
        $this->assertFalse(CwmepisodenumberHelper::sameNumber('5', 'Five'));
        $this->assertFalse(CwmepisodenumberHelper::sameNumber('Intro', 'Outro'));
    }

    /**
     * findAllDuplicates() exists to surface groups created before #1579 added
     * the unique constraint, and its filters -- series_id > 0 and a non-empty
     * studynumber -- match that constraint exactly.
     *
     * A synthetic duplicate group can no longer be built to test it against:
     * the database now rejects the second row. What can be asserted is that it
     * does not report a series whose numbers are unique, which is the state
     * every constrained database should now be in.
     *
     * @return  void
     *
     * @since   10.5.6
     */
    public function testFindAllDuplicatesDoesNotReportAUniqueSeries(): void
    {
        $rows = CwmepisodenumberHelper::findAllDuplicates($this->db);

        $match = array_filter($rows, fn ($row) => (int) $row->series_id === $this->seriesId);

        $this->assertSame([], $match, 'A series with distinct episode numbers is not a duplicate group');
    }

    /**
     * A combined number counts by its highest part, so after 5+6 comes 7.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testNextNumberCountsTheHighestPartOfACombinedNumber(): void
    {
        $combined = $this->insertSermon('Episodes 5 and 6', $this->seriesId, '5+6');

        $this->assertSame(7, CwmepisodenumberHelper::nextNumber($this->db, $this->seriesId));
        $this->assertSame(5, CwmepisodenumberHelper::nextNumber($this->db, $this->seriesId, $combined), 'Without it, the plain numbers end at 4');
    }

    /**
     * Numbers that share an episode form one group, linked through any
     * member, and each member keeps its own number. Numbers that share
     * nothing aren't reported.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testFindAllDuplicatesReportsOverlappingNumbers(): void
    {
        $pair    = $this->insertSeries('Overlap Test Pair');
        $five    = $this->insertSermon('Episode 5', $pair, '5');
        $fiveSix = $this->insertSermon('Episodes 5 and 6', $pair, '5+6');
        $this->insertSermon('Episode 8', $pair, '8');

        $chain    = $this->insertSeries('Overlap Test Chain');
        $fourFive = $this->insertSermon('Episodes 4 and 5', $chain, '4+5');
        $sixSeven = $this->insertSermon('Episodes 6 and 7', $chain, ' 6 + 7 ');
        $linking  = $this->insertSermon('Episodes 5 and 6 linking', $chain, '5+6');

        $bySeries = [];

        foreach (CwmepisodenumberHelper::findAllDuplicates($this->db) as $row) {
            $bySeries[(int) $row->series_id][] = $row;
        }

        $this->assertCount(1, $bySeries[$pair] ?? [], '8 overlaps nothing');
        $this->assertSame('5, 5+6', $bySeries[$pair][0]->studynumber);
        $this->assertSame($five . ',' . $fiveSix, $bySeries[$pair][0]->message_ids);
        $this->assertSame(['5', '5+6'], array_column($bySeries[$pair][0]->messages, 'number'));

        $this->assertCount(1, $bySeries[$chain] ?? [], 'Linked through 5+6, the three form one group');
        $this->assertSame([$fourFive, $sixSeven, $linking], array_column($bySeries[$chain][0]->messages, 'id'));
        $this->assertSame('4+5, 6 + 7, 5+6', $bySeries[$chain][0]->studynumber);
    }
}
