<?php

/**
 * Integration tests for the YouTube API key in the addon's error messages.
 *
 * @package    Proclaim.IntegrationTest
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

namespace CWM\Component\Proclaim\Tests\Integration\Admin\Addons;

use CWM\Component\Proclaim\Administrator\Addons\Servers\Youtube\CWMAddonYoutube;
use CWM\Component\Proclaim\Tests\Integration\IntegrationTestCase;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * A YouTube request that fails before any response arrives (DNS, TLS, a
 * timeout) leaves the request URL in the error, and the Google client puts the
 * API key in that URL. The addon's error must not show the key.
 *
 * The request is routed through a proxy on a closed local port, so it fails at
 * the connection the same way with no network, and nothing reaches Google.
 *
 * @since  __DEPLOY_VERSION__
 */
class CWMAddonYoutubeApiKeyRedactionTest extends IntegrationTestCase
{
    /**
     * A key in the Google API key format, used only here.
     *
     * @var    string
     * @since  __DEPLOY_VERSION__
     */
    private const string KEY = 'AIzaSyProclaimTestKey0123456789abcdefgh';

    /**
     * The proxy variables this test sets, with the values to restore.
     *
     * @var    array<string, string|false>
     * @since  __DEPLOY_VERSION__
     */
    private array $environment = [];

    /**
     * Route HTTPS requests to a closed local port, and keep no host out of the
     * proxy.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    protected function setUp(): void
    {
        parent::setUp();

        foreach (['https_proxy' => 'http://127.0.0.1:1', 'no_proxy' => 'example.invalid', 'NO_PROXY' => 'example.invalid'] as $name => $value) {
            $this->environment[$name] = getenv($name, true);
            putenv($name . '=' . $value);
        }
    }

    /**
     * Put the proxy variables back as they were.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    protected function tearDown(): void
    {
        foreach ($this->environment as $name => $value) {
            putenv($value === false ? $name : $name . '=' . $value);
        }

        parent::tearDown();
    }

    /**
     * A connection failure in the API test reports the failure without the
     * key, whether the addon returns the error or the exception leaves it.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('a connection failure reports the error without the API key')]
    public function testAConnectionFailureReportsTheErrorWithoutTheApiKey(): void
    {
        try {
            $result = (new CWMAddonYoutube())->testApiConnection(self::KEY, 'UCproclaimTestChannel');
            $text   = (string) ($result['error'] ?? '');
        } catch (\Throwable $error) {
            $text = $error->getMessage();
        }

        $this->assertStringContainsString('cURL error', $text, 'The request did not fail at the connection, so this proves nothing.');
        $this->assertStringContainsString('youtube.googleapis.com', $text);
        $this->assertStringNotContainsString(self::KEY, $text);
        $this->assertStringContainsString('key=***', $text);
    }
}
