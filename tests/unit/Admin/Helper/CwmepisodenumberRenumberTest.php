<?php

/**
 * Unit tests for the episode renumber planner.
 *
 * @package    Proclaim.Test
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

namespace CWM\Component\Proclaim\Tests\Admin\Helper;

use CWM\Component\Proclaim\Administrator\Helper\CwmepisodenumberHelper;
use CWM\Component\Proclaim\Tests\ProclaimTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The renumber planner turns a series' messages and the admin's options into
 * the new episode numbers, without touching the database, so preview and
 * apply can't disagree.
 *
 * @since  __DEPLOY_VERSION__
 */
class CwmepisodenumberRenumberTest extends ProclaimTestCase
{
    /**
     * Messages are numbered from 1 in date order, with ties broken by id.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testDateOrderNumbersFromOneWithTiesBrokenById(): void
    {
        $plan = CwmepisodenumberHelper::planRenumber([
            $this->message(3, '2026-03-01 09:00:00', '1'),
            $this->message(1, '2026-01-01 09:00:00', '9'),
            $this->message(2, '2026-03-01 09:00:00', ''),
        ], []);

        $this->assertSame([[1, '9', '1'], [2, '', '2'], [3, '1', '3']], $this->steps($plan));
    }

    /**
     * A message without a date goes after every dated one.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testUndatedMessagesGoLast(): void
    {
        $plan = CwmepisodenumberHelper::planRenumber([
            $this->message(1, null, ''),
            $this->message(2, '0000-00-00 00:00:00', ''),
            $this->message(3, '2026-05-01 10:00:00', ''),
        ], []);

        $this->assertSame([3, 1, 2], array_column($plan, 'id'));
    }

    /**
     * The manual ordering can replace the date order.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testManualOrderingCanReplaceTheDateOrder(): void
    {
        $plan = CwmepisodenumberHelper::planRenumber([
            $this->message(1, '2026-01-01 09:00:00', '', ordering: 3),
            $this->message(2, '2026-02-01 09:00:00', '', ordering: 1),
            $this->message(3, '2026-03-01 09:00:00', '', ordering: 2),
        ], ['order' => 'ordering']);

        $this->assertSame([[2, '', '1'], [3, '', '2'], [1, '', '3']], $this->steps($plan));
    }

    /**
     * The numbering can start somewhere other than 1.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testTheNumberingCanStartElsewhere(): void
    {
        $plan = CwmepisodenumberHelper::planRenumber([
            $this->message(1, '2026-01-01 09:00:00', ''),
            $this->message(2, '2026-02-01 09:00:00', ''),
        ], ['start' => 10]);

        $this->assertSame(['10', '11'], array_column($plan, 'new'));
    }

    /**
     * Messages in a state left out have their numbers cleared and follow the
     * numbered ones, and trashed messages are always left out.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testLeftOutMessagesAreClearedAndListedLast(): void
    {
        $plan = CwmepisodenumberHelper::planRenumber([
            $this->message(1, '2026-01-01 09:00:00', '4', published: 0),
            $this->message(2, '2026-02-01 09:00:00', '7', published: -2),
            $this->message(3, '2026-03-01 09:00:00', '2'),
        ], ['states' => [1]]);

        $this->assertSame([[3, '2', '1'], [1, '4', ''], [2, '7', '']], $this->steps($plan));
        $this->assertSame([true, false, false], array_column($plan, 'included'));
    }

    /**
     * A combined number stays a range, taking a number per part, and shifts
     * the messages after it.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testACombinedNumberStaysARangeAndShiftsTheRest(): void
    {
        $plan = CwmepisodenumberHelper::planRenumber([
            $this->message(1, '2026-01-01 09:00:00', '7'),
            $this->message(2, '2026-02-01 09:00:00', '2+3'),
            $this->message(3, '2026-03-01 09:00:00', '4 + 5 + 6'),
            $this->message(4, '2026-04-01 09:00:00', '1'),
        ], []);

        $this->assertSame(['1', '2+3', '4+5+6', '7'], array_column($plan, 'new'));
    }

    /**
     * A number that isn't a plain or combined number takes one slot.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testAnOddNumberTakesOneSlot(): void
    {
        $plan = CwmepisodenumberHelper::planRenumber([
            $this->message(1, '2026-01-01 09:00:00', 'Part A'),
            $this->message(2, '2026-02-01 09:00:00', '2&3'),
            $this->message(3, '2026-03-01 09:00:00', ''),
        ], []);

        $this->assertSame(['1', '2', '3'], array_column($plan, 'new'));
    }

    /**
     * A series already numbered this way plans no change.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testAnAlreadyNumberedSeriesPlansNoChange(): void
    {
        $plan = CwmepisodenumberHelper::planRenumber([
            $this->message(1, '2026-01-01 09:00:00', '1'),
            $this->message(2, '2026-02-01 09:00:00', '2+3'),
            $this->message(3, '2026-03-01 09:00:00', '4'),
        ], []);

        foreach ($plan as $step) {
            $this->assertSame($step['old'], $step['new']);
        }
    }

    /**
     * Request options are made safe: an unknown order means date, a start
     * below 1 means 1, unknown states are dropped, and no states means all.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testRequestOptionsAreMadeSafe(): void
    {
        $this->assertSame(
            ['order' => 'date', 'start' => 1, 'states' => [1, 2]],
            CwmepisodenumberHelper::renumberOptions('random', -5, [2, -2, 9, 1])
        );
        $this->assertSame(
            ['order' => 'ordering', 'start' => 3, 'states' => CwmepisodenumberHelper::RENUMBER_STATES],
            CwmepisodenumberHelper::renumberOptions('ordering', 3, [])
        );
    }

    /**
     * How many episodes a stored number covers.
     *
     * @param   string  $number    A stored episode number.
     * @param   int     $expected  How many episodes it covers.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[DataProvider('rangeCases')]
    public function testRangeSize(string $number, int $expected): void
    {
        $this->assertSame($expected, CwmepisodenumberHelper::rangeSize($number));
    }

    /**
     * Stored numbers and how many episodes each covers.
     *
     * @return  array<string, array{string, int}>  Cases by description
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function rangeCases(): array
    {
        return [
            'a plain number'          => ['12', 1],
            'a pair'                  => ['2+3', 2],
            'three parts with spaces' => [' 4 + 5 + 6 ', 3],
            'blank'                   => ['', 1],
            'another separator'       => ['2&3', 1],
            'a trailing plus'         => ['2+', 1],
            'text'                    => ['Part A', 1],
        ];
    }

    /**
     * The fingerprint changes whenever the plan does, and only then.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \JsonException
     */
    public function testTheFingerprintFollowsThePlan(): void
    {
        $rows = [
            $this->message(1, '2026-01-01 09:00:00', '2'),
            $this->message(2, '2026-02-01 09:00:00', '1'),
        ];

        $before = CwmepisodenumberHelper::planFingerprint(CwmepisodenumberHelper::planRenumber($rows, []));
        $again  = CwmepisodenumberHelper::planFingerprint(CwmepisodenumberHelper::planRenumber($rows, []));

        $rows[0]['studydate'] = '2026-03-01 09:00:00';
        $after                = CwmepisodenumberHelper::planFingerprint(CwmepisodenumberHelper::planRenumber($rows, []));

        $this->assertSame($before, $again, 'The same series and options give the same fingerprint');
        $this->assertNotSame($before, $after, 'A date that reorders the series changes it');
    }

    /**
     * A message row as the model loads it.
     *
     * @param   int      $id           The message id.
     * @param   ?string  $date         The studydate.
     * @param   string   $number       The stored episode number.
     * @param   int      $published    The state.
     * @param   int      $ordering     The manual ordering.
     *
     * @return  array  The row
     *
     * @since   __DEPLOY_VERSION__
     */
    private function message(int $id, ?string $date, string $number, int $published = 1, int $ordering = 0): array
    {
        return ['id' => $id, 'studydate' => $date, 'studynumber' => $number, 'published' => $published, 'ordering' => $ordering];
    }

    /**
     * A plan as [id, old, new] triples, for compact assertions.
     *
     * @param   array  $plan  A plan from planRenumber().
     *
     * @return  array  One triple per step, in plan order
     *
     * @since   __DEPLOY_VERSION__
     */
    private function steps(array $plan): array
    {
        return array_map(static fn (array $step): array => [$step['id'], $step['old'], $step['new']], $plan);
    }
}
