<?php

/**
 * Files a site writes into media/ at runtime are never packed into a release
 *
 * @package    Proclaim.UnitTest
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

namespace CWM\Component\Proclaim\Tests\Repo;

use CWM\BuildTools\Build\BuildConfig;
use CWM\BuildTools\Build\PackageBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * The build packs media/ from disk, so whatever a development site writes
 * there at runtime ships with the component unless the build's excludes leave
 * it out. 10.7.x releases up to 10.7.12 shipped a seed backup, because the
 * exclude matched .sql only, and the YouTube addon's cache.
 *
 * Checked with build-tools' own include rules and this repository's build
 * config, so a change to either is caught.
 *
 * @since  __DEPLOY_VERSION__
 */
class SiteWrittenFilesAreNotPackagedTest extends TestCase
{
    /**
     * Files in media/backup and media/youtube_cache, and whether a release may ship them.
     *
     * @return  array<string, array{0: string, 1: bool}>  The path, and whether it is packaged
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function mediaFiles(): array
    {
        return [
            'a zipped backup'         => ['media/backup/proclaim-backup_site_2026-12-01_v10.7.12_0123456789abcdef.sql.zip', false],
            'the shipped seed backup' => ['media/backup/proclaim-backup_seed-j6_2026-10-02_v10.7.2.sql.zip', false],
            'a plain dump'            => ['media/backup/proclaim-backup_site_2026-12-01_v10.7.12_0123456789abcdef.sql', false],
            'the guarding .htaccess'  => ['media/backup/.htaccess', true],
            'the guarding web.config' => ['media/backup/web.config', true],
            'a YouTube quota counter' => ['media/youtube_cache/a7f58c38/quota_6.json', false],
            'the YouTube event log'   => ['media/youtube_cache/f06f37a3/youtube_events.log', false],
        ];
    }

    /**
     * Backups and the YouTube cache stay out of the package, and the files
     * that keep media/backup off the web go in.
     *
     * @param   string  $path      A file's path in the repository
     * @param   bool    $packaged  Whether the build packs it
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \JsonException
     * @throws  \ReflectionException
     */
    #[DataProvider('mediaFiles')]
    #[TestDox('backups and the YouTube cache are not packaged, the backup folder\'s guard files are')]
    public function testFilesASiteWritesAreNotPackaged(string $path, bool $packaged): void
    {
        $root    = \dirname(__DIR__, 3);
        $config  = json_decode((string) file_get_contents($root . '/cwm-build.config.json'), true, 512, JSON_THROW_ON_ERROR);
        $builder = new PackageBuilder(BuildConfig::fromArray($config['build']), $root);

        $this->assertSame($packaged, (new \ReflectionMethod($builder, 'shouldInclude'))->invoke($builder, $path));
    }
}
