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

use Joomla\CMS\User\User;
use Joomla\Database\DatabaseInterface;
use Joomla\Registry\Registry;

/**
 * Shared query logic for the "check delete files" AJAX guard used before
 * deleting media files (directly, by id) or messages (cascading, by
 * study_id) — both need to warn the admin when the delete would also remove
 * physical files on a delete-enabled server.
 *
 * @since  10.5.6
 */
class CwmmediafilesHelper
{
    /**
     * Keep the ids of the records the user may delete.
     *
     * A record is kept when the user's view levels include its access level and
     * the user holds core.delete on its own asset, or on the section asset when
     * the record has none.
     *
     * @param   DatabaseInterface  $db       Database driver
     * @param   User               $user     The user who asks
     * @param   string             $section  The access.xml section: 'message' or 'mediafile'
     * @param   int[]              $ids      Record ids to check
     *
     * @return  int[]  The ids the user may delete
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function deletableIds(DatabaseInterface $db, User $user, string $section, array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));

        if ($ids === []) {
            return [];
        }

        $table = match ($section) {
            'message'   => '#__bsms_studies',
            'mediafile' => '#__bsms_mediafiles',
            default     => throw new \InvalidArgumentException('Invalid section: ' . $section),
        };

        $query = $db->createQuery()
            ->select($db->quoteName(['id', 'access', 'asset_id']))
            ->from($db->quoteName($table))
            ->whereIn($db->quoteName('id'), $ids);

        $allowed = [];

        foreach ($db->setQuery($query)->loadObjectList() as $row) {
            if (!CwmcampusAccess::userMaySeeLevel((int) $row->access, $user)) {
                continue;
            }

            $asset = (int) $row->asset_id > 0 ? 'com_proclaim.' . $section . '.' . (int) $row->id : 'com_proclaim.' . $section;

            if ($user->authorise('core.delete', $asset)) {
                $allowed[] = (int) $row->id;
            }
        }

        return $allowed;
    }

    /**
     * Find media files, among the given ids, that have a physical file on a
     * delete-enabled server — the set a delete confirmation must warn about.
     *
     * @param   DatabaseInterface  $db        Database driver
     * @param   int[]              $ids       Record ids to check
     * @param   string             $idColumn  Which id the caller's $ids are: 'id' (media
     *                                        file ids, CwmmediafilesController) or
     *                                        'study_id' (message/study ids, CwmmessagesController)
     *
     * @return  array<int, array{id: int, filename: string, message: string, server: string}>
     *
     * @since   10.5.6
     */
    public static function findFilesForDelete(DatabaseInterface $db, array $ids, string $idColumn): array
    {
        if (empty($ids)) {
            return [];
        }

        $column = match ($idColumn) {
            'id', 'study_id' => $db->quoteName('mf.' . $idColumn),
            default          => throw new \InvalidArgumentException('Invalid id column: ' . $idColumn),
        };

        $query = $db->createQuery()
            ->select([
                $db->quoteName('mf.id'),
                $db->quoteName('mf.params', 'mf_params'),
                $db->quoteName('sv.server_name'),
                $db->quoteName('sv.params', 'sv_params'),
                $db->quoteName('st.studytitle'),
            ])
            ->from($db->quoteName('#__bsms_mediafiles', 'mf'))
            ->join('INNER', $db->quoteName('#__bsms_servers', 'sv') . ' ON ' . $db->quoteName('sv.id') . ' = ' . $db->quoteName('mf.server_id'))
            ->join('LEFT', $db->quoteName('#__bsms_studies', 'st') . ' ON ' . $db->quoteName('st.id') . ' = ' . $db->quoteName('mf.study_id'))
            ->whereIn($column, $ids)
            ->where($db->quoteName('mf.server_id') . ' > 0');
        $db->setQuery($query);
        $rows = $db->loadObjectList();

        $files = [];

        foreach ($rows as $row) {
            $svParams = new Registry($row->sv_params ?: '{}');

            if (!(int) $svParams->get('delete_files', 0)) {
                continue;
            }

            $mfParams = new Registry($row->mf_params ?: '{}');
            $filename = $mfParams->get('filename', '');

            if ($filename === '') {
                continue;
            }

            $files[] = [
                'id'       => (int) $row->id,
                'filename' => $filename,
                'message'  => $row->studytitle ?: '',
                'server'   => $row->server_name ?: '',
            ];
        }

        return $files;
    }
}
