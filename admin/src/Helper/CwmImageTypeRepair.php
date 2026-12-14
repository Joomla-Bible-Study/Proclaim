<?php

/**
 * Part of Proclaim Package
 *
 * @package    Proclaim.Admin
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

namespace CWM\Component\Proclaim\Administrator\Helper;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;

// phpcs:enable PSR1.Files.SideEffects

use Joomla\CMS\Language\Text;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;

/**
 * Renames image files whose name doesn't match their type, such as a JPEG named
 * ".png", to their real type, and points every record that uses one at the new name.
 *
 * Thumbnails made before 10.1 were JPEG data under the original's name, and the 10.1
 * image move made such a thumbnail a record's image when the original was gone. A
 * save keeps such an image, but warns, since it fails validation.
 *
 * Only the image file is renamed. Its WebP and thumbnail siblings are named after the
 * base name, which stays. A file outside Proclaim's own image folders is left as it
 * is, and so is one whose new name is taken.
 *
 * @since  __DEPLOY_VERSION__
 */
final class CwmImageTypeRepair
{
    /**
     * The columns that hold image paths, by table.
     *
     * @since  __DEPLOY_VERSION__
     */
    private const array COLUMNS = [
        '#__bsms_studies'   => ['image', 'thumbnailm'],
        '#__bsms_series'    => ['image', 'series_thumbnail'],
        '#__bsms_teachers'  => ['image', 'teacher_image', 'teacher_thumbnail'],
        '#__bsms_podcast'   => ['image', 'podcastimage', 'alternateimage', 'podcast_image_subscribe'],
        '#__bsms_locations' => ['image'],
    ];

    /**
     * The extensions a file must have to be renamed.
     *
     * @since  __DEPLOY_VERSION__
     */
    private const array IMAGE_EXTENSIONS = ['jpg', 'jpeg', 'png', 'gif', 'webp'];

    /**
     * The image files records use whose name doesn't match their type.
     *
     * @param   DatabaseInterface  $db      The database
     * @param   string             $folder  Only files under this folder, relative to the site root, or '' for all
     *
     * @return  array<string, array{extension: string, refs: list<array{table: string, column: string, id: int, value: string}>}>
     *          Each file's path relative to the site root, in path order, with the extension its content
     *          calls for and every column that holds it
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function find(DatabaseInterface $db, string $folder = ''): array
    {
        $prefix = $folder === '' ? '' : rtrim($folder, '/') . '/';
        $uses   = [];

        foreach (self::COLUMNS as $table => $columns) {
            $filled = array_map(static fn (string $column): string => $db->quoteName($column) . " != ''", $columns);

            $rows = $db->setQuery(
                $db->createQuery()
                    ->select($db->quoteName(['id', ...$columns]))
                    ->from($db->quoteName($table))
                    ->where('(' . implode(' OR ', $filled) . ')')
            )->loadObjectList();

            foreach ($rows as $row) {
                foreach ($columns as $column) {
                    $value = (string) ($row->$column ?? '');
                    $path  = Cwmthumbnail::mediaFieldPath($value);

                    if ($path !== '' && ($prefix === '' || str_starts_with($path, $prefix))) {
                        $uses[$path][] = ['table' => $table, 'column' => $column, 'id' => (int) $row->id, 'value' => $value];
                    }
                }
            }
        }

        ksort($uses, SORT_STRING);

        $found = [];

        foreach ($uses as $path => $refs) {
            $path      = (string) $path;
            $file      = JPATH_ROOT . '/' . ltrim($path, '/');
            $extension = Cwmthumbnail::fittingExtension($file);

            // A missing or unreadable file keeps its own extension here, so it isn't listed.
            if ($extension !== strtolower(pathinfo($path, PATHINFO_EXTENSION))) {
                $found[$path] = ['extension' => $extension, 'refs' => $refs];
            }
        }

        return $found;
    }

    /**
     * Rename the next images whose name doesn't match their type, after a given one.
     * An image that can't be renamed is reported and passed over, so the next batch
     * starts after it.
     *
     * @param   DatabaseInterface  $db      The database
     * @param   string             $after   The path to continue after, or '' to start from the first
     * @param   int                $limit   How many images to rename at most
     * @param   string             $folder  Only files under this folder, relative to the site root, or '' for all
     *
     * @return  array{renamed: int, failed: list<array{path: string, reason: string}>, last: string, remaining: int}
     *          How many were renamed, which weren't and why, the path to continue after, and how many images
     *          come after it
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function repairBatch(DatabaseInterface $db, string $after = '', int $limit = 25, string $folder = ''): array
    {
        $pending = array_filter(
            self::find($db, $folder),
            static fn (int|string $path): bool => $after === '' || strcmp((string) $path, $after) > 0,
            ARRAY_FILTER_USE_KEY
        );

        $batch  = \array_slice($pending, 0, max(1, $limit), true);
        $result = ['renamed' => 0, 'failed' => [], 'last' => $after, 'remaining' => \count($pending) - \count($batch)];

        foreach ($batch as $path => $found) {
            $path   = (string) $path;
            $reason = self::repair($db, $path, $found['extension'], $found['refs']);

            if ($reason === null) {
                $result['renamed']++;
            } else {
                $result['failed'][] = ['path' => $path, 'reason' => $reason];
            }

            $result['last'] = $path;
        }

        return $result;
    }

    /**
     * Why an image can't be renamed to the given extension, if it can't. "outside": it
     * isn't named as an image, or lies outside Proclaim's image folders. "taken": a file
     * already has the new name.
     *
     * @param   string  $path       The file, relative to the site root
     * @param   string  $extension  The extension its content calls for
     *
     * @return  ?string  "outside" or "taken", or null when it can be renamed
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function blocker(string $path, string $extension): ?string
    {
        $own = pathinfo($path, PATHINFO_EXTENSION);

        if (
            !\in_array(strtolower($own), self::IMAGE_EXTENSIONS, true)
            || !\in_array($extension, self::IMAGE_EXTENSIONS, true)
            || !Cwmthumbnail::withinImageFolders($path)
        ) {
            return 'outside';
        }

        return file_exists(JPATH_ROOT . '/' . ltrim(self::renamed($path, $extension), '/')) ? 'taken' : null;
    }

    /**
     * Rename one image to the extension its content calls for, and point every column
     * that holds it at the new name. When a column can't be updated, the updates are
     * rolled back and the file gets its old name back.
     *
     * @param   DatabaseInterface  $db         The database
     * @param   string             $path       The file, relative to the site root
     * @param   string             $extension  The extension its content calls for
     * @param   array              $refs       The columns that hold it: table, column, id and the stored value
     *
     * @return  ?string  Why it wasn't renamed, or null when it was
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function repair(DatabaseInterface $db, string $path, string $extension, array $refs): ?string
    {
        $blocker = self::blocker($path, $extension);

        if ($blocker !== null) {
            return Text::_($blocker === 'taken' ? 'JBS_ADM_IMAGE_TYPES_NAME_TAKEN' : 'JBS_ADM_IMAGE_TYPES_OUTSIDE');
        }

        $newPath = self::renamed($path, $extension);
        $oldFile = JPATH_ROOT . '/' . ltrim($path, '/');
        $newFile = JPATH_ROOT . '/' . ltrim($newPath, '/');

        if (!@rename($oldFile, $newFile)) {
            return Text::_('JBS_ADM_IMAGE_TYPES_RENAME_FAILED');
        }

        try {
            $db->transactionStart(true);

            foreach ($refs as $ref) {
                $db->setQuery(
                    $db->createQuery()
                        ->update($db->quoteName($ref['table']))
                        ->set($db->quoteName($ref['column']) . ' = :new')
                        ->where($db->quoteName('id') . ' = :id')
                        ->where($db->quoteName($ref['column']) . ' = :old')
                        ->bind(':new', $newPath)
                        ->bind(':id', $ref['id'], ParameterType::INTEGER)
                        ->bind(':old', $ref['value'])
                )->execute();

                // A record changed since the scan would keep pointing at the old name.
                if ($db->getAffectedRows() !== 1) {
                    throw new \RuntimeException('A record changed while its image was being renamed.');
                }
            }

            $db->transactionCommit(true);
        } catch (\Throwable) {
            try {
                $db->transactionRollback(true);
            } catch (\Throwable) {
                // Nothing was written, so there is nothing to undo.
            }

            @rename($newFile, $oldFile);

            return Text::_('JBS_ADM_IMAGE_TYPES_UPDATE_FAILED');
        }

        return null;
    }

    /**
     * A path with its extension replaced.
     *
     * @param   string  $path       The path, which has an extension
     * @param   string  $extension  The new extension
     *
     * @return  string  The path with the new extension
     *
     * @since   __DEPLOY_VERSION__
     */
    private static function renamed(string $path, string $extension): string
    {
        return substr($path, 0, -\strlen(pathinfo($path, PATHINFO_EXTENSION))) . $extension;
    }
}
