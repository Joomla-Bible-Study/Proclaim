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
 * The migration screen doesn't promise a backup that migration never takes.
 * It asks for one instead, and links to Backup / Restore.
 *
 * @since  __DEPLOY_VERSION__
 */
class MigrationBackupPromiseTest extends ProclaimTestCase
{
    /**
     * The migration screen's template, relative to the repository root.
     *
     * @var    string
     * @since  __DEPLOY_VERSION__
     */
    private const string TEMPLATE = 'admin/tmpl/cwminstall/default.php';

    /**
     * No language file still carries the old tips, which promised an
     * automatic backup and a restore from it.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('no language promises an automatic backup')]
    public function testNoLanguagePromisesAnAutomaticBackup(): void
    {
        $root  = \dirname(__DIR__, 3);
        $files = glob($root . '/admin/language/*/*.com_proclaim.ini') ?: [];
        $found = [];

        foreach ($files as $file) {
            if (preg_match('/^JBS_MIG_TIP[23]\s*=/m', (string) file_get_contents($file))) {
                $found[] = substr($file, \strlen($root) + 1);
            }
        }

        $this->assertGreaterThan(1, \count($files), 'Too few language files were found for the check to mean anything.');
        $this->assertSame([], $found, 'These language files still promise the automatic backup.');
        $this->assertStringNotContainsString("JBS_MIG_TIP2'", (string) file_get_contents($root . '/' . self::TEMPLATE));
        $this->assertStringNotContainsString("JBS_MIG_TIP3'", (string) file_get_contents($root . '/' . self::TEMPLATE));
    }

    /**
     * The screen asks for a backup first and links to Backup / Restore to
     * make it.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('the screen asks for a backup and links to Backup / Restore')]
    public function testTheScreenAsksForABackupAndLinksToBackupRestore(): void
    {
        $root     = \dirname(__DIR__, 3);
        $english  = (string) file_get_contents($root . '/admin/language/en-GB/en-GB.com_proclaim.ini');
        $template = (string) file_get_contents($root . '/' . self::TEMPLATE);

        $this->assertMatchesRegularExpression('/^JBS_MIG_TIP_BACKUP_FIRST = "Migration does not back up your data\..* %s\."$/m', $english);
        $this->assertMatchesRegularExpression('/^JBS_MIG_TIP_BACKUP_LINK = "Backup \/ Restore"$/m', $english);
        $this->assertMatchesRegularExpression('/^JBS_MIG_TIP_RESTORE_BACKUP = "/m', $english);
        $this->assertStringContainsString("'JBS_MIG_TIP_BACKUP_FIRST',", $template);

        // Underlined, because in running text the link's colour alone fails WCAG 1.4.1.
        $this->assertStringContainsString('<a class="text-decoration-underline" href="', $template);
        $this->assertStringContainsString("Route::_('index.php?option=com_proclaim&view=cwmbackup')", $template);
        $this->assertStringContainsString("Text::_('JBS_MIG_TIP_BACKUP_LINK')", $template);
        $this->assertStringContainsString("Text::_('JBS_MIG_TIP_RESTORE_BACKUP')", $template);
    }
}
