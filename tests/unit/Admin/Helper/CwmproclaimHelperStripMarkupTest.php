<?php

/**
 * Unit tests for CwmproclaimHelper::stripMarkup()
 *
 * @package    Proclaim.UnitTest
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

namespace CWM\Component\Proclaim\Tests\Admin\Helper;

use CWM\Component\Proclaim\Administrator\Helper\CwmproclaimHelper;
use CWM\Component\Proclaim\Tests\ProclaimTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * Markup is removed from a plain-text value the way a browser reads it: what
 * would open a tag, a comment or a processing instruction goes, and a "<" that
 * a browser shows as text stays, with everything after it.
 *
 * @since  __DEPLOY_VERSION__
 */
class CwmproclaimHelperStripMarkupTest extends ProclaimTestCase
{
    /**
     * Values holding markup, with what is left once it is removed.
     *
     * @return  array<string, array{string, string}>  Value, value without its markup
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function markup(): array
    {
        return [
            'tags around words'            => ['Faith & Works <img src=x onerror=alert(1)><em>today</em>', 'Faith & Works today'],
            'a script element'             => ['<script>alert(1)</script>Prayer', 'alert(1)Prayer'],
            'a tag never closed'           => ['Grace <img src=x onerror=alert(1)//', 'Grace '],
            'an end tag'                   => ['Grace</b>', 'Grace'],
            'a comment'                    => ['Grace<!-- hidden -->', 'Grace'],
            'an instruction'               => ['Grace<?php echo 1; ?>', 'Grace'],
            'an upper-case tag'            => ['Grace<IMG SRC=x ONERROR=alert(1)>', 'Grace'],
            'a tag after a less-than sign' => ['1<2 <b>bold</b>', '1<2 bold'],
            'a tag that would rebuild one' => ['<<b>img src=x onerror=alert(1)>', 'img src=x onerror=alert(1)>'],
            'tags nested to rebuild one'   => ['Grace <<<b>b>b>img src=x onerror=alert(1)>', 'Grace b>b>img src=x onerror=alert(1)>'],
            'a tag split by another'       => ['<scr<b>ipt>alert(1)</script>', 'ipt>alert(1)'],
        ];
    }

    /**
     * The markup is removed and the words around it are kept.
     *
     * @param   string  $value     A value holding markup
     * @param   string  $expected  The value without its markup
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[DataProvider('markup')]
    #[TestDox('$_dataName is removed')]
    public function testMarkupIsRemoved(string $value, string $expected): void
    {
        $this->assertSame($expected, CwmproclaimHelper::stripMarkup($value));
    }

    /**
     * Values a browser shows as text, each holding a "<" or ">" that opens
     * nothing.
     *
     * @return  array<string, array{string}>  A value with no markup in it
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function text(): array
    {
        return [
            'a heart'              => ['Love<3'],
            'a comparison'         => ['Why 1<2 matters'],
            'less than or equal'   => ['a<=b'],
            'a spaced less-than'   => ['a < b'],
            'a trailing less-than' => ['Faith <'],
            'a greater-than'       => ['5 > 3'],
            'an escaped tag'       => ['&lt;b&gt;'],
            'an ampersand'         => ['Faith & Works'],
            'a shift'              => ['x << y'],
            'a doubled less-than'  => ['1<<2'],
        ];
    }

    /**
     * A value with no markup in it comes back unchanged.
     *
     * @param   string  $value  A value a browser shows as text
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[DataProvider('text')]
    #[TestDox('$_dataName is kept')]
    public function testTextIsKept(string $value): void
    {
        $this->assertSame($value, CwmproclaimHelper::stripMarkup($value));
    }

    /**
     * No value leaves a "<" that a browser would read as the start of a tag,
     * comment or processing instruction, even where removing one tag brings a
     * "<" and a letter together. Every string of up to six characters made of
     * the symbols that matter is tried.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('nothing is left that could open markup')]
    public function testNothingIsLeftThatCouldOpenMarkup(): void
    {
        $symbols = ['<', '>', 'b', '/', '!', '?', ' '];
        $level   = [''];
        $open    = [];
        $tried   = 0;

        for ($length = 1; $length <= 6; $length++) {
            $next = [];

            foreach ($level as $prefix) {
                foreach ($symbols as $symbol) {
                    $value  = $prefix . $symbol;
                    $next[] = $value;
                    $tried++;

                    if (\count($open) < 5 && preg_match('/<[a-zA-Z\/!?]/', CwmproclaimHelper::stripMarkup($value))) {
                        $open[] = $value;
                    }
                }
            }

            $level = $next;
        }

        $this->assertSame(137256, $tried);
        $this->assertSame([], $open, 'These values still open markup once stripped.');
    }

    /**
     * A long run of "<" with no markup after it comes back whole, so the
     * expression reads it without failing and the fallback, which drops every
     * "<", is not used.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('a long run of less-than signs is kept whole')]
    public function testALongRunOfLessThanSignsIsKeptWhole(): void
    {
        $run = str_repeat('<', 200000) . ' end';

        $this->assertSame($run, CwmproclaimHelper::stripMarkup($run));
    }
}
