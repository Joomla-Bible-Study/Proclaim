<?php

/**
 * Unit tests for CwmoutboundUrlPolicy
 *
 * @package    Proclaim.UnitTest
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

namespace CWM\Component\Proclaim\Tests\Admin\Helper;

use CWM\Component\Proclaim\Administrator\Helper\CwmoutboundUrlPolicy;
use CWM\Component\Proclaim\Tests\ProclaimTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Coverage for the one policy that decides which editor-supplied URLs the
 * server may contact. Every case uses an IP literal, so no test needs DNS or
 * a network.
 *
 * @since  __DEPLOY_VERSION__
 */
#[CoversClass(CwmoutboundUrlPolicy::class)]
class CwmoutboundUrlPolicyTest extends ProclaimTestCase
{
    /**
     * URLs that must never be contacted.
     *
     * @return  iterable<string, array{0: string}>  Each case: a URL, keyed by what makes it unsafe
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function refusedUrlProvider(): iterable
    {
        yield 'Alibaba metadata' => ['http://100.100.100.200/latest/meta-data/'];
        yield 'carrier-grade NAT' => ['http://100.64.1.1/x.mp3'];
        yield 'benchmarking range' => ['http://198.18.0.1/x.mp3'];
        yield 'IETF protocol range' => ['http://192.0.0.1/x.mp3'];
        yield 'link-local metadata' => ['http://169.254.169.254/latest/meta-data/'];
        yield 'loopback' => ['http://127.0.0.1/x.mp3'];
        yield 'loopback with port' => ['http://127.0.0.1:8080/x.mp3'];
        yield 'private 10/8' => ['https://10.0.0.1/x.mp3'];
        yield 'private 192.168/16' => ['https://192.168.1.1/x.mp3'];
        yield 'IPv6 loopback' => ['http://[::1]/x.mp3'];
        yield 'IPv6 unique local' => ['http://[fd00::1]/x.mp3'];
        yield 'IPv6 link-local' => ['http://[fe80::1]/x.mp3'];
        yield 'IPv4-mapped loopback' => ['http://[::ffff:127.0.0.1]/x.mp3'];
        yield 'NAT64 embedding loopback' => ['http://[64:ff9b::7f00:1]/x.mp3'];
        yield 'IPv4 multicast' => ['http://224.0.0.1/x.mp3'];
        yield 'ftp scheme' => ['ftp://93.184.216.34/x.mp3'];
        yield 'file scheme' => ['file:///etc/passwd'];
        yield 'no scheme' => ['93.184.216.34/x.mp3'];
        yield 'empty' => [''];
    }

    /**
     * An unsafe URL is refused.
     *
     * @param   string  $url  A URL that must be refused
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[DataProvider('refusedUrlProvider')]
    public function testUnsafeUrlsAreRefused(string $url): void
    {
        $this->assertNull(CwmoutboundUrlPolicy::check($url));
    }

    /**
     * A public IP literal is accepted and reported with its pinning details.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testPublicIpv4IsAccepted(): void
    {
        $this->assertSame(
            ['host' => '93.184.216.34', 'ip' => '93.184.216.34', 'port' => 80, 'scheme' => 'http'],
            CwmoutboundUrlPolicy::check('http://93.184.216.34/ep.mp3')
        );
    }

    /**
     * The scheme sets the default port and an explicit port is reported as given.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testPortDefaultsFollowTheScheme(): void
    {
        $this->assertSame(443, CwmoutboundUrlPolicy::check('https://8.8.8.8/x')['port']);
        $this->assertSame(8443, CwmoutboundUrlPolicy::check('https://8.8.8.8:8443/x')['port']);
    }

    /**
     * A public IPv6 literal is accepted without its brackets.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testPublicIpv6IsAccepted(): void
    {
        $target = CwmoutboundUrlPolicy::check('https://[2606:4700:4700::1111]/x');

        $this->assertNotNull($target);
        $this->assertSame('2606:4700:4700::1111', $target['ip']);
    }

    /**
     * Address classification matches the policy for both families.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testIsPublicIp(): void
    {
        $this->assertTrue(CwmoutboundUrlPolicy::isPublicIp('93.184.216.34'));
        $this->assertFalse(CwmoutboundUrlPolicy::isPublicIp('100.100.100.200'));
        $this->assertFalse(CwmoutboundUrlPolicy::isPublicIp('not an ip'));
    }

    /**
     * Location headers resolve to absolute http(s) URLs only.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testResolveLocation(): void
    {
        $base = 'https://8.8.8.8:8443/a/b/ep.mp3';

        $this->assertSame('http://1.1.1.1/x', CwmoutboundUrlPolicy::resolveLocation($base, 'http://1.1.1.1/x'));
        $this->assertSame('https://1.1.1.1/x', CwmoutboundUrlPolicy::resolveLocation($base, '//1.1.1.1/x'));
        $this->assertSame('https://8.8.8.8:8443/x', CwmoutboundUrlPolicy::resolveLocation($base, '/x'));
        $this->assertSame('https://8.8.8.8:8443/a/b/x', CwmoutboundUrlPolicy::resolveLocation($base, 'x'));
        $this->assertNull(CwmoutboundUrlPolicy::resolveLocation($base, 'ftp://1.1.1.1/x'));
        $this->assertNull(CwmoutboundUrlPolicy::resolveLocation($base, 'file:///etc/passwd'));
        $this->assertNull(CwmoutboundUrlPolicy::resolveLocation($base, ''));
    }

    /**
     * A HEAD to a refused address returns null without any connection attempt.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testSafeHeadRefusesInternalAddress(): void
    {
        $this->assertNull(CwmoutboundUrlPolicy::safeHead('http://100.100.100.200/latest/meta-data/', 2));
        $this->assertNull(CwmoutboundUrlPolicy::safeHead('http://127.0.0.1:9/x', 2));
    }

    /**
     * Callers that fetch editor-supplied URLs.
     *
     * @return  iterable<string, array{0: string, 1: string}>  Each case: repo-relative file and a fragment that must not appear
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function bypassProvider(): iterable
    {
        yield 'legacy size check follows redirects' => ['admin/src/Helper/Cwmhelper.php', 'get_headers('];
        yield 'podcast headers use the redirect-following client' => ['site/src/Helper/Cwmpodcast.php', 'HttpFactory'];
    }

    /**
     * The size check and the podcast header check go through the policy.
     *
     * @param   string  $relative   Repo-relative path
     * @param   string  $forbidden  Fragment that must be absent
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[DataProvider('bypassProvider')]
    public function testCallersDoNotBypassThePolicy(string $relative, string $forbidden): void
    {
        $source = (string) file_get_contents(\dirname(__DIR__, 4) . '/' . $relative);

        $this->assertStringNotContainsString($forbidden, $source);
        $this->assertStringContainsString('CwmoutboundUrlPolicy::safeHead(', $source);
    }

    /**
     * The ffprobe command is limited to http(s) for remote media and never follows a redirect itself.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testFfprobeIsRestrictedForRemoteUrls(): void
    {
        $source = (string) file_get_contents(\dirname(__DIR__, 4) . '/site/src/Helper/Cwmpodcast.php');

        $this->assertStringContainsString("'https,http,tls,tcp'", $source);
        $this->assertStringContainsString('-max_redirects 0', $source);
        $this->assertStringContainsString('-protocol_whitelist', $source);
    }
}
