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
 * Message titles and topic names are printed as text everywhere the site and
 * its module show them.
 *
 * Anyone who can create a message or edit a topic writes these, so markup in
 * them must never reach a page as markup. Templates are checked by their
 * lines; the HTML builders, which hold the title and topic cells and the
 * landing page's topic links, by the expressions that print them.
 *
 * @since  __DEPLOY_VERSION__
 */
class TitleAndTopicOutputTest extends ProclaimTestCase
{
    /**
     * The template folders, relative to the repository root.
     *
     * @var    string[]
     * @since  __DEPLOY_VERSION__
     */
    private const array TEMPLATE_FOLDERS = ['site/tmpl', 'site/layouts', 'modules/site'];

    /**
     * No template prints a title without escaping it. A line that only copies
     * the title into a variable is left out; the escaping is checked where the
     * variable is printed, by the same rule.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('no template prints a message title as markup')]
    public function testNoTemplatePrintsAMessageTitleAsMarkup(): void
    {
        $root    = \dirname(__DIR__, 3);
        $raw     = [];
        $printed = 0;

        foreach (self::TEMPLATE_FOLDERS as $folder) {
            $files = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($root . '/' . $folder, \FilesystemIterator::SKIP_DOTS)
            );

            foreach ($files as $file) {
                if (!str_ends_with($file->getFilename(), '.php')) {
                    continue;
                }

                foreach (file($file->getPathname()) as $number => $line) {
                    if (!preg_match('/->studytitle\b/', $line) || preg_match('/^\s*\$\w+\s*=\s*\$[\w>-]+->studytitle\b/', $line)) {
                        continue;
                    }

                    $printed++;

                    if (!preg_match('/escape\(|htmlspecialchars\(|renderPicture\(/', $line)) {
                        $raw[] = substr($file->getPathname(), \strlen($root) + 1) . ':' . ($number + 1);
                    }
                }
            }
        }

        $this->assertGreaterThan(5, $printed, 'Too few title lines were found for the check to mean anything.');
        $this->assertSame([], $raw, 'These lines print a message title as markup.');
    }

    /**
     * The list builder escapes the title and topics cells it builds, and the
     * landing page escapes the topic names in its links.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('the HTML builders escape titles and topic names')]
    public function testTheHtmlBuildersEscapeTitlesAndTopicNames(): void
    {
        $root    = \dirname(__DIR__, 3);
        $listing = (string) file_get_contents($root . '/site/src/Helper/Cwmlisting.php');
        $landing = (string) file_get_contents($root . '/site/src/Helper/Cwmlanding.php');

        $this->assertStringContainsString("htmlspecialchars(stripslashes(\$item->studytitle), ENT_QUOTES, 'UTF-8')", $listing);
        $this->assertStringContainsString("htmlspecialchars(\$row->studytitle ?? '', ENT_QUOTES, 'UTF-8')", $listing);
        $this->assertSame(2, substr_count($listing, "htmlspecialchars(Text::_(\$value), ENT_QUOTES, 'UTF-8')"), 'A topics cell prints a topic name as markup.');
        $this->assertStringContainsString("htmlspecialchars(Text::_(\$item->topics_text), ENT_QUOTES, 'UTF-8')", $listing);
        $this->assertStringContainsString("htmlspecialchars(Text::_(\$row->topics_text), ENT_QUOTES, 'UTF-8')", $listing);
        $this->assertStringNotContainsString(". Cwmtranslated::getTopicItemTranslated(\$item) . '</a>", $landing, 'A landing link prints a topic name as markup.');
        $this->assertStringContainsString("htmlspecialchars(Cwmtranslated::getTopicItemTranslated(\$item), ENT_QUOTES, 'UTF-8') . '</a>", $landing);
    }
}
