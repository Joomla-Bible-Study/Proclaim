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

use Joomla\CMS\Application\ApplicationHelper;
use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Image\Image;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Log\Log;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;
use Joomla\Filesystem\File;
use Joomla\Filesystem\Folder;
use Joomla\Filesystem\Path;

/**
 * Thumbnail helper class
 *
 * @package  Proclaim.Admin
 * @since    9.0.0
 */
class Cwmthumbnail
{
    public const int SCALE_INSIDE = 2;

    /**
     * JPEG quality (0-100) for the thumbnails and copies Proclaim writes. Joomla's
     * Image::toFile() uses 100 when no quality is given, which makes files two to
     * three times larger with no visible gain.
     *
     * @since __DEPLOY_VERSION__
     */
    public const int JPEG_QUALITY = 82;

    /**
     * WebP quality (0-100) for the thumbnails and WebP copies Proclaim writes.
     *
     * @since __DEPLOY_VERSION__
     */
    public const int WEBP_QUALITY = 80;

    /**
     * PNG compression level (0-9) for the thumbnails Proclaim writes. PNG is
     * lossless at every level; Joomla's default of 0 stores it uncompressed.
     *
     * @since __DEPLOY_VERSION__
     */
    public const int PNG_COMPRESSION = 8;

    /**
     * Allowed base paths for image operations (safety whitelist)
     */
    private const array ALLOWED_PATHS = [
        'images/biblestudy/studies/',
        'images/biblestudy/teachers/',
        'images/biblestudy/series/',
    ];

    /**
     * Maximum length of the generated base filename (before the version hash and
     * extension are appended). Keeps the final name — including the "thumb_"
     * prefix and ".webp" variants — comfortably within the 255-byte filesystem
     * limit and avoids unwieldy names built from long sermon titles.
     *
     * @since 10.3.3
     */
    private const int MAX_BASENAME_LENGTH = 80;

    /**
     * The folders the image fields upload into, relative to the site root. A save moves
     * a file found directly in one of them into its record's folder.
     *
     * @since 10.7.16
     */
    private const array UPLOAD_FOLDERS = [
        'images/biblestudy',
        'images/biblestudy/studies',
        'images/biblestudy/series',
        'images/biblestudy/teachers',
    ];

    /**
     * The file extensions each accepted image type may carry. A file of that type
     * is named with the first.
     *
     * @since 10.7.16
     */
    private const array TYPE_EXTENSIONS = [
        'image/jpeg' => ['jpg', 'jpeg'],
        'image/png'  => ['png'],
        'image/gif'  => ['gif'],
        'image/webp' => ['webp'],
    ];

    /**
     * Validate an image file before processing
     *
     * @param   string  $filePath       Absolute path to the file
     * @param   array   $allowedTypes   Allowed MIME types
     * @param   int     $maxSizeBytes   Maximum file size in bytes (default: 10MB)
     * @param   int     $maxDimension   Maximum width/height in pixels (default: 5000)
     *
     * @return  array{valid: bool, error: ?string}  Validation result
     *
     * @since 10.1.0
     */
    public static function validate(
        string $filePath,
        array $allowedTypes = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'],
        int $maxSizeBytes = 10485760,
        int $maxDimension = 5000
    ): array {
        // Check file exists and is readable
        if (!is_file($filePath) || !is_readable($filePath)) {
            return ['valid' => false, 'error' => 'File not found or not readable'];
        }

        // Check file size
        $fileSize = filesize($filePath);
        if ($fileSize > $maxSizeBytes) {
            $maxMB = round($maxSizeBytes / 1048576, 1);

            return ['valid' => false, 'error' => "File size exceeds maximum allowed ({$maxMB}MB)"];
        }

        // Check MIME type using finfo
        $finfo    = new \finfo(FILEINFO_MIME_TYPE);
        $mimeType = $finfo->file($filePath);

        if (!\in_array($mimeType, $allowedTypes, true)) {
            return ['valid' => false, 'error' => 'Invalid file type. Allowed: JPG, PNG, GIF, WEBP'];
        }

        // Verify extension matches MIME type (security check)
        $extension = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));

        if (isset(self::TYPE_EXTENSIONS[$mimeType]) && !\in_array($extension, self::TYPE_EXTENSIONS[$mimeType], true)) {
            return ['valid' => false, 'error' => 'File extension does not match content type'];
        }

        // Check image dimensions
        $imageInfo = @getimagesize($filePath);
        if ($imageInfo === false) {
            return ['valid' => false, 'error' => 'Could not read image dimensions'];
        }

        if ($imageInfo[0] > $maxDimension || $imageInfo[1] > $maxDimension) {
            return ['valid' => false, 'error' => "Image dimensions exceed maximum ({$maxDimension}px)", 'warning' => null];
        }

        // Warn about low-resolution images (below 400px on longest side)
        $minRecommended = 400;
        $warning        = null;

        if ($imageInfo[0] < $minRecommended && $imageInfo[1] < $minRecommended) {
            $warning = "Image is only {$imageInfo[0]}×{$imageInfo[1]}px. "
                . "For best quality, use images at least {$minRecommended}px on the longest side.";
        }

        return ['valid' => true, 'error' => null, 'warning' => $warning];
    }

    /**
     * Resolve a path and confirm it really lands inside ALLOWED_PATHS.
     *
     * The previous check was `str_starts_with($relative, $prefix)` followed by
     * Path::clean(). Path::clean() normalises separators but does NOT collapse
     * '..', so 'images/biblestudy/studies/../../../administrator' satisfied the
     * prefix test and still resolved outside the allowed tree once the
     * filesystem walked it -- the same defect fixed in CwmImageMigration
     *  and CwmImageCleanup.
     *
     * Resolution is lexical rather than realpath()-based: callers legitimately
     * pass paths that do not exist yet (deleteFolder() reports success for an
     * already-absent folder, create() writes new files), and realpath() returns
     * false for those. Both the candidate and each allowed base go through the
     * same normaliser so the comparison is like-for-like.
     *
     * @param   string  $path  Absolute path, or one relative to JPATH_ROOT
     *
     * @return  string|false  Normalised path, or false if outside the allow-list
     *
     * @since 10.5.6
     */
    private static function resolveWithinAllowedPaths(string $path): string|false
    {
        $candidate = Path::clean(
            str_starts_with($path, JPATH_ROOT) ? $path : JPATH_ROOT . '/' . ltrim($path, '/')
        );

        $resolved = self::normaliseLexically($candidate);

        if ($resolved === false) {
            return false;
        }

        foreach (self::ALLOWED_PATHS as $prefix) {
            // The base goes through the same normaliser as the candidate --
            // comparing a normalised path against a raw one silently never
            // matches (JPATH_ROOT is './' under phpunit.xml, so the base keeps
            // a './' the candidate has already shed).
            $base = self::normaliseLexically(Path::clean(JPATH_ROOT . '/' . $prefix));

            if ($base === false) {
                continue;
            }

            $base = rtrim($base, \DIRECTORY_SEPARATOR);

            if ($resolved === $base || str_starts_with($resolved, $base . \DIRECTORY_SEPARATOR)) {
                return $resolved;
            }
        }

        return false;
    }

    /**
     * Collapse '.' and '..' segments without requiring the path to exist.
     *
     * Path::clean() normalises separators but leaves '..' in place, so a prefix
     * check alone can be walked out of. realpath() would collapse them but
     * returns false for paths that do not exist yet, and callers legitimately
     * pass those.
     *
     * Relative-vs-absolute is preserved rather than assumed: JPATH_ROOT is not
     * always absolute (phpunit.xml defines it as '.'), so forcing a leading
     * separator would turn a repo-relative path into a filesystem-root one.
     *
     * @param   string  $path  Path to normalise
     *
     * @return  string|false  Normalised path, or false if it escapes its start
     *
     * @since 10.5.6
     */
    private static function normaliseLexically(string $path): string|false
    {
        $isAbsolute = str_starts_with($path, \DIRECTORY_SEPARATOR);
        $normalised = [];

        foreach (explode(\DIRECTORY_SEPARATOR, $path) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }

            if ($part === '..') {
                if ($normalised === []) {
                    // Walked out past the starting point — reject outright.
                    return false;
                }

                array_pop($normalised);

                continue;
            }

            $normalised[] = $part;
        }

        return ($isAbsolute ? \DIRECTORY_SEPARATOR : '') . implode(\DIRECTORY_SEPARATOR, $normalised);
    }

    /**
     * Delete a record's own image folder (only within allowed paths).
     *
     * Only a folder exactly one level below an allowed base is removed, and only when
     * its name is the record's own: its id, or text ending in a dash and its id. A base
     * folder, a deeper folder, another record's folder and a symbolic link are refused.
     *
     * @param   string  $folderPath  Relative path to folder (e.g., 'images/biblestudy/studies/alias-123')
     * @param   int     $recordId    The id of the record the folder belongs to
     *
     * @return  bool  True on success, false if path not allowed or deletion failed
     *
     * @since 10.1.0
     */
    public static function deleteFolder(string $folderPath, int $recordId = 0): bool
    {
        // Normalize path
        $folderPath   = trim($folderPath, '/');
        $absolutePath = self::resolveWithinAllowedPaths($folderPath);

        if ($absolutePath !== false) {
            foreach (self::ALLOWED_PATHS as $prefix) {
                $base = Path::clean(JPATH_ROOT . '/' . $prefix);
                $norm = self::normaliseLexically($base);

                if ($norm !== false && str_starts_with($absolutePath, rtrim($norm, \DIRECTORY_SEPARATOR) . \DIRECTORY_SEPARATOR)) {
                    if (self::deleteFolderBelow($base, $absolutePath, $recordId)) {
                        return true;
                    }

                    break;
                }
            }
        }

        Log::add(
            'Refused to delete image folder: ' . $folderPath,
            Log::WARNING,
            'com_proclaim'
        );

        return false;
    }

    /**
     * Delete a folder that sits exactly one level below a base folder, when its name is
     * the record's own. A folder that does not exist counts as deleted.
     *
     * @param   string  $base      The base folder, such as the studies image folder
     * @param   string  $folder    The folder to delete
     * @param   int     $recordId  The id of the record the folder belongs to
     *
     * @return  bool  True when the folder is gone, false when it was refused or could not be deleted
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function deleteFolderBelow(string $base, string $folder, int $recordId): bool
    {
        if ($recordId <= 0) {
            return false;
        }

        $name = basename($folder);

        if ($name !== (string) $recordId && !preg_match('/-' . $recordId . '$/', $name)) {
            return false;
        }

        $normalisedBase   = self::normaliseLexically(Path::clean($base));
        $normalisedFolder = self::normaliseLexically(Path::clean($folder));

        if ($normalisedBase === false || $normalisedFolder === false) {
            return false;
        }

        if (\dirname($normalisedFolder) !== rtrim($normalisedBase, \DIRECTORY_SEPARATOR)) {
            return false;
        }

        if (!file_exists($normalisedFolder) && !is_link($normalisedFolder)) {
            return true;
        }

        // A link could point the delete anywhere; the folder must be real and still one
        // level below the real base.
        $realBase   = realpath($normalisedBase);
        $realFolder = realpath($normalisedFolder);

        if (
            is_link($normalisedFolder)
            || $realBase === false
            || $realFolder === false
            || \dirname($realFolder) !== $realBase
            || !is_dir($realFolder)
        ) {
            return false;
        }

        $result = Folder::delete($realFolder);

        if ($result) {
            Log::add('Deleted image folder: ' . $normalisedFolder, Log::INFO, 'com_proclaim');
        }

        return $result;
    }

    /**
     * Creates a thumbnail for an uploaded image and moves original to destination
     *
     * @param   string       $file        Source file path (relative to JPATH_ROOT)
     * @param   string       $path        Destination folder path (relative to JPATH_ROOT)
     * @param   int          $size        Thumbnail size (default 300)
     * @param   string|null  $title       Optional title to use in filename (will be converted to URL-safe alias)
     * @param   bool         $preserveOld If true, keeps existing files; if false, archives old folder
     *
     * @return array{image: string, thumbnail: string, image_webp: ?string, thumbnail_webp: ?string}|false
     *
     * @since 9.0.0
     */
    /**
     * Build a filesystem- and URL-safe base filename from a title (or fall back
     * to the original filename), slugified and length-capped.
     *
     * Both inputs are run through ApplicationHelper::stringURLSafe so that spaces,
     * smart quotes, commas and other characters that break filesystem paths and
     * URLs are stripped — the previous behaviour passed the raw original filename
     * through unchanged, producing names such as
     * "Anticipating the Return of Christ … 1105 am by.jpg". The result is
     * truncated to MAX_BASENAME_LENGTH characters and falls back to "image" when
     * slugification yields an empty string.
     *
     * @param   string|null  $title         Preferred source for the name (e.g. sermon title)
     * @param   string       $originalPath  Path used for the fallback basename
     *
     * @return  string  A safe, non-empty base filename (no extension, no version hash)
     *
     * @since 10.3.3
     */
    public static function buildSafeBaseFilename(?string $title, string $originalPath): string
    {
        $source = ($title !== null && trim($title) !== '')
            ? $title
            : pathinfo($originalPath, PATHINFO_FILENAME);

        $base = ApplicationHelper::stringURLSafe((string) $source);

        if (mb_strlen($base) > self::MAX_BASENAME_LENGTH) {
            // Trim to the limit, then drop any dash left dangling by the cut.
            $base = rtrim(mb_substr($base, 0, self::MAX_BASENAME_LENGTH), '-');
        }

        return $base !== '' ? $base : 'image';
    }

    /**
     * Turn a stored media-field value into a path relative to JPATH_ROOT.
     *
     * The media field stores a URL: the #joomlaImage:// fragment is stripped
     * and percent-escapes are decoded (Joomla's local adapter encodes spaces
     * as %20). rawurldecode keeps a literal "+" intact. A decoded value that
     * contains a NUL byte or a ".." segment is refused, since the result is
     * handed to filesystem calls.
     *
     * @param   ?string  $value  Value as saved by a type="media" field
     *
     * @return  string  Relative path, or '' when empty or refused
     *
     * @since   10.7.3
     */
    public static function mediaFieldPath(?string $value): string
    {
        if ($value === null || $value === '') {
            return '';
        }

        $path = rawurldecode(HTMLHelper::cleanImageURL($value)->url);

        if (str_contains($path, "\0") || \in_array('..', preg_split('#[/\\\\]#', $path), true)) {
            return '';
        }

        return $path;
    }

    /**
     * The extension a copy of an image file should carry: its own when that fits the
     * file's content, otherwise the one for the content's type. Thumbnails made before
     * 10.1 are JPEG data under the original's name, so a ".png" one gets ".jpg". A file
     * that can't be read, or isn't an accepted image type, keeps its own extension.
     *
     * @param   string  $file  Absolute path to the file
     *
     * @return  string  The extension, without a leading dot
     *
     * @since   10.7.16
     */
    public static function fittingExtension(string $file): string
    {
        $extension = strtolower(pathinfo($file, PATHINFO_EXTENSION));

        if (!is_file($file) || !is_readable($file)) {
            return $extension;
        }

        $fitting = self::TYPE_EXTENSIONS[(new \finfo(FILEINFO_MIME_TYPE))->file($file)] ?? null;

        if ($fitting === null || \in_array($extension, $fitting, true)) {
            return $extension;
        }

        return $fitting[0];
    }

    /**
     * Whether a path lies inside Proclaim's own image folders, where its records'
     * images are kept, once '.' and '..' segments are resolved.
     *
     * @param   string  $path  A path relative to the site root, or an absolute one under it
     *
     * @return  bool  True when the path is inside one of those folders
     *
     * @since   10.7.16
     */
    public static function withinImageFolders(string $path): bool
    {
        return self::resolveWithinAllowedPaths($path) !== false;
    }

    /**
     * The message a save shows for an image that failed validation, and its type. A
     * refused image gets the validation error. A kept one gets a warning, which names
     * the file's real type when only its name is wrong, since Image Tools can fix that.
     *
     * @param   bool    $kept   Whether the save kept the image, as the record's own
     * @param   string  $file   Absolute path to the image file
     * @param   string  $error  Why validation failed
     *
     * @return  array{string, string}  The message, and its type: error or warning
     *
     * @since   10.7.16
     */
    public static function failedImageMessage(bool $kept, string $file, string $error): array
    {
        if (!$kept) {
            return [Text::sprintf('JBS_STY_IMAGE_VALIDATION_FAILED', $error), 'error'];
        }

        $own     = strtolower(pathinfo($file, PATHINFO_EXTENSION));
        $fitting = self::fittingExtension($file);

        if ($fitting !== $own) {
            return [Text::sprintf('JBS_STY_IMAGE_KEPT_MISLABELED', strtoupper($fitting), $own), 'warning'];
        }

        return [Text::sprintf('JBS_STY_IMAGE_KEPT_INVALID', $error), 'warning'];
    }

    /**
     * Whether a file sits directly in a folder the image fields upload into, rather than
     * in a record's folder or elsewhere in the media library. A save moves an upload into
     * its record's folder, and copies any other file, which may still be in use.
     *
     * @param   string  $file  The file, relative to the site root
     *
     * @return  bool  True for an upload
     *
     * @since   10.7.16
     */
    public static function isUpload(string $file): bool
    {
        $folder = self::normaliseLexically(Path::clean(JPATH_ROOT . '/' . ltrim(\dirname($file), '/')));

        if ($folder === false) {
            return false;
        }

        foreach (self::UPLOAD_FOLDERS as $upload) {
            if ($folder === self::normaliseLexically(Path::clean(JPATH_ROOT . '/' . $upload))) {
                return true;
            }
        }

        return false;
    }

    /**
     * The image a record has stored, read before a save replaces it.
     *
     * @param   DatabaseInterface  $db     The database
     * @param   string             $table  The record's table, such as #__bsms_studies
     * @param   int                $id     The record's id, 0 for a new record
     *
     * @return  ?string  The stored image, '' when it has none, or null for a new record or one not found
     *
     * @since   10.7.16
     */
    public static function storedImage(DatabaseInterface $db, string $table, int $id): ?string
    {
        if ($id <= 0) {
            return null;
        }

        $row = $db->setQuery(
            $db->createQuery()
                ->select($db->quoteName('image'))
                ->from($db->quoteName($table))
                ->where($db->quoteName('id') . ' = :id')
                ->bind(':id', $id, ParameterType::INTEGER)
        )->loadObject();

        return $row === null ? null : (string) ($row->image ?? '');
    }

    /**
     * Whether a save submitted the image its record already has. A save keeps that
     * image even when it fails validation, and refuses a new or changed one.
     *
     * @param   string   $submitted  The submitted image, as mediaFieldPath() returns it
     * @param   ?string  $stored     The record's stored image, or null for a new record
     *
     * @return  bool  True when the submitted image is the stored one
     *
     * @since   10.7.16
     */
    public static function keepsStoredImage(string $submitted, ?string $stored): bool
    {
        return $stored !== null && $submitted !== '' && self::mediaFieldPath($stored) === $submitted;
    }

    /**
     * Save data that leaves a record's image alone, for a save whose image failed
     * validation. An existing record keeps its stored image and thumbnails, whether
     * the failed image was that one or a replacement. A new record is saved without one.
     *
     * @param   array     $data     The data being saved
     * @param   string[]  $columns  The record's image and thumbnail columns
     * @param   ?string   $stored   The record's stored image, or null for a new record
     *
     * @return  array  The data without those columns, or with them empty for a new record
     *
     * @since   10.7.16
     */
    public static function withoutImageChange(array $data, array $columns, ?string $stored): array
    {
        foreach ($columns as $column) {
            if ($stored === null) {
                $data[$column] = '';
            } else {
                unset($data[$column]);
            }
        }

        return $data;
    }

    public static function create(
        string $file,
        string $path,
        int $size = 300,
        ?string $title = null,
        bool $preserveOld = true
    ): array|false {
        $originalPath = Path::clean(JPATH_ROOT . '/' . $file);
        $destFolder   = Path::clean(JPATH_ROOT . '/' . $path);

        // Verify source image exists
        if (!is_file($originalPath)) {
            return false;
        }

        // The copy is named by its content, so one saved under the wrong extension
        // is renamed to its real one.
        $extension = self::fittingExtension($originalPath);

        // Generate a filesystem- and URL-safe filename from the title (falling
        // back to the original basename), slugified and length-capped.
        $baseFilename = self::buildSafeBaseFilename($title, $originalPath);

        // Add a short version hash based on file content to bust browser cache
        // when the image is replaced with a new file at the same logical path.
        $versionHash  = substr(md5_file($originalPath), 0, 8);
        $newFilename  = $baseFilename . '-' . $versionHash . '.' . $extension;
        $thumbName    = 'thumb_' . $baseFilename . '-' . $versionHash . '.jpg';
        $newImagePath = $destFolder . '/' . $newFilename;
        $thumbPath    = $destFolder . '/' . $thumbName;

        // Superseded files are identified now but deleted only after the
        // replacements are confirmed on disk (see the end of this method), so a
        // failed copy or encode leaves the record's existing image intact.
        // $versionHash is a content hash, so a different photo for the same
        // record yields a different filename and the live file is not among
        // those kept.
        $supersededFiles = [];

        // Handle existing destination folder
        if (is_dir($destFolder)) {
            if ($preserveOld) {
                // Matches both versioned (name-hash.ext) and pre-versioning (name.ext) files.
                // Protect both the new target files and the source file from deletion
                $keepFiles = [$newFilename, $thumbName, basename($originalPath)];
                $patterns  = [
                    $destFolder . '/' . $baseFilename . '-*',
                    $destFolder . '/' . $baseFilename . '.*',
                    $destFolder . '/thumb_' . $baseFilename . '-*',
                    $destFolder . '/thumb_' . $baseFilename . '.*',
                ];

                foreach ($patterns as $pattern) {
                    $oldFiles = glob($pattern);

                    if ($oldFiles) {
                        foreach ($oldFiles as $oldFile) {
                            if (!\in_array(basename($oldFile), $keepFiles, true)) {
                                $supersededFiles[] = $oldFile;
                            }
                        }
                    }
                }
            } else {
                // Archive old folder with timestamp instead of deleting
                $archivePath = $destFolder . '_archive_' . date('YmdHis');
                Folder::move($destFolder, $archivePath);
                Log::add('Archived old image folder to: ' . $archivePath, Log::INFO, 'com_proclaim');
            }
        }

        // Create destination folder if it doesn't exist
        if (!is_dir($destFolder)) {
            Folder::create($destFolder);
        }

        // Move original image to destination folder (if not already there)
        $normalizedOriginal = Path::clean($originalPath);
        $normalizedNew      = Path::clean($newImagePath);

        if ($normalizedOriginal !== $normalizedNew) {
            // Cleanup is deferred until after the copy, so reaching here with
            // no source file means it genuinely vanished.
            if (!is_file($originalPath)) {
                return false;
            }

            // Copy instead of move if source is in a different location
            if (!File::copy($originalPath, $newImagePath)) {
                return false;
            }

            // An upload moves into the record's folder. Any other file, such as another
            // record's image or one from the media library, may still be in use, so it stays.
            if (!str_starts_with($normalizedOriginal, $destFolder) && self::isUpload($file)) {
                File::delete($originalPath);
            }
        }

        // Create JPEG thumbnail preserving original aspect ratio.
        // $size is the max dimension — the other scales proportionally.
        $image        = new Image($newImagePath);
        $sourceWidth  = $image->getWidth();
        $sourceHeight = $image->getHeight();

        if ($sourceWidth >= $sourceHeight) {
            // Landscape or square: width is the max
            $thumbWidth  = $size;
            $thumbHeight = (int) round($size * ($sourceHeight / $sourceWidth));
        } else {
            // Portrait: height is the max
            $thumbHeight = $size;
            $thumbWidth  = (int) round($size * ($sourceWidth / $sourceHeight));
        }

        $thumbnail = $image->resize($thumbWidth, $thumbHeight, true, self::SCALE_INSIDE);

        // toFile() returns imagejpeg()'s bool rather than throwing, so the
        // result has to be checked or a failed encode looks like success and
        // the caller stores a path to a file that does not exist. Returning
        // false is safe for the record: the superseded files are still on disk.
        if (!$thumbnail->toFile($thumbPath, IMAGETYPE_JPEG, self::encodeOptions(IMAGETYPE_JPEG)) || !is_file($thumbPath)) {
            Log::add('Thumbnail encode failed, keeping previous image: ' . $newImagePath, Log::WARNING, 'com_proclaim');

            return false;
        }

        $result = [
            'image'          => $path . '/' . $newFilename,
            'thumbnail'      => $path . '/' . $thumbName,
            'image_webp'     => null,
            'thumbnail_webp' => null,
        ];

        // Generate WebP variants if GD supports it. These are optional
        // enhancements, so a failed encode is logged and the variant left null
        // rather than failing the whole operation. The path is reported only
        // when the file exists, so no reference to an unwritten file is stored.
        if (\function_exists('imagewebp')) {
            $webpThumbName = 'thumb_' . $baseFilename . '-' . $versionHash . '.webp';
            $webpThumbPath = $destFolder . '/' . $webpThumbName;

            if ($thumbnail->toFile($webpThumbPath, IMAGETYPE_WEBP, self::encodeOptions(IMAGETYPE_WEBP)) && is_file($webpThumbPath)) {
                $result['thumbnail_webp'] = $path . '/' . $webpThumbName;
            } else {
                Log::add('WebP thumbnail encode failed for: ' . $newImagePath, Log::WARNING, 'com_proclaim');
            }

            // Generate WebP of the full-size image (skip if source is already WebP)
            if ($extension !== 'webp') {
                $webpImageName = $baseFilename . '-' . $versionHash . '.webp';
                $webpImagePath = $destFolder . '/' . $webpImageName;
                $fullImage     = new Image($newImagePath);

                if ($fullImage->toFile($webpImagePath, IMAGETYPE_WEBP, self::encodeOptions(IMAGETYPE_WEBP)) && is_file($webpImagePath)) {
                    $result['image_webp'] = $path . '/' . $webpImageName;
                } else {
                    Log::add('WebP full-image encode failed for: ' . $newImagePath, Log::WARNING, 'com_proclaim');
                }
            } else {
                $result['image_webp'] = $result['image'];
            }
        }

        // Every replacement is now confirmed on disk — retire the superseded
        // files. Anything we just wrote is excluded defensively, in case a
        // glob pattern above matched a name we then reused.
        $justWritten = array_filter([
            $newFilename,
            $thumbName,
            basename((string) ($result['thumbnail_webp'] ?? '')),
            basename((string) ($result['image_webp'] ?? '')),
        ]);

        foreach ($supersededFiles as $oldFile) {
            if (!\in_array(basename($oldFile), $justWritten, true)) {
                File::delete($oldFile);
            }
        }

        return $result;
    }

    /**
     * Resize image thumbnail
     *
     * @param   string    $path        Absolute path to source image file
     * @param   int       $newSize     New thumbnail size (width)
     * @param   int|null  $outputType  Output image type constant (default: IMAGETYPE_JPEG)
     *
     * @return bool True on success, false if source image doesn't exist
     *
     * @since 9.0
     */
    public static function resize(string $path, int $newSize, ?int $outputType = null): bool
    {
        // CRITICAL: this method deletes every thumb_* sibling in the target
        // directory and writes new files there, and its only caller
        // (CwmadminController::createThumbnailXHR) takes `image_path` straight
        // from request input. Without this check a crafted path reaches any
        // directory on disk.
        $resolvedPath = self::resolveWithinAllowedPaths($path);

        if ($resolvedPath === false) {
            Log::add(
                'Attempted to resize an image outside allowed scope: ' . $path,
                Log::WARNING,
                'com_proclaim'
            );

            return false;
        }

        $path = $resolvedPath;

        // Verify source image exists
        if (!is_file($path)) {
            return false;
        }

        // Determine output type - use JPEG for consistency with create() or preserve original
        if ($outputType === null) {
            $imageInfo  = @getimagesize($path);
            $outputType = ($imageInfo !== false && isset($imageInfo[2])) ? $imageInfo[2] : IMAGETYPE_JPEG;
        }

        // Get filename without any prefix patterns
        $filename = basename($path);

        // Remove common prefixes if present
        $prefixesToRemove = ['original_', 'thumb_'];
        foreach ($prefixesToRemove as $prefix) {
            if (str_starts_with($filename, $prefix)) {
                $filename = substr($filename, \strlen($prefix));
                break;
            }
        }

        // Get extension for output type.
        $extension = self::extensionForType($outputType);

        // Remove old extension and add new one
        $filenameBase  = pathinfo($filename, PATHINFO_FILENAME);
        $thumbFilename = 'thumb_' . $filenameBase . '.' . $extension;

        // Old thumbnails are collected now but deleted only after the
        // replacement is confirmed on disk (below), so a failed GD encode
        // leaves the existing thumbnail in place.
        $directory = \dirname($path);
        $oldThumbs = Folder::files($directory, '^thumb_' . preg_quote($filenameBase, '/'), false, true);

        // Create new thumbnail preserving original aspect ratio
        $image        = new Image($path);
        $sourceWidth  = $image->getWidth();
        $sourceHeight = $image->getHeight();

        if ($sourceWidth >= $sourceHeight) {
            $thumbWidth  = $newSize;
            $thumbHeight = (int) round($newSize * ($sourceHeight / $sourceWidth));
        } else {
            $thumbHeight = $newSize;
            $thumbWidth  = (int) round($newSize * ($sourceWidth / $sourceHeight));
        }

        $thumbnail    = $image->resize($thumbWidth, $thumbHeight, true, self::SCALE_INSIDE);
        $newThumbPath = $directory . '/' . $thumbFilename;

        // Image::toFile() calls imagejpeg()/imagewebp() and returns their bool
        // rather than throwing, so the result has to be checked: a failed
        // encode (disk full, GD hitting memory_limit) is otherwise
        // indistinguishable from success.
        if (!$thumbnail->toFile($newThumbPath, $outputType, self::encodeOptions($outputType)) || !is_file($newThumbPath)) {
            Log::add('Thumbnail encode failed for: ' . $path, Log::WARNING, 'com_proclaim');

            return false;
        }

        // Generate WebP variant alongside. Optional: a failure here is logged
        // and tolerated, since the primary thumbnail above already succeeded.
        if (\function_exists('imagewebp')) {
            $webpThumbFilename = 'thumb_' . $filenameBase . '.webp';

            if (!$thumbnail->toFile($directory . '/' . $webpThumbFilename, IMAGETYPE_WEBP, self::encodeOptions(IMAGETYPE_WEBP))) {
                Log::add('WebP thumbnail encode failed for: ' . $path, Log::WARNING, 'com_proclaim');
            }
        }

        // Replacement confirmed — now retire the superseded thumbnails, skipping
        // anything we just wrote.
        $justWritten = [$thumbFilename, 'thumb_' . $filenameBase . '.webp'];

        foreach ($oldThumbs as $thumb) {
            if (!\in_array(basename($thumb), $justWritten, true)) {
                File::delete($thumb);
            }
        }

        return true;
    }

    /**
     * Check an image path
     *
     * @param string  $path  Path to file
     * @param ?string $file  file to check
     *
     * @return bool
     *
     * @since 9.0
     */
    public static function check(string $path, ?string $file = null): bool
    {
        if (!is_dir($path)) {
            return false;
        }

        if ($file) {
            return file_exists(JPATH_ROOT . $path . $file);
        }

        return true;
    }

    /**
     * The file extension for a GD image type constant.
     *
     * ⚠️ `image_type_to_extension()` returns "jpeg" for IMAGETYPE_JPEG, but
     * every other thumbnail path here writes and looks for ".jpg". A JPEG
     * thumbnail named ".jpeg" is then searched for as ".jpg" and reads as
     * missing, so JPEG is canonicalised to "jpg".
     *
     * @param   int  $outputType  A GD IMAGETYPE_* constant.
     *
     * @return  string  The extension without a leading dot.
     *
     * @since   10.7.2
     */
    public static function extensionForType(int $outputType): string
    {
        return $outputType === IMAGETYPE_JPEG
            ? 'jpg'
            : image_type_to_extension($outputType, false);
    }

    /**
     * The options to pass to Image::toFile() for a GD image type.
     *
     * JPEG and WebP take a 0-100 quality. PNG takes a 0-9 compression level
     * under the same "quality" key, so it gets its own number and never a JPEG
     * or WebP one; GIF and any other type get no options.
     *
     * @param   int  $outputType  A GD IMAGETYPE_* constant.
     *
     * @return  array<string, int>  The options for Image::toFile().
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function encodeOptions(int $outputType): array
    {
        return match ($outputType) {
            IMAGETYPE_JPEG => ['quality' => self::JPEG_QUALITY],
            IMAGETYPE_WEBP => ['quality' => self::WEBP_QUALITY],
            IMAGETYPE_PNG  => ['quality' => self::PNG_COMPRESSION],
            default        => [],
        };
    }
}
