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

use Joomla\CMS\Factory;

/**
 * Where on this site a media file may be read, deleted or moved from.
 *
 * A media file's stored filename is written by whoever can edit media files,
 * not only by Super Users. So before Proclaim serves a file from disk, deletes
 * one, or moves one in or out of protected storage, the file must sit where
 * media can live. That rules out:
 * - a file directly in the site root, such as configuration.php;
 * - Joomla's code, cache, log and tmp folders, and Proclaim's backup folder;
 * - hidden files and folders;
 * - by extension, code, configuration, credentials, logs, databases and
 *   whole-site archives.
 *
 * Everything else stays usable. Sites keep their media in folders of their own
 * choosing, and none of those may stop working.
 *
 * @since  __DEPLOY_VERSION__
 */
final class CwmmediaPathPolicy
{
    /**
     * Top-level folders of a Joomla site that hold code or private data.
     *
     * @var    string[]
     * @since  __DEPLOY_VERSION__
     */
    private const array PRIVATE_FOLDERS = [
        'administrator', 'api', 'bin', 'cache', 'cli', 'components', 'includes', 'installation',
        'language', 'layouts', 'libraries', 'logs', 'modules', 'plugins', 'templates', 'tmp',
    ];

    /**
     * Folders below the top level that Proclaim keeps private.
     *
     * @var    string[]
     * @since  __DEPLOY_VERSION__
     */
    private const array PRIVATE_SUBFOLDERS = ['media/com_proclaim/backup'];

    /**
     * Extensions no media file has. Everything Proclaim's own upload setting
     * allows stays off this list, csv and txt included.
     *
     * @var    string[]
     * @since  __DEPLOY_VERSION__
     */
    private const array PRIVATE_EXTENSIONS = [
        // Code a web server runs
        'php', 'php3', 'php4', 'php5', 'php6', 'php7', 'php8', 'php9', 'phtml', 'phar', 'pht', 'phps', 'inc',
        'asp', 'aspx', 'jsp', 'java', 'jar', 'cgi', 'fcgi', 'pl', 'py', 'sh', 'shtml', 'shtm', 'sht', 'stm',
        // Configuration and credentials
        'ini', 'conf', 'cfg', 'cnf', 'env', 'dist', 'htaccess', 'htpasswd', 'json', 'yml', 'yaml', 'xml',
        'toml', 'pem', 'crt', 'cer', 'pfx', 'p12',
        // Logs, databases and leftovers
        'log', 'sql', 'db', 'sqlite', 'sqlite3', 'mdb', 'bak', 'old', 'orig', 'swp',
        // Whole-site and database archives
        'jpa', 'jps', 'gz', 'tgz', 'bz2', 'tbz', 'xz', 'tar',
    ];

    /**
     * Whether a path, relative to the site root, is somewhere media can live.
     * Checked on the path alone, so it also answers for a file not yet there.
     *
     * @param   string    $relativePath    The path, relative to the site root, with either separator
     * @param   string[]  $privateFolders  More folders to refuse, relative to the site root
     *
     * @return  bool  True when a media file may be kept there
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function isMediaLocation(string $relativePath, array $privateFolders = []): bool
    {
        $path     = trim(str_replace('\\', '/', $relativePath), '/');
        $segments = explode('/', $path);

        // A file straight in the site root is the site's own: configuration.php, index.php
        if ($path === '' || \count($segments) < 2) {
            return false;
        }

        // Hidden files and folders, and any segment that would walk the tree
        foreach ($segments as $segment) {
            if ($segment === '' || $segment[0] === '.') {
                return false;
            }
        }

        if (\in_array(strtolower($segments[0]), self::PRIVATE_FOLDERS, true)) {
            return false;
        }

        $lower = strtolower($path) . '/';

        foreach ([...self::PRIVATE_SUBFOLDERS, ...$privateFolders] as $folder) {
            $folder = strtolower(trim(str_replace('\\', '/', $folder), '/'));

            if ($folder !== '' && str_starts_with($lower, $folder . '/')) {
                return false;
            }
        }

        return !\in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), self::PRIVATE_EXTENSIONS, true);
    }

    /**
     * A file's real path relative to the real site root, with forward slashes.
     *
     * @param   string  $absolutePath  The file or folder
     * @param   string  $root          The site root
     *
     * @return  string|null  The relative path, or null when the path is missing or resolves outside the root
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function relativeToRoot(string $absolutePath, string $root): ?string
    {
        $real = realpath($absolutePath);
        $base = realpath($root);

        if ($real === false || $base === false) {
            return null;
        }

        $real = str_replace('\\', '/', $real);
        $base = rtrim(str_replace('\\', '/', $base), '/') . '/';

        // Windows compares paths without regard to case
        $inside = \DIRECTORY_SEPARATOR === '\\'
            ? str_starts_with(strtolower($real), strtolower($base))
            : str_starts_with($real, $base);

        return $inside ? substr($real, \strlen($base)) : null;
    }

    /**
     * Whether an existing file inside the site root is a media file Proclaim
     * may serve, delete or move.
     *
     * @param   string         $absolutePath    The file
     * @param   string         $root            The site root
     * @param   string[]|null  $privateFolders  More folders to refuse; null reads the site's tmp and log folders
     *
     * @return  bool  True only for a file inside the root, somewhere media can live
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function allows(string $absolutePath, string $root, ?array $privateFolders = null): bool
    {
        $relative = self::relativeToRoot($absolutePath, $root);

        return $relative !== null
            && is_file($absolutePath)
            && self::isMediaLocation($relative, $privateFolders ?? self::configuredPrivateFolders($root));
    }

    /**
     * Whether an existing file inside the site root must be refused because it
     * is not a media file. A path that is missing, or resolves outside the
     * root, is not refused here: whatever handled it before still does.
     *
     * @param   string         $absolutePath    The file
     * @param   string         $root            The site root
     * @param   string[]|null  $privateFolders  More folders to refuse; null reads the site's tmp and log folders
     *
     * @return  bool  True for a file inside the root that is not somewhere media can live
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function refuses(string $absolutePath, string $root, ?array $privateFolders = null): bool
    {
        $relative = self::relativeToRoot($absolutePath, $root);

        return $relative !== null
            && !self::isMediaLocation($relative, $privateFolders ?? self::configuredPrivateFolders($root));
    }

    /**
     * The site's tmp and log folders, relative to the root, when the site keeps
     * them inside it under names of its own.
     *
     * @param   string  $root  The site root
     *
     * @return  string[]  The folders, relative to the root
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function configuredPrivateFolders(string $root): array
    {
        $folders = [];

        try {
            $app = Factory::getApplication();

            foreach (['tmp_path', 'log_path'] as $key) {
                $path     = (string) $app->get($key, '');
                $relative = $path !== '' ? self::relativeToRoot($path, $root) : null;

                if ($relative !== null && $relative !== '') {
                    $folders[] = $relative;
                }
            }
        } catch (\Throwable) {
            // Without an application only the fixed lists apply.
        }

        return $folders;
    }
}
