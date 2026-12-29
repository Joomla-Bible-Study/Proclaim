<?php

/**
 * Unit tests for the podcast subscribe link scheme allow-list
 *
 * @package    Proclaim.UnitTest
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

namespace CWM\Component\Proclaim\Tests\Site\Helper;

use CWM\Component\Proclaim\Administrator\Helper\CwmpodcastPlatformHelper;
use CWM\Component\Proclaim\Site\Helper\Cwmpodcastsubscribe;
use CWM\Component\Proclaim\Tests\ProclaimTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * A subscribe link is a feed or listing address; a script-running scheme in it
 * is dropped, and a relative address stays.
 *
 * @since  __DEPLOY_VERSION__
 */
class CwmpodcastsubscribeSafeUrlTest extends ProclaimTestCase
{
    /**
     * Start each test with an empty platform list, so no test reads the installed platforms file.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    protected function setUp(): void
    {
        parent::setUp();

        (new \ReflectionProperty(CwmpodcastPlatformHelper::class, 'cache'))->setValue(null, []);
    }

    /**
     * Clear the platform list setUp() put in place, so later tests load the file again.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    protected function tearDown(): void
    {
        (new \ReflectionProperty(CwmpodcastPlatformHelper::class, 'cache'))->setValue(null, null);

        parent::tearDown();
    }

    /**
     * Link targets and what the allow-list keeps of them.
     *
     * @return  array<string, array{string, string}>  Stored target, kept target
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function targets(): array
    {
        return [
            'https'                 => ['https://example.com/feed', 'https://example.com/feed'],
            'http'                  => ['http://example.com/feed', 'http://example.com/feed'],
            'itpc'                  => ['itpc://example.com/feed.xml', 'itpc://example.com/feed.xml'],
            'pcast'                 => ['pcast://example.com/feed.xml', 'pcast://example.com/feed.xml'],
            'podcast'               => ['podcast://example.com/feed.xml', 'podcast://example.com/feed.xml'],
            'feed'                  => ['feed://example.com/feed.xml', 'feed://example.com/feed.xml'],
            'uppercase scheme'      => ['HTTPS://example.com/', 'HTTPS://example.com/'],
            'relative path'         => ['/podcasts/feed.xml', '/podcasts/feed.xml'],
            'relative with colon'   => ['/a:b', '/a:b'],
            'javascript'            => ['javascript:alert(1)', ''],
            'mixed case javascript' => ['JaVaScRiPt:alert(1)', ''],
            'tab inside scheme'     => ["java\tscript:alert(1)", ''],
            'leading control char'  => ["\x01javascript:alert(1)", ''],
            'leading space'         => ['  javascript:alert(1)', ''],
            'data'                  => ['data:text/html,<script>alert(1)</script>', ''],
            'vbscript'              => ['vbscript:msgbox(1)', ''],
            'empty'                 => ['', ''],
        ];
    }

    /**
     * The allow-list keeps feed and web addresses and drops the rest.
     *
     * @param   string  $stored    The stored link target
     * @param   string  $expected  What the allow-list keeps
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[DataProvider('targets')]
    public function testSafeUrlKeepsOnlyAllowedSchemes(string $stored, string $expected): void
    {
        $this->assertSame($expected, Cwmpodcastsubscribe::safeUrl($stored));
    }

    /**
     * A platform link with a script scheme renders no link.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testPlatformLinksSkipAScriptScheme(): void
    {
        $podcast = (object) [
            'platform_links' => json_encode([
                ['platform' => 'custom', 'url' => 'javascript:alert(1)', 'label' => 'Listen'],
                ['platform' => 'custom', 'url' => 'https://example.com/show', 'label' => 'Show'],
            ]),
        ];

        $html = (new Cwmpodcastsubscribe())->buildPlatformLinks($podcast);

        $this->assertStringNotContainsString('javascript:', $html);
        $this->assertStringContainsString('href="https://example.com/show"', $html);
    }

    /**
     * The legacy alternate link drops a script scheme as well.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testAlternateLinkSkipsAScriptScheme(): void
    {
        $podcast = (object) ['alternatelink' => 'javascript:alert(1)', 'alternatewords' => 'Listen', 'alternateimage' => ''];

        $html = (new Cwmpodcastsubscribe())->buildAlternatePodcast($podcast);

        $this->assertStringNotContainsString('javascript:', $html);
    }
}
