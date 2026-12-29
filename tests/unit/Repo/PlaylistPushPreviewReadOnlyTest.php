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
 * The Preview Push toolbar button runs the playlist sync read-only; the Push
 * button runs it for real.
 *
 * @since  10.7.10
 */
class PlaylistPushPreviewReadOnlyTest extends ProclaimTestCase
{
    /**
     * The playlists list controller, relative to the repository root.
     *
     * @var    string
     * @since  10.7.10
     */
    private const string CONTROLLER = 'admin/src/Controller/CwmplaylistsController.php';

    /**
     * Each button passes its own flag to runPush(), and runPush() hands that flag
     * to import() as both the dry run and the read-only switch.
     *
     * @return  void
     *
     * @since   10.7.10
     */
    #[TestDox('the preview runs the sync read-only')]
    public function testThePreviewRunsTheSyncReadOnly(): void
    {
        $source = (string) file_get_contents(\dirname(__DIR__, 3) . '/' . self::CONTROLLER);

        $this->assertMatchesRegularExpression('/function pushpreview\(\): void\s*\{\s*\$this->runPush\(true\);/', $source);
        $this->assertMatchesRegularExpression('/function push\(\): void\s*\{\s*\$this->runPush\(false\);/', $source);
        $this->assertMatchesRegularExpression(
            '/\$this->importScoped\(\$serverId, false, true, \$dryRun\);/',
            $source
        );

        // Every sync call the controller makes passes the preview flag through as readOnly.
        $calls = substr_count($source, 'CwmplaylistSyncHelper::import(');
        $this->assertGreaterThan(0, $calls);
        $this->assertSame($calls, substr_count($source, ', readOnly: $dryRun)'));
    }
}
