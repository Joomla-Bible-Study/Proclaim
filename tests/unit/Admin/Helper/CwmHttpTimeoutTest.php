<?php

/**
 * Unit tests asserting outbound HTTP calls carry a timeout.
 *
 * @package    Proclaim.Test
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

namespace CWM\Component\Proclaim\Tests\Admin\Helper;

use CWM\Component\Proclaim\Tests\ProclaimTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * Regression coverage for #1587.
 *
 * Joomla's curl transport sets CURLOPT_TIMEOUT only when one is supplied
 * (`if (isset($timeout))` in Transport/Curl.php), so a call that omits the
 * argument gets no timeout at all. These requests run synchronously inside
 * admin requests, so an unresponsive provider holds a PHP worker open with no
 * bound from this code.
 *
 * The issue named CwmpodcastIndexHelper::apiGet(). A sweep found the same
 * omission in CWMAddon::apiRequest(), which is the shared HTTP path for every
 * server addon -- eighteen call sites across Vimeo, Wistia and Resi.
 *
 * @since  10.5.6
 */
class CwmHttpTimeoutTest extends ProclaimTestCase
{
    /**
     * Files that make outbound HTTP calls through Joomla's HttpFactory.
     *
     * @return  array<string, array{0: string}>  Each case: a repo-relative path to a file that makes HTTP calls
     *
     * @since   10.5.6
     */
    public static function httpCallerProvider(): array
    {
        return [
            'podcast index'      => ['admin/src/Helper/CwmpodcastIndexHelper.php'],
            'addon base'         => ['admin/src/Addons/CWMAddon.php'],
            'ai helper'          => ['admin/src/Helper/CwmaiHelper.php'],
            'demo content fetch' => ['admin/src/Lib/Cwmdemocontentfetcher.php'],
        ];
    }

    /**
     * Every HTTP verb call in these files must pass something in the timeout
     * position -- a constant, or a variable carrying one.
     *
     * @param   string  $relative  Repo-relative file path
     *
     * @return  void
     *
     * @since   10.5.6
     */
    #[DataProvider('httpCallerProvider')]
    #[TestDox('Every outbound HTTP call passes a timeout')]
    public function testEveryHttpCallHasATimeout(string $relative): void
    {
        $source = (string) file_get_contents(\dirname(__DIR__, 4) . '/' . $relative);

        // Normalise multi-line calls onto one line so the argument list can be
        // inspected whole; several of these span four or five lines.
        $flat = preg_replace('/\s+/', ' ', $source);

        preg_match_all(
            '/\$http->(get|post|put|patch|delete)\((.*?)\);/',
            (string) $flat,
            $matches,
            PREG_SET_ORDER
        );

        $this->assertNotEmpty($matches, 'Expected to find HTTP calls in ' . $relative);

        foreach ($matches as $call) {
            [$whole, $verb, $args] = $call;

            $this->assertMatchesRegularExpression(
                '/(TIMEOUT|\$timeout|,\s*\d+\s*$)/',
                $args,
                $verb . '() in ' . $relative . ' has no timeout — curl then waits forever — see #1587: '
                . substr($whole, 0, 90)
            );
        }
    }

    /**
     * The value has to be a sane bound, not a placeholder.
     *
     * @return  array<string, array{0: string, 1: string}>  A repo-relative file path, then its timeout constant's name
     *
     * @since   10.5.6
     */
    public static function timeoutConstantProvider(): array
    {
        return [
            'podcast index'      => ['admin/src/Helper/CwmpodcastIndexHelper.php', 'HTTP_TIMEOUT'],
            'addon base'         => ['admin/src/Addons/CWMAddon.php', 'HTTP_TIMEOUT'],
            'demo content fetch' => ['admin/src/Lib/Cwmdemocontentfetcher.php', 'HTTP_TIMEOUT'],
        ];
    }

    /**
     * The timeout constant is declared and bounded.
     *
     * @param   string  $relative  Repo-relative file path
     * @param   string  $constant  Constant name
     *
     * @return  void
     *
     * @since   10.5.6
     */
    #[DataProvider('timeoutConstantProvider')]
    #[TestDox('The timeout constant is declared and bounded')]
    public function testTimeoutConstantIsSane(string $relative, string $constant): void
    {
        $source = (string) file_get_contents(\dirname(__DIR__, 4) . '/' . $relative);

        $this->assertMatchesRegularExpression(
            '/const int ' . $constant . ' = (\d+);/',
            $source,
            $constant . ' must be declared in ' . $relative
        );

        preg_match('/const int ' . $constant . ' = (\d+);/', $source, $m);
        $seconds = (int) ($m[1] ?? 0);

        $this->assertGreaterThan(0, $seconds, 'A zero timeout means no timeout in curl');
        $this->assertLessThanOrEqual(
            60,
            $seconds,
            'A minute is already long for a synchronous admin request'
        );
    }

    /**
     * AI Assist's two limits. Its quick lookups keep the ordinary 20 seconds,
     * and generation gets the one to two minutes the AI Assist screen promises.
     * Generation runs after the reply to the browser where the server allows
     * it, which is why it may exceed the one-minute ceiling for synchronous
     * requests above.
     *
     * @return  void
     *
     * @since   10.7.15
     */
    #[TestDox('AI Assist keeps 20 seconds for lookups and gives generation two minutes')]
    public function testAiAssistLimitsMatchTheirJobs(): void
    {
        $source = (string) file_get_contents(\dirname(__DIR__, 4) . '/admin/src/Helper/CwmaiHelper.php');

        $this->assertMatchesRegularExpression('/const int HTTP_TIMEOUT = 20;/', $source);
        $this->assertMatchesRegularExpression('/const int GENERATION_TIMEOUT = 120;/', $source);
    }

    /**
     * The addon helper is shared, so a caller with a slower provider needs to
     * be able to raise the bound without abandoning it.
     *
     * @return  void
     *
     * @since   10.5.6
     * @throws  \ReflectionException
     */
    #[TestDox('The addon HTTP helper lets callers override the timeout')]
    public function testAddonRequestTimeoutIsOverridable(): void
    {
        $params = (new \ReflectionMethod(
            \CWM\Component\Proclaim\Administrator\Addons\CWMAddon::class,
            'apiRequest'
        ))->getParameters();

        $names = array_map(static fn (\ReflectionParameter $p): string => $p->getName(), $params);

        $this->assertContains('timeout', $names, 'A shared helper must not force one bound on every provider');

        $timeout = $params[array_search('timeout', $names, true)];

        $this->assertTrue($timeout->isDefaultValueAvailable(), 'Existing call sites must keep working unchanged');
        $this->assertSame(20, $timeout->getDefaultValue());
    }
}
