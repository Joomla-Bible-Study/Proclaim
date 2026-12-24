<?php

/**
 * Part of Proclaim Package
 *
 * @package    Proclaim.Tests
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 * */

namespace CWM\Component\Proclaim\Tests\Admin\Install;

use CWM\Component\Proclaim\Tests\ProclaimTestCase;

/**
 * 11.0 refuses to update a site older than 10.5.8, the first release whose
 * update moved the flat scripture columns on `#__bsms_studies` into
 * `#__bsms_study_scriptures` and dropped them.
 *
 * 11.0 removed the 9.x upgrade path and supports updates only from sites that
 * have been through that move. The package and the component both refuse an
 * older site, the package first, so a refused site is left as it was.
 *
 * ⚠️ The guard is the supported-from boundary. Removing it is an easy tidy-up
 * to make while reading preflight() and noticing an early return -- hence
 * these.
 *
 * Source-inspection, like CwmrestoreTest: preflight() needs a database and an
 * application. What is checkable without either is that the gate is called
 * before anything else happens on the update route, and that it asks the right
 * question.
 *
 * @since  __DEPLOY_VERSION__
 */
class MinimumUpgradeSourceTest extends ProclaimTestCase
{
    /**
     * Read the repository's proclaim.script.php.
     *
     * @return  string  The script's source.
     *
     * @since   __DEPLOY_VERSION__
     */
    private static function script(): string
    {
        return (string) file_get_contents(\dirname(__DIR__, 4) . '/proclaim.script.php');
    }

    /**
     * The script's source sets MINIMUM_UPGRADE_SOURCE to 10.5.8, the release that
     * shipped retireLegacyColumns().
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testTheMinimumIsDeclaredOnceAndIsTheReleaseThatRetiredTheColumns(): void
    {
        $this->assertMatchesRegularExpression(
            "/MINIMUM_UPGRADE_SOURCE\s*=\s*'10\.5\.8'/",
            self::script(),
            'retireLegacyColumns() shipped in 10.5.8. The tested upgrade paths start there; '
            . 'changing the floor means testing the new oldest source first.'
        );
    }

    /**
     * In the script's source, a failed upgrade-source gate returns false, and the
     * installed version is read before the gate is called.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testPreflightConsultsTheGateOnTheUpdateRoute(): void
    {
        $script = self::script();

        $this->assertMatchesRegularExpression(
            '/if \(!\$this->upgradeSourceIsSupported\(\)\) \{\s*return false;/',
            $script,
            'The gate must abort preflight, not merely warn.'
        );

        // Ordering matters: the version has to be read before the gate can
        // report it, and both have to happen before any install work.
        // The call site, not the declaration -- the method is defined above
        // preflight(), so searching for the bare name compares the wrong things.
        $readAt = strpos($script, '$this->fromVersion = $this->readInstalledVersion();');
        $gateAt = strpos($script, 'if (!$this->upgradeSourceIsSupported())');

        $this->assertNotFalse($readAt);
        $this->assertNotFalse($gateAt);
        $this->assertLessThan(
            $gateAt,
            $readAt,
            'The installed version is read before the gate runs.'
        );
    }

    /**
     * The authoritative check is the column, not the version.
     *
     * A version is a proxy: manifest_cache can be unreadable, and a -dev build
     * of the minimum compares lower than the release while carrying the fix.
     * The column is the fact. It is read through the database driver, never a
     * component helper: preflight runs against the installed release's classes,
     * and 10.5.8's CwmdbHelper has no columnExists(), which crashed the update.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testTheGateAsksTheDatabaseNotJustTheVersion(): void
    {
        $script = self::script();

        $check = substr(
            $script,
            (int) strpos($script, 'private function studiesStillHaveScriptureColumns')
        );
        $check = substr($check, 0, (int) strpos($check, "\n    }"));

        $this->assertMatchesRegularExpression(
            "/getTableColumns\(\s*'#__bsms_studies'\s*\)/",
            $check,
            'The precondition is that the flat columns are gone. Ask that.'
        );
        $this->assertStringContainsString("'booknumber'", $check);

        $gate = substr(
            $script,
            (int) strpos($script, 'private function upgradeSourceIsSupported')
        );
        $gate = substr($gate, 0, (int) strpos($gate, "\n    }"));

        $this->assertStringNotContainsString(
            'CwmdbHelper::',
            $gate,
            'Preflight runs against the installed release\'s classes; a helper method newer than 10.5.8 crashes the update.'
        );

        $columnAt  = strpos($gate, 'studiesStillHaveScriptureColumns');
        $messageAt = strpos($gate, 'abortUnsupportedSource');

        $this->assertNotFalse($columnAt);
        $this->assertNotFalse($messageAt);
        $this->assertLessThan(
            $messageAt,
            $columnAt,
            'A site whose columns are already gone must pass, whatever its version says.'
        );
    }

    /**
     * The script's source declares abortUnsupportedSource() and calls logInstall()
     * with a message starting "preflight: REFUSED", the only record a CLI or cron
     * update leaves of why it stopped.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testARefusalIsRecordedForHeadlessUpdatesToo(): void
    {
        $script = self::script();

        $this->assertMatchesRegularExpression(
            '/private function abortUnsupportedSource/',
            $script
        );
        $this->assertMatchesRegularExpression(
            '/logInstall\(\s*\'preflight: REFUSED/',
            $script,
            'A CLI or cron update has no screen for enqueueMessage(), so the log line '
            . 'is the only record of why it stopped.'
        );
    }

    /**
     * The package's install script declares the same minimum as the component's.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testThePackageDeclaresTheSameMinimum(): void
    {
        preg_match("/MINIMUM_UPGRADE_SOURCE\s*=\s*'([^']+)'/", self::script(), $component);
        preg_match('/\$minimumUpgradeSource\s*=\s*\'([^\']+)\'/', self::packageScript(), $package);

        $this->assertNotEmpty($component[1] ?? null);
        $this->assertSame($component[1], $package[1] ?? null, 'The package and the component must refuse the same sites.');
    }

    /**
     * The package refuses an unsupported site before it updates the scripture
     * stack, so a refused site is left as it was. Before this, the scripture
     * package was updated and only then did the component refuse.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testThePackageRefusesBeforeTheScriptureStackIsTouched(): void
    {
        $script = self::packageScript();

        $gateAt      = strpos($script, '!$this->upgradeSourceIsSupported()');
        $disarmAt    = strpos($script, '$this->disarmLegacyScriptureUninstallSql();');
        $scriptureAt = strpos($script, '!$this->installScriptureStack($adapter)');

        $this->assertNotFalse($gateAt);
        $this->assertNotFalse($disarmAt);
        $this->assertNotFalse($scriptureAt);
        $this->assertLessThan($disarmAt, $gateAt);
        $this->assertLessThan($scriptureAt, $gateAt);

        $gate = substr($script, (int) strpos($script, 'private function upgradeSourceIsSupported'));
        $gate = substr($gate, 0, (int) strpos($gate, "\n    }"));

        $this->assertMatchesRegularExpression("/getTableColumns\(\s*'#__bsms_studies'\s*\)/", $gate);
        $this->assertStringContainsString("'booknumber'", $gate);
    }

    /**
     * Read the repository's package install script.
     *
     * @return  string  The script's source.
     *
     * @since   __DEPLOY_VERSION__
     */
    private static function packageScript(): string
    {
        return (string) file_get_contents(\dirname(__DIR__, 4) . '/build/script.install.php');
    }
}
