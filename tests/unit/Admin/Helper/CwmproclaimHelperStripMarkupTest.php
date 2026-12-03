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
}
