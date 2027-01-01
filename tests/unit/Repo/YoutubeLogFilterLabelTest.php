<?php

/**
 * The YouTube log viewer's level filter has an accessible name and translated levels.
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
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Checks the Settings template and the en-GB strings for the YouTube log level filter.
 *
 * @since  __DEPLOY_VERSION__
 */
class YoutubeLogFilterLabelTest extends ProclaimTestCase
{
    /**
     * Reads the Settings edit template.
     *
     * @return  string  The template source
     *
     * @since   __DEPLOY_VERSION__
     */
    private static function template(): string
    {
        return (string) file_get_contents(\dirname(__DIR__, 3) . '/admin/tmpl/cwmadmin/edit.php');
    }

    /**
     * The level filter has a label element pointing at it.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testFilterHasLabel(): void
    {
        $this->assertMatchesRegularExpression(
            '/<label for="yt-log-level-filter"[^>]*>\s*<\?php echo Text::_\(\'JBS_ADM_YOUTUBE_LOG_FILTER_LABEL\'\); \?>\s*<\/label>/',
            self::template()
        );
    }

    /**
     * Each level, with the language key that names it.
     *
     * @return  array<string, array{0: string, 1: string}>  The option value and its language key
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function levelProvider(): array
    {
        return [
            'info'    => ['info', 'JBS_ADM_YOUTUBE_LOG_LEVEL_INFO'],
            'warning' => ['warning', 'JBS_ADM_YOUTUBE_LOG_LEVEL_WARNING'],
            'error'   => ['error', 'JBS_ADM_YOUTUBE_LOG_LEVEL_ERROR'],
        ];
    }

    /**
     * Each filter option shows a language string that en-GB defines.
     *
     * @param   string  $value  The option value
     * @param   string  $key    The language key for its text
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[DataProvider('levelProvider')]
    public function testOptionIsTranslated(string $value, string $key): void
    {
        $this->assertStringContainsString(
            '<option value="' . $value . '"><?php echo Text::_(\'' . $key . '\'); ?></option>',
            self::template()
        );

        $ini = (string) file_get_contents(\dirname(__DIR__, 3) . '/admin/language/en-GB/en-GB.com_proclaim.ini');
        $this->assertMatchesRegularExpression('/^' . $key . '\s*=\s*"[^"]+"/m', $ini);
    }
}
