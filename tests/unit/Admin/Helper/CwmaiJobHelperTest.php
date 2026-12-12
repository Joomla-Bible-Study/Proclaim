<?php

/**
 * Unit tests for AI Assist's background job store.
 *
 * @package    Proclaim.Test
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

namespace CWM\Component\Proclaim\Tests\Admin\Helper;

use CWM\Component\Proclaim\Administrator\Helper\CwmaiHelper;
use CWM\Component\Proclaim\Administrator\Helper\CwmaiJobHelper;
use CWM\Component\Proclaim\Tests\ProclaimTestCase;
use Joomla\CMS\Language\Text;

/**
 * The job store behind AI Assist's start-then-poll flow.
 *
 * Generation runs after the reply to the browser, and the browser polls for
 * the result, so the store decides what each poll sees: a running job, its
 * content, its error, or a job that stopped without a trace. An in-memory
 * store and a fake clock stand in for Joomla's cache and the time.
 *
 * @since  __DEPLOY_VERSION__
 */
class CwmaiJobHelperTest extends ProclaimTestCase
{
    /**
     * The in-memory store the jobs are written to, by key.
     *
     * @var    array<string, string>
     * @since  __DEPLOY_VERSION__
     */
    private array $store = [];

    /**
     * The fake clock's current Unix time.
     *
     * @var    int
     * @since  __DEPLOY_VERSION__
     */
    private int $now = 1_000_000;

    /**
     * A job store over the in-memory store and the fake clock.
     *
     * @return  CwmaiJobHelper  A store whose reads, writes and clock are this test's
     *
     * @since   __DEPLOY_VERSION__
     */
    private function jobs(): CwmaiJobHelper
    {
        return new CwmaiJobHelper(
            fn (string $key): ?string => $this->store[$key] ?? null,
            function (string $key, string $value): void {
                $this->store[$key] = $value;
            },
            fn (): int => $this->now,
        );
    }

    /**
     * A first request starts a pending job under a random 32-character hex id.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Random\RandomException
     */
    public function testAFirstRequestStartsAPendingJob(): void
    {
        $job = $this->jobs()->start(7, 'key-a');

        $this->assertTrue($job['isNew']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $job['id']);
        $this->assertSame(['pending' => true], $this->jobs()->status($job['id'], 7));
    }

    /**
     * The same request while its job runs gets that job, so the caller starts no
     * second worker.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Random\RandomException
     */
    public function testTheSameRequestWhileRunningGetsTheRunningJob(): void
    {
        $first = $this->jobs()->start(7, 'key-a');

        $this->now += 30;
        $again = $this->jobs()->start(7, 'key-a');

        $this->assertSame($first['id'], $again['id']);
        $this->assertFalse($again['isNew']);
    }

    /**
     * A different request while one runs is refused: each job holds a PHP worker
     * for up to two minutes.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Random\RandomException
     */
    public function testADifferentRequestWhileOneRunsIsRefused(): void
    {
        $this->jobs()->start(7, 'key-a');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage(Text::_('JBS_CMN_AI_BUSY'));

        $this->jobs()->start(7, 'key-b');
    }

    /**
     * Another user's running job doesn't block this user.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Random\RandomException
     */
    public function testAnotherUsersJobDoesNotBlock(): void
    {
        $this->jobs()->start(7, 'key-a');

        $this->assertTrue($this->jobs()->start(8, 'key-b')['isNew']);
    }

    /**
     * A job still pending past the stall limit is reported as stalled and no
     * longer blocks a new request.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Random\RandomException
     */
    public function testAJobPendingPastTheLimitIsStalled(): void
    {
        $job = $this->jobs()->start(7, 'key-a');

        $this->now += CwmaiJobHelper::STALLED_AFTER;

        $this->assertSame(['error' => Text::_('JBS_CMN_AI_JOB_STALLED')], $this->jobs()->status($job['id'], 7));
        $this->assertTrue($this->jobs()->start(7, 'key-b')['isNew']);
    }

    /**
     * A finished job hands back its content, and the same request within five
     * minutes gets that job again; after that it starts afresh.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Random\RandomException|\JsonException
     */
    public function testAFinishedJobIsReusedForFiveMinutes(): void
    {
        $content = ['topics' => ['Grace'], 'studyintro' => 'Intro', 'studytext' => '<p>Text</p>', 'chapters' => []];
        $job     = $this->jobs()->start(7, 'key-a');

        $this->now += 40;
        $this->jobs()->complete($job['id'], $content);

        $this->assertSame($content, $this->jobs()->status($job['id'], 7));

        $this->now += 200;
        $this->assertSame($job['id'], $this->jobs()->start(7, 'key-a')['id']);

        $this->now += 100;
        $this->assertTrue($this->jobs()->start(7, 'key-a')['isNew']);
    }

    /**
     * A failed job reports its own message, and the same request starts a new
     * job rather than reusing the failure.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Random\RandomException|\JsonException
     */
    public function testAFailedJobReportsItsErrorAndIsNotReused(): void
    {
        $job = $this->jobs()->start(7, 'key-a');

        $this->jobs()->fail($job['id'], 'The AI provider did not answer within 120 seconds.');

        $this->assertSame(
            ['error' => 'The AI provider did not answer within 120 seconds.'],
            $this->jobs()->status($job['id'], 7)
        );
        $this->assertTrue($this->jobs()->start(7, 'key-a')['isNew']);
    }

    /**
     * A job is readable only by the user who started it, and another user gets
     * the same answer as for an unknown id.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Random\RandomException|\JsonException
     */
    public function testAJobIsReadableOnlyByItsOwner(): void
    {
        $job = $this->jobs()->start(7, 'key-a');

        $this->jobs()->complete($job['id'], ['studytext' => 'private draft']);

        $this->assertSame(['error' => Text::_('JBS_CMN_AI_JOB_LOST')], $this->jobs()->status($job['id'], 8));
        $this->assertSame(['error' => Text::_('JBS_CMN_AI_JOB_LOST')], $this->jobs()->status(str_repeat('0', 32), 7));
    }

    /**
     * An id that isn't 32 hex characters is turned away before the store is read.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testAMalformedIdIsTurnedAwayUnread(): void
    {
        $reads = [];
        $jobs  = new CwmaiJobHelper(
            function (string $key) use (&$reads): ?string {
                $reads[] = $key;

                return null;
            },
            static function (string $key, string $value): void {
            },
            fn (): int => $this->now,
        );

        $this->assertSame(['error' => Text::_('JBS_CMN_AI_JOB_LOST')], $jobs->status('../../configuration', 7));
        $this->assertSame([], $reads);
    }

    /**
     * A record that can't be read counts as no record.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testAnUnreadableRecordCountsAsMissing(): void
    {
        $id                        = str_repeat('a', 32);
        $this->store['job.' . $id] = '{not json';

        $this->assertSame(['error' => Text::_('JBS_CMN_AI_JOB_LOST')], $this->jobs()->status($id, 7));
    }

    /**
     * The stall limit leaves room for the video lookup and a whole generation,
     * so a slow but healthy job is never reported as stalled.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testTheStallLimitCoversTheLookupAndGeneration(): void
    {
        $this->assertGreaterThan(20 + CwmaiHelper::GENERATION_TIMEOUT, CwmaiJobHelper::STALLED_AFTER);
    }
}
