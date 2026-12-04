<?php

/**
 * Integration tests for Cwmhelper URL building and remote size lookups.
 *
 * @package    Proclaim.IntegrationTest
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

namespace CWM\Component\Proclaim\Tests\Integration\Admin\Helper;

use CWM\Component\Proclaim\Administrator\Helper\Cwmhelper;
use CWM\Component\Proclaim\Tests\Integration\IntegrationTestCase;
use Joomla\Registry\Registry;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * Regression coverage for #1576.
 *
 * 1. mediaBuildUrl() declared a non-nullable Registry, but Cwmmedia::
 *    getAVmediacode() passes null for it whenever a record uses the legacy
 *    inline player. Object type declarations are never weak-coerced, so that
 *    was a TypeError -- a fatal instead of a rendered video.
 *
 * 2. getRemoteFileSize() computed the host for its streaming-platform skip
 *    before normalising the URL's scheme. parse_url() reports no host for a
 *    schemeless value, so the skip never fired for exactly the stored shape the
 *    normalisation below it exists to repair, and a real HEAD request went out
 *    to the streaming platform.
 *
 * 3. mediaBuildUrl() read $_SERVER['HTTP_HOST'] unguarded. The podcast feed
 *    rebuild runs from the CLI scheduler, where that key does not exist, so
 *    every media file emitted a warning. The value fed a block whose result was
 *    discarded.
 *
 * @since  10.5.6
 */
#[CoversClass(Cwmhelper::class)]
class CwmhelperUrlTest extends IntegrationTestCase
{
    /**
     * The HTTP_HOST value when setUp() ran, null when it was unset.
     *
     * @var    mixed
     * @since  10.5.6
     */
    private mixed $savedHost = null;

    /**
     * Keep the HTTP_HOST value for tearDown() to restore.
     *
     * @return  void
     *
     * @since   10.5.6
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->savedHost = $_SERVER['HTTP_HOST'] ?? null;
    }

    /**
     * Restore HTTP_HOST as setUp() found it, unsetting it if it was absent.
     *
     * @return  void
     *
     * @since   10.5.6
     */
    protected function tearDown(): void
    {
        if ($this->savedHost === null) {
            unset($_SERVER['HTTP_HOST']);
        } else {
            $_SERVER['HTTP_HOST'] = $this->savedHost;
        }

        parent::tearDown();
    }

    // -------------------------------------------------------------------------
    // Finding 1 -- the null a live caller passes
    // -------------------------------------------------------------------------

    /**
     * mediaBuildUrl() joins the path and file when its params are null, as the legacy
     * inline player's caller passes them.
     *
     * @return  void
     *
     * @since   10.5.6
     */
    #[TestDox('mediaBuildUrl accepts the null params its site caller passes')]
    public function testNullParamsIsAccepted(): void
    {
        $_SERVER['HTTP_HOST'] = 'example.org';

        // Exactly the call Cwmmedia::getAVmediacode() makes for the legacy
        // inline player.
        $result = Cwmhelper::mediaBuildUrl('media/sermons', 'talk.mp4', null);

        $this->assertSame(
            'media/sermons/talk.mp4',
            $result,
            'A live caller passes null here; a non-nullable Registry made that a fatal — see #1576'
        );
    }

    /**
     * With params giving https:// and the protocol asked for, mediaBuildUrl() puts it in
     * front of the server path and file.
     *
     * @return  void
     *
     * @since   10.5.6
     */
    #[TestDox('mediaBuildUrl still works when params are supplied')]
    public function testRegistryParamsStillHonoured(): void
    {
        $_SERVER['HTTP_HOST'] = 'example.org';

        $params = new Registry();
        $params->set('protocol', 'https://');

        $this->assertSame(
            'https://cdn.example.org/talk.mp4',
            Cwmhelper::mediaBuildUrl('cdn.example.org', 'talk.mp4', $params, true)
        );
    }

    /**
     * With no Registry the protocol has to fall back rather than dereference
     * null, since $setProtocol is what reaches that branch.
     *
     * @return  void
     *
     * @since   10.5.6
     */
    #[TestDox('A null Registry falls back to a default protocol')]
    public function testNullParamsFallsBackToDefaultProtocol(): void
    {
        $_SERVER['HTTP_HOST'] = 'example.org';

        $this->assertSame(
            'https://cdn.example.org/talk.mp4',
            Cwmhelper::mediaBuildUrl('cdn.example.org', 'talk.mp4', null, true)
        );
    }

    /**
     * mediaBuildUrl() returns an empty string, not false, for an empty file.
     *
     * @return  void
     *
     * @since   10.5.6
     */
    #[TestDox('An empty path yields an empty string, not false')]
    public function testEmptyPathReturnsAString(): void
    {
        $_SERVER['HTTP_HOST'] = 'example.org';

        $this->assertSame('', Cwmhelper::mediaBuildUrl('media', '', null));
    }

    // -------------------------------------------------------------------------
    // Finding 3 -- no HTTP request means no HTTP_HOST
    // -------------------------------------------------------------------------

    /**
     * The podcast feed rebuild runs under the CLI scheduler, where there is no
     * request at all. A warning per media file is noise in the task log, and
     * phpunit.xml's failOnWarning would turn it into a failure here.
     *
     * @return  void
     *
     * @since   10.5.6
     */
    #[TestDox('mediaBuildUrl works with no HTTP_HOST, as under the CLI scheduler')]
    public function testWorksWithoutHttpHost(): void
    {
        unset($_SERVER['HTTP_HOST']);

        $this->assertSame(
            'media/sermons/talk.mp4',
            Cwmhelper::mediaBuildUrl('media/sermons', 'talk.mp4', null),
            'The scheduled podcast rebuild has no request context — see #1576'
        );
    }

    // -------------------------------------------------------------------------
    // Finding 2 -- the streaming skip has to see a normalised URL
    // -------------------------------------------------------------------------

    /**
     * Clear the per-request file-size cache.
     *
     * @return  void
     *
     * @since   10.5.6
     */
    private function clearFileSizeCache(): void
    {
        $prop = new \ReflectionProperty(Cwmhelper::class, 'fileSizeCache');
        $prop->setValue(null, []);
    }

    /**
     * The per-request file-size cache, read by reflection.
     *
     * @return  array<string, int>  Current contents of the cache.
     *
     * @since   10.5.6
     */
    private function fileSizeCache(): array
    {
        $prop = new \ReflectionProperty(Cwmhelper::class, 'fileSizeCache');

        return (array) $prop->getValue();
    }

    /**
     * A schemeless stored URL is the shape the normalisation in this method
     * exists to repair, so it is precisely the case the skip must handle.
     *
     * Asserting only that 0 comes back proves nothing: a HEAD request that
     * fails also returns 0. The cache is the discriminator -- it is written
     * only once a lookup has been attempted, so an empty cache means the URL
     * was recognised and no request went out.
     *
     * @param   string  $url  Stored URL
     *
     * @return  void
     *
     * @since   10.5.6
     */
    #[DataProvider('streamingUrlProvider')]
    #[TestDox('Streaming platforms are skipped without a request, scheme or not')]
    public function testStreamingHostsAreSkipped(string $url): void
    {
        $this->clearFileSizeCache();

        $this->assertSame(0, Cwmhelper::getRemoteFileSize($url));
        $this->assertSame(
            [],
            $this->fileSizeCache(),
            'The host was read before the scheme was normalised, so the skip never fired and a real '
            . 'HEAD request went out to the streaming platform — see #1576'
        );
    }

    /**
     * YouTube URLs with a scheme, without one and protocol-relative, and schemeless youtu.be
     * and Vimeo URLs.
     *
     * @return  array<string, array{0: string}>  Each URL
     *
     * @since   10.5.6
     */
    public static function streamingUrlProvider(): array
    {
        return [
            'youtube with scheme'       => ['https://www.youtube.com/watch?v=abc123'],
            'youtube schemeless'        => ['youtube.com/watch?v=abc123'],
            'youtube protocol-relative' => ['//www.youtube.com/watch?v=abc123'],
            'youtu.be schemeless'       => ['youtu.be/abc123'],
            'vimeo schemeless'          => ['vimeo.com/123456'],
        ];
    }

    /**
     * getRemoteFileSize() returns 0 for an empty URL.
     *
     * @return  void
     *
     * @since   10.5.6
     */
    #[TestDox('An empty URL is not looked up')]
    public function testEmptyUrlReturnsZero(): void
    {
        $this->assertSame(0, Cwmhelper::getRemoteFileSize(''));
    }

    // -------------------------------------------------------------------------
    // A media URL never runs script
    // -------------------------------------------------------------------------

    /**
     * A file or server path that would run script when followed or framed
     * builds no URL at all, however its scheme is written, in every mode the
     * callers use.
     *
     * @param   string  $address  A script URL, in one of the forms a browser still runs.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[DataProvider('scriptUrlProvider')]
    #[TestDox('A script URL builds no media URL: $address')]
    public function testAScriptUrlBuildsNoMediaUrl(string $address): void
    {
        $params = new Registry(['protocol' => 'https://']);

        $this->assertSame('', Cwmhelper::mediaBuildUrl('', $address, null));
        $this->assertSame('', Cwmhelper::mediaBuildUrl('', $address, $params, true));
        $this->assertSame('', Cwmhelper::mediaBuildUrl('media', $address, $params, true));
        $this->assertSame('', Cwmhelper::mediaBuildUrl('', $address, $params, false, false, true));
        $this->assertSame('', Cwmhelper::mediaBuildUrl($address, 'talk.mp3', $params, true));
    }

    /**
     * Script URLs as a browser would still run them: cased, padded, broken by
     * a newline, hidden behind an entity, or after leading slashes.
     *
     * @return  array<string, array{0: string}>  Each address, keyed by the form it takes.
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function scriptUrlProvider(): array
    {
        return [
            'javascript'          => ['javascript:alert(document.domain)'],
            'mixed case'          => ['JavaScript:alert(document.domain)'],
            'leading space'       => [' javascript:alert(document.domain)'],
            'newline in scheme'   => ["java\nscript:alert(document.domain)"],
            'comment and newline' => ['javascript://%0aalert(document.domain)'],
            'entity'              => ['&#106;avascript:alert(document.domain)'],
            'leading slashes'     => ['//javascript:alert(document.domain)'],
            'vbscript'            => ['vbscript:msgbox(1)'],
            'data'                => ['data:text/html;base64,PHNjcmlwdD5hbGVydCgxKTwvc2NyaXB0Pg=='],
        ];
    }

    /**
     * Media on other schemes old sites still use is left as it was.
     *
     * @param   string  $address  A media address on a scheme that runs no script.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[DataProvider('mediaSchemeProvider')]
    #[TestDox('A media scheme is left alone: $address')]
    public function testAMediaSchemeIsLeftAlone(string $address): void
    {
        $this->assertSame($address, Cwmhelper::mediaBuildUrl('', $address, null));
    }

    /**
     * Media addresses on schemes that run no script.
     *
     * @return  array<string, array{0: string}>  Each address, keyed by scheme.
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function mediaSchemeProvider(): array
    {
        return [
            'https' => ['https://cdn.example.org/talk.mp3'],
            'http'  => ['http://cdn.example.org/talk.mp3'],
            'rtsp'  => ['rtsp://media.example.org/talk.rm'],
            'mms'   => ['mms://media.example.org/talk.wma'],
            'ftp'   => ['ftp://files.example.org/talk.mp3'],
        ];
    }
}
