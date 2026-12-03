<?php

/**
 * Unit tests for CwmmediaPathPolicy
 *
 * @package    Proclaim.UnitTest
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

namespace CWM\Component\Proclaim\Tests\Admin\Helper;

use CWM\Component\Proclaim\Administrator\Addons\Servers\Local\CWMAddonLocal;
use CWM\Component\Proclaim\Administrator\Helper\CwmmediaPathPolicy;
use CWM\Component\Proclaim\Administrator\Helper\CwmmediaStreamer;
use CWM\Component\Proclaim\Administrator\Helper\CwmprotectedMove;
use CWM\Component\Proclaim\Administrator\Table\CwmmediafileTable;
use CWM\Component\Proclaim\Tests\ProclaimTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * Proclaim serves, deletes and moves a media file only where media can live,
 * never the site's own code, configuration, logs or backups.
 *
 * The rule is tested on a site root of the test's own, under the system's temp
 * directory, never on the repository: its root holds exactly the kind of files
 * the rule refuses, and a test that drove a delete or a move at them would
 * remove repository files the moment the rule regressed. The places that apply
 * the rule are checked in their source for the same reason.
 *
 * @since  __DEPLOY_VERSION__
 */
class CwmmediaPathPolicyTest extends ProclaimTestCase
{
    /**
     * The test's own site root, with a sibling folder outside it.
     *
     * @var    string
     * @since  __DEPLOY_VERSION__
     */
    private string $root = '';

    /**
     * Make a small site: a media file, a root-level configuration file, a dump
     * in tmp, and links in the media folder that point back at the
     * configuration and out of the site.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Random\RandomException
     */
    protected function setUp(): void
    {
        parent::setUp();

        $base       = sys_get_temp_dir() . '/proclaim-media-policy-' . bin2hex(random_bytes(4));
        $this->root = $base . '/site';

        mkdir($this->root . '/images/stories', 0o700, true);
        mkdir($this->root . '/tmp', 0o700, true);
        mkdir($base . '/site-other', 0o700, true);

        file_put_contents($this->root . '/images/stories/sermon.mp3', 'audio');
        file_put_contents($this->root . '/configuration.php', '<?php // secrets');
        file_put_contents($this->root . '/tmp/import.sql', 'dump');
        file_put_contents($base . '/site-other/sermon.mp3', 'audio');

        symlink($this->root . '/configuration.php', $this->root . '/images/stories/innocent.mp3');
        symlink($base . '/site-other/sermon.mp3', $this->root . '/images/stories/elsewhere.mp3');
    }

    /**
     * Remove the test's own folders and everything in them.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    protected function tearDown(): void
    {
        $base = \dirname($this->root);

        if ($this->root !== '' && is_dir($base) && str_contains($base, 'proclaim-media-policy-')) {
            $items = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST
            );

            foreach ($items as $item) {
                $item->isDir() && !$item->isLink() ? rmdir($item->getPathname()) : unlink($item->getPathname());
            }

            rmdir($base);
        }

        parent::tearDown();
    }

    /**
     * Paths where media can live, including folders a site chose for itself.
     *
     * @return  array<string, array{0: string}>  The path, relative to the site root
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function mediaLocations(): array
    {
        return [
            'images'                      => ['images/stories/sermon.mp3'],
            'a site folder of its own'    => ['ppt-keynote-pdf/2012/outline.pdf'],
            'protected storage'           => ['images/biblestudy/protected/sermon.mp3'],
            'the media folder'            => ['media/sermons/talk.mp4'],
            'an old video type'           => ['sermons/2009/talk.wmv'],
            'a document the upload takes' => ['images/notes/members.csv'],
            'a Keynote file'              => ['images/slides/talk.key'],
            'a zipped pack'               => ['downloads/pack.zip'],
            'upper case'                  => ['Images/Stories/SERMON.MP3'],
            'backslashes'                 => ['images\\stories\\sermon.mp3'],
            'RealAudio from long ago'     => ['sermons/1999/talk.ra'],
            'a Word document'             => ['handouts/week.docx'],
            'a name with Pharisees'       => ['sermons/Jesus.Pharisees.mp3'],
            'a name with Aspen'           => ['retreats/Mens.Aspen.Retreat.mp3'],
            'a name with Conf'            => ['youth/Youth.Conf.2019.mp3'],
        ];
    }

    /**
     * Paths that are the site's own, or private.
     *
     * @return  array<string, array{0: string}>  The path, relative to the site root
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function privateLocations(): array
    {
        return [
            'configuration in the root'      => ['configuration.php'],
            'any file in the root'           => ['robots.txt'],
            'nothing'                        => [''],
            'administrator'                  => ['administrator/index.php'],
            'administrator, any case'        => ['Administrator/components/com_x/x.mp3'],
            'components'                     => ['components/com_content/x.mp3'],
            'libraries'                      => ['libraries/vendor/x.pdf'],
            'logs'                           => ['logs/error.php'],
            'tmp'                            => ['tmp/import.sql'],
            'cache'                          => ['cache/page/x.mp3'],
            'templates'                      => ['templates/cassiopeia/index.php'],
            'a hidden folder'                => ['images/.git/config'],
            'a hidden file'                  => ['images/.htaccess'],
            'a walk up the tree'             => ['images/../configuration.php'],
            'Proclaim backups'               => ['media/com_proclaim/backup/x.sql.zip'],
            'Proclaim backups, any case'     => ['MEDIA/com_proclaim/BACKUP/x.zip'],
            'backslashes into a code folder' => ['administrator\\index.php'],
            'PHP in a media folder'          => ['images/notes.php'],
            'PHP in any case'                => ['images/notes.PhP'],
            'a database dump'                => ['images/dump.sql'],
            'a site archive'                 => ['backups/site.jpa'],
            'a compressed dump'              => ['backups/db.sql.gz'],
            'configuration data'             => ['images/config.json'],
            'settings'                       => ['images/settings.yml'],
            'a key file'                     => ['images/site.pem'],
            'a log'                          => ['images/error.log'],
            'no extension'                   => ['images/talk'],
            'a stray private key'            => ['images/id_rsa'],
            'PHP dressed as audio'           => ['images/x.php.mp3'],
            'an editor\'s saved copy'        => ['images/wp-config.php.save'],
            'an editor\'s backup copy'       => ['images/config.php~'],
            'a zipped dump'                  => ['downloads/db.sql.zip'],
            'a web page'                     => ['images/page.html'],
            'a script'                       => ['images/app.js'],
            'a program'                      => ['images/tool.exe'],
            'a password database'            => ['images/vault.kdbx'],
            'a type nobody listed'           => ['images/x.unknownext'],
        ];
    }

    /**
     * Each place media can live is allowed.
     *
     * @param   string  $path  The path, relative to the site root
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[DataProvider('mediaLocations')]
    #[TestDox('media can live here')]
    public function testMediaCanLiveHere(string $path): void
    {
        $this->assertTrue(CwmmediaPathPolicy::isMediaLocation($path));
    }

    /**
     * Each private place is refused.
     *
     * @param   string  $path  The path, relative to the site root
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[DataProvider('privateLocations')]
    #[TestDox('media never lives here')]
    public function testMediaNeverLivesHere(string $path): void
    {
        $this->assertFalse(CwmmediaPathPolicy::isMediaLocation($path));
    }

    /**
     * A folder the site names as its tmp or log folder is refused too.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('a tmp or log folder of the site\'s own naming is refused')]
    public function testATmpOrLogFolderOfTheSitesOwnNamingIsRefused(): void
    {
        $this->assertTrue(CwmmediaPathPolicy::isMediaLocation('site-tmp/x.mp3'));
        $this->assertFalse(CwmmediaPathPolicy::isMediaLocation('site-tmp/x.mp3', ['site-tmp']));
        $this->assertFalse(CwmmediaPathPolicy::isMediaLocation('Site-Tmp/inner/x.mp3', ['site-tmp/']));
    }

    /**
     * A type the site allows for uploads counts as media, in any case, but
     * never a private type, whatever the site allows.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('a type the site allows for uploads counts, but never a private one')]
    public function testATypeTheSiteAllowsForUploadsCountsButNeverAPrivateOne(): void
    {
        $this->assertFalse(CwmmediaPathPolicy::isMediaLocation('images/talk.xyz'));
        $this->assertTrue(CwmmediaPathPolicy::isMediaLocation('images/talk.xyz', [], ['xyz']));
        $this->assertTrue(CwmmediaPathPolicy::isMediaLocation('images/talk.XYZ', [], ['Xyz']));
        $this->assertFalse(CwmmediaPathPolicy::isMediaLocation('images/notes.php', [], ['php']));
        $this->assertFalse(CwmmediaPathPolicy::isMediaLocation('images/config.json', [], ['json']));
    }

    /**
     * On disk, a media file is allowed and not refused, and the configuration
     * file and a dump in tmp are refused and not allowed.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('on disk, a media file is allowed and the site\'s own files are refused')]
    public function testOnDiskAMediaFileIsAllowedAndTheSitesOwnFilesAreRefused(): void
    {
        $media = $this->root . '/images/stories/sermon.mp3';

        $this->assertTrue(CwmmediaPathPolicy::allows($media, $this->root, [], []));
        $this->assertFalse(CwmmediaPathPolicy::refuses($media, $this->root, [], []));

        foreach (['/configuration.php', '/tmp/import.sql', '/images/../configuration.php'] as $path) {
            $this->assertTrue(CwmmediaPathPolicy::refuses($this->root . $path, $this->root, [], []), $path . ' is not refused.');
            $this->assertFalse(CwmmediaPathPolicy::allows($this->root . $path, $this->root, [], []), $path . ' is allowed.');
        }
    }

    /**
     * A link with a media name that points at the configuration file is judged
     * by where it leads, and refused.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('a link is judged by where it leads')]
    public function testALinkIsJudgedByWhereItLeads(): void
    {
        $link = $this->root . '/images/stories/innocent.mp3';

        $this->assertTrue(CwmmediaPathPolicy::refuses($link, $this->root, [], []));
        $this->assertFalse(CwmmediaPathPolicy::allows($link, $this->root, [], []));
    }

    /**
     * A file outside the site, reached through a link or a look-alike sibling
     * folder, is not this rule's to refuse, and it is not allowed either: what
     * handled it before still does.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('a file outside the site is neither refused nor allowed')]
    public function testAFileOutsideTheSiteIsNeitherRefusedNorAllowed(): void
    {
        foreach ([$this->root . '/images/stories/elsewhere.mp3', $this->root . '-other/sermon.mp3'] as $path) {
            $this->assertNull(CwmmediaPathPolicy::relativeToRoot($path, $this->root), $path . ' resolved inside the site.');
            $this->assertFalse(CwmmediaPathPolicy::refuses($path, $this->root, [], []), $path . ' is refused.');
            $this->assertFalse(CwmmediaPathPolicy::allows($path, $this->root, [], []), $path . ' is allowed.');
        }
    }

    /**
     * A path that names nothing on disk is neither refused nor allowed.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('a missing file is neither refused nor allowed')]
    public function testAMissingFileIsNeitherRefusedNorAllowed(): void
    {
        $path = $this->root . '/images/stories/missing.mp3';

        $this->assertFalse(CwmmediaPathPolicy::refuses($path, $this->root, [], []));
        $this->assertFalse(CwmmediaPathPolicy::allows($path, $this->root, [], []));
    }

    /**
     * Every place a stored filename reaches the disk applies the rule before
     * it acts. Read from the source: see the class description for why these
     * are not run.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \ReflectionException
     */
    #[TestDox('every place a stored filename reaches the disk applies the rule first')]
    public function testEveryPlaceAStoredFilenameReachesTheDiskAppliesTheRuleFirst(): void
    {
        $this->assertRuleBefore(CwmmediaStreamer::class, 'serve', 'CwmmediaPathPolicy::refuses(', 'self::resolveLocalPath(');
        $this->assertRuleBefore(CwmmediaStreamer::class, 'serve', 'self::fail(404)', 'self::resolveLocalPath(');
        $this->assertRuleBefore(CWMAddonLocal::class, 'deleteFile', 'CwmmediaPathPolicy::allows(', 'File::delete(');
        $this->assertRuleBefore(CwmprotectedMove::class, 'moveIn', 'CwmmediaPathPolicy::allows(', 'CwmprotectedStorage::moveInto(');
        $this->assertRuleBefore(CwmprotectedMove::class, 'moveOut', 'CwmmediaPathPolicy::isMediaLocation(', 'Folder::create(');
        $this->assertRuleBefore(CwmmediafileTable::class, 'deleteCaptionFiles', 'CwmmediaPathPolicy::relativeToRoot(', 'unlink(');
    }

    /**
     * Assert that a method makes the check before the call that acts.
     *
     * @param   string  $class   The class
     * @param   string  $method  The method
     * @param   string  $check   The check, as written in the source
     * @param   string  $act     The call that acts, as written in the source
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \ReflectionException
     */
    private function assertRuleBefore(string $class, string $method, string $check, string $act): void
    {
        $reflection = new \ReflectionMethod($class, $method);
        $lines      = file((string) $reflection->getFileName());
        $body       = implode('', \array_slice($lines, $reflection->getStartLine() - 1, $reflection->getEndLine() - $reflection->getStartLine() + 1));
        $where      = $class . '::' . $method . '()';

        $this->assertNotFalse(strpos($body, $act), $where . ' no longer makes the call this test expects: ' . $act);
        $this->assertNotFalse(strpos($body, $check), $where . ' does not apply the rule: ' . $check);
        $this->assertLessThan(strpos($body, $act), strpos($body, $check), $where . ' acts before it checks.');
    }
}
