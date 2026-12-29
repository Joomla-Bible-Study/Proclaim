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

use Joomla\CMS\Client\ClientHelper;
use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\Helper\MediaHelper;
use Joomla\CMS\Plugin\PluginHelper;
use Joomla\CMS\Session\Session;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;
use Joomla\Filesystem\File;
use Joomla\Input\Input;
use Joomla\Registry\Registry;

/**
 * Class UploadScript
 *
 * @package  Proclaim.Admin
 * @since    9.0.0
 */
class Cwmuploadscript
{
    public mixed $runtimeScript;
    public mixed $runtime;

    /**
     * @var string
     * @since 9.0.0
     */
    protected string $folder = '';

    /**
     * Upload media files
     *
     * Reached through CwmmediafileController::xhr(), which passes the request
     * Input object straight through to the addon's upload(). Typed as Input
     * because that is what arrives and what the body uses; the addon overrides
     * must match, or the call raises a TypeError before this method is entered.
     *
     * @param   Input  $data  Request input carrying the server id and the subfolder inside its upload folder
     *
     * @return array
     *
     * @throws \Exception
     * @since 9.0.0
     */
    public function upload(Input $data): array
    {
        Session::checkToken('get') or die('Invalid Token');
        $params = ComponentHelper::getParams('com_proclaim');

        // Get some data from the request
        $file = $_FILES['file'] ?? null;

        if (!\is_array($file)) {
            return ['data' => '', 'error' => 'No file'];
        }

        $this->folder = (string) $data->get('path', '', 'raw');

        // Total length of post back data in bytes.
        $contentLength = (int)$_SERVER['CONTENT_LENGTH'];

        // Instantiate the media helper
        $mediaHelper = new MediaHelper();

        // Maximum allowed size of post back data in MB.
        $postMaxSize = $mediaHelper->toBytes(\ini_get('post_max_size'));

        // Maximum allowed size of script execution in MB.
        $memoryLimit = $mediaHelper->toBytes(\ini_get('memory_limit'));

        // Check for the total size of post-back data.
        if (
            ($postMaxSize > 0 && $contentLength > $postMaxSize)
            || ($memoryLimit != -1 && $contentLength > $memoryLimit)
        ) {
            return ['data' => '', 'error' => ''];
        }

        $uploadMaxSize     = $params->get('upload_maxsize', 0) * 1024 * 1024;
        $uploadMaxFileSize = $mediaHelper->toBytes(\ini_get('upload_max_filesize'));

        $file['name'] = File::makeSafe($file['name']);
        $file['name'] = str_replace(' ', '-', $file['name']);

        if (
            ($file['error'] == 1)
            || ($uploadMaxSize > 0 && $file['size'] > $uploadMaxSize)
            || ($uploadMaxFileSize > 0 && $file['size'] > $uploadMaxFileSize)
        ) {
            // File size exceed either 'upload_max_filesize' or 'upload_maxsize'.
            return ['data' => '', 'error' => 'File size exceed either \'upload_max_filesize\' or \'upload_maxsize\''];
        }

        if (!isset($file['name'])) {
            // No filename (after the name was cleaned by JFile::makeSafe)
            return ['data' => '', 'error' => 'No filename'];
        }

        // Set FTP credentials, if given
        ClientHelper::setCredentialsFromRequest('ftp');
        PluginHelper::importPlugin('content');
        $app = Factory::getApplication();

        self::applyConfiguredExtensions($params);

        if (!$mediaHelper->canUpload($file, 'com_proclaim')) {
            // The file can't be uploaded
            return ['data' => '', 'error' => 'The file can\'t be uploaded by types allowed'];
        }

        // The folder is the chosen server's own upload folder, never a path the request names.
        try {
            $file['filepath'] = self::resolveTarget(
                JPATH_ROOT,
                self::serverUploadPath((int) $data->get('server_id', 0, 'int')),
                $this->folder,
                (string) $file['name'],
                CwmmediaPathPolicy::configuredPrivateFolders(JPATH_ROOT),
                CwmmediaPathPolicy::configuredMediaExtensions()
            );
        } catch (\InvalidArgumentException $e) {
            return ['data' => '', 'error' => $e->getMessage()];
        }

        // Trigger the onContentBeforeSave event.
        $object_file = (object)$file;
        $result      = $app->triggerEvent('onContentBeforeSave', ['com_proclaim.file', &$object_file, true]);

        if (\in_array(false, $result, true)) {
            // There are some errors in the plugins
            return ['data' => '', 'error' => 'Plugin errors on upload'];
        }

        if (!File::upload($object_file->tmp_name, $object_file->filepath)) {
            return ['data' => '', 'error' => 'Could not upload'];
        }

        // Trigger the onContentAfterSave event.
        $app->triggerEvent('onContentAfterSave', ['com_proclaim.file', &$object_file, true]);

        // Return Success
        return [
            'data' => [
                'filename' => $object_file->filepath,
                'size'     => $_FILES['file']['size'],
            ],
        ];
    }

    /**
     * The upload folder of the server an upload targets, relative to the site root.
     *
     * The server must exist, be one the user's view levels reach, and have an
     * upload folder configured. A request that names no server, or one the user
     * cannot see, has nowhere to put a file.
     *
     * @param   int  $serverId  The server record id from the request
     *
     * @return  string  The configured upload folder
     *
     * @throws  \InvalidArgumentException  When there is no usable server or upload folder
     * @since   __DEPLOY_VERSION__
     */
    public static function serverUploadPath(int $serverId): string
    {
        if ($serverId <= 0) {
            throw new \InvalidArgumentException('No server selected for the upload');
        }

        $db    = Factory::getContainer()->get(DatabaseInterface::class);
        $query = $db->getQuery(true)
            ->select($db->quoteName(['id', 'params', 'media']))
            ->from($db->quoteName('#__bsms_servers'))
            ->where($db->quoteName('id') . ' = :id')
            ->bind(':id', $serverId, ParameterType::INTEGER);
        $row = $db->setQuery($query)->loadObject();

        if (!$row || !CwmcampusAccess::userMaySeeRecord('#__bsms_servers', $serverId)) {
            throw new \InvalidArgumentException('The selected server is not available');
        }

        $path = self::uploadPathFromServerRow((string) $row->media, (string) $row->params);

        if ($path === '') {
            throw new \InvalidArgumentException('The selected server has no upload folder');
        }

        return $path;
    }

    /**
     * The upload folder a server record carries, read from its media settings
     * and then its server settings.
     *
     * @param   string  $mediaJson   The record's media column
     * @param   string  $paramsJson  The record's params column
     *
     * @return  string  The folder as saved, or an empty string when none is set
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function uploadPathFromServerRow(string $mediaJson, string $paramsJson): string
    {
        foreach ([$mediaJson, $paramsJson] as $json) {
            $value = (new Registry($json))->get('uploadpath', '');

            if (\is_string($value) && trim($value) !== '') {
                return trim($value);
            }
        }

        return '';
    }

    /**
     * Where an uploaded file goes: inside a server's upload folder, under a
     * name nothing there already uses.
     *
     * The folder and any subfolder are checked as text first: no `..`, no
     * leading separator on the subfolder, no control character or drive letter.
     * Missing folders are then created, but only below a real folder inside the
     * site root, and the real path of the result must still sit inside the
     * upload folder, so a symlink cannot lead out. The final path has to be a
     * place and a type of file the media path policy allows.
     *
     * @param   string    $siteRoot         The site root
     * @param   string    $uploadPath       The server's upload folder, relative to the site root
     * @param   string    $subfolder        A folder inside the upload folder; empty for the folder itself
     * @param   string    $fileName         The file's name
     * @param   string[]  $privateFolders   More folders to refuse, relative to the site root
     * @param   string[]  $mediaExtensions  More file types to allow
     *
     * @return  string  The absolute path to write the file to
     *
     * @throws  \InvalidArgumentException  When the file has no acceptable place
     * @since   __DEPLOY_VERSION__
     */
    public static function resolveTarget(
        string $siteRoot,
        string $uploadPath,
        string $subfolder,
        string $fileName,
        array $privateFolders = [],
        array $mediaExtensions = []
    ): string {
        $base = self::pathSegments($uploadPath, true);
        $sub  = self::pathSegments($subfolder, false);
        $name = basename(str_replace('\\', '/', $fileName));

        if ($base === null || $base === [] || $sub === null) {
            throw new \InvalidArgumentException('The upload folder is not valid');
        }

        if ($name === '' || $name[0] === '.' || str_contains($name, "\0")) {
            throw new \InvalidArgumentException('The file name is not valid');
        }

        $root = realpath($siteRoot);

        if ($root === false) {
            throw new \InvalidArgumentException('The site root is not available');
        }

        $root      = rtrim(str_replace('\\', '/', $root), '/');
        $uploadDir = $root . '/' . implode('/', $base);
        $targetDir = $sub === [] ? $uploadDir : $uploadDir . '/' . implode('/', $sub);

        self::createFolderInside($root, $uploadDir);

        $realUpload = realpath($uploadDir);

        if ($realUpload === false || CwmmediaPathPolicy::relativeToRoot($realUpload, $root) === null) {
            throw new \InvalidArgumentException('The upload folder is outside the site');
        }

        self::createFolderInside($realUpload, $targetDir);

        $realDir = realpath($targetDir);

        if ($realDir === false || !self::isInside($realDir, $realUpload)) {
            throw new \InvalidArgumentException('The folder is outside the upload folder');
        }

        $realDir  = rtrim(str_replace('\\', '/', $realDir), '/');
        $name     = self::uniqueName($realDir, $name);
        $relative = CwmmediaPathPolicy::relativeToRoot($realDir, $root);

        if (
            $relative === null
            || !CwmmediaPathPolicy::isMediaLocation($relative . '/' . $name, $privateFolders, $mediaExtensions)
        ) {
            throw new \InvalidArgumentException('Files of this type cannot be uploaded here');
        }

        return $realDir . '/' . $name;
    }

    /**
     * Split a relative folder path into its parts, refusing any that could leave it.
     *
     * @param   string  $path          The path, with either separator
     * @param   bool    $allowLeading  Whether a leading separator is tolerated, as in a stored folder setting
     *
     * @return  string[]|null  The parts, or null when the path is not acceptable
     *
     * @since   __DEPLOY_VERSION__
     */
    private static function pathSegments(string $path, bool $allowLeading): ?array
    {
        if (preg_match('/[\x00-\x1f]/', $path) === 1) {
            return null;
        }

        $path = str_replace('\\', '/', trim($path));

        if (!$allowLeading && str_starts_with($path, '/')) {
            return null;
        }

        $parts = [];

        foreach (explode('/', $path) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }

            if ($part === '..' || str_contains($part, ':')) {
                return null;
            }

            $parts[] = $part;
        }

        return $parts;
    }

    /**
     * Create a folder, and any missing parents, only when the nearest existing
     * parent is a real folder inside the given one.
     *
     * @param   string  $within  The real folder the new one has to stay inside
     * @param   string  $folder  The folder to create
     *
     * @return  void
     *
     * @throws  \InvalidArgumentException  When the folder would be outside or cannot be created
     * @since   __DEPLOY_VERSION__
     */
    private static function createFolderInside(string $within, string $folder): void
    {
        if (is_dir($folder)) {
            return;
        }

        $existing = $folder;

        while (!is_dir($existing)) {
            $parent = \dirname($existing);

            if ($parent === $existing) {
                throw new \InvalidArgumentException('The folder cannot be created');
            }

            $existing = $parent;
        }

        $real = realpath($existing);

        if ($real === false || !self::isInside($real, $within)) {
            throw new \InvalidArgumentException('The folder is outside the allowed location');
        }

        if (!mkdir($folder, 0o755, true) && !is_dir($folder)) {
            throw new \InvalidArgumentException('The folder cannot be created');
        }
    }

    /**
     * Whether a real path is the given real folder or below it.
     *
     * @param   string  $path    The real path to test
     * @param   string  $folder  The real folder
     *
     * @return  bool  True when the path is the folder or inside it
     *
     * @since   __DEPLOY_VERSION__
     */
    private static function isInside(string $path, string $folder): bool
    {
        $path   = rtrim(str_replace('\\', '/', $path), '/');
        $folder = rtrim(str_replace('\\', '/', $folder), '/');

        if (\DIRECTORY_SEPARATOR === '\\') {
            $path   = strtolower($path);
            $folder = strtolower($folder);
        }

        return $path === $folder || str_starts_with($path, $folder . '/');
    }

    /**
     * A file name no file or link in the folder already has: the name itself,
     * or `name-1.ext`, `name-2.ext` and so on.
     *
     * @param   string  $folder  The real folder
     * @param   string  $name    The wanted file name
     *
     * @return  string  The name to use
     *
     * @since   __DEPLOY_VERSION__
     */
    private static function uniqueName(string $folder, string $name): string
    {
        $candidate = $name;
        $dot       = strrpos($name, '.');
        $stem      = $dot === false ? $name : substr($name, 0, $dot);
        $suffix    = $dot === false ? '' : substr($name, $dot);

        for ($i = 1; file_exists($folder . '/' . $candidate) || is_link($folder . '/' . $candidate); $i++) {
            $candidate = $stem . '-' . $i . $suffix;
        }

        return $candidate;
    }

    /**
     * Make the admin's configured "Legal Extensions" the list actually enforced.
     *
     * MediaHelper::canUpload() reads its extension allow-list from
     * `restrict_uploads_extensions` (com_media's key name), which
     * com_proclaim's config.xml never defines -- it defines `upload_extensions`
     * instead. Registry::get() therefore fell back to Joomla's hardcoded
     * default list every time, so the admin's setting was silently ignored:
     * adding e.g. `vtt` to "Legal Extensions" still got the upload rejected,
     * with no way to fix it from the UI.
     *
     * canUpload() re-reads the params internally via
     * ComponentHelper::getParams('com_proclaim'), which returns this same
     * cached Registry instance, so setting the key here is observed by it.
     *
     * Copied only when non-empty -- an empty list would make canUpload()
     * reject every file, which is worse than falling back to Joomla's
     * defaults (the pre-fix behaviour).
     *
     * @param   Registry  $params  com_proclaim's params (the shared instance)
     *
     * @return  void
     *
     * @since 10.5.6
     */
    protected static function applyConfiguredExtensions(Registry $params): void
    {
        $legalExtensions = trim((string) $params->get('upload_extensions', ''));

        if ($legalExtensions !== '') {
            $params->set('restrict_uploads_extensions', $legalExtensions);
        }
    }

    /**
     * Upload media files
     *
     * @return string
     *
     * @throws \Exception
     * @since 9.0.0
     */
    public function UIScript(): string
    {
        return '';
    }
}
