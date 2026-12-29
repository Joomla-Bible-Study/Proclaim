<?php

/**
 * Unit tests for CwmpodcastTrackHelper
 *
 * @package    Proclaim.UnitTest
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

namespace CWM\Component\Proclaim\Tests\Admin\Helper;

use CWM\Component\Proclaim\Administrator\Helper\CwmmediaStreamer;
use CWM\Component\Proclaim\Administrator\Helper\CwmpodcastTrackHelper;
use CWM\Component\Proclaim\Tests\ProclaimTestCase;
use Joomla\CMS\Factory;
use Joomla\Database\DatabaseInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Pure-logic tests for the podcast download tracking helper (#1281):
 * bot detection and client fingerprinting used by the tracking redirect.
 *
 * @since  10.3.3
 */
#[CoversClass(CwmpodcastTrackHelper::class)]
class CwmpodcastTrackHelperTest extends ProclaimTestCase
{
    /**
     * Key material the fingerprint tests use in place of the site secret.
     *
     * @var    string
     * @since  __DEPLOY_VERSION__
     */
    private const string SECRET = 'unit-test-secret';

    /**
     * Rotation day the fingerprint tests pin.
     *
     * @var    string
     * @since  __DEPLOY_VERSION__
     */
    private const string DAY = '2026-12-29';

    /**
     * User agents, each with whether isBot() should treat it as a bot.
     *
     * @return  array<string, array{0: string, 1: bool}>  Each case
     *
     * @since   10.3.3
     */
    public static function userAgentProvider(): array
    {
        return [
            // Excluded — crawlers, monitors, link previews, scripted fetches.
            'empty is bot'      => ['', true],
            'whitespace is bot' => ['   ', true],
            'googlebot'         => ['Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)', true],
            'bingbot'           => ['Mozilla/5.0 (compatible; bingbot/2.0)', true],
            'facebook preview'  => ['facebookexternalhit/1.1', true],
            'curl'              => ['curl/8.4.0', true],
            'wget'              => ['Wget/1.21.3', true],
            'python-requests'   => ['python-requests/2.31.0', true],
            'ahrefs'            => ['Mozilla/5.0 (compatible; AhrefsBot/7.0)', true],
            'pingdom monitor'   => ['Pingdom.com_bot_version_1.4', true],

            // Counted — real podcast clients / prefetchers must NOT be excluded.
            'apple podcasts'  => ['Apple Podcasts/1580.5', false],
            'applecoremedia'  => ['AppleCoreMedia/1.0.0.21G93 (iPhone; U; CPU OS 17_6)', false],
            'spotify'         => ['Spotify/9.0.10 iOS/17.5', false],
            'overcast'        => ['Overcast/2024.7 (+http://overcast.fm/; iPhone)', false],
            'itunes'          => ['iTunes/12.12 (Macintosh; OS X 14.5)', false],
            'castbox'         => ['CastBox/8.0 (Linux; Android 14)', false],
            'generic browser' => ['Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) Safari/605.1.15', false],
        ];
    }

    /**
     * isBot() excludes empty agents, crawlers, monitors, link previews and scripted
     * fetches, and counts podcast clients and browsers.
     *
     * @param   string  $userAgent  User agent
     * @param   bool    $expected   Whether it is a bot
     *
     * @return  void
     *
     * @since   10.3.3
     */
    #[DataProvider('userAgentProvider')]
    public function testIsBotClassifiesUserAgents(string $userAgent, bool $expected): void
    {
        $this->assertSame($expected, CwmpodcastTrackHelper::isBot($userAgent));
    }

    /**
     * clientHash() returns the same 40-character fingerprint for the same IP and agent, and a
     * different one when either changes.
     *
     * @return  void
     *
     * @since   10.3.3
     */
    public function testClientHashIsDeterministicAndDistinct(): void
    {
        $a = CwmpodcastTrackHelper::clientHash('203.0.113.7', 'Apple Podcasts/1580.5', self::SECRET, self::DAY);
        $b = CwmpodcastTrackHelper::clientHash('203.0.113.7', 'Apple Podcasts/1580.5', self::SECRET, self::DAY);
        $c = CwmpodcastTrackHelper::clientHash('203.0.113.8', 'Apple Podcasts/1580.5', self::SECRET, self::DAY);
        $d = CwmpodcastTrackHelper::clientHash('203.0.113.7', 'Spotify/9.0.10', self::SECRET, self::DAY);

        // Same inputs -> same 40-char fingerprint.
        $this->assertSame($a, $b);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{40}$/', $a);

        // A different IP or UA -> a different fingerprint.
        $this->assertNotSame($a, $c);
        $this->assertNotSame($a, $d);
    }

    /**
     * clientHash() ignores spaces around the IP and the agent.
     *
     * @return  void
     *
     * @since   10.3.3
     */
    public function testClientHashIgnoresSurroundingWhitespace(): void
    {
        $this->assertSame(
            CwmpodcastTrackHelper::clientHash('203.0.113.7', 'Apple Podcasts/1580.5', self::SECRET, self::DAY),
            CwmpodcastTrackHelper::clientHash('  203.0.113.7  ', '  Apple Podcasts/1580.5  ', self::SECRET, self::DAY)
        );
    }

    /**
     * The fingerprint is not the plain sha1 of the IP and agent, so a guessed
     * pair can't be checked against stored rows without the site secret.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testClientHashIsKeyedNotPlainSha1(): void
    {
        $plain = sha1('203.0.113.7|Apple Podcasts/1580.5');

        $this->assertNotSame($plain, CwmpodcastTrackHelper::clientHash('203.0.113.7', 'Apple Podcasts/1580.5', self::SECRET, self::DAY));
        $this->assertNotSame(
            CwmpodcastTrackHelper::clientHash('203.0.113.7', 'Apple Podcasts/1580.5', self::SECRET, self::DAY),
            CwmpodcastTrackHelper::clientHash('203.0.113.7', 'Apple Podcasts/1580.5', 'another-secret', self::DAY)
        );
    }

    /**
     * The fingerprint changes from one day to the next.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testClientHashRotatesDaily(): void
    {
        $this->assertNotSame(
            CwmpodcastTrackHelper::clientHash('203.0.113.7', 'Spotify/9', self::SECRET, '2026-12-29'),
            CwmpodcastTrackHelper::clientHash('203.0.113.7', 'Spotify/9', self::SECRET, '2026-12-30')
        );
    }

    /**
     * resolveGuid() returns a stored guid as it is, ignoring the legacy value.
     *
     * @return  void
     *
     * @since   10.3.3
     */
    public function testResolveGuidReturnsStoredWithoutTouchingDatabase(): void
    {
        $db = Factory::getContainer()->get(DatabaseInterface::class);

        // A frozen guid is returned verbatim; the legacy value is ignored and no
        // write occurs (media id 0 would be an invalid write target anyway).
        $this->assertSame(
            'https://example.org/media/frozen.mp3',
            CwmpodcastTrackHelper::resolveGuid(
                $db,
                0,
                'https://example.org/media/frozen.mp3',
                'https://example.org/media/CHANGED.mp3'
            )
        );
    }

    /**
     * With no stored guid and no media id, resolveGuid() returns the legacy value.
     *
     * @return  void
     *
     * @since   10.3.3
     */
    public function testResolveGuidFallsBackToLegacyWhenNothingToStamp(): void
    {
        $db = Factory::getContainer()->get(DatabaseInterface::class);

        // No stored value and no valid media id -> emit legacy without persisting.
        $this->assertSame(
            'https://example.org/media/new.mp3',
            CwmpodcastTrackHelper::resolveGuid($db, 0, null, 'https://example.org/media/new.mp3')
        );
    }

    // -------------------------------------------------------------------------
    // Regression tests for #1552
    // -------------------------------------------------------------------------

    /**
     * Call the streamer's private isLocalHost().
     *
     * @param   string  $siteHost  This site's host
     * @param   string  $target    Media URL
     *
     * @return  bool  Whether the URL is on this site
     *
     * @since   10.5.6
     * @throws  \ReflectionException
     */
    private function invokeIsLocalHost(string $siteHost, string $target): bool
    {
        $method = new \ReflectionMethod(CwmmediaStreamer::class, 'isLocalHost');

        return $method->invoke(null, $siteHost, $target);
    }

    /**
     * isLocalHost() is true for a URL on the site's configured host.
     *
     * @return  void
     *
     * @since   10.5.6
     * @throws  \ReflectionException
     */
    public function testIsLocalHostMatchesOnSiteConfiguredHostname(): void
    {
        $this->assertTrue($this->invokeIsLocalHost('nfsda.org', 'https://nfsda.org/media/sermon.mp3'));
    }

    /**
     * isLocalHost() still matches when the site's host carries a port and the URL's
     * doesn't.
     *
     * @return  void
     *
     * @since   10.5.6
     * @throws  \ReflectionException
     */
    public function testIsLocalHostStripsPortFromBothSidesBeforeComparing(): void
    {
        $this->assertTrue($this->invokeIsLocalHost('nfsda.org:8890', 'https://nfsda.org/media/sermon.mp3'));
    }

    /**
     * isLocalHost() is false for a URL on another host.
     *
     * @return  void
     *
     * @since   10.5.6
     * @throws  \ReflectionException
     */
    public function testIsLocalHostReturnsFalseForAGenuinelyExternalHost(): void
    {
        $this->assertFalse($this->invokeIsLocalHost('nfsda.org', 'https://cdn.otherhost.com/media/sermon.mp3'));
    }

    /**
     * track() must derive $host from Uri::root() (this site's own
     * configured hostname), not the raw, client-supplied and
     * reverse-proxy-rewritable HTTP_HOST request header -- comparing
     * against the latter could misroute genuinely local media down the
     * remote-proxy path on a benign hostname-form mismatch (e.g.
     * "site.com" vs "www.site.com"), with no attacker involved. Checked
     * structurally against the controller source. See #1552.
     *
     * @return  void
     *
     * @since   10.5.6
     */
    public function testTrackDerivesHostFromUriRootNotTheRequestHostHeader(): void
    {
        $reflection = new \ReflectionMethod(
            \CWM\Component\Proclaim\Site\Controller\CwmpodcastController::class,
            'track'
        );
        $lines = file($reflection->getFileName());
        $body  = implode(
            '',
            \array_slice($lines, $reflection->getStartLine() - 1, $reflection->getEndLine() - $reflection->getStartLine() + 1)
        );

        $this->assertStringNotContainsString(
            "getString('HTTP_HOST'",
            $body,
            'must not derive $host from the raw HTTP_HOST request header -- see #1552'
        );
        $this->assertStringContainsString(
            'Uri::root()',
            $body,
            'must derive $host from Uri::root() -- see #1552'
        );
    }

    /**
     * streamRemoteFile()'s header relay allow-list previously excluded
     * Location, so a 3xx from the upstream media host (e.g. an
     * http->https upgrade, or a CDN 301/302-ing to a signed URL) reached
     * the client as a bare redirect status with no Location and no body
     * -- breaking playback for the exact "external host" case this
     * method exists to support. CURLOPT_FOLLOWLOCATION stays off; only
     * the header is now relayed so the client follows it itself, same as
     * the pre-#1424 behavior. Checked structurally: exercising the real
     * header-relay closure requires a live HTTP fetch this suite doesn't
     * perform. See #1552.
     *
     * @return  void
     *
     * @since   10.5.6
     */
    public function testStreamRemoteFileRelaysTheLocationHeader(): void
    {
        $reflection = new \ReflectionMethod(CwmmediaStreamer::class, 'streamRemoteFile');
        $lines      = file($reflection->getFileName());
        $body       = implode(
            '',
            \array_slice($lines, $reflection->getStartLine() - 1, $reflection->getEndLine() - $reflection->getStartLine() + 1)
        );

        $this->assertMatchesRegularExpression(
            '/preg_match\(\'\/\^\([^)]*\|Location\)[^)]*\)/',
            $body,
            'the relayed-header allow-list must include Location -- see #1552'
        );
        $this->assertStringContainsString(
            'CURLOPT_FOLLOWLOCATION => false',
            $body,
            'curl itself must still not follow redirects -- only the header is relayed, see #1552'
        );
    }

    /**
     * This endpoint is unauthenticated and unrate-limited, with
     * set_time_limit(0) and CURLOPT_TIMEOUT=0 -- nothing else bounds how
     * long a worker stays pinned to a slow/stalled upstream host. A
     * LOW_SPEED guard (not a hard total-time cap) must be present so a
     * stalled transfer aborts while a large legitimately-slow episode
     * download can still complete. See #1552.
     *
     * @return  void
     *
     * @since   10.5.6
     */
    public function testStreamRemoteFileSetsALowSpeedStallGuard(): void
    {
        $reflection = new \ReflectionMethod(CwmmediaStreamer::class, 'streamRemoteFile');
        $lines      = file($reflection->getFileName());
        $body       = implode(
            '',
            \array_slice($lines, $reflection->getStartLine() - 1, $reflection->getEndLine() - $reflection->getStartLine() + 1)
        );

        $this->assertStringContainsString('CURLOPT_LOW_SPEED_LIMIT', $body);
        $this->assertStringContainsString('CURLOPT_LOW_SPEED_TIME', $body);
    }
}
