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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * Every language file this repository ships reaches the site, under a tag a
 * Joomla language pack uses.
 *
 * A manifest installs language files two ways. `languages` copies the files it
 * names into Joomla's own language folder, and only when that folder already
 * exists. A `language` folder in `files` copies the whole folder into the
 * extension's directory, where Joomla looks next. The schemaorg and webservices
 * plugins named only their en-GB files and copied no folder, so their other
 * languages were packed and never installed.
 *
 * Norwegian sat under no-NO, while Joomla's Norwegian (Bokmål) pack is nb-NO,
 * so no site ever loaded it. The package itself zipped and installed only its
 * en-GB file.
 *
 * @since  __DEPLOY_VERSION__
 */
class LanguageInstallTest extends ProclaimTestCase
{
    /**
     * Tags no Joomla language pack uses, each with the tag that pack does use.
     *
     * @var    array<string, string>
     * @since  __DEPLOY_VERSION__
     */
    private const array UNPUBLISHED_TAGS = [
        'no-NO' => 'nb-NO',
    ];

    /**
     * Trees that are other repositories, dependencies or build output, skipped
     * when looking for language folders.
     *
     * @var    string[]
     * @since  __DEPLOY_VERSION__
     */
    private const array SKIP = [
        '/.git/',
        '/libraries/',
        '/vendor/',
        '/node_modules/',
        '/build/dist/',
        '/plugins/content/scripturelinks/',
    ];

    /**
     * Repository root.
     *
     * @return  string  Absolute path, without a trailing slash
     *
     * @since   __DEPLOY_VERSION__
     */
    private static function root(): string
    {
        return \dirname(__DIR__, 3);
    }

    /**
     * Collapse `.` segments and doubled slashes in a repository-relative path.
     *
     * @param   string  $path  Path relative to the repository root
     *
     * @return  string  The same path without `.` segments or empty segments
     *
     * @since   __DEPLOY_VERSION__
     */
    private static function normalise(string $path): string
    {
        $parts = array_filter(explode('/', $path), static fn (string $part): bool => $part !== '' && $part !== '.');

        return implode('/', $parts);
    }

    /**
     * One case per manifest that has a language folder beside it.
     *
     * The component's translations sit in admin/language and install through its
     * administration files; a module's or plugin's sit in its own language folder.
     *
     * @return  array<string, array{0: string, 1: string}>  Manifest path and the language folder it
     *                                                      must install, both repository-relative,
     *                                                      keyed by the manifest path
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function manifestProvider(): array
    {
        $root  = self::root();
        $cases = ['proclaim.xml' => ['proclaim.xml', 'admin/language']];

        foreach (array_merge(glob($root . '/modules/*/*/*.xml') ?: [], glob($root . '/plugins/*/*/*.xml') ?: []) as $file) {
            $manifest = substr($file, \strlen($root) + 1);

            if (str_starts_with($manifest, 'plugins/content/scripturelinks/')) {
                continue;
            }

            $xml = simplexml_load_string((string) file_get_contents($file));

            if ($xml === false || $xml->getName() !== 'extension') {
                continue;
            }

            $languageDir = \dirname($manifest) . '/language';

            if (is_dir($root . '/' . $languageDir)) {
                $cases[$manifest] = [$manifest, $languageDir];
            }
        }

        return $cases;
    }

    /**
     * One case per language folder this repository ships.
     *
     * @return  array<string, array{0: string}>  Tag folder, repository-relative, keyed by itself
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function languageFolderProvider(): array
    {
        $root  = self::root();
        $cases = [];

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveCallbackFilterIterator(
                new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
                static function (\SplFileInfo $entry) use ($root): bool {
                    if (!$entry->isDir()) {
                        return false;
                    }

                    $relative = '/' . substr(str_replace('\\', '/', $entry->getPathname()), \strlen($root) + 1) . '/';

                    foreach (self::SKIP as $skip) {
                        if (str_contains($relative, $skip)) {
                            return false;
                        }
                    }

                    return true;
                }
            ),
            \RecursiveIteratorIterator::SELF_FIRST
        );

        foreach ($iterator as $entry) {
            $path = str_replace('\\', '/', $entry->getPathname());

            if (basename(\dirname($path)) === 'language') {
                $relative         = substr($path, \strlen($root) + 1);
                $cases[$relative] = [$relative];
            }
        }

        ksort($cases);

        return $cases;
    }

    /**
     * The manifest installs every file in its language folder, by copying the
     * folder or by naming each file.
     *
     * @param   string  $manifest     Manifest path, repository-relative
     * @param   string  $languageDir  The language folder it must install, repository-relative
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[DataProvider('manifestProvider')]
    #[TestDox('$manifest installs every file in its language folder')]
    public function testManifestInstallsEveryShippedLanguageFile(string $manifest, string $languageDir): void
    {
        $root = self::root();
        $xml  = simplexml_load_string((string) file_get_contents($root . '/' . $manifest));
        $base = \dirname($manifest);

        $this->assertNotFalse($xml, $manifest . ' must be valid XML.');

        foreach ($xml->xpath('/extension/files | /extension/administration/files') ?: [] as $files) {
            $copied = self::normalise($base . '/' . $files['folder'] . '/language');

            foreach ($files->folder as $folder) {
                if ((string) $folder === 'language' && $copied === $languageDir) {
                    $this->addToAssertionCount(1);

                    return;
                }
            }
        }

        $listed = [];

        foreach ($xml->xpath('/extension/languages | /extension/administration/languages') ?: [] as $languages) {
            foreach ($languages->language as $file) {
                $listed[] = self::normalise($base . '/' . $languages['folder'] . '/' . $file);
            }
        }

        $shipped = array_map(
            static fn (string $file): string => substr($file, \strlen($root) + 1),
            glob($root . '/' . $languageDir . '/*/*.ini') ?: []
        );

        $this->assertNotSame([], $shipped, $languageDir . ' holds no language files.');
        $this->assertSame(
            [],
            array_values(array_diff($shipped, $listed)),
            $manifest . ' neither copies ' . $languageDir . ' nor names these files in its languages list, '
            . 'so no site ever gets them.'
        );
    }

    /**
     * The package zips and installs every file in build/language.
     *
     * `package.languageFiles` in cwm-build.config.json puts each file into the
     * zip, and the package manifest's languages list installs it from there.
     * Both named only en-GB, so the package's other translations reached no site.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \JsonException
     */
    #[TestDox('The package zips and installs every file in build/language')]
    public function testPackageShipsEveryLanguageFile(): void
    {
        $root    = self::root();
        $config  = json_decode((string) file_get_contents($root . '/cwm-build.config.json'), true, 512, JSON_THROW_ON_ERROR);
        $shipped = array_map(
            static fn (string $file): string => substr($file, \strlen($root . '/build/')),
            glob($root . '/build/language/*/*.ini') ?: []
        );

        $zipped = [];

        foreach ($config['package']['languageFiles'] ?? [] as $entry) {
            $this->assertSame('build/' . $entry['to'], $entry['from'], $entry['from'] . ' is zipped to another path.');
            $zipped[] = $entry['to'];
        }

        $xml = simplexml_load_string((string) file_get_contents($root . '/' . $config['package']['manifest']));

        $this->assertNotFalse($xml, $config['package']['manifest'] . ' must be valid XML.');

        $installed = [];

        foreach ($xml->xpath('/extension/languages') ?: [] as $languages) {
            foreach ($languages->language as $file) {
                $path = self::normalise($languages['folder'] . '/' . $file);

                $this->assertSame(basename(\dirname($path)), (string) $file['tag'], $path . ' is installed under another tag.');
                $installed[] = $path;
            }
        }

        sort($shipped);
        sort($zipped);
        sort($installed);

        $this->assertNotSame([], $shipped, 'build/language holds no language files.');
        $this->assertSame($shipped, $zipped, 'package.languageFiles must zip exactly the files in build/language.');
        $this->assertSame($shipped, $installed, 'The package manifest must install exactly the files in build/language.');
    }

    /**
     * A folder named for a tag no Joomla language pack uses is never read.
     *
     * @param   string  $folder  Tag folder, repository-relative
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[DataProvider('languageFolderProvider')]
    #[TestDox('$folder is named for a tag Joomla installs')]
    public function testFolderUsesATagJoomlaInstalls(string $folder): void
    {
        $tag = basename($folder);

        $this->assertArrayNotHasKey(
            $tag,
            self::UNPUBLISHED_TAGS,
            $folder . " is never loaded: Joomla's pack for this language is " . (self::UNPUBLISHED_TAGS[$tag] ?? '') . '.'
        );
    }

    /**
     * A file named with a tag prefix carries its own folder's tag.
     *
     * Joomla reads `<tag>.<extension>.ini` from the active tag's folder, so a file
     * left with another tag's prefix sits in the right place and is never read.
     * Files without a prefix are the newer form and need no check.
     *
     * @param   string  $folder  Tag folder, repository-relative
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[DataProvider('languageFolderProvider')]
    #[TestDox('Prefixed files in $folder carry its tag')]
    public function testPrefixedFilesCarryTheirFolderTag(string $folder): void
    {
        $tag   = basename($folder);
        $files = array_map('basename', glob(self::root() . '/' . $folder . '/*.ini') ?: []);

        $this->assertNotSame([], $files, $folder . ' holds no language files.');

        foreach ($files as $file) {
            if (preg_match('/^([a-z]{2,3}-[A-Z]{2})\./', $file, $match)) {
                $this->assertSame($tag, $match[1], $folder . '/' . $file . ' is named for another tag.');
            }
        }
    }
}
