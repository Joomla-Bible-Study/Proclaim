<?php

/**
 * Proclaim styles the icon-* classes that Joomla's own layouts print on its pages.
 *
 * Joomla's search tools bar and pagination links still use icon-* classes,
 * which only joomla-fontawesome.css defines. Templates other than Cassiopeia
 * often don't load it, so cwmcore.css draws the ones Proclaim pages show.
 *
 * @package    Proclaim.UnitTest
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 *
 * @since __DEPLOY_VERSION__
 */

namespace CWM\Component\Proclaim\Tests\Repo;

use CWM\Component\Proclaim\Tests\ProclaimTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Checks cwmcore.css for a glyph rule per core-layout icon class.
 *
 * @since  __DEPLOY_VERSION__
 */
class CoreLayoutIconsTest extends ProclaimTestCase
{
    /**
     * The icon classes Joomla's search tools and pagination layouts print, with
     * the Font Awesome code point each one is drawn with.
     *
     * @return  array<string, array{0: string, 1: string}>  Each class with its code point
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function iconProvider(): array
    {
        return [
            'search button' => ['icon-search', 'f002'],
            'filter toggle' => ['icon-angle-down', 'f107'],
            'previous page' => ['icon-angle-left', 'f104'],
            'next page'     => ['icon-angle-right', 'f105'],
            'first page'    => ['icon-angle-double-left', 'f100'],
            'last page'     => ['icon-angle-double-right', 'f101'],
        ];
    }

    /**
     * Each class has a content rule inside Proclaim's page wrapper and is in the
     * shared rule that sets the Font Awesome font.
     *
     * @param   string  $class      The icon-* class
     * @param   string  $codePoint  The Font Awesome code point, without the backslash
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[DataProvider('iconProvider')]
    public function testClassIsDrawnWithFontAwesome(string $class, string $codePoint): void
    {
        $css = (string) file_get_contents(\dirname(__DIR__, 3) . '/build/media_source/css/cwmcore.css');

        $this->assertMatchesRegularExpression(
            '/\.com-proclaim \.' . preg_quote($class, '/') . '::before\s*\{\s*content:\s*"\\\\' . $codePoint . '";/',
            $css,
            $class . ' has no glyph rule'
        );
        $this->assertMatchesRegularExpression(
            '/\.com-proclaim \.' . preg_quote($class, '/') . '::before[^{]*\{[^}]*font-family:\s*"Font Awesome 6 Free"/s',
            $css,
            $class . ' is not in the rule that sets the Font Awesome font'
        );
    }
}
