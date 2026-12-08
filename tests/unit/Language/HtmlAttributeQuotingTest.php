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
 * An HTML attribute in a language string has one pair of quotes around its
 * value, never doubled ones.
 *
 * Joomla parses language files in raw mode, which keeps `""` as written. The
 * 9.x upgrade notice wrote its link as `href=""%s""`, so a browser read an
 * empty href followed by a junk attribute, and the link led nowhere. German
 * wrote `href="%s""`, which only worked because the stray quote came last.
 *
 * @since  __DEPLOY_VERSION__
 */
class HtmlAttributeQuotingTest extends TestCase
{
    /**
     * An attribute whose value opens with doubled quotes and goes on, as in
     * `href=""%s""`, or closes with them, as in `href="%s""`. An empty value
     * such as `alt=""` is left alone.
     *
     * @var    string
     * @since  __DEPLOY_VERSION__
     */
    private const string DOUBLED = '/<[a-z][^>]*?\s([a-z][a-z-]*)=(?:""[^"\s>]|"[^"]*"")/i';

    /**
     * Trees that are other repositories, dependencies or build output.
     *
     * @var    string[]
     * @since  __DEPLOY_VERSION__
     */
    private const array SKIP = ['/libraries/', '/vendor/', '/node_modules/', '/build/dist/', '/plugins/content/scripturelinks/'];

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
     * The attributes in a value that open with doubled quotes.
     *
     * @param   string  $value  A raw language string
     *
     * @return  string[]  The attribute names, in order
     *
     * @since   __DEPLOY_VERSION__
     */
    private static function doubledAttributes(string $value): array
    {
        preg_match_all(self::DOUBLED, $value, $matches);

        return $matches[1];
    }

    /**
     * The detector catches a doubled-quote link and leaves an empty value alone.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('A doubled-quote attribute is caught, and an empty one is not')]
    public function testTheDetector(): void
    {
        $this->assertSame(['href'], self::doubledAttributes('Go to the <a href=""%s"">Admin Center</a>.'));
        $this->assertSame(['href'], self::doubledAttributes('Gehen Sie zum <a href="%s"">Admin Center</a>.'));
        $this->assertSame([], self::doubledAttributes('Go to the <a href="%s">Admin Center</a>.'));
        $this->assertSame([], self::doubledAttributes('<img src="%s" alt="">'));
        $this->assertSame([], self::doubledAttributes('<img alt="" title="%s">'));
    }

    /**
     * No value in the file writes an HTML attribute with doubled quotes.
     *
     * @param   string  $path  Absolute path of the language file
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[DataProvider('languageFileProvider')]
    #[TestDox('$path writes no HTML attribute with doubled quotes')]
    public function testNoAttributeOpensWithDoubledQuotes(string $path): void
    {
        $strings = parse_ini_file($path, false, \INI_SCANNER_RAW);

        $this->assertIsArray($strings, 'Language file failed to parse: ' . $path);

        $problems = [];

        foreach ($strings as $key => $value) {
            foreach (self::doubledAttributes((string) $value) as $attribute) {
                $problems[] = $key . ': ' . $attribute . '=""…"" is read as an empty ' . $attribute;
            }
        }

        $this->assertSame([], $problems, implode("\n", $problems));
    }
}
