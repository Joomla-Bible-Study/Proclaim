<?php

/**
 * Unit tests for CwmpodcastFeedFile
 *
 * @package    Proclaim.UnitTest
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

namespace CWM\Component\Proclaim\Tests\Admin\Helper;

use CWM\Component\Proclaim\Administrator\Helper\CwmpodcastFeedFile;
use CWM\Component\Proclaim\Administrator\Table\CwmpodcastTable;
use CWM\Component\Proclaim\Site\Helper\Cwmpodcast;
use CWM\Component\Proclaim\Tests\ProclaimTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * A podcast's feed is written only to a feed's name under the site root, and
 * only over nothing or over a feed.
 *
 * No test here builds a feed: in the test harness the site root is the
 * repository, so a build would write into it. The rule is tested on its own,
 * the overwrite check on files in a folder of the test's own under the
 * system's temp directory, and the places that write or read a feed are
 * checked in their source.
 *
 * @since  __DEPLOY_VERSION__
 */
class CwmpodcastFeedFileTest extends ProclaimTestCase
{
    /**
     * The test's own folder.
     *
     * @var    string
     * @since  __DEPLOY_VERSION__
     */
    private string $root = '';

    /**
     * Make the test's folder.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Random\RandomException
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->root = sys_get_temp_dir() . '/proclaim-feed-file-' . bin2hex(random_bytes(4));

        mkdir($this->root, 0o700, true);
    }

    /**
     * Remove the test's folder and everything in it.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    protected function tearDown(): void
    {
        if ($this->root !== '' && is_dir($this->root)) {
            $items = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST
            );

            foreach ($items as $item) {
                $item->isDir() && !$item->isLink() ? rmdir($item->getPathname()) : unlink($item->getPathname());
            }

            rmdir($this->root);
        }

        parent::tearDown();
    }

    /**
     * Feed names a site may use, with the path each is written to.
     *
     * @return  array<string, array{0: string, 1: string}>  The stored name and its path from the site root
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function feedNames(): array
    {
        return [
            'the site root'               => ['audio.xml', 'audio.xml'],
            'a leading slash'             => ['/video.xml', 'video.xml'],
            'a folder of the site\'s own' => ['podcasts/audio.xml', 'podcasts/audio.xml'],
            'spaces and the media folder' => ['media/podcasts/Sunday Sermons.xml', 'media/podcasts/Sunday Sermons.xml'],
            'an rss name in upper case'   => ['Feed.RSS', 'Feed.RSS'],
            'backslashes'                 => ['images\\feeds\\audio.xml', 'images/feeds/audio.xml'],
            'letters beyond ASCII'        => ['Prédications/culte.xml', 'Prédications/culte.xml'],
        ];
    }

    /**
     * Names a feed may not use.
     *
     * @return  array<string, array{0: string}>  The stored name
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function refusedNames(): array
    {
        return [
            'nothing'                 => [''],
            'no extension'            => ['audio'],
            'PHP'                     => ['audio.php'],
            'PHP after a feed name'   => ['audio.xml.php'],
            'a parent folder'         => ['../audio.xml'],
            'a parent folder midway'  => ['images/../index.xml'],
            'a hidden file'           => ['.htaccess'],
            'a hidden folder'         => ['.feeds/audio.xml'],
            'an extension manifest'   => ['administrator/components/com_proclaim/access.xml'],
            'administrator, any case' => ['Administrator/feed.xml'],
            'components'              => ['components/com_proclaim/feed.xml'],
            'templates'               => ['templates/cassiopeia/templateDetails.xml'],
            'tmp'                     => ['tmp/feed.xml'],
            'Proclaim backups'        => ['media/com_proclaim/backup/feed.xml'],
            'a trailing slash'        => ['feeds/audio.xml/'],
            'an absolute path'        => ['/etc/passwd'],
            'a Windows drive'         => ['C:\\Windows\\feed.xml'],
        ];
    }

    /**
     * Each feed name a site may use is accepted, and written under the site root.
     *
     * @param   string  $filename  The stored name
     * @param   string  $relative  Its path from the site root
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[DataProvider('feedNames')]
    #[TestDox('a feed may use this name')]
    public function testAFeedMayUseThisName(string $filename, string $relative): void
    {
        $this->assertSame($relative, CwmpodcastFeedFile::normalise($filename));
        $this->assertSame('/site/root/' . $relative, CwmpodcastFeedFile::path($filename, '/site/root/'));
    }

    /**
     * Each other name is refused, and gives no path.
     *
     * @param   string  $filename  The stored name
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[DataProvider('refusedNames')]
    #[TestDox('a feed may not use this name')]
    public function testAFeedMayNotUseThisName(string $filename): void
    {
        $this->assertNull(CwmpodcastFeedFile::normalise($filename));
        $this->assertNull(CwmpodcastFeedFile::path($filename, '/site/root'));
    }

    /**
     * A feed may be written where nothing is, or over a feed, and over
     * nothing else: not a sitemap, not code, not a folder, not a link.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('a feed replaces nothing but a feed')]
    public function testAFeedReplacesNothingButAFeed(): void
    {
        $feed = "<?xml version=\"1.0\" encoding=\"utf-8\"?>\n<rss version=\"2.0\">\n<channel>\n\t<generator>Proclaim</generator>\n</channel>\n</rss>";

        file_put_contents($this->root . '/audio.xml', $feed);
        file_put_contents($this->root . '/sitemap.xml', '<?xml version="1.0"?><urlset></urlset>');
        file_put_contents($this->root . '/access.xml', '<?xml version="1.0"?><access component="com_proclaim"></access>');
        file_put_contents($this->root . '/index.php', '<?php // code');
        mkdir($this->root . '/folder.xml');
        symlink($this->root . '/audio.xml', $this->root . '/link.xml');

        $this->assertTrue(CwmpodcastFeedFile::mayWrite($this->root . '/new.xml'), 'Nothing is there yet.');
        $this->assertTrue(CwmpodcastFeedFile::mayWrite($this->root . '/audio.xml'), 'A feed is rebuilt.');

        foreach (['sitemap.xml', 'access.xml', 'index.php', 'folder.xml', 'link.xml'] as $name) {
            $this->assertFalse(CwmpodcastFeedFile::mayWrite($this->root . '/' . $name), $name . ' would be replaced.');
        }
    }

    /**
     * The build and the validator take the feed's path from the rule, never
     * from the request, and the build checks what is there before it writes.
     * A save refuses a name the rule refuses. Read from the source: see the
     * class description for why these are not run.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \ReflectionException
     */
    #[TestDox('every place a feed\'s name reaches the disk applies the rule first')]
    public function testEveryPlaceAFeedsNameReachesTheDiskAppliesTheRuleFirst(): void
    {
        $build = $this->body(Cwmpodcast::class, 'makePodcasts');

        $this->assertBefore($build, 'CwmpodcastFeedFile::path(', '$this->writeFile(', 'makePodcasts()');
        $this->assertBefore($build, 'CwmpodcastFeedFile::mayWrite(', '$this->writeFile(', 'makePodcasts()');
        $this->assertStringNotContainsString('$client->path', $build, 'makePodcasts() takes its base from the request again.');

        $validate = $this->body(Cwmpodcast::class, 'validatePodcast');

        $this->assertBefore($validate, 'CwmpodcastFeedFile::path(', 'is_file($filePath)', 'validatePodcast()');
        $this->assertStringNotContainsString('$client->path', $validate, 'validatePodcast() takes its base from the request again.');

        $this->assertStringContainsString(
            'CwmpodcastFeedFile::normalise(',
            $this->body(CwmpodcastTable::class, 'check'),
            'A save no longer checks the feed name.'
        );
    }

    /**
     * The source of a method.
     *
     * @param   string  $class   The class
     * @param   string  $method  The method
     *
     * @return  string  Its source, from the signature to the closing brace
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \ReflectionException
     */
    private function body(string $class, string $method): string
    {
        $reflection = new \ReflectionMethod($class, $method);
        $lines      = file((string) $reflection->getFileName());

        return implode('', \array_slice($lines, $reflection->getStartLine() - 1, $reflection->getEndLine() - $reflection->getStartLine() + 1));
    }

    /**
     * Assert that one piece of source comes before another.
     *
     * @param   string  $body    The source
     * @param   string  $first   What must come first
     * @param   string  $second  What must come after it
     * @param   string  $where   The method, for the message
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    private function assertBefore(string $body, string $first, string $second, string $where): void
    {
        $this->assertNotFalse(strpos($body, $second), $where . ' no longer makes the call this test expects: ' . $second);
        $this->assertNotFalse(strpos($body, $first), $where . ' does not apply the rule: ' . $first);
        $this->assertLessThan(strpos($body, $second), strpos($body, $first), $where . ' acts before it checks.');
    }
}
