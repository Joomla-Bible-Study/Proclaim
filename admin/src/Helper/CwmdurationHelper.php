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

use Joomla\CMS\Cache\CacheControllerFactoryInterface;
use Joomla\CMS\Factory;
use Joomla\CMS\User\User;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;
use Joomla\Registry\Registry;

/**
 * A media file's duration: reading a platform's value, and filling it in.
 *
 * A duration lives in a media file's params as media_hours, media_minutes and
 * media_seconds, each zero-padded. Filling one writes those three keys and
 * nothing else, and only while the file still has no duration, so a value an
 * administrator set by hand is never replaced.
 *
 * @since  __DEPLOY_VERSION__
 */
final class CwmdurationHelper
{
    /**
     * Seconds in an ISO 8601 duration such as PT1H2M3S, or 0 when it can't be
     * read or is zero.
     *
     * A day part is counted too, as YouTube writes a duration of a day or more
     * that way. A live or upcoming broadcast reports P0D, which reads as 0.
     *
     * @param   string  $iso  The duration, such as PT1H2M3S.
     *
     * @return  int  The duration in seconds
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function toSeconds(string $iso): int
    {
        if (preg_match('/^P(?:(\d+)D)?(?:T(?:(\d+)H)?(?:(\d+)M)?(?:(\d+)S)?)?$/', trim($iso), $m) !== 1) {
            return 0;
        }

        return ((int) ($m[1] ?? 0)) * 86400
            + ((int) ($m[2] ?? 0)) * 3600
            + ((int) ($m[3] ?? 0)) * 60
            + (int) ($m[4] ?? 0);
    }

    /**
     * Whether a media file has no duration.
     *
     * Blank and zero parts both count as none, whether stored as '0' or '00'.
     *
     * @param   Registry  $params  The media file's params.
     *
     * @return  bool  True when every part is blank or zero
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function isMissing(Registry $params): bool
    {
        return !(int) $params->get('media_hours', 0)
            && !(int) $params->get('media_minutes', 0)
            && !(int) $params->get('media_seconds', 0);
    }

    /**
     * A media file's stored duration in seconds, 0 when it has none.
     *
     * @param   Registry  $params  The media file's params.
     *
     * @return  int  The duration
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function seconds(Registry $params): int
    {
        return max(
            0,
            (int) $params->get('media_hours', 0) * 3600
            + (int) $params->get('media_minutes', 0) * 60
            + (int) $params->get('media_seconds', 0)
        );
    }

    /**
     * A duration as the message edit screen shows it: 1:02:03, or 4:05 under
     * an hour.
     *
     * @param   int  $seconds  The duration in seconds.
     *
     * @return  string  The formatted duration
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function format(int $seconds): string
    {
        $seconds = max(0, $seconds);
        $hours   = intdiv($seconds, 3600);
        $minutes = intdiv($seconds % 3600, 60);
        $rest    = $seconds % 60;

        return $hours > 0
            ? \sprintf('%d:%02d:%02d', $hours, $minutes, $rest)
            : \sprintf('%d:%02d', $minutes, $rest);
    }

    /**
     * Give media files a duration, where they still have none.
     *
     * Each file's params are read again just before its write, so a value set
     * since the caller looked is kept, and only the three duration keys change.
     *
     * @param   DatabaseInterface  $db        The database.
     * @param   int[]              $mediaIds  The media files, such as every file showing one video.
     * @param   int                $seconds   The duration in seconds.
     *
     * @return  int[]  The ids of the files given the duration
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function fill(DatabaseInterface $db, array $mediaIds, int $seconds): array
    {
        if ($seconds <= 0) {
            return [];
        }

        $filled = [];

        foreach (array_unique(array_map('intval', $mediaIds)) as $mediaId) {
            if ($mediaId <= 0) {
                continue;
            }

            $query = $db->createQuery()
                ->select($db->quoteName('params'))
                ->from($db->quoteName('#__bsms_mediafiles'))
                ->where($db->quoteName('id') . ' = :id')
                ->bind(':id', $mediaId, ParameterType::INTEGER);
            $json = $db->setQuery($query)->loadResult();

            if ($json === null) {
                continue;
            }

            $params = new Registry($json);

            if (!self::isMissing($params)) {
                continue;
            }

            $params->set('media_hours', str_pad((string) intdiv($seconds, 3600), 2, '0', STR_PAD_LEFT));
            $params->set('media_minutes', str_pad((string) intdiv($seconds % 3600, 60), 2, '0', STR_PAD_LEFT));
            $params->set('media_seconds', str_pad((string) ($seconds % 60), 2, '0', STR_PAD_LEFT));

            $encoded = $params->toString();
            $update  = $db->createQuery()
                ->update($db->quoteName('#__bsms_mediafiles'))
                ->set($db->quoteName('params') . ' = :params')
                ->where($db->quoteName('id') . ' = :id')
                ->where($db->quoteName('params') . ' = :read')
                ->bind(':params', $encoded)
                ->bind(':id', $mediaId, ParameterType::INTEGER)
                ->bind(':read', $json);
            $db->setQuery($update)->execute();

            // A save since the read changed the row; that save stands.
            if ($db->getAffectedRows() < 1) {
                continue;
            }

            $filled[] = $mediaId;
        }

        return $filled;
    }

    /**
     * Whether a user may give a media file a duration: the checks that decide
     * whether they may edit it.
     *
     * The file's view level must be one of the user's, unless they are an
     * administrator, and they need edit on the file. That is its own asset
     * when it has one, else the media file section's.
     *
     * @param   User  $user     The user.
     * @param   int   $access   The media file's view level.
     * @param   int   $id       The media file id.
     * @param   int   $assetId  The media file's asset id, 0 when it has none.
     *
     * @return  bool  True when the user may edit the file
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function mayFill(User $user, int $access, int $id, int $assetId): bool
    {
        if ($access > 0 && !$user->authorise('core.admin') && !\in_array($access, array_map('intval', $user->getAuthorisedViewLevels()), true)) {
            return false;
        }

        $asset = $assetId > 0 ? 'com_proclaim.mediafile.' . $id : 'com_proclaim.mediafile';

        return $user->authorise('core.edit', $asset);
    }

    /**
     * Clean the caches a duration shows through, after durations were filled.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function cleanCache(): void
    {
        foreach (['com_proclaim', 'mod_proclaim', 'mod_proclaim_podcast'] as $group) {
            try {
                Factory::getContainer()
                    ->get(CacheControllerFactoryInterface::class)
                    ->createCacheController('callback', ['defaultgroup' => $group])
                    ->clean();
            } catch (\Throwable) {
                // A cache that can't be cleaned keeps a stale copy until it
                // expires; the durations are written either way.
            }
        }
    }
}
