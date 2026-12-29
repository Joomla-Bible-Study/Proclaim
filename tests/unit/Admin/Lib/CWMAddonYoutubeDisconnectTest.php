<?php

/**
 * Unit tests for the YouTube addon's disconnect, token flag and load order
 *
 * @package    Proclaim.UnitTest
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

namespace CWM\Component\Proclaim\Tests\Admin\Lib;

use CWM\Component\Proclaim\Administrator\Addons\Servers\Youtube\CWMAddonYoutube;
use CWM\Component\Proclaim\Tests\ProclaimTestCase;
use Google\Client;
use Joomla\Registry\Registry;

/**
 * Disconnecting revokes the grant at Google and clears everything the
 * connection stored, saving the tokens keeps the live access token out of the
 * connected flag, and the Google autoloader loads after the direct-access guard.
 *
 * @since  __DEPLOY_VERSION__
 */
class CWMAddonYoutubeDisconnectTest extends ProclaimTestCase
{
    /**
     * The addon source.
     *
     * @return  string  The addon source text
     *
     * @since   __DEPLOY_VERSION__
     */
    private function source(): string
    {
        return (string) file_get_contents((string) (new \ReflectionClass(CWMAddonYoutube::class))->getFileName());
    }

    /**
     * Revoking sends the refresh token to the Google client.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testRevokeSendsTheRefreshTokenToGoogle(): void
    {
        // Loading the addon file brings in the Google autoloader
        $this->assertTrue(class_exists(CWMAddonYoutube::class));

        $client = $this->createMock(Client::class);
        $client->expects($this->once())->method('revokeToken')->with('refresh-123')->willReturn(true);

        $addon = new class ($client) extends CWMAddonYoutube {
            /**
             * The stub client.
             *
             * @var    Client
             * @since  __DEPLOY_VERSION__
             */
            private Client $stub;

            /**
             * Keep the stub client.
             *
             * @param   Client  $stub  The client to hand back
             *
             * @since   __DEPLOY_VERSION__
             */
            public function __construct(Client $stub)
            {
                $this->stub = $stub;
            }

            /**
             * Hand back the stub instead of building a client.
             *
             * @param   int     $serverId     Server ID
             * @param   string  $redirectUri  Unused
             *
             * @return  ?Client  The stub client
             *
             * @since   __DEPLOY_VERSION__
             */
            public function createOAuthClient(int $serverId, string $redirectUri = ''): ?Client
            {
                return $this->stub;
            }

            /**
             * Expose the protected revoke call.
             *
             * @param   string  $token  The refresh token
             *
             * @return  bool  Whether the revoke was accepted
             *
             * @since   __DEPLOY_VERSION__
             */
            public function revoke(string $token): bool
            {
                return $this->revokeOAuthToken(1, $token);
            }
        };

        $this->assertTrue($addon->revoke('refresh-123'));
    }

    /**
     * Clearing takes the tokens, the connected flag and the account's live stream.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testClearRemovesEverythingTheConnectionStored(): void
    {
        $params = new Registry([
            'client_id'           => 'keep-me',
            'oauth_token'         => ['access_token' => 'a'],
            'oauth_refresh_token' => 'r',
            'access_token'        => '1',
            'live_stream_id'      => 's',
            'live_stream_key'     => 'k',
            'live_rtmp_url'       => 'rtmp://x',
        ]);

        CWMAddonYoutube::clearOAuthParams($params);

        $this->assertSame(['client_id' => 'keep-me'], $params->toArray());
    }

    /**
     * Disconnect revokes before it clears, and tolerates a failed revoke.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testDisconnectRevokesBeforeClearing(): void
    {
        $source = $this->source();
        $start  = strpos($source, 'public function disconnectOAuth');

        $this->assertNotFalse($start);
        $this->assertLessThan(
            strpos($source, 'self::clearOAuthParams', $start),
            strpos($source, '$this->revokeOAuthToken(', $start)
        );
        $this->assertGreaterThan($start, strpos($source, 'catch (\Throwable', $start));
    }

    /**
     * The connected flag does not hold the live access token.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testConnectedFlagDoesNotHoldTheAccessToken(): void
    {
        $this->assertStringNotContainsString("\$params->set('access_token', \$tokenData", $this->source());
        $this->assertStringContainsString("\$params->set('access_token', '1')", $this->source());
    }

    /**
     * The direct-access guard runs before the Google autoloader loads.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testGuardPrecedesAutoloader(): void
    {
        $source = $this->source();

        $this->assertLessThan(
            strpos($source, "require_once __DIR__ . '/vendor/autoload.php'"),
            strpos($source, "\\defined('_JEXEC') or die")
        );
    }
}
