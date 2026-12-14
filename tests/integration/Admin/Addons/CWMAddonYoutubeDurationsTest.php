<?php

/**
 * Integration tests for reading YouTube durations in batches.
 *
 * @package    Proclaim.Tests
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

declare(strict_types=1);

namespace CWM\Component\Proclaim\Tests\Integration\Admin\Addons;

use CWM\Component\Proclaim\Administrator\Addons\Servers\Youtube\CWMAddonYoutube;
use CWM\Component\Proclaim\Administrator\Helper\CwmyoutubeQuota;
use CWM\Component\Proclaim\Tests\Integration\IntegrationTestCase;
use Google\Service\YouTube;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;

/**
 * Videos are asked about 50 at a time and once each, answers are keyed by
 * id, and the quota and a missing API key stop the run.
 *
 * YouTube is never called: a double answers each batch. The quota is the
 * real one, kept in a file for a server id no site uses, and removed again.
 *
 * @since  __DEPLOY_VERSION__
 */
#[CoversClass(CWMAddonYoutube::class)]
class CWMAddonYoutubeDurationsTest extends IntegrationTestCase
{
    /**
     * A server id no site uses, for the quota file.
     *
     * @var    int
     * @since  __DEPLOY_VERSION__
     */
    private const int SERVER_ID = 999997;

    /**
     * The quota file this test may create.
     *
     * @var    string
     * @since  __DEPLOY_VERSION__
     */
    private string $quotaFile = '';

    /**
     * Start from an unused quota.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    protected function setUp(): void
    {
        parent::setUp();

        // Mirrors CwmyoutubeQuota's private path scheme, as CwmyoutubeQuotaTest does.
        $this->quotaFile = JPATH_ROOT . '/media/com_proclaim/youtube_cache/' . substr(md5(JPATH_CACHE), 0, 8)
            . '/quota_' . self::SERVER_ID . '.json';

        CwmyoutubeQuota::resetQuota(self::SERVER_ID);
    }

    /**
     * Delete the quota file and the directories it left empty.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    protected function tearDown(): void
    {
        if (is_file($this->quotaFile)) {
            @unlink($this->quotaFile);
        }

        CwmyoutubeQuota::resetQuota(self::SERVER_ID);

        // Left behind empty, the directory shows as a stray untracked folder.
        $dir = \dirname($this->quotaFile);
        @rmdir($dir);
        @rmdir(\dirname($dir));
        @rmdir(\dirname($dir, 2));

        parent::tearDown();
    }

    /**
     * 101 different videos, some named twice, are asked about in batches of
     * 50, 50 and 1. A video YouTube doesn't return is asked about but has no
     * duration, and a live broadcast's zero duration is left out.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[Test]
    public function videosAreAskedAbout50AtATimeAndOnceEach(): void
    {
        $ids     = array_map(static fn (int $n): string => \sprintf('vid%08d', $n), range(1, 101));
        $answers = array_fill_keys($ids, 'PT1M');

        unset($answers['vid00000007']);
        $answers['vid00000009'] = 'P0D';

        $addon  = $this->addon('test-key', $answers);
        $result = $addon->fetchDurations(self::SERVER_ID, array_merge($ids, \array_slice($ids, 0, 9)));

        $this->assertSame([50, 50, 1], array_map('count', $addon->batches));
        $this->assertSame($ids, $result['asked']);
        $this->assertCount(99, $result['durations']);
        $this->assertSame(60, $result['durations']['vid00000001']);
        $this->assertArrayNotHasKey('vid00000007', $result['durations'], 'Not returned by YouTube');
        $this->assertArrayNotHasKey('vid00000009', $result['durations'], 'A zero duration is left out');
        $this->assertFalse($result['quotaStopped']);
        $this->assertSame(3, CwmyoutubeQuota::getUsedToday(self::SERVER_ID), 'One unit per batch');
    }

    /**
     * A server without an API key asks YouTube nothing.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[Test]
    public function aServerWithoutAnApiKeyAsksNothing(): void
    {
        $addon  = $this->addon('', ['vid00000001' => 'PT1M']);
        $result = $addon->fetchDurations(self::SERVER_ID, ['vid00000001']);

        $this->assertTrue($result['noKey']);
        $this->assertSame([], $addon->batches);
        $this->assertSame([], $result['durations']);
    }

    /**
     * The run stops once the quota is spent, and the videos it didn't reach
     * aren't counted as asked.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[Test]
    public function theQuotaStopsTheRun(): void
    {
        CwmyoutubeQuota::recordUsage(self::SERVER_ID, CwmyoutubeQuota::getDailyBudget(self::SERVER_ID) - 1);

        $ids    = array_map(static fn (int $n): string => \sprintf('vid%08d', $n), range(1, 60));
        $addon  = $this->addon('test-key', array_fill_keys($ids, 'PT1M'));
        $result = $addon->fetchDurations(self::SERVER_ID, $ids);

        $this->assertCount(1, $addon->batches, 'One unit was left, so one batch');
        $this->assertTrue($result['quotaStopped']);
        $this->assertSame(\array_slice($ids, 0, 50), $result['asked']);
        $this->assertCount(50, $result['durations']);
    }

    /**
     * The add-on, with the given API key, answering each batch from the given
     * durations and recording the batches it was asked.
     *
     * @param   string                 $apiKey   The server's API key, or '' for none.
     * @param   array<string, string>  $answers  ISO 8601 duration by video id.
     *
     * @return  CWMAddonYoutube  The add-on, with a batches list
     *
     * @since   __DEPLOY_VERSION__
     */
    private function addon(string $apiKey, array $answers): CWMAddonYoutube
    {
        return new class ($apiKey, $answers) extends CWMAddonYoutube {
            /**
             * The video ids of each batch asked, in order.
             *
             * @var    array<int, string[]>
             * @since  __DEPLOY_VERSION__
             */
            public array $batches = [];

            /**
             * Keep the key and the answers. The type is given, since an
             * anonymous class's name can't be read as one.
             *
             * @param   string                 $apiKey   The server's API key.
             * @param   array<string, string>  $answers  ISO 8601 duration by video id.
             *
             * @since   __DEPLOY_VERSION__
             */
            public function __construct(private readonly string $apiKey, private readonly array $answers)
            {
                parent::__construct(['type' => 'youtube']);
            }

            /**
             * The server's configuration: only its API key.
             *
             * @param   int  $serverId  The server.
             *
             * @return  array  The configuration
             *
             * @since   __DEPLOY_VERSION__
             */
            protected function getServerConfig(int $serverId): array
            {
                return $this->apiKey === '' ? [] : ['api_key' => $this->apiKey];
            }

            /**
             * Answer a batch from the map, leaving out videos it doesn't have.
             *
             * @param   YouTube   $youtube   Unused.
             * @param   string[]  $videoIds  The batch.
             *
             * @return  array<string, string>  ISO 8601 duration by video id
             *
             * @since   __DEPLOY_VERSION__
             */
            protected function listDurations(YouTube $youtube, array $videoIds): array
            {
                $this->batches[] = $videoIds;

                return array_intersect_key($this->answers, array_flip($videoIds));
            }
        };
    }
}
