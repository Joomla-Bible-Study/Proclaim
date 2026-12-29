<?php

/**
 * Every admin controller that overrides batch() verifies the form token first.
 *
 * Joomla's FormController::batch() does not check the token itself, so an
 * override that goes straight to the model accepts a forged cross-site request.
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
 * Each batch() override in admin/src/Controller starts with checkToken().
 *
 * @since  __DEPLOY_VERSION__
 */
class BatchRequiresTokenTest extends ProclaimTestCase
{
    /**
     * Controllers whose batch() is not covered by this test.
     *
     * @var    string[]
     * @since __DEPLOY_VERSION__
     */
    private const EXEMPT = ['CwmpodcastController.php'];

    /**
     * The batch() overrides found in the admin controllers.
     *
     * @return  array<string, string>  Controller file name mapped to the text of its batch() body.
     *
     * @since   __DEPLOY_VERSION__
     */
    private static function batchBodies(): array
    {
        $bodies = [];

        foreach (glob(\dirname(__DIR__, 3) . '/admin/src/Controller/*.php') ?: [] as $path) {
            $source = (string) file_get_contents($path);

            if (!preg_match('/function\s+batch\s*\([^)]*\)[^{]*\{/', $source, $m, PREG_OFFSET_CAPTURE)) {
                continue;
            }

            $bodies[basename($path)] = substr($source, $m[0][1] + \strlen($m[0][0]), 400);
        }

        return $bodies;
    }

    /**
     * The first statement of every batch() override is the token check.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('Every batch() override verifies the form token before doing anything else')]
    public function testBatchChecksTokenFirst(): void
    {
        $offences = [];

        foreach (self::batchBodies() as $file => $body) {
            if (\in_array($file, self::EXEMPT, true)) {
                continue;
            }

            if (!preg_match('/^\s*\$this->checkToken\(\);/', $body)) {
                $offences[] = $file;
            }
        }

        $this->assertSame([], $offences, 'These batch() overrides must start with $this->checkToken().');
    }

    /**
     * A scan that finds nothing proves nothing.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('The scan finds the batch() overrides')]
    public function testScanIsNotVacuous(): void
    {
        $files = array_keys(self::batchBodies());

        $this->assertGreaterThanOrEqual(9, \count($files));
        $this->assertContains('CwmteacherController.php', $files);
        $this->assertContains('CwmmessageController.php', $files);
    }
}
