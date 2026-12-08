<?php

/**
 * Part of Proclaim Package
 *
 * @package    Proclaim.UnitTest
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 */

namespace CWM\Component\Proclaim\Tests\Language;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * Every language value is quoted once, and nothing follows its closing quote.
 *
 * Joomla parses language files in PHP's raw INI mode. A value missing its
 * closing quote keeps the opening one, so English showed `"Upload`. A comment
 * after a value is dropped by Joomla, but the translation sync read it as part
 * of the value and translated it, so 22 translations showed text such as
 * `"Nastavit oprávnění" ; recenze`.
 *
 * @since  __DEPLOY_VERSION__
 */
class ValueQuotingTest extends TestCase
{
    /**
     * Trees that are other repositories, dependencies or build output.
     *
     * @var    string[]
     * @since  __DEPLOY_VERSION__
     */
    private const array SKIP = ['/libraries/', '/vendor/', '/node_modules/', '/build/dist/', '/plugins/content/scripturelinks/'];

    /**
     * A key line whose quoted value is followed by a comment.
     *
     * @var    string
     * @since  __DEPLOY_VERSION__
     */
    private const string TRAILING_COMMENT = '/^\s*[A-Z0-9_]+\s*=\s*".*"\s*;/';

    /**
     * Every language file this repository ships, en-GB included.
     *
     * @return  array<string, array{0: string}>  Absolute path, keyed by the repository-relative path
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function languageFileProvider(): array
    {
        $base  = \dirname(__DIR__, 3);
        $files = [];

        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS)
        );

        foreach ($it as $file) {
            $path = str_replace('\\', '/', $file->getPathname());

            if (!str_ends_with($path, '.ini') || !str_contains($path, '/language/')) {
                continue;
            }

            foreach (self::SKIP as $skip) {
                if (str_contains($path, $skip)) {
                    continue 2;
                }
            }

            $files[substr($path, \strlen($base) + 1)] = [$path];
        }

        ksort($files);

        return $files;
    }

    /**
     * No value, as Joomla reads it, begins with a quote.
     *
     * @param   string  $path  Absolute path of the language file
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[DataProvider('languageFileProvider')]
    #[TestDox('$path has no value that begins with a stray quote')]
    public function testNoValueBeginsWithAQuote(string $path): void
    {
        $strings = parse_ini_file($path, false, \INI_SCANNER_RAW);

        $this->assertIsArray($strings, 'Language file failed to parse: ' . $path);

        $problems = [];

        foreach ($strings as $key => $value) {
            if (str_starts_with((string) $value, '"')) {
                $problems[] = $key . ' reads as ' . $value;
            }
        }

        $this->assertSame([], $problems, implode("\n", $problems));
    }

    /**
     * No value line carries a comment after its closing quote.
     *
     * @param   string  $path  Absolute path of the language file
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[DataProvider('languageFileProvider')]
    #[TestDox('$path has no comment after a value')]
    public function testNoCommentFollowsAValue(string $path): void
    {
        $lines = preg_grep(self::TRAILING_COMMENT, file($path, \FILE_IGNORE_NEW_LINES) ?: []);

        $this->assertSame([], array_values($lines), 'A comment after a value: ' . implode(' | ', $lines));
    }
}
