<?php

/**
 * Unit tests for CwmsecretRedactor
 *
 * @package    Proclaim.UnitTest
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

namespace CWM\Component\Proclaim\Tests\Admin\Helper;

use CWM\Component\Proclaim\Administrator\Helper\CwmsecretRedactor;
use CWM\Component\Proclaim\Tests\ProclaimTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * Credentials are removed from text people read: a credential query
 * parameter's value, a Google API key anywhere, and a bearer token. Text
 * without one is left alone, and an exception keeps everything but the
 * credential.
 *
 * @since  __DEPLOY_VERSION__
 */
class CwmsecretRedactorTest extends ProclaimTestCase
{
    /**
     * A key in the Google API key format, used only here.
     *
     * @var    string
     * @since  __DEPLOY_VERSION__
     */
    private const string KEY = 'AIzaSyProclaimTestKey0123456789abcdefgh';

    /**
     * Texts holding a credential, with what is left once it is removed.
     *
     * @return  array<string, array{string, string}>  Text, text without the credential
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function secrets(): array
    {
        $guzzle = 'cURL error 7: Failed to connect to youtube.googleapis.com port 443 via 127.0.0.1 after 0 ms: '
            . 'Could not connect to server (see https://curl.se/libcurl/c/libcurl-errors.html) for '
            . 'https://youtube.googleapis.com/youtube/v3/channels?part=snippet%2Cstatistics&id=UCx&key=';

        return [
            'a Guzzle connection error'  => [$guzzle . self::KEY, $guzzle . '***'],
            'a key first in the query'   => ['https://x.test/v3/videos?key=abc123&part=id', 'https://x.test/v3/videos?key=***&part=id'],
            'an access token'            => ['GET https://x.test/a?access_token=ya29.abc-DEF_1&alt=json', 'GET https://x.test/a?access_token=***&alt=json'],
            'an upper-case name'         => ['https://x.test/a?API_KEY=s3cr3t', 'https://x.test/a?API_KEY=***'],
            'a password'                 => ['https://x.test/a?user=me&password=hunter2', 'https://x.test/a?user=me&password=***'],
            'a URL in parentheses'       => ['(see https://x.test/a?key=abc)', '(see https://x.test/a?key=***)'],
            'a Google key outside a URL' => ['{"key": "' . self::KEY . '"}', '{"key": "***"}'],
            'an encoded Google key'      => ['url=https%3A%2F%2Fx.test%2F%3Fkey%3D' . self::KEY, 'url=https%3A%2F%2Fx.test%2F%3Fkey%3D***'],
            'a bearer token'             => ['Authorization: Bearer ya29.a0AfH6SM-abc_DEF', 'Authorization: Bearer ***'],
        ];
    }

    /**
     * The credential is replaced by the mask, and the rest of the text kept.
     *
     * @param   string  $text      Text holding a credential
     * @param   string  $expected  The text without it
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[DataProvider('secrets')]
    #[TestDox('$_dataName loses its credential')]
    public function testTheCredentialIsRemoved(string $text, string $expected): void
    {
        $this->assertSame($expected, CwmsecretRedactor::redact($text));
    }

    /**
     * Texts that hold no credential, including parameters whose names only
     * resemble one.
     *
     * @return  array<string, array{string}>  A text with no credential in it
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function plainText(): array
    {
        return [
            'a page token'          => ['https://youtube.googleapis.com/youtube/v3/search?pageToken=CAUQAA&part=id'],
            'names ending in key'   => ['https://x.test/a?monkey=1&key_hint=2'],
            'an API error'          => ['API key not valid. Please pass a valid API key.'],
            'a word starting AIza'  => ['AIzaShort'],
            'a message with no URL' => ['Could not resolve host: youtube.googleapis.com'],
        ];
    }

    /**
     * A text with no credential comes back unchanged.
     *
     * @param   string  $text  A text with no credential in it
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[DataProvider('plainText')]
    #[TestDox('$_dataName is left alone')]
    public function testTextWithoutACredentialIsLeftAlone(string $text): void
    {
        $this->assertSame($text, CwmsecretRedactor::redact($text));
    }

    /**
     * Scrubbing rewrites the messages of an exception and of the one before
     * it, and keeps the objects, their classes and their codes.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('scrubbing rewrites messages and keeps the exceptions')]
    public function testScrubbingRewritesMessagesAndKeepsTheExceptions(): void
    {
        $previous = new \RuntimeException('inner https://x.test/?key=abc');
        $error    = new \LogicException('outer https://x.test/?token=t0k', 42, $previous);

        CwmsecretRedactor::scrub($error);

        $this->assertSame('outer https://x.test/?token=***', $error->getMessage());
        $this->assertSame(42, $error->getCode());
        $this->assertSame($previous, $error->getPrevious());
        $this->assertSame('inner https://x.test/?key=***', $previous->getMessage());
    }

    /**
     * An error, not only an exception, has its message scrubbed.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('an error has its message scrubbed')]
    public function testAnErrorHasItsMessageScrubbed(): void
    {
        $error = new \TypeError('bad call to https://x.test/?key=' . self::KEY);

        CwmsecretRedactor::scrub($error);

        $this->assertSame('bad call to https://x.test/?key=***', $error->getMessage());
    }
}
