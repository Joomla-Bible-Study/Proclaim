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

use Joomla\CMS\Factory;
use Joomla\CMS\User\User;
use Joomla\Database\DatabaseInterface;

/**
 * The publish rule a message has to meet before anything of it is served.
 *
 * The message list shows a message when it is published (or archived), inside
 * its publish dates, and in no series or one that is published and inside its
 * own dates. Downloads, streams, feeds and suggestion lists apply the same rule
 * through this class so the paths cannot disagree about what is published.
 *
 * @since  __DEPLOY_VERSION__
 */
abstract class CwmpublishHelper
{
    /**
     * SQL for "inside the publish dates" on a table alias.
     *
     * Empty and null-date bounds are open.
     *
     * @param   DatabaseInterface  $db     Database driver.
     * @param   string             $alias  Table alias with publish_up and publish_down columns.
     * @param   ?string            $now    The current time as an SQL datetime; null for now.
     *
     * @return  string  A bracketed condition
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function windowSql(DatabaseInterface $db, string $alias, ?string $now = null): string
    {
        $nullDate = $db->quote($db->getNullDate());
        $nowDate  = $db->quote($now ?? Factory::getDate()->toSql());
        $up       = $db->quoteName($alias . '.publish_up');
        $down     = $db->quoteName($alias . '.publish_down');

        return '((' . $up . ' IS NULL OR ' . $up . ' = ' . $nullDate . ' OR ' . $up . ' <= ' . $nowDate . ')'
            . ' AND (' . $down . ' IS NULL OR ' . $down . ' = ' . $nullDate . ' OR ' . $down . ' >= ' . $nowDate . '))';
    }

    /**
     * SQL for "this message may be served", from the message's publish state down to its series.
     *
     * The message must be published or archived, and the series, when it has
     * one, published. With $dates the message and series must also be inside
     * their publish dates. A media file with no message at all passes when
     * $allowNoStudy is set.
     *
     * @param   DatabaseInterface  $db           Database driver.
     * @param   string             $study        Alias of the joined message table.
     * @param   string             $series       Alias of the joined series table.
     * @param   bool               $dates        Whether the publish dates apply.
     * @param   bool               $allowNoStudy  Whether a row with no message passes.
     *
     * @return  string  A bracketed condition
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function messageSql(
        DatabaseInterface $db,
        string $study,
        string $series,
        bool $dates = true,
        bool $allowNoStudy = false
    ): string {
        $seriesId = $db->quoteName($study . '.series_id');

        $seriesOk = $db->quoteName($series . '.published') . ' = 1';

        if ($dates) {
            $seriesOk .= ' AND ' . self::windowSql($db, $series);
        }

        $sql = $db->quoteName($study . '.published') . ' IN (1, 2)';

        if ($dates) {
            $sql .= ' AND ' . self::windowSql($db, $study);
        }

        $sql .= ' AND (' . $seriesId . ' IS NULL OR ' . $seriesId . ' <= 0 OR (' . $seriesOk . '))';

        if ($allowNoStudy) {
            return '(' . $db->quoteName($study . '.id') . ' IS NULL OR (' . $sql . '))';
        }

        return '(' . $sql . ')';
    }

    /**
     * Whether the user is exempt from the publish dates.
     *
     * Those who can edit state or edit see what is scheduled, as they do in the message list.
     *
     * @param   ?User  $user  The user; null for the current user.
     *
     * @return  bool
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function seesScheduled(?User $user = null): bool
    {
        $user ??= Factory::getApplication()->getIdentity();

        return $user->authorise('core.edit.state', 'com_proclaim') || $user->authorise('core.edit', 'com_proclaim');
    }
}
