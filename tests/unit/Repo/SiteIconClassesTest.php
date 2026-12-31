<?php

/**
 * Site-side code names icons with Font Awesome classes, not Joomla's icon-*.
 *
 * Joomla's icon-* classes are defined only in joomla-fontawesome.css. The
 * fontawesome asset Proclaim depends on resolves to the plain Font Awesome
 * stylesheet in core, which has no icon-* rules; Cassiopeia hides that by
 * redefining the asset. On any other template an icon-* class renders blank.
 * The administrator loads joomla-fontawesome through Atum, so only the site
 * tree, the site modules and the plugins are held to this.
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
use PHPUnit\Framework\Attributes\TestDox;

/**
 * No site layout, site module or plugin emits a Joomla icon-* class.
 *
 * @since  __DEPLOY_VERSION__
 */
class SiteIconClassesTest extends ProclaimTestCase
{
    /**
     * Shipped trees whose output reaches the site.
     *
     * @var    string[]
     * @since  __DEPLOY_VERSION__
     */
    private const ROOTS = ['site', 'modules/site', 'plugins'];

    /**
     * Third-party code and submodules, which this repository does not write.
     *
     * @var    string[]
     * @since  __DEPLOY_VERSION__
     */
    private const SKIP = ['/vendor/', '/node_modules/', '/plugins/content/cwmscripture/'];

    /**
     * A Joomla icon class: icon- and a letter, not part of a longer name.
     *
     * The lookbehind keeps names such as proclaim-icon-sm out.
     *
     * @var    string
     * @since  __DEPLOY_VERSION__
     */
    private const PATTERN = '/(?<![\w-])icon-[a-z]/';

    /**
     * Every PHP file the rule covers, read from this checkout.
     *
     * @return  string[]  Absolute paths of every PHP file to inspect.
     *
     * @since   __DEPLOY_VERSION__
     */
    private static function sourceFiles(): array
    {
        $base  = \dirname(__DIR__, 3);
        $files = [];

        foreach (self::ROOTS as $root) {
            if (!is_dir($base . '/' . $root)) {
                continue;
            }

            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($base . '/' . $root));

            foreach ($it as $file) {
                $path = $file->getPathname();

                if (!str_ends_with($path, '.php')) {
                    continue;
                }

                foreach (self::SKIP as $skip) {
                    if (str_contains($path, $skip)) {
                        continue 2;
                    }
                }

                $files[] = $path;
            }
        }

        return $files;
    }

    /**
     * No site-facing file names a Joomla icon-* class.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('No site layout, site module or plugin uses a Joomla icon-* class')]
    public function testNoJoomlaIconClasses(): void
    {
        $base     = \dirname(__DIR__, 3);
        $offences = [];

        foreach (self::sourceFiles() as $path) {
            $lines = file($path);

            if ($lines === false) {
                continue;
            }

            foreach ($lines as $number => $line) {
                if (preg_match(self::PATTERN, $line)) {
                    $offences[] = str_replace($base . '/', '', $path) . ':' . ($number + 1);
                }
            }
        }

        $this->assertSame(
            [],
            $offences,
            'icon-* classes are blank on templates that do not load joomla-fontawesome.css. Use the fa-solid name.'
        );
    }

    /**
     * A scan that matches nothing proves nothing; this pins that it sees the
     * tree and tells an icon-* class from a longer name.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('The scan reads real files and tells icon-* from a longer class name')]
    public function testScanIsNotVacuous(): void
    {
        $this->assertGreaterThan(100, \count(self::sourceFiles()), 'The scan should see the site source tree');

        $this->assertSame(1, preg_match(self::PATTERN, '<span class="icon-user icon-fw"></span>'));
        $this->assertSame(1, preg_match(self::PATTERN, "\$icon = \$params->get('icon', 'icon-play');"));
        $this->assertSame(0, preg_match(self::PATTERN, '<span class="fa-solid fa-user fa-fw"></span>'));
        $this->assertSame(0, preg_match(self::PATTERN, '<div class="proclaim-icon-sm"></div>'));
        $this->assertSame(0, preg_match(self::PATTERN, '<span class="platform-icon-preview"></span>'));
    }
}
