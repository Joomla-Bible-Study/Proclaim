<?php

/**
 * Part of Proclaim Package
 *
 * @package    Proclaim.Admin
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 * */

namespace CWM\Component\Proclaim\Administrator\Helper;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * Helpers for writing CSV exports that spreadsheet programs open safely.
 *
 * @since  __DEPLOY_VERSION__
 */
final class CwmcsvHelper
{
    /**
     * Make one cell safe to open in a spreadsheet.
     *
     * A string that starts with a formula character is prefixed with an
     * apostrophe so it is read as text. Integers, floats, and strings that
     * are plain numbers (including negative ones) are left alone.
     *
     * @param   mixed  $value  The cell value.
     *
     * @return  mixed  The value, prefixed when it could be read as a formula.
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function safeCell(mixed $value): mixed
    {
        if (!\is_string($value) || $value === '') {
            return $value;
        }

        if (!\in_array($value[0], ['=', '+', '-', '@', "\t", "\r", "\n"], true)) {
            return $value;
        }

        if (preg_match('/^[+-]?\d+(\.\d+)?$/', $value) === 1) {
            return $value;
        }

        return "'" . $value;
    }

    /**
     * Make every cell of a row safe to open in a spreadsheet.
     *
     * @param   array<int|string, mixed>  $row  The row values.
     *
     * @return  array<int|string, mixed>  The row with each cell made safe.
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function safeRow(array $row): array
    {
        return array_map([self::class, 'safeCell'], $row);
    }
}
