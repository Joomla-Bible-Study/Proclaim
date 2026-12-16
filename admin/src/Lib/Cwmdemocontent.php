<?php

/**
 * Part of Proclaim Package
 *
 * @package    Proclaim.Admin
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

namespace CWM\Component\Proclaim\Administrator\Lib;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;

// phpcs:enable PSR1.Files.SideEffects

use Joomla\CMS\Factory;
use Joomla\CMS\MVC\Factory\MVCFactoryInterface;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;

/**
 * The demo content the setup wizard downloads: whether it is installed, what
 * removing it would do, and the removal itself, through {@see Cwmimportremover}.
 *
 * @since  __DEPLOY_VERSION__
 */
final class Cwmdemocontent
{
    /**
     * The import tag the setup wizard records the demo content under. Fixed,
     * so a second run of the wizard finds the first import and skips it.
     *
     * @var    string
     * @since  __DEPLOY_VERSION__
     */
    public const string TAG = 'wizard-remote-demo-content';

    /**
     * Each table an import can create rows in, with the column that names a
     * row, for listing what a removal keeps. A media file has no name of its
     * own, so its message's title is used.
     *
     * @var    array<string, string>
     * @since  __DEPLOY_VERSION__
     */
    private const array TITLE_COLUMNS = [
        '#__bsms_teachers'  => 'teachername',
        '#__bsms_series'    => 'series_text',
        '#__bsms_studies'   => 'studytitle',
        '#__bsms_locations' => 'location_text',
        '#__bsms_servers'   => 'server_name',
    ];

    /**
     * Whether any of the demo content is still recorded on this site.
     *
     * @return  bool
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function isInstalled(): bool
    {
        return Cwmimportmanifest::exists(self::TAG);
    }

    /**
     * What removing an import would do, ready to show: how many of each kind
     * it deletes, and each thing it keeps, named, with the reason.
     *
     * @param   array  $plan  A plan from {@see Cwmimportremover::plan()}.
     *
     * @return  array{delete: array<string, int>, keep: list<array{type: string, name: string, reason: string}>}
     *          `delete` and `type` use a table name, or `files`.
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function describe(array $plan): array
    {
        $delete = [];
        $keep   = [];

        foreach ($plan as $entry) {
            $type = $entry['file'] !== null ? 'files' : (string) $entry['table'];

            if ($entry['action'] === 'delete') {
                $delete[$type] = ($delete[$type] ?? 0) + 1;

                continue;
            }

            $keep[] = [
                'type'   => $type,
                'name'   => $entry['file'] !== null ? (string) $entry['file'] : self::rowName($type, (int) $entry['id']),
                'reason' => (string) $entry['reason'],
            ];
        }

        return ['delete' => $delete, 'keep' => $keep];
    }

    /**
     * Remove the demo content: delete what can go, release what is kept to
     * the site, and keep tracking only what a model refused to delete.
     *
     * The plan is worked out here, never taken from a request.
     *
     * @param   ?MVCFactoryInterface  $factory  Overrides the component's MVC factory. Exists for tests.
     *
     * @return  array{removed: int, kept: list<array{type: string, name: string, reason: string}>, retry: bool}
     *          How many rows and files were deleted, what was kept, and whether
     *          some of it is still tracked for another try.
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function remove(?MVCFactoryInterface $factory = null): array
    {
        if (!self::isInstalled()) {
            return ['removed' => 0, 'kept' => [], 'retry' => false];
        }

        $remover = new Cwmimportremover($factory);
        $result  = $remover->execute(self::TAG, $remover->plan(self::TAG));

        $kept = [];

        foreach ($result['kept'] as $entry) {
            $type   = $entry['file'] !== null ? 'files' : (string) $entry['table'];
            $kept[] = [
                'type'   => $type,
                'name'   => $entry['file'] !== null ? (string) $entry['file'] : self::rowName($type, (int) $entry['id']),
                'reason' => (string) $entry['reason'],
            ];
        }

        $remover->releaseKept(self::TAG, $result['kept']);

        $removed = 0;

        foreach (['#__bsms_mediafiles', '#__bsms_servers', '#__bsms_studies', '#__bsms_locations', '#__bsms_series', '#__bsms_teachers', 'files'] as $key) {
            $removed += (int) ($result['removed'][$key] ?? 0);
        }

        return ['removed' => $removed, 'kept' => $kept, 'retry' => self::isInstalled()];
    }

    /**
     * A row's name for the list of what a removal keeps.
     *
     * @param   string  $table  The row's table.
     * @param   int     $id     The row's id.
     *
     * @return  string  Its name, or `#id` when it has none or is gone
     *
     * @since   __DEPLOY_VERSION__
     */
    private static function rowName(string $table, int $id): string
    {
        $db = Factory::getContainer()->get(DatabaseInterface::class);

        try {
            if ($table === '#__bsms_mediafiles') {
                $query = $db->createQuery()
                    ->select($db->quoteName('s.studytitle'))
                    ->from($db->quoteName('#__bsms_mediafiles', 'm'))
                    ->join('LEFT', $db->quoteName('#__bsms_studies', 's') . ' ON ' . $db->quoteName('s.id') . ' = ' . $db->quoteName('m.study_id'))
                    ->where($db->quoteName('m.id') . ' = :id')
                    ->bind(':id', $id, ParameterType::INTEGER);
            } elseif (isset(self::TITLE_COLUMNS[$table])) {
                $query = $db->createQuery()
                    ->select($db->quoteName(self::TITLE_COLUMNS[$table]))
                    ->from($db->quoteName($table))
                    ->where($db->quoteName('id') . ' = :id')
                    ->bind(':id', $id, ParameterType::INTEGER);
            } else {
                return '#' . $id;
            }

            $name = (string) $db->setQuery($query)->loadResult();
        } catch (\RuntimeException) {
            $name = '';
        }

        return $name !== '' ? $name : '#' . $id;
    }
}
