<?php

/**
 * Part of Proclaim Package
 *
 * @package    Proclaim.UnitTest
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 */

namespace CWM\Component\Proclaim\Tests\Repo;

use CWM\Component\Proclaim\Tests\ProclaimTestCase;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * No template opens a `<form>` while another is still open.
 *
 * HTML does not allow a form inside a form. The browser drops the inner
 * `<form>` tag, so its action and method are lost and its buttons submit the
 * outer form instead. Nothing errors and the page looks right; the button just
 * posts somewhere else. The Control Panel's demo-content card did this: its
 * removal form sat inside adminForm, so "Remove demo content now" reloaded the
 * Control Panel and removed nothing.
 *
 * A button inside an outer form that needs another target uses `formaction`.
 *
 * @since __DEPLOY_VERSION__
 */
class FormsAreNotNestedTest extends ProclaimTestCase
{
    /**
     * Trees whose markup reaches a browser.
     *
     * @var    array<int, string>
     * @since  __DEPLOY_VERSION__
     */
    private const array ROOTS = ['site', 'admin/tmpl', 'admin/layouts', 'modules', 'plugins'];

    /**
     * Every PHP template under ROOTS.
     *
     * @return  array<int, string>  Absolute paths, vendor and library folders skipped
     *
     * @since  __DEPLOY_VERSION__
     */
    private static function templates(): array
    {
        $base  = \dirname(__DIR__, 3);
        $files = [];

        foreach (self::ROOTS as $root) {
            if (!is_dir($base . '/' . $root)) {
                continue;
            }

            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($base . '/' . $root));

            foreach ($it as $file) {
                $path = str_replace('\\', '/', $file->getPathname());

                if (!str_ends_with($path, '.php') || str_contains($path, '/vendor/') || str_contains($path, '/libraries/')) {
                    continue;
                }

                $files[] = $path;
            }
        }

        return $files;
    }

    /**
     * Walks each file's `<form` and `</form` tags in order and reports any
     * opening tag met while a form is already open.
     *
     * ⚠️ A per-file check. A layout that renders a form and is included inside
     * another template's form escapes it; such a layout should say so in its
     * own docblock.
     *
     * @return  void
     *
     * @since  __DEPLOY_VERSION__
     */
    #[TestDox('No template opens a form inside another form')]
    public function testNoTemplateNestsAForm(): void
    {
        $base     = \dirname(__DIR__, 3);
        $offences = [];
        $forms    = 0;

        foreach (self::templates() as $path) {
            $source = (string) file_get_contents($path);

            if (stripos($source, '<form') === false) {
                continue;
            }

            // Comments mention forms too; a comment is not markup.
            $markup = (string) preg_replace('#/\*.*?\*/|(?<!:)//[^\n]*|<!--.*?-->#s', '', $source);

            preg_match_all('#<(/?)form\b#i', $markup, $matches, PREG_OFFSET_CAPTURE);

            $depth = 0;

            foreach ($matches[1] as [$slash, $offset]) {
                if ($slash === '/') {
                    $depth = max(0, $depth - 1);

                    continue;
                }

                $forms++;

                if ($depth > 0) {
                    $offences[] = \sprintf(
                        '%s:%d  <form> opened inside another <form>',
                        substr($path, \strlen($base) + 1),
                        substr_count(substr($markup, 0, $offset), "\n") + 1
                    );
                }

                $depth++;
            }
        }

        // Not a silent pass over an empty scan.
        $this->assertGreaterThan(10, $forms, 'Too few forms found; the scan is broken, not the markup.');

        $this->assertSame(
            [],
            $offences,
            "The browser drops a form nested in another, and its buttons submit the outer one.\n"
            . "Give the button a formaction instead.\n"
            . implode("\n", $offences)
        );
    }
}
