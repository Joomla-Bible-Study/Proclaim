<?php

/**
 * Part of Proclaim Package
 *
 * @package    Proclaim.Admin
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 * */

namespace CWM\Component\Proclaim\Administrator\Addons\Servers\Local;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;

// phpcs:enable PSR1.Files.SideEffects

use CWM\Component\Proclaim\Administrator\Addons\CWMAddon;
use CWM\Component\Proclaim\Administrator\Helper\Cwmhelper;
use CWM\Component\Proclaim\Administrator\Helper\CwmmediaPathPolicy;
use CWM\Component\Proclaim\Administrator\Helper\Cwmmime;
use CWM\Component\Proclaim\Administrator\Helper\CwmserverMigrationHelper;
use CWM\Component\Proclaim\Administrator\Helper\Cwmuploadscript;
use CWM\Component\Proclaim\Site\Helper\Cwmpodcast;
use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Log\Log;
use Joomla\Filesystem\File;
use Joomla\Filesystem\Path;
use Joomla\Input\Input;
use Joomla\Registry\Registry;

/**
 * Class CWMAddonLocal
 *
 * @package  Proclaim.Admin
 * @since    9.0.0
 */
class CWMAddonLocal extends CWMAddon
{
    /**
     * Name of Add-on
     *
     * @var     string
     * @since   9.0.0
     */
    protected $name = 'local';

    /**
     * Description of add-on
     *
     * @var     string
     * @since   9.0.0
     */
    protected $description = 'Used for local server files';

    /**
     * {@inheritdoc}
     *
     * Called through cwmmediafile.xhr by the media-file upload path (, which made this reachable again).
     *
     * @since   10.5.6
     */
    public function getXhrHandlers(): array
    {
        return [
            'upload',
        ];
    }

    /**
     * Upload
     *
     * @param   Input  $data  Data to upload
     *
     * @return array
     *
     * @throws \Exception
     * @since 9.0.0
     */
    public function upload(Input $data): array
    {
        return (new Cwmuploadscript())->upload($data);
    }

    /**
     * {@inheritdoc}
     *
     * Local files are detected by heuristics (file extensions, relative paths),
     * not by URL patterns. Only type/label are declared for registry discovery.
     *
     * @since   10.1.0
     */
    public function getMigrationPatterns(): array
    {
        return [
            'type'     => 'local',
            'label'    => 'Local',
            'patterns' => [],
        ];
    }

    /**
     * {@inheritdoc}
     *
     * @since   10.1.0
     */
    public function transformMigrationParams(
        array $params,
        string $mediacode,
        string $filename,
        string $avContent,
        string $combined,
        array $legacyServerParams = []
    ): array {
        return [
            'filename'  => CwmserverMigrationHelper::stripLegacyPrefix($filename, $legacyServerParams),
            'player'    => $params['player'] ?? '',
            'mediacode' => $mediacode,
        ];
    }

    /**
     * The path on disk a stored filename names, for deleting it.
     *
     * A leading slash is dropped, as Cwmhelper::mediaBuildUrl() drops it for
     * playback, so `/images/…` and `images/…` name the same file. A filename
     * under images/, media/ or tmp/ is relative to the site, and any other is
     * relative to the server's folder.
     *
     * @param   string  $filename    The stored filename
     * @param   string  $serverPath  The server's folder, relative to the site
     * @param   string  $siteRoot    The site's root folder
     *
     * @return  string  The path, or '' when the filename names nothing
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function deletePath(string $filename, string $serverPath, string $siteRoot): string
    {
        $filename = ltrim($filename, '/');

        if ($filename === '') {
            return '';
        }

        foreach (['images/', 'media/', 'tmp/'] as $prefix) {
            if (str_starts_with($filename, $prefix)) {
                return Path::clean($siteRoot . '/' . $filename);
            }
        }

        return Path::clean($siteRoot . '/' . trim($serverPath, '/') . '/' . $filename);
    }

    /**
     * Delete a physical file from the local server
     *
     * @param   string    $filename      The filename or relative path to delete
     * @param   Registry  $serverParams  The server configuration parameters
     *
     * @return  bool  True if the file was deleted or already absent
     *
     * @since   10.1.0
     */
    #[\Override]
    public function deleteFile(string $filename, Registry $serverParams): bool
    {
        if (!(int) $serverParams->get('delete_files', 0)) {
            Log::add(
                'Local server: physical file deletion disabled, skipping: ' . $filename,
                Log::INFO,
                'com_proclaim'
            );

            return false;
        }

        if (empty($filename)) {
            return true;
        }

        $absPath = self::deletePath($filename, (string) $serverParams->get('path', 'images/biblestudy/media'), JPATH_SITE);

        if ($absPath === '') {
            return true;
        }

        // Safety: resolve symlinks and verify within JPATH_SITE
        $realPath = realpath($absPath);
        $realSite = realpath(JPATH_SITE);

        if ($realPath === false) {
            // File does not exist on disk — nothing to delete
            Log::add(
                'Local server: file not found on disk (already absent): ' . $absPath,
                Log::INFO,
                'com_proclaim'
            );

            return true;
        }

        if ($realSite === false || !str_starts_with($realPath, $realSite)) {
            Log::add(
                'Local server: path traversal blocked for: ' . $absPath . ' (resolved: ' . $realPath . ')',
                Log::WARNING,
                'com_proclaim'
            );

            return false;
        }

        if (!is_file($realPath)) {
            Log::add(
                'Local server: path is not a file: ' . $realPath,
                Log::WARNING,
                'com_proclaim'
            );

            return false;
        }

        // Only a media file is deleted, never the site's code, configuration or backups
        if (!CwmmediaPathPolicy::allows($realPath, JPATH_SITE)) {
            Log::add(
                'Local server: refused to delete a file that is not media: ' . $realPath,
                Log::WARNING,
                'com_proclaim'
            );

            return false;
        }

        try {
            $result = File::delete($realPath);

            if ($result) {
                Log::add(
                    'Local server: deleted physical file: ' . $realPath,
                    Log::INFO,
                    'com_proclaim'
                );
            } else {
                Log::add(
                    'Local server: File::delete() returned false for: ' . $realPath,
                    Log::WARNING,
                    'com_proclaim'
                );
            }

            return $result;
        } catch (\Exception $e) {
            Log::add(
                'Local server: failed to delete file: ' . $realPath . ' — ' . $e->getMessage(),
                Log::ERROR,
                'com_proclaim'
            );

            return false;
        }
    }

    /**
     * Render Fields for general view.
     *
     * @param   object  $media_form  Medea files form
     * @param bool      $new         If media is new
     *
     * @return string
     *
     * @since 9.1.3
     */
    public function renderGeneral(object $media_form, bool $new): string
    {
        $html   = '';
        $fields = $media_form->getFieldset('general');

        if ($fields) {
            foreach ($fields as $field) {
                if ($new) {
                    $s_name = $field->fieldname;

                    if (isset($media_form->s_params[$s_name])) {
                        $field->setValue($media_form->s_params[$s_name]);
                    }
                }

                $html .= $field->renderField();
            }
        }

        return $html;
    }

    /**
     * Render Layout and fields
     *
     * @param   object  $media_form  Media files form
     * @param bool      $new         If media is new
     *
     * @return string
     *
     * @since 9.1.3
     */
    public function render(object $media_form, bool $new): string
    {
        $html = HTMLHelper::_('uitab.addTab', 'myTab', 'options', Text::_('JBS_ADDON_MEDIA_OPTIONS_LABEL'));
        $html .= $this->renderOptionsFields($media_form, $new);
        $html .= HTMLHelper::_('uitab.endTab');

        return $html;
    }


    /**
     * Detect metadata for a local file.
     *
     * @param   Registry    $params      Media params (modified in place)
     * @param   object      $server      Server object
     * @param   string      $set_path    Server path prefix
     * @param   Registry    $path        Server params
     * @param   Cwmpodcast  $jbspodcast  Podcast helper
     *
     * @return  void
     *
     * @since   10.1.0
     */
    #[\Override]
    public function detectMetadata(Registry $params, object $server, string $set_path, Registry $path, Cwmpodcast $jbspodcast): void
    {
        $filename = $params->get('filename');

        if (empty($filename)) {
            return;
        }

        // Build local file path
        $path_server = Cwmhelper::mediaBuildUrl($set_path, $filename, $params, false, false, true);
        $prefix      = \Joomla\CMS\Uri\Uri::root();
        $nohttp      = $jbspodcast->removeHttp($prefix);
        $siteinfo    = strpos($path_server, $nohttp);

        if ($siteinfo !== false) {
            $localPath = JPATH_SITE . '/' . substr($path_server, \strlen($nohttp));
        } else {
            $localPath = $path_server;
        }

        if (!is_file($localPath)) {
            return;
        }

        ['needsSize' => $needsSize, 'needsMime' => $needsMime, 'needsDuration' => $needsDuration] = $this->needsDetection($params);

        if (!$needsSize && !$needsMime && !$needsDuration) {
            return;
        }

        // File size
        if ($needsSize) {
            $size = filesize($localPath);

            if ($size !== false && $size > 0) {
                $params->set('size', $size);
            }
        }

        // MIME type: try real detection first, fall back to extension
        if ($needsMime) {
            $mimeType = Cwmmime::detect($localPath);

            if ($mimeType) {
                $params->set('mime_type', $mimeType);
            }
        }

        // Duration
        if ($needsDuration) {
            $this->setDurationFromFFprobe($params, $localPath, $jbspodcast);
        }
    }

}
