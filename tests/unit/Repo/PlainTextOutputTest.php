<?php

/**
 * Part of Proclaim Package
 * @package    Proclaim.UnitTest
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 */

namespace CWM\Component\Proclaim\Tests\Repo;

use CWM\Component\Proclaim\Tests\ProclaimTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * Stored plain text is printed as text everywhere the site and its modules show
 * it: message titles, topic names, teacher names, series, location and message
 * type names, and a message's secondary reference.
 *
 * Anyone who can edit the matching record writes these, so markup in them must
 * never reach a page as markup. Templates are checked by their lines; the HTML
 * builders that unit tests cannot run without the CMS, by the expressions that
 * print them.
 *
 * @since  __DEPLOY_VERSION__
 */
class PlainTextOutputTest extends ProclaimTestCase
{
    /**
     * The template folders, relative to the repository root.
     *
     * @var    string[]
     * @since  __DEPLOY_VERSION__
     */
    private const array TEMPLATE_FOLDERS = ['site/tmpl', 'site/layouts', 'modules/site'];

    /**
     * What escapes a value on a template line.
     *
     * @var    string
     * @since  __DEPLOY_VERSION__
     */
    private const string ESCAPES = '/escape\(|htmlspecialchars\(|renderPicture\(/';

    /**
     * The fields templates print, with the fewest print lines the scan must
     * find for each, so that it cannot pass on nothing.
     *
     * @return  array<string, array{string, int}>  Field name, fewest print lines
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function templateFields(): array
    {
        return [
            'message titles' => ['studytitle', 8],
            'teacher names'  => ['teachername', 5],
            'series names'   => ['series_text', 4],
        ];
    }

    /**
     * No template prints the field without escaping it, directly or through a
     * plain copy of it in a variable. A copy built with the field already
     * escaped holds markup, and is printed as it is.
     *
     * @param   string  $field   The field's property name
     * @param   int     $fewest  The fewest print lines the scan must find
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[DataProvider('templateFields')]
    #[TestDox('no template prints $_dataName as markup')]
    public function testNoTemplatePrintsTheFieldAsMarkup(string $field, int $fewest): void
    {
        $root    = \dirname(__DIR__, 3);
        $raw     = [];
        $printed = 0;

        foreach (self::templateFiles($root) as $path) {
            $copies = [];

            foreach (file($root . '/' . $path) as $number => $line) {
                // A test such as !empty($item->field) prints nothing
                $line  = (string) preg_replace('/\b(?:empty|isset)\(\s*\$[\w>\[\]\'-]+->' . $field . '\s*\)/', '', $line);
                $where = $path . ':' . ($number + 1);

                if (preg_match('/^\s*\$(\w+)\s*=.*->' . $field . '\b/', $line, $copy)) {
                    if (!preg_match(self::ESCAPES, $line)) {
                        $copies[] = $copy[1];
                    }

                    continue;
                }

                if (preg_match('/->' . $field . '\b/', $line)) {
                    $printed++;

                    if (!preg_match(self::ESCAPES, $line)) {
                        $raw[] = $where;
                    }

                    continue;
                }

                foreach ($copies as $copy) {
                    if (preg_match('/\$' . $copy . '\b/', $line) && preg_match('/echo|<\?=/', $line)) {
                        $printed++;

                        if (!preg_match(self::ESCAPES, $line)) {
                            $raw[] = $where;
                        }
                    }
                }
            }
        }

        $this->assertGreaterThanOrEqual($fewest, $printed, 'Too few print lines were found for the check to mean anything.');
        $this->assertSame([], $raw, 'These lines print the field as markup.');
    }

    /**
     * The list builder escapes the title and topics cells it builds.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('the list builder escapes titles and topic names')]
    public function testTheListBuilderEscapesTitlesAndTopicNames(): void
    {
        $listing = self::source('site/src/Helper/Cwmlisting.php');

        $this->assertStringContainsString("htmlspecialchars(stripslashes(\$item->studytitle), ENT_QUOTES, 'UTF-8')", $listing);
        $this->assertStringContainsString("htmlspecialchars(\$row->studytitle ?? '', ENT_QUOTES, 'UTF-8')", $listing);
        $this->assertSame(2, substr_count($listing, "htmlspecialchars(Text::_(\$value), ENT_QUOTES, 'UTF-8')"), 'A topics cell prints a topic name as markup.');
        $this->assertStringContainsString("htmlspecialchars(Text::_(\$item->topics_text), ENT_QUOTES, 'UTF-8')", $listing);
        $this->assertStringContainsString("htmlspecialchars(Text::_(\$row->topics_text), ENT_QUOTES, 'UTF-8')", $listing);
    }

    /**
     * The landing page escapes the text of every link it builds: topic,
     * teacher and series names, and the location, message type, year and book
     * links that share one builder.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('the landing page escapes its link text')]
    public function testTheLandingPageEscapesItsLinkText(): void
    {
        $landing = self::source('site/src/Helper/Cwmlanding.php');

        foreach (
            [
                'the shared filter link' => "htmlspecialchars(\$text, ENT_QUOTES, 'UTF-8') . '</a>'",
                'a topic link'           => "htmlspecialchars((string) Cwmtranslated::getTopicItemTranslated(\$item), ENT_QUOTES, 'UTF-8') . '</a>",
                'a teacher link'         => "htmlspecialchars((string) \$item->teachername, ENT_QUOTES, 'UTF-8') . '</a>'",
                'a series link'          => "htmlspecialchars((string) \$item->series_text, ENT_QUOTES, 'UTF-8') . '</a>'",
            ] as $link => $escaped
        ) {
            $this->assertStringContainsString($escaped, $landing, 'The landing page prints ' . $link . ' as markup.');
        }

        $this->assertDoesNotMatchRegularExpression(
            '/\.\s*(?:\$text|\$item->\w+|Cwmtranslated::getTopicItemTranslated\(\$item\))\s*\.\s*\'<\/a>/',
            $landing,
            'A landing link prints a stored value as markup.'
        );
    }

    /**
     * A secondary reference is escaped once before content plugins see it, so
     * a plugin can still turn it into links while markup stored in it stays
     * text. The list's page builder escapes it. The message page escapes it
     * only when the page builder did not run, since the builder has already
     * escaped it and run the plugins, and escaping that output again would
     * show the plugins' links as text.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('a secondary reference reaches content plugins as text, escaped once')]
    public function testASecondaryReferenceReachesContentPluginsAsTextEscapedOnce(): void
    {
        $view = self::source('site/src/View/Cwmsermon/HtmlView.php');

        $this->assertMatchesRegularExpression(
            '/\$item->text\s*=\s*htmlspecialchars\(\$item->secondary_reference, ENT_QUOTES, \'UTF-8\'\);/',
            self::source('site/src/Helper/Cwmpagebuilder.php')
        );
        $this->assertMatchesRegularExpression(
            '/->enrichStudy\([^;]*\);\s*\$built = true;/',
            $view,
            'The message page does not record that the page builder ran.'
        );
        $this->assertMatchesRegularExpression(
            '/\$article->text = \$built\s*\?\s*\(string\) \$this->item->secondary_reference\s*'
            . ':\s*htmlspecialchars\(\(string\) \$this->item->secondary_reference, ENT_QUOTES, \'UTF-8\'\);/',
            $view,
            'The message page escapes the reference twice, or not at all.'
        );
    }

    /**
     * The teacher captions on the message list and the podcast build message
     * escape the names they carry.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('teacher captions and the podcast build message escape names')]
    public function testTeacherCaptionsAndThePodcastBuildMessageEscapeNames(): void
    {
        $this->assertStringContainsString(
            "'<div class=\"caption\"><p>' . \$this->escape(\$teacher['name']) . '</p></div>'",
            self::source('site/tmpl/cwmsermons/default_main.php')
        );
        $this->assertStringContainsString(
            "' (' . htmlspecialchars((string) \$podinfo->title, ENT_QUOTES, 'UTF-8') . ')'",
            self::source('site/src/Helper/Cwmpodcast.php')
        );
    }

    /**
     * The PHP files in the template folders.
     *
     * @param   string  $root  The repository root
     *
     * @return  string[]  Paths relative to the root
     *
     * @since   __DEPLOY_VERSION__
     */
    private static function templateFiles(string $root): array
    {
        $paths = [];

        foreach (self::TEMPLATE_FOLDERS as $folder) {
            $files = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($root . '/' . $folder, \FilesystemIterator::SKIP_DOTS)
            );

            foreach ($files as $file) {
                if (str_ends_with($file->getFilename(), '.php')) {
                    $paths[] = substr($file->getPathname(), \strlen($root) + 1);
                }
            }
        }

        sort($paths);

        return $paths;
    }

    /**
     * A file's source.
     *
     * @param   string  $path  The file, relative to the repository root
     *
     * @return  string  Its contents
     *
     * @since   __DEPLOY_VERSION__
     */
    private static function source(string $path): string
    {
        return (string) file_get_contents(\dirname(__DIR__, 3) . '/' . $path);
    }
}
