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

/**
 * Where a podcast's feed file may be written.
 *
 * The filename is typed by whoever can edit a podcast, and every save rebuilds
 * every feed, so the name is checked before anything is written. A feed lives
 * under the site root, because that is where its address points, and only in
 * the site root or a folder of the site's own: never in Joomla's own folders,
 * never in a hidden one, and never above the root. It replaces an existing
 * file only when that file is already a feed.
 *
 * @since  __DEPLOY_VERSION__
 */
final class CwmpodcastFeedFile
{
    /**
     * Top-level folders of a Joomla site that hold code or private data.
     *
     * @var    string[]
     * @since  __DEPLOY_VERSION__
     */
    private const array SITE_FOLDERS = [
        'administrator', 'api', 'bin', 'cache', 'cli', 'components', 'includes', 'installation',
        'language', 'layouts', 'libraries', 'logs', 'modules', 'plugins', 'templates', 'tmp',
    ];

    /**
     * The feed's filename relative to the site root, or null when it is not a
     * name a feed may use. Each segment starts with a letter, a digit, - or _,
     * so none is hidden or climbs the tree, and the name ends in .xml or .rss.
     *
     * @param   string  $filename  The filename as stored, with either separator
     *
     * @return  string|null  The relative path with forward slashes, or null
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function normalise(string $filename): ?string
    {
        $name = ltrim(str_replace('\\', '/', trim($filename)), '/');

        if (preg_match('#^([\p{L}\p{N}_-][\p{L}\p{N} ._-]*/)*[\p{L}\p{N}_-][\p{L}\p{N} ._-]*\.(xml|rss)$#iu', $name) !== 1) {
            return null;
        }

        $lower = strtolower($name);

        if (
            str_starts_with($lower, 'media/com_proclaim/backup/')
            || (str_contains($name, '/') && \in_array(explode('/', $lower)[0], self::SITE_FOLDERS, true))
        ) {
            return null;
        }

        return $name;
    }

    /**
     * Where on disk the feed is written: always under the site root.
     *
     * @param   string  $filename  The filename as stored
     * @param   string  $root      The site root
     *
     * @return  string|null  The absolute path, or null when the name is refused
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function path(string $filename, string $root = JPATH_ROOT): ?string
    {
        $name = self::normalise($filename);

        return $name === null ? null : rtrim($root, '/\\') . '/' . $name;
    }

    /**
     * Whether a feed may be written to this path. Nothing there, or a file that
     * is already an RSS feed, may be; any other file, or a link, is left alone.
     *
     * @param   string  $absolutePath  Where the feed would be written
     *
     * @return  bool  True when writing the feed replaces nothing but a feed
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function mayWrite(string $absolutePath): bool
    {
        if (is_link($absolutePath)) {
            return false;
        }

        if (!file_exists($absolutePath)) {
            return true;
        }

        if (!is_file($absolutePath)) {
            return false;
        }

        $head = file_get_contents($absolutePath, false, null, 0, 4096);

        return \is_string($head) && stripos($head, '<rss') !== false;
    }
}
