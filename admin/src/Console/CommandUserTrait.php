<?php

/**
 * Part of Proclaim Package
 *
 * @package    Proclaim.Admin
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

namespace CWM\Component\Proclaim\Administrator\Console;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;

// phpcs:enable PSR1.Files.SideEffects

use Joomla\CMS\Access\Access;
use Joomla\Database\ParameterType;

/**
 * The user a Proclaim console command acts as: one named by `--user`, or the
 * first active Super User. The models the commands save and delete through
 * check permissions, so the command has to act as a real user.
 *
 * Expects a `$db` property holding the database driver.
 *
 * @since  __DEPLOY_VERSION__
 */
trait CommandUserTrait
{
    /**
     * @param   string  $identifier  A numeric user id, or a username.
     *
     * @return  int|null  The user's id, or null if no active user matches.
     *
     * @since  __DEPLOY_VERSION__
     */
    protected function resolveNamedUser(string $identifier): ?int
    {
        $query = $this->db->createQuery()
            ->select($this->db->quoteName('id'))
            ->from($this->db->quoteName('#__users'))
            ->where($this->db->quoteName('block') . ' = 0');

        if (ctype_digit($identifier)) {
            $id = (int) $identifier;
            $query->where($this->db->quoteName('id') . ' = :id')->bind(':id', $id, ParameterType::INTEGER);
        } else {
            $query->where($this->db->quoteName('username') . ' = :username')
                ->bind(':username', $identifier, ParameterType::STRING);
        }

        $id = $this->db->setQuery($query)->loadResult();

        return $id !== null ? (int) $id : null;
    }

    /**
     * The first active user in a group that carries `core.admin`.
     *
     * @return  int|null
     *
     * @since  __DEPLOY_VERSION__
     */
    protected function resolveDefaultSuperUser(): ?int
    {
        $groupIds = $this->db->setQuery(
            $this->db->createQuery()
                ->select($this->db->quoteName('id'))
                ->from($this->db->quoteName('#__usergroups'))
        )->loadColumn();

        // The (bool) cast is load-bearing: Access::checkGroup() can return
        // null, which fatals a strict-typed closure return without it.
        $superGroupIds = array_values(array_filter(
            $groupIds,
            static fn ($groupId): bool => (bool) Access::checkGroup((int) $groupId, 'core.admin')
        ));

        if ($superGroupIds === []) {
            return null;
        }

        $id = $this->db->setQuery(
            $this->db->createQuery()
                ->select('DISTINCT ' . $this->db->quoteName('u.id'))
                ->from($this->db->quoteName('#__users', 'u'))
                ->join(
                    'INNER',
                    $this->db->quoteName('#__user_usergroup_map', 'm'),
                    $this->db->quoteName('m.user_id') . ' = ' . $this->db->quoteName('u.id')
                )
                ->whereIn($this->db->quoteName('m.group_id'), array_map('intval', $superGroupIds))
                ->where($this->db->quoteName('u.block') . ' = 0')
                ->order($this->db->quoteName('u.id') . ' ASC')
                ->setLimit(1)
        )->loadResult();

        return $id !== null ? (int) $id : null;
    }
}
