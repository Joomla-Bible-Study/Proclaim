<?php

/**
 * Part of Proclaim Package
 *
 * @package    Proclaim.Admin
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 * @since      __DEPLOY_VERSION__
 */

namespace CWM\Component\Proclaim\Administrator\Helper;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

use Joomla\CMS\Factory;
use Joomla\CMS\User\User;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;

/**
 * Record-level view-level checks for multi-campus installations.
 *
 * Each campus has its own view level, so whether a user may act on a record
 * depends on the record's access level as well as on the Joomla asset rules.
 * Super Users (core.admin) are never restricted. A record whose access level
 * is 0 or unknown carries no restriction.
 *
 * @package  Proclaim.Admin
 * @since    __DEPLOY_VERSION__
 */
final class CwmcampusAccess
{
    /**
     * Whether the user's authorised view levels include an access level.
     *
     * @param   int        $access  The record's access level ID
     * @param   User|null  $user    The user to test; the current identity when null
     *
     * @return  bool  True when the user may see records at this level
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function userMaySeeLevel(int $access, ?User $user = null): bool
    {
        $user ??= Factory::getApplication()->getIdentity();

        if ($user->authorise('core.admin')) {
            return true;
        }

        return $access === 0 || \in_array($access, $user->getAuthorisedViewLevels(), true);
    }

    /**
     * Whether the user's view levels include the access level of a record.
     *
     * A record that cannot be found is not restricted here; the caller's own
     * load fails on it.
     *
     * @param   string     $table  The table name, with the #__ prefix
     * @param   int        $id     The record primary key
     * @param   User|null  $user   The user to test; the current identity when null
     *
     * @return  bool  True when the user may act on the record
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function userMaySeeRecord(string $table, int $id, ?User $user = null): bool
    {
        return self::filterIdsByViewLevel($table, [$id], $user) !== [];
    }

    /**
     * Keep only the record IDs whose access level the user may see.
     *
     * Reads the access levels of all IDs in one query. IDs with no matching
     * row are kept, so the caller's own load reports them.
     *
     * @param   string     $table  The table name, with the #__ prefix
     * @param   array      $ids    The record primary keys
     * @param   User|null  $user   The user to test; the current identity when null
     *
     * @return  int[]  The permitted IDs, in their original order
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function filterIdsByViewLevel(string $table, array $ids, ?User $user = null): array
    {
        $ids   = array_values(array_unique(array_filter(array_map('intval', $ids))));
        $user ??= Factory::getApplication()->getIdentity();

        if ($ids === [] || $user->authorise('core.admin')) {
            return $ids;
        }

        $db    = Factory::getContainer()->get(DatabaseInterface::class);
        $query = $db->createQuery()
            ->select($db->quoteName(['id', 'access']))
            ->from($db->quoteName($table))
            ->whereIn($db->quoteName('id'), $ids, ParameterType::INTEGER);
        $rows = $db->setQuery($query)->loadAssocList('id') ?: [];

        return array_values(array_filter(
            $ids,
            static fn (int $id): bool => !isset($rows[$id])
                || self::userMaySeeLevel((int) $rows[$id]['access'], $user)
        ));
    }

    /**
     * Keep only the comment IDs whose parent message's view level the user may see.
     *
     * A comment's own access level defaults to 0, which carries no
     * restriction, so the message the comment belongs to decides. A comment
     * with no matching message is kept, so the caller's own load reports it.
     *
     * @param   array      $ids   The comment primary keys
     * @param   User|null  $user  The user to test; the current identity when null
     *
     * @return  int[]  The permitted IDs, in their original order
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function filterCommentIdsByMessageLevel(array $ids, ?User $user = null): array
    {
        $ids   = array_values(array_unique(array_filter(array_map('intval', $ids))));
        $user ??= Factory::getApplication()->getIdentity();

        if ($ids === [] || $user->authorise('core.admin')) {
            return $ids;
        }

        $db    = Factory::getContainer()->get(DatabaseInterface::class);
        $query = $db->createQuery()
            ->select([
                $db->quoteName('c.id'),
                $db->quoteName('c.access', 'comment_access'),
                $db->quoteName('s.access', 'message_access'),
            ])
            ->from($db->quoteName('#__bsms_comments', 'c'))
            ->join(
                'LEFT',
                $db->quoteName('#__bsms_studies', 's') . ' ON ' . $db->quoteName('s.id') . ' = ' . $db->quoteName('c.study_id')
            )
            ->whereIn($db->quoteName('c.id'), $ids, ParameterType::INTEGER);
        $rows = $db->setQuery($query)->loadAssocList('id') ?: [];

        return array_values(array_filter(
            $ids,
            static fn (int $id): bool => !isset($rows[$id])
                || (
                    ($rows[$id]['message_access'] === null
                        || self::userMaySeeLevel((int) $rows[$id]['message_access'], $user))
                    && self::userMaySeeLevel((int) $rows[$id]['comment_access'], $user)
                )
        ));
    }
}
