<?php

/**
 * Unit tests for the ids, the stale-file sweep and the restore guard in CwmbackupController
 *
 * @package    Proclaim.UnitTest
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

namespace CWM\Component\Proclaim\Tests\Admin\Controller;

use CWM\Component\Proclaim\Administrator\Controller\CwmbackupController;
use CWM\Component\Proclaim\Tests\ProclaimTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Export and import ids come from the system's random source, an export id read
 * from the request must have that shape, abandoned exports are swept when a new
 * one starts, and a restore writes template code only for a core.admin user.
 *
 * @since  __DEPLOY_VERSION__
 */
class CwmbackupSecretsTest extends ProclaimTestCase
{
    /**
     * The folder the sweep tests work in.
     *
     * @var    string
     * @since  __DEPLOY_VERSION__
     */
    private string $folder = '';

    /**
     * Make a folder of its own under the system temp directory.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Random\RandomException
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->folder = sys_get_temp_dir() . '/proclaim-sweep-' . bin2hex(random_bytes(4));
        mkdir($this->folder, 0o700, true);
    }

    /**
     * Remove the test folder.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    protected function tearDown(): void
    {
        foreach (glob($this->folder . '/*') ?: [] as $file) {
            unlink($file);
        }

        rmdir($this->folder);

        parent::tearDown();
    }

    /**
     * The controller source.
     *
     * @return  string  The controller source text
     *
     * @since   __DEPLOY_VERSION__
     */
    private function source(): string
    {
        return (string) file_get_contents((string) (new \ReflectionClass(CwmbackupController::class))->getFileName());
    }

    /**
     * Ids that must be refused.
     *
     * @return  array<string, array{0: string}>  A bad id per name
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function badExportIds(): array
    {
        return [
            'empty'     => [''],
            'traversal' => ['../../configuration'],
            'too short' => ['abc123'],
            'upper'     => [strtoupper(str_repeat('a', 32))],
            'suffix'    => [str_repeat('a', 32) . '.php'],
            'newline'   => [str_repeat('a', 32) . "\n"],
        ];
    }

    /**
     * An export id is 32 lower-case hex characters, and nothing else passes.
     *
     * @param   string  $id  A bad id
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[DataProvider('badExportIds')]
    public function testBadExportIdsAreRefused(string $id): void
    {
        $this->assertFalse(CwmbackupController::isValidExportId($id));
    }

    /**
     * A well-formed id passes.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testWellFormedExportIdPasses(): void
    {
        $this->assertTrue(CwmbackupController::isValidExportId(bin2hex(random_bytes(16))));
    }

    /**
     * Ids are made from random_bytes, not from uniqid or mt_rand.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testIdsComeFromRandomBytes(): void
    {
        $source = $this->source();

        $this->assertStringNotContainsString('uniqid(', $source);
        $this->assertStringNotContainsString('mt_rand(', $source);
        $this->assertSame(3, substr_count($source, 'bin2hex(random_bytes(16))'));
    }

    /**
     * Every request read of an export id goes through the shape check.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testRequestExportIdsAreValidated(): void
    {
        $source = $this->source();

        $this->assertSame(2, substr_count($source, '!self::isValidExportId($exportId)'));
        $this->assertStringNotContainsString('if (empty($exportId))', $source);
    }

    /**
     * The sweep removes old scratch files and leaves new ones and other files alone.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testSweepRemovesOnlyStaleScratchFiles(): void
    {
        $old   = $this->folder . '/proclaim_export_' . str_repeat('a', 32) . '.sql';
        $fresh = $this->folder . '/proclaim_export_' . str_repeat('b', 32) . '.sql';
        $other = $this->folder . '/notes.sql';

        foreach ([$old, $fresh, $other] as $file) {
            file_put_contents($file, 'x');
        }

        touch($old, time() - 7200);
        touch($other, time() - 7200);

        $this->assertSame(1, CwmbackupController::sweepStaleScratchFiles($this->folder));
        $this->assertFileDoesNotExist($old);
        $this->assertFileExists($fresh);
        $this->assertFileExists($other);
    }

    /**
     * An export sweeps stale files before it makes its own.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testExportStartSweepsStaleFiles(): void
    {
        $source = $this->source();
        $start  = strpos($source, 'public function getExportTablesXHR');

        $this->assertNotFalse($start);
        $this->assertLessThan(
            strpos($source, 'file_put_contents($tmpPath', $start),
            strpos($source, 'sweepStaleScratchFiles', $start)
        );
    }

    /**
     * A restore checks core.admin before it writes template code to disk.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testRestoreChecksCoreAdminBeforeWritingTemplateCode(): void
    {
        $source = $this->source();
        $start  = strpos($source, 'private function recreateTemplatecodeFiles');

        $this->assertNotFalse($start);

        $guard = strpos($source, "authorise('core.admin', 'com_proclaim')", $start);
        $write = strpos($source, 'CwmtemplatecodeTable::writeLayout(', $start);

        $this->assertNotFalse($guard);
        $this->assertLessThan($write, $guard);
    }
}
