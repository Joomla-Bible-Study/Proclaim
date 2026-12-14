<?php

/**
 * Unit tests for the media duration helper.
 *
 * @package    Proclaim.Test
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

namespace CWM\Component\Proclaim\Tests\Admin\Helper;

use CWM\Component\Proclaim\Administrator\Helper\CwmdurationHelper;
use CWM\Component\Proclaim\Tests\ProclaimTestCase;
use Joomla\Registry\Registry;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * A platform's ISO 8601 duration is read in seconds, a missing duration is
 * told from a set one, and a duration is shown as the edit screen shows it.
 *
 * @since  __DEPLOY_VERSION__
 */
class CwmdurationHelperTest extends ProclaimTestCase
{
    /**
     * An ISO 8601 duration reads as its seconds, and anything else as 0.
     *
     * @param   string  $iso       The duration as YouTube writes it.
     * @param   int     $expected  Its seconds.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[DataProvider('isoCases')]
    public function testAnIsoDurationReadsAsItsSeconds(string $iso, int $expected): void
    {
        $this->assertSame($expected, CwmdurationHelper::toSeconds($iso));
    }

    /**
     * ISO 8601 durations and their seconds.
     *
     * @return  array<string, array{string, int}>  Cases by description: the duration, then its seconds
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function isoCases(): array
    {
        return [
            'hours, minutes and seconds' => ['PT1H2M3S', 3723],
            'minutes only'               => ['PT45M', 2700],
            'seconds only'               => ['PT30S', 30],
            'a day and two hours'        => ['P1DT2H', 93600],
            'a live broadcast'           => ['P0D', 0],
            'zero seconds'               => ['PT0S', 0],
            'blank'                      => ['', 0],
            'a clock time'               => ['1:02:03', 0],
            'lower case'                 => ['pt1h', 0],
        ];
    }

    /**
     * A duration is missing when every part is blank or zero, however the
     * zero is written, and present when any part is not.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testADurationIsMissingOnlyWhenEveryPartIsBlankOrZero(): void
    {
        $this->assertTrue(CwmdurationHelper::isMissing(new Registry([])));
        $this->assertTrue(CwmdurationHelper::isMissing(new Registry(['media_hours' => '00', 'media_minutes' => '0', 'media_seconds' => ''])));
        $this->assertFalse(CwmdurationHelper::isMissing(new Registry(['media_seconds' => '05'])));
        $this->assertFalse(CwmdurationHelper::isMissing(new Registry(['media_hours' => '1'])));
    }

    /**
     * A duration shows with hours only when it has any.
     *
     * @param   int     $seconds   The duration in seconds.
     * @param   string  $expected  How it shows.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[DataProvider('formatCases')]
    public function testADurationShowsAsTheEditScreenShowsIt(int $seconds, string $expected): void
    {
        $this->assertSame($expected, CwmdurationHelper::format($seconds));
    }

    /**
     * Durations and how they show.
     *
     * @return  array<string, array{int, string}>  Cases by description: the seconds, then how they show
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function formatCases(): array
    {
        return [
            'over an hour'    => [3723, '1:02:03'],
            'under an hour'   => [245, '4:05'],
            'under a minute'  => [59, '0:59'],
            'nothing'         => [0, '0:00'],
            'more than a day' => [90061, '25:01:01'],
        ];
    }
}
