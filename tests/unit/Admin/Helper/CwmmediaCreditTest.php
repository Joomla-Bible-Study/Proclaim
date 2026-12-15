<?php

/**
 * Unit tests for CwmmediaCredit
 *
 * @package    Proclaim.UnitTest
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

namespace CWM\Component\Proclaim\Tests\Admin\Helper;

use CWM\Component\Proclaim\Administrator\Helper\CwmmediaCredit;
use CWM\Component\Proclaim\Tests\ProclaimTestCase;
use Joomla\Registry\Registry;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * A media file's credit is kept as plain text with an optional https link,
 * and printed escaped under its player.
 *
 * @since  __DEPLOY_VERSION__
 */
#[CoversClass(CwmmediaCredit::class)]
class CwmmediaCreditTest extends ProclaimTestCase
{
    /**
     * Entered credit text, with the text that is kept.
     *
     * @return  array<string, array{mixed, string}>  What was entered, what is kept
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function texts(): array
    {
        return [
            'plain text'               => ['Courtesy of the U.S. Marine Band', 'Courtesy of the U.S. Marine Band'],
            'markup removed'           => ['Video: <a href="x">Jesus Film Project®</a>', 'Video: Jesus Film Project®'],
            'a less-than sign kept'    => ['Love<3 Ministries', 'Love<3 Ministries'],
            'whitespace made single'   => ["  Courtesy\n\tof\r\nthe band  ", 'Courtesy of the band'],
            'control characters'       => ["Band\x00\x07 recording", 'Band recording'],
            'quotes kept for escaping' => ['"The" band\'s', '"The" band\'s'],
            'only markup'              => ['<b></b>', ''],
            'a number'                 => [2026, '2026'],
            'an array'                 => [['Band'], ''],
            'null'                     => [null, ''],
        ];
    }

    /**
     * Markup, control characters and spare whitespace go; the words stay.
     *
     * @param   mixed   $entered   What was entered
     * @param   string  $expected  What is kept
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[DataProvider('texts')]
    #[TestDox('cleanText() keeps the words of $_dataName')]
    public function testCleanText(mixed $entered, string $expected): void
    {
        $this->assertSame($expected, CwmmediaCredit::cleanText($entered));
    }

    /**
     * Text longer than the limit is cut to it, by characters, not bytes.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testCleanTextCutsToTheLimitByCharacters(): void
    {
        $kept = CwmmediaCredit::cleanText(str_repeat('é', CwmmediaCredit::MAX_TEXT + 10));

        $this->assertSame(CwmmediaCredit::MAX_TEXT, mb_strlen($kept));
        $this->assertTrue(mb_check_encoding($kept, 'UTF-8'));
    }

    /**
     * Links, with whether each may be kept.
     *
     * @return  array<string, array{mixed, bool}>  The link, whether it may be kept
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function urls(): array
    {
        return [
            'https'                => ['https://www.jesusfilm.org', true],
            'https with a path'    => ['https://www.jesusfilm.org/watch?id=1#t', true],
            'upper-case scheme'    => ['HTTPS://example.org/', true],
            'http'                 => ['http://www.jesusfilm.org', false],
            'javascript'           => ['javascript:alert(1)', false],
            'data'                 => ['data:text/html,<b>x</b>', false],
            'protocol-relative'    => ['//www.jesusfilm.org', false],
            'no scheme'            => ['www.jesusfilm.org', false],
            'no host'              => ['https:///path', false],
            'user and password'    => ['https://user:pass@example.org/', false],
            'a space'              => ['https://example.org/a b', false],
            'a newline'            => ["https://example.org/\nx", false],
            'a quote breaking out' => ['https://example.org/"onmouseover="x', false],
            'an angle bracket'     => ['https://example.org/<script>', false],
            'a backslash'          => ['https://example.org\\@evil.example/', false],
            'too long'             => ['https://example.org/' . str_repeat('a', CwmmediaCredit::MAX_URL), false],
            'empty'                => ['', false],
            'not a string'         => [['https://example.org'], false],
        ];
    }

    /**
     * Only an absolute https URL with a host, and no credentials, may be kept.
     *
     * @param   mixed  $url       The link
     * @param   bool   $expected  Whether it may be kept
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[DataProvider('urls')]
    #[TestDox('isValidUrl() on $_dataName')]
    public function testIsValidUrl(mixed $url, bool $expected): void
    {
        $this->assertSame($expected, CwmmediaCredit::isValidUrl($url));
    }

    /**
     * No credit text prints nothing, even with a link.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testRenderPrintsNothingWithoutText(): void
    {
        $this->assertSame('', CwmmediaCredit::render(new Registry([])));
        $this->assertSame('', CwmmediaCredit::render(new Registry(['credit' => '  ', 'credit_url' => 'https://example.org'])));
    }

    /**
     * The text is escaped, and linked to a valid link, escaped too.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testRenderEscapesAndLinks(): void
    {
        $html = CwmmediaCredit::render(new Registry([
            'credit'     => 'Video © "Jesus Film Project®" & friends',
            'credit_url' => 'https://www.jesusfilm.org/?a=1&b=2',
        ]));

        $this->assertSame(
            '<p class="proclaim-media-credit small text-body-secondary mt-1 mb-0">'
            . '<a href="https://www.jesusfilm.org/?a=1&amp;b=2" target="_blank" rel="noopener noreferrer">'
            . 'Video © &quot;Jesus Film Project®&quot; &amp; friends</a></p>',
            $html
        );
    }

    /**
     * Markup stored in the text is printed as text, never as markup, and an
     * invalid link leaves the text unlinked.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testRenderNeverPrintsMarkupOrABadLink(): void
    {
        $html = CwmmediaCredit::render(new Registry([
            'credit'     => 'Band <<b>img src=x onerror=alert(1)>',
            'credit_url' => 'javascript:alert(1)',
        ]));

        $this->assertStringNotContainsString('<img', $html);
        $this->assertStringNotContainsString('<a ', $html);
        $this->assertStringNotContainsString('javascript', $html);
        $this->assertStringContainsString('Band img src=x onerror=alert(1)&gt;', $html);
    }

    /**
     * A popup asks for the credit without the muted colour.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testRenderUnmutedForAPopup(): void
    {
        $html = CwmmediaCredit::render(new Registry(['credit' => 'Band']), false);

        $this->assertSame('<p class="proclaim-media-credit small mt-1 mb-0">Band</p>', $html);
    }
}
