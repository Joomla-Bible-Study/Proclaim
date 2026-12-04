<?php

/**
 * Part of Proclaim Package
 * @package    Proclaim.UnitTest
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 */

namespace CWM\Component\Proclaim\Tests\Repo;

use CWM\Component\Proclaim\Tests\ProclaimTestCase;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * The YouTube API key travels in request URLs, and a failed request is
 * reported with its URL. So every path that sends the key removes it from the
 * error: every Google client is built by CWMAddonYoutube::newGoogleClient(),
 * which adds a redacting handler, and the one keyed request made without the
 * Google client scrubs its own transport error.
 *
 * @since  __DEPLOY_VERSION__
 */
class YoutubeApiKeyErrorTextTest extends ProclaimTestCase
{
    /**
     * The folders that hold Proclaim's own PHP, relative to the repository root.
     *
     * @var    string[]
     * @since  __DEPLOY_VERSION__
     */
    private const array FOLDERS = ['admin', 'site', 'modules', 'plugins', 'api'];

    /**
     * The file that holds the factory.
     *
     * @var    string
     * @since  __DEPLOY_VERSION__
     */
    private const string FACTORY_FILE = 'admin/src/Addons/Servers/Youtube/CWMAddonYoutube.php';

    /**
     * Outside vendor code, a Google client is built in one place only: the
     * factory, which adds the redacting handler.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \JsonException
     */
    #[TestDox('a Google client is built only by the redacting factory')]
    public function testAGoogleClientIsBuiltOnlyByTheRedactingFactory(): void
    {
        $root  = \dirname(__DIR__, 3);
        $found = [];

        foreach (self::FOLDERS as $folder) {
            $files = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($root . '/' . $folder, \FilesystemIterator::SKIP_DOTS)
            );

            foreach ($files as $file) {
                $path = substr($file->getPathname(), \strlen($root) + 1);

                if (!str_ends_with($path, '.php') || str_contains($path, '/vendor/')) {
                    continue;
                }

                $source = (string) file_get_contents($file->getPathname());

                if (preg_match_all('/new\s+\\\\?Google[\\\\_]Client\s*\(/', $source, $matches, PREG_OFFSET_CAPTURE)) {
                    foreach ($matches[0] as [, $offset]) {
                        $found[] = [$path, $offset];
                    }
                }
            }
        }

        $this->assertCount(1, $found, 'A Google client is built outside the factory: ' . json_encode($found, JSON_THROW_ON_ERROR));
        $this->assertSame(self::FACTORY_FILE, $found[0][0]);

        $source = (string) file_get_contents($root . '/' . self::FACTORY_FILE);
        $start  = strpos($source, 'private static function newGoogleClient(');
        $end    = strpos($source, "\n    }\n", (int) $start);

        $this->assertNotFalse($start, 'The factory is gone.');
        $this->assertGreaterThan($start, $found[0][1], 'The one Google client is not built in the factory.');
        $this->assertLessThan($end, $found[0][1], 'The one Google client is not built in the factory.');

        $factory = substr($source, (int) $start, (int) $end - (int) $start);

        $this->assertStringContainsString('CwmsecretRedactor::scrub($reason)', $factory);
        $this->assertStringContainsString("'proclaim_redact_credentials'", $factory);
    }

    /**
     * A Google service is always built from a client. Given a config array, or
     * nothing, a service builds a Google client of its own, outside the
     * factory and without its handler.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('a Google service is always built from a client')]
    public function testAGoogleServiceIsAlwaysBuiltFromAClient(): void
    {
        $root      = \dirname(__DIR__, 3);
        $fromVar   = 0;
        $ownClient = [];

        foreach (self::FOLDERS as $folder) {
            $files = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($root . '/' . $folder, \FilesystemIterator::SKIP_DOTS)
            );

            foreach ($files as $file) {
                $path = substr($file->getPathname(), \strlen($root) + 1);

                if (!str_ends_with($path, '.php') || str_contains($path, '/vendor/')) {
                    continue;
                }

                $source = (string) file_get_contents($file->getPathname());
                $fromVar += preg_match_all('/new\s+\\\\?(?:Google\\\\Service\\\\[A-Za-z\\\\]+|YouTube)\s*\(\s*\$/', $source);

                if (preg_match('/new\s+\\\\?(?:Google\\\\Service\\\\[A-Za-z\\\\]+|YouTube)\s*\(\s*(?:\[|\)|array\s*\()/', $source)) {
                    $ownClient[] = $path;
                }
            }
        }

        $this->assertGreaterThan(10, $fromVar, 'Too few Google services were found for the check to mean anything.');
        $this->assertSame([], $ownClient, 'These files build a Google service that makes its own client.');
    }

    /**
     * The AI helper's YouTube request, which puts the key in its URL without
     * the Google client, scrubs a transport error before it leaves.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('the AI helper\'s keyed request scrubs its transport error')]
    public function testTheAiHelpersKeyedRequestScrubsItsTransportError(): void
    {
        $source = (string) file_get_contents(\dirname(__DIR__, 3) . '/admin/src/Helper/CwmaiHelper.php');

        $this->assertMatchesRegularExpression(
            '/\'&key=\' \. urlencode\(\$apiKey\);\s*try \{\s*\$response = \$http->get\(\$url, \[], self::HTTP_TIMEOUT\);\s*'
            . '} catch \(\\\\RuntimeException \$e\) \{\s*(?:\/\/[^\n]*\s*)?CwmsecretRedactor::scrub\(\$e\);\s*throw \$e;/',
            $source
        );
    }
}
