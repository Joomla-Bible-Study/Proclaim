<?php

/**
 * Integration tests for the credential badges each server addon reports.
 *
 * @package    Proclaim.Tests
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

declare(strict_types=1);

namespace CWM\Component\Proclaim\Tests\Integration\Admin\Addons;

use CWM\Component\Proclaim\Administrator\Addons\CWMAddon;
use CWM\Component\Proclaim\Administrator\Addons\Servers\Resi\CWMAddonResi;
use CWM\Component\Proclaim\Administrator\Addons\Servers\Vimeo\CWMAddonVimeo;
use CWM\Component\Proclaim\Administrator\Addons\Servers\Wistia\CWMAddonWistia;
use CWM\Component\Proclaim\Administrator\Addons\Servers\Youtube\CWMAddonYoutube;
use CWM\Component\Proclaim\Tests\Integration\IntegrationTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/**
 * The Servers list shows a badge for each credential a server has filled in,
 * and nothing for one that is missing. Each addon decides from the stored
 * params alone, so these tests need no database.
 *
 * @since  __DEPLOY_VERSION__
 */
#[CoversClass(CWMAddon::class)]
#[CoversClass(CWMAddonYoutube::class)]
#[CoversClass(CWMAddonVimeo::class)]
#[CoversClass(CWMAddonWistia::class)]
#[CoversClass(CWMAddonResi::class)]
class CWMAddonConnectionBadgesTest extends IntegrationTestCase
{
    /**
     * The addon types that have credentials to report.
     *
     * @var    string[]
     * @since  __DEPLOY_VERSION__
     */
    private const array CREDENTIAL_TYPES = ['youtube', 'vimeo', 'wistia', 'resi'];

    /**
     * Each addon reports only the credentials that are filled in.
     *
     * @param   string    $type      The server type.
     * @param   array     $params    The server's stored params.
     * @param   string[]  $expected  The language keys it must report, in order.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[Test]
    #[DataProvider('badgeCases')]
    public function eachAddonReportsOnlyFilledInCredentials(string $type, array $params, array $expected): void
    {
        $this->assertSame($expected, CWMAddon::getInstance($type)->getConnectionBadges($params));
    }

    /**
     * Server params and the badges they must produce.
     *
     * @return  array<string, array{string, array, string[]}>  Cases keyed by what they show
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function badgeCases(): array
    {
        return [
            'YouTube with nothing set'              => ['youtube', [], []],
            'YouTube with an API key'               => ['youtube', ['api_key' => 'k'], ['JBS_SVR_CONNECTION_API_KEY']],
            'YouTube with a blank API key'          => ['youtube', ['api_key' => '  '], []],
            'YouTube with OAuth credentials only'   => ['youtube', ['client_id' => 'a', 'client_secret' => 'b'], []],
            'YouTube with a key and a stored token' => [
                'youtube',
                ['api_key' => 'k', 'oauth_token' => ['access_token' => 't']],
                ['JBS_SVR_CONNECTION_API_KEY', 'JBS_SVR_CONNECTION_OAUTH'],
            ],
            'Vimeo with an access token'       => ['vimeo', ['access_token' => 't'], ['JBS_SVR_CONNECTION_ACCESS_TOKEN']],
            'Vimeo with nothing set'           => ['vimeo', [], []],
            'Wistia with an API token'         => ['wistia', ['api_token' => 't'], ['JBS_SVR_CONNECTION_API_TOKEN']],
            'Resi with a client ID only'       => ['resi', ['client_id' => 'a'], []],
            'Resi with a client ID and secret' => [
                'resi',
                ['client_id' => 'a', 'client_secret' => 'b'],
                ['JBS_SVR_CONNECTION_CLIENT_CREDENTIALS'],
            ],
            'Local, whatever its params hold' => ['local', ['api_key' => 'k', 'access_token' => 't'], []],
        ];
    }

    /**
     * No badge carries a credential's value, only a language key naming it.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[Test]
    public function noBadgeCarriesACredentialValue(): void
    {
        $secret = 'sekrit-value-1234';

        foreach (self::CREDENTIAL_TYPES as $type) {
            $badges = CWMAddon::getInstance($type)->getConnectionBadges($this->everythingFilled($secret));

            $this->assertNotSame([], $badges, $type . ' reports its filled-in credentials');

            foreach ($badges as $badge) {
                $this->assertMatchesRegularExpression('/^JBS_SVR_CONNECTION_[A-Z_]+$/', $badge, $type);
                $this->assertStringNotContainsString($secret, $badge, $type);
            }
        }
    }

    /**
     * The column heading and every badge have an English string, so the list
     * never shows a raw language key.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[Test]
    public function everyBadgeHasAnEnglishString(): void
    {
        $keys = ['JBS_SVR_CONNECTION'];

        foreach (self::CREDENTIAL_TYPES as $type) {
            $keys = [...$keys, ...CWMAddon::getInstance($type)->getConnectionBadges($this->everythingFilled('x'))];
        }

        $ini = (string) file_get_contents(\dirname(__DIR__, 4) . '/admin/language/en-GB/en-GB.com_proclaim.ini');

        foreach (array_unique($keys) as $key) {
            $this->assertMatchesRegularExpression('/^' . preg_quote($key, '/') . ' = "[^"]+"$/m', $ini, $key);
        }
    }

    /**
     * Params with every credential any addon reads filled in.
     *
     * @param   string  $value  The value each credential holds.
     *
     * @return  array  The params, the OAuth token included
     *
     * @since   __DEPLOY_VERSION__
     */
    private function everythingFilled(string $value): array
    {
        return [
            'api_key'       => $value,
            'api_token'     => $value,
            'access_token'  => $value,
            'client_id'     => $value,
            'client_secret' => $value,
            'oauth_token'   => ['access_token' => $value],
        ];
    }
}
