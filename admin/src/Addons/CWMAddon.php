<?php

/**
 * Part of Proclaim Package
 *
 * @package    Proclaim.Admin
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 * */

namespace CWM\Component\Proclaim\Administrator\Addons;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;

// phpcs:enable PSR1.Files.SideEffects

use CWM\Component\Proclaim\Administrator\Helper\CwmcampusAccess;
use CWM\Component\Proclaim\Administrator\Helper\CwmDebug;
use CWM\Component\Proclaim\Administrator\Helper\Cwmhelper;
use CWM\Component\Proclaim\Administrator\Helper\Cwmmime;
use CWM\Component\Proclaim\Site\Helper\Cwmpodcast;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\User\User;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;
use Joomla\Filesystem\Path;
use Joomla\Http\HttpFactory;
use Joomla\Http\Response;
use Joomla\Input\Input;
use Joomla\Registry\Registry;

/**
 * Abstract Server class
 *
 * @since  9.0.0
 */
abstract class CWMAddon
{
    /**
     * Seconds to wait on an addon API request before giving up.
     *
     * Joomla's curl transport only sets CURLOPT_TIMEOUT when one is given, so
     * omitting it means no timeout at all. These calls run inside admin
     * requests -- connection tests, description sync, stats -- so a
     * unresponsive provider would hold a PHP worker open indefinitely.
     *
     * @since  10.5.6
     */
    protected const int HTTP_TIMEOUT = 20;

    /**
     * Addon configuration
     *
     * @var     bool|null|\SimpleXMLElement
     * @since   9.0.0
     */
    protected bool|null|\SimpleXMLElement $xml = null;

    /**
     * Name of Add-on
     *
     * @var     string
     * @since   9.0.0
     */
    protected $name = '';

    /**
     * Description of add-on
     *
     * @var     string
     * @since   9.0.0
     */
    protected $description = '';

    /**
     * Config information
     *
     * @var     string
     * @since   9.0.0
     */
    protected $config = '';

    /**
     * The type of server
     *
     * @var     string
     * @since   9.0.0
     */
    protected $type = '';

    /**
     * Construct
     *
     * @param array $config Array of Obtains
     *
     * @throws \Exception
     *
     * @since 9.0.0
     */
    public function __construct(array $config = [])
    {
        if (empty($this->type)) {
            if (\array_key_exists('type', $config)) {
                $this->type = $config['type'];
            } else {
                $this->type = $this->getType();
            }
        }

        if (empty($this->xml)) {
            $this->xml = $this->getXml();

            if ($this->xml) {
                $this->name        = $this->xml->name->__toString();
                $this->description = $this->xml->description->__toString();
                $this->config      = $this->xml->config;
            }
        }
    }

    /**
     * Gets the type of addon loaded based on the class name
     *
     * @return  string
     *
     * @throws  \Exception
     * @since   9.0.0
     */
    public function getType(): string
    {
        if (empty($this->type)) {
            $r = null;

            if (!preg_match('/CWMAddon(.*)/i', \get_class($this), $r)) {
                throw new \RuntimeException(Text::sprintf('JBS_CMN_CANT_ADDON_CLASS_NAME', $this->type), 500);
            }

            $this->type = strtolower($r[1]);
        }

        return $this->type;
    }

    /**
     * Loads the addon configuration from the XML file
     *
     * @return  \SimpleXMLElement  The parsed XML configuration
     *
     * @throws  \RuntimeException  If the configuration file cannot be found or parsed
     * @since   9.0.0
     */
    public function getXml(): \SimpleXMLElement
    {
        $path = Path::find(BIBLESTUDY_PATH_ADMIN . '/src/Addons/Servers/' . ucfirst($this->type), $this->type . '.xml');

        if (!$path) {
            throw new \RuntimeException(Text::_('JBS_CMN_COULD_NOT_LOAD_ADDON_CONFIGURATION'), 404);
        }

        $contents = file_get_contents($path);

        if ($contents === false) {
            throw new \RuntimeException(Text::sprintf('JBS_CMN_COULD_NOT_READ_ADDON_FILE', $path), 500);
        }

        $xml = simplexml_load_string($contents);

        if ($xml === false) {
            throw new \RuntimeException(Text::sprintf('JBS_CMN_COULD_NOT_PARSE_ADDON_XML', $path), 500);
        }

        return $xml;
    }

    /**
     * Returns an Addon object, always creating it
     *
     * @param   string  $type    The addon type to instantiate
     * @param   array   $config  Configuration options for the addon
     *
     * @return  static  The addon instance
     *
     * @throws  \RuntimeException  If the addon class does not exist
     * @since   9.0.0
     */
    public static function getInstance(string $type, array $config = []): static
    {
        $type  = ucfirst(preg_replace('/[^A-Z0-9_\.-]/i', '', $type));
        $class = "CWM\\Component\\Proclaim\\Administrator\\Addons\\Servers\\" . ucfirst($type) . "\\CWMAddon" . ucfirst(
            $type
        );

        if (!class_exists($class)) {
            throw new \RuntimeException(Text::sprintf('JBS_CMN_ADDON_CLASS_NOT_FOUND', $type), 404);
        }

        return new $class($config);
    }

    /**
     * Delete a physical file managed by this addon
     *
     * Base implementation returns false (not supported). Only addons
     * that manage local files should override this method.
     *
     * @param   string    $filename      The filename or relative path to delete
     * @param   Registry  $serverParams  The server configuration parameters
     *
     * @return  bool  True if the file was deleted or already absent, false if not supported
     *
     * @since   10.1.0
     */
    public function deleteFile(string $filename, Registry $serverParams): bool
    {
        return false;
    }

    /**
     * Render Fields for a general view.
     *
     * @param   object  $media_form  Media files form
     * @param bool      $new         If media is new
     *
     * @return string
     *
     * @since 9.1.3
     */
    abstract public function renderGeneral(object $media_form, bool $new): string;

    /**
     * Render Layout and fields (full tab with addTab/endTab wrappers)
     *
     * @param   object  $media_form  Media files form
     * @param bool      $new         If media is new
     *
     * @return string
     *
     * @since 9.1.3
     */
    abstract public function render(object $media_form, bool $new): string;

    /**
     * Render non-general fieldset fields WITHOUT tab wrappers.
     *
     * Used by AJAX addon loading to return just the options HTML content
     * that gets injected into an existing tab shell.
     *
     * @param   object  $media_form  Media files form
     * @param   bool    $new         If media is new
     *
     * @return  string  The rendered HTML
     *
     * @since   10.1.0
     */
    public function renderOptionsFields(object $media_form, bool $new): string
    {
        $html = '';

        foreach ($media_form->getFieldsets('params') as $name => $fieldset) {
            if ($name === 'general') {
                continue;
            }

            // A fieldset can claim the general tab (addon_section="general"
            // in the media XML) — renderGeneral owns it, with its own
            // gating; rendering it here too would duplicate it into the
            // Options tab for every server, gate or no gate.
            if ((string) ($fieldset->addon_section ?? '') === 'general') {
                continue;
            }

            $fields = $media_form->getFieldset($name);

            if (empty($fields)) {
                continue;
            }

            // Fall back to a humanised fieldset name when the XML omits a label,
            // so every section still has a recognisable header.
            $label = !empty($fieldset->label)
                ? Text::_($fieldset->label)
                : ucwords(str_replace(['_', '-'], ' ', $name));

            $description = !empty($fieldset->description)
                ? Text::_($fieldset->description)
                : '';

            $html .= '<div class="card shadow-sm mb-4 border-start border-4 border-primary proclaim-addon-section">';
            $html .= '<div class="card-header bg-body-tertiary fw-semibold d-flex align-items-center">';
            $html .= '<i class="icon-cog text-primary me-2" aria-hidden="true"></i>';
            $html .= '<span class="fs-5">'
                . htmlspecialchars($label, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
                . '</span>';
            $html .= '</div>';
            $html .= '<div class="card-body">';

            if ($description !== '') {
                $html .= '<p class="text-muted small mb-4 border-bottom pb-3">'
                    . htmlspecialchars($description, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
                    . '</p>';
            }

            foreach ($fields as $field) {
                if ($new) {
                    $s_name = $field->fieldname;

                    if (isset($media_form->s_params[$s_name])) {
                        $field->setValue($media_form->s_params[$s_name]);
                    }
                }

                $html .= $field->renderField();
            }

            $html .= '</div></div>';
        }

        return $html;
    }

    /**
     * Upload
     *
     * @param   Input  $data Data to upload
     *
     * @return mixed
     *
     * @since 9.0.0
     */
    abstract protected function upload(Input $data): mixed;

    /**
     * Handler names this addon exposes to CwmmediafileController::xhr().
     *
     * xhr() is a generic dispatcher: it takes a `handler` name straight from
     * the request and invokes it on the resolved addon, passing the request
     * Input. Gating on method_exists() alone would make every public method on
     * every addon callable by name -- including state-changing ones such as
     * createLiveEvent()/cancelLiveEvent() -- with no permission check.
     *
     * Returning an empty list here means an addon exposes nothing: an addon
     * must opt each handler in explicitly. getAjaxActions() does the same for
     * the handleAjaxAction() path, where getAjaxActionScopes() also sets the
     * permission each action needs.
     *
     * Only list handlers a UI actually calls through xhr(). Methods invoked
     * server-side -- createLiveEvent() from CwmmediafileModel, cancelLiveEvent()
     * from CwmmediafileTable -- are called directly on the addon object and do
     * not need, and must not have, dispatcher exposure.
     *
     * @return  array  List of handler names callable via cwmmediafile.xhr
     *
     * @since   10.5.6
     */
    public function getXhrHandlers(): array
    {
        return [];
    }

    /**
     * Get available AJAX actions for this addon
     *
     * Override in child classes to register available AJAX actions.
     * Return an array of action names that map to handle{ActionName}Action methods.
     *
     * @return  array  List of available action names (e.g., ['testApi', 'fetchVideos'])
     *
     * @since   10.0.0
     */
    public function getAjaxActions(): array
    {
        return [];
    }

    /**
     * What each AJAX action works on, which decides the permission it needs:
     *
     * - `server`: the server in `server_id`. The user must be allowed to edit
     *   it, or to create servers when no id is sent, as the server form asks.
     * - `media`: the media file in `media_id`, in the same way.
     * - `content`: creating or editing Proclaim content, which is what
     *   CwmmediafileController::xhr() asks of the same browsers.
     * - `admin`: Super Users only.
     *
     * An action without a scope runs for Super Users only, so a new action
     * stays closed until it declares one.
     *
     * @return  array<string, string>  Scope by action name
     *
     * @since   10.7.16
     */
    public function getAjaxActionScopes(): array
    {
        return [];
    }

    /**
     * Handle an AJAX action request
     *
     * This method dispatches to the appropriate handler method based on the action name.
     * Handler methods should be named handle{ActionName}Action (e.g., handleTestApiAction).
     * The base class handles the 'fetchStats' action for all stats-capable addons.
     *
     * @param   string  $action  The action name to handle
     *
     * @return  array  Response data array with a 'success' key and additional data
     *
     * @throws  \RuntimeException|\Exception  If the action is not supported
     * @since   10.0.0
     */
    public function handleAjaxAction(string $action): array
    {
        if (!$this->mayRunAjaxAction($action)) {
            return ['success' => false, 'error' => Text::_('JERROR_ALERTNOAUTHOR')];
        }

        // Base class handles fetchStats for all stats-capable addons
        if ($action === 'fetchStats') {
            if (!$this->supportsStats()) {
                return [
                    'success' => false,
                    'error'   => Text::sprintf('JBS_CMN_ADDON_ACTION_NOT_SUPPORTED', $action, $this->type),
                ];
            }

            $app        = Factory::getApplication();
            $serverId   = $app->getInput()->getInt('server_id', 0);
            $batchLimit = $app->getInput()->getInt('batch_limit', 500);

            if (!$serverId) {
                return ['success' => false, 'error' => 'No server ID provided'];
            }

            return $this->fetchPlatformStats($serverId, $batchLimit);
        }

        $availableActions = $this->getAjaxActions();

        if (!\in_array($action, $availableActions, true)) {
            return [
                'success' => false,
                'error'   => Text::sprintf('JBS_CMN_ADDON_ACTION_NOT_SUPPORTED', $action, $this->type),
            ];
        }

        // Convert action name to method name (e.g., 'testApi' -> 'handleTestApiAction')
        $methodName = 'handle' . ucfirst($action) . 'Action';

        if (!method_exists($this, $methodName)) {
            return [
                'success' => false,
                'error'   => Text::sprintf('JBS_CMN_ADDON_ACTION_METHOD_NOT_FOUND', $methodName, $this->type),
            ];
        }

        return $this->$methodName();
    }

    /**
     * Whether the current user may run an AJAX action, by the scope it
     * declares in getAjaxActionScopes().
     *
     * The statistics sync is the base class's own action. It counts as
     * content work, like the browsers that read the same platform.
     *
     * @param   string  $action  The action name.
     *
     * @return  bool  True when the user may run it
     *
     * @since   10.7.16
     * @throws  \Exception
     */
    protected function mayRunAjaxAction(string $action): bool
    {
        $app  = Factory::getApplication();
        $user = $app->getIdentity();

        if ($user === null) {
            return false;
        }

        $scope = $action === 'fetchStats' ? 'content' : ($this->getAjaxActionScopes()[$action] ?? 'admin');
        $input = $app->getInput();

        return match ($scope) {
            'server'  => self::mayWorkOnRecord($user, 'server', '#__bsms_servers', $input->getInt('server_id', 0)),
            'media'   => self::mayWorkOnRecord($user, 'mediafile', '#__bsms_mediafiles', $input->getInt('media_id', 0)),
            'content' => self::mayRunContentAction($user, $input->getInt('server_id', 0)),
            default   => $user->authorise('core.admin'),
        };
    }

    /**
     * Whether a user may run a content action, such as a platform browser or
     * the statistics sync.
     *
     * The user needs to create or edit in one of the sections the browsers
     * serve: messages, media files or playlists. When the request names a
     * server, it must also be at a view level the user holds.
     *
     * @param   User  $user      The user.
     * @param   int   $serverId  The server in the request, or 0 for none.
     *
     * @return  bool  True when the user may
     *
     * @since   __DEPLOY_VERSION__
     */
    protected static function mayRunContentAction(User $user, int $serverId): bool
    {
        $allowed = false;

        foreach (['message', 'mediafile', 'playlist'] as $section) {
            if ($user->authorise('core.create', 'com_proclaim.' . $section) || $user->authorise('core.edit', 'com_proclaim.' . $section)) {
                $allowed = true;
                break;
            }
        }

        return $allowed && ($serverId <= 0 || CwmcampusAccess::userMaySeeRecord('#__bsms_servers', $serverId, $user));
    }

    /**
     * Whether a user may work on a record: edit it when an id is given, by the
     * rule its controller's allowEdit() applies, or create one in its section
     * when not.
     *
     * Editing needs the record's view level, unless the user is a Super User,
     * and edit on the record's own asset when it has one, else on its section.
     *
     * @param   User    $user     The user.
     * @param   string  $section  The permission section, such as server or mediafile.
     * @param   string  $table    The record's table.
     * @param   int     $id       The record id, or 0 for none.
     *
     * @return  bool  True when the user may
     *
     * @since   10.7.16
     */
    protected static function mayWorkOnRecord(User $user, string $section, string $table, int $id): bool
    {
        if ($id <= 0) {
            return $user->authorise('core.create', 'com_proclaim.' . $section);
        }

        $db    = Factory::getContainer()->get(DatabaseInterface::class);
        $query = $db->createQuery()
            ->select($db->quoteName(['access', 'asset_id']))
            ->from($db->quoteName($table))
            ->where($db->quoteName('id') . ' = :id')
            ->bind(':id', $id, ParameterType::INTEGER);
        $row = $db->setQuery($query)->loadObject();

        if (!$row) {
            return false;
        }

        $access = (int) $row->access;

        if (
            $access > 0
            && !$user->authorise('core.admin')
            && !\in_array($access, array_map('intval', $user->getAuthorisedViewLevels()), true)
        ) {
            return false;
        }

        $asset = (int) $row->asset_id > 0 ? 'com_proclaim.' . $section . '.' . $id : 'com_proclaim.' . $section;

        return $user->authorise('core.edit', $asset);
    }

    /**
     * Prepare the environment for AJAX response (suppress errors, clear buffers)
     *
     * Call this at the start of an AJAX handler to ensure clean JSON output.
     *
     * @return  void
     *
     * @since   10.0.0
     */
    public static function prepareAjaxEnvironment(): void
    {
        // Suppress any error output that might corrupt JSON
        @ini_set('display_errors', '0');
        @error_reporting(0);

        // Clear any output buffers completely
        while (@ob_get_level()) {
            @ob_end_clean();
        }
    }

    /**
     * Output JSON response and terminate
     *
     * @param   array  $data  The data to encode as JSON
     *
     * @return  void
     *
     * @since   10.0.0
     */
    public static function outputJson(array $data): void
    {
        // Clear all output buffers
        while (@ob_get_level()) {
            @ob_end_clean();
        }

        // Send headers before any output
        if (!headers_sent()) {
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-cache, no-store, must-revalidate');
            header('Pragma: no-cache');
            header('Expires: 0');
        }

        // Encode and output JSON
        $json = json_encode($data);

        if ($json === false) {
            $json = '{"success":false,"error":"JSON encoding failed"}';
        }

        echo $json;

        // Force flush and terminate
        if (\function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        }

        exit;
    }

    /**
     * Handle a generic AJAX request for any addon
     *
     * This static method is the main entry point for addon AJAX requests from the controller.
     * It loads the appropriate addon, prepares the environment, and dispatches to the action handler.
     *
     * @param   string  $addonType  The addon type (e.g., 'youtube', 'vimeo')
     * @param   string  $action     The action to perform
     *
     * @return  void  Outputs JSON and exits
     *
     * @since   10.0.0
     */
    public static function handleAjaxRequest(string $addonType, string $action): void
    {
        self::prepareAjaxEnvironment();

        try {
            // Load the addon
            $addon = self::getInstance($addonType);

            // Start buffering to capture any deprecation warnings from vendor code
            ob_start();

            // Handle the action
            $result = @$addon->handleAjaxAction($action);

            // Discard any output from vendor code (deprecation warnings, etc.)
            ob_end_clean();

            self::outputJson($result);
        } catch (\Exception $e) {
            self::outputJson([
                'success' => false,
                'error'   => $e->getMessage(),
            ]);
        }
    }

    /**
     * Whether this addon supports pushing descriptions to the platform via API.
     * Override in a child class and return true to enable description sync.
     *
     * @return  bool
     *
     * @since   10.1.0
     */
    public function supportsDescriptionSync(): bool
    {
        return false;
    }

    /**
     * Whether this *server* can push a description right now.
     *
     * `supportsDescriptionSync()` answers "could the platform"; this answers
     * "is this particular server set up to". They are different questions: a
     * capable platform still cannot be written to until its credentials are
     * configured, so offering the action on the strength of the capability
     * alone produces a button that always fails.
     *
     * Base implementation denies it, so an addon that has not thought about
     * its own prerequisites never claims readiness. Override alongside
     * `syncDescription()` and check exactly what that method needs.
     *
     * @param   int  $serverId  The server record ID.
     *
     * @return  bool
     *
     * @since   10.6.0
     */
    public function isDescriptionSyncReady(int $serverId): bool
    {
        return false;
    }

    /**
     * Push a description to a video on the platform.
     * Override in child class to implement platform-specific API calls.
     *
     * @param   int     $mediaId      The media file ID (to look up platform video ID)
     * @param   string  $description  The description text to push
     *
     * @return  array{success: bool, error?: string}
     *
     * @since   10.1.0
     */
    public function syncDescription(int $mediaId, string $description): array
    {
        return ['success' => false, 'error' => 'Not supported by this addon'];
    }

    /**
     * Whether this addon supports importing chapters from the platform.
     *
     * When true, the Chapters & Tracks tab shows a platform-specific
     * "Import Chapters" button. Override in child class for platforms
     * that expose chapter/timestamp data (e.g. YouTube descriptions).
     *
     * @return  bool
     *
     * @since   10.2.0
     */
    public function supportsChapters(): bool
    {
        return false;
    }

    /**
     * Whether this addon supports downloading captions from the platform.
     *
     * When true, the Chapters & Tracks tab shows a "Download Captions"
     * button. Override in child class for platforms that expose caption
     * tracks (e.g. YouTube Captions API via OAuth).
     *
     * @return  bool
     *
     * @since   10.2.0
     */
    public function supportsCaptions(): bool
    {
        return false;
    }

    /**
     * Format chapters array as a timestamp block for video descriptions.
     *
     * The `0:00 Label` format is recognized by YouTube, Vimeo, and most
     * video platforms for automatic chapter markers.
     *
     * @param   array  $chapters  Chapters from media params
     *
     * @return  string  Formatted timestamp block
     *
     * @since   10.2.0
     */
    public static function formatChaptersForDescription(array $chapters): string
    {
        $lines = [];

        foreach ($chapters as $ch) {
            $ch      = (array) $ch;
            $time    = $ch['time'] ?? '0:00';
            $label   = $ch['label'] ?? '';
            $lines[] = $time . ' ' . $label;
        }

        return implode("\n", $lines);
    }

    /**
     * Whether this addon can test its connection to the platform.
     *
     * Answers "could the platform be reached at all", the same way
     * `supportsDescriptionSync()` answers for descriptions. Addons with
     * nothing to reach -- Local, Direct, Embed, Article and the rest -- leave
     * this false and never appear as a testable connection.
     *
     * @return  bool
     *
     * @since   10.6.0
     */
    public function supportsConnectionTest(): bool
    {
        return false;
    }

    /**
     * Reach the platform and report whether the server's credentials work.
     *
     * ⚠️ This makes a real outbound request and, on metered platforms, spends
     * quota. It is never called from a page render or a scheduled task -- only
     * from an explicit "test now", which is why `HealthCheckInterface` marks
     * the check that calls it as not passive.
     *
     * Takes the server id rather than reading the request, so the same method
     * serves the AJAX handler and the health view.
     *
     * @param   int  $serverId  The server record ID.
     *
     * @return  array{success: bool, message?: string, error?: string}
     *
     * @since   10.6.0
     */
    public function testConnection(int $serverId): array
    {
        return ['success' => false, 'error' => Text::_('JBS_HEALTH_CONNECTION_NOT_SUPPORTED')];
    }

    /**
     * Every published server whose addon can test its own connection.
     *
     * @return  array<int, array{id: int, server_name: string, type: string}>
     *
     * @since   10.6.0
     */
    public static function getConnectionTestableServers(): array
    {
        $db    = Factory::getContainer()->get(DatabaseInterface::class);
        $query = $db->createQuery()
            ->select([$db->quoteName('id'), $db->quoteName('server_name'), $db->quoteName('type')])
            ->from($db->quoteName('#__bsms_servers'))
            ->where($db->quoteName('published') . ' = 1')
            ->order($db->quoteName('server_name') . ' ASC');
        $servers = $db->setQuery($query)->loadAssocList() ?? [];

        return array_values(array_filter($servers, static function ($srv) {
            try {
                return static::getInstance($srv['type'])->supportsConnectionTest();
            } catch (\RuntimeException) {
                return false;
            }
        }));
    }

    /**
     * The credentials this server has filled in, for the Servers list.
     *
     * Each entry is a language key naming one credential that is set, such as
     * an API key. A missing credential is not reported, and neither is any
     * value. Addons with nothing to set up -- Local, Direct, Embed and the
     * rest -- report nothing.
     *
     * @param   array  $params  The server's stored params.
     *
     * @return  string[]  Language keys, one per credential that is filled in
     *
     * @since   10.7.16
     */
    public function getConnectionBadges(array $params): array
    {
        return [];
    }

    /**
     * Whether every named param holds a value, counting blank text as none.
     *
     * @param   array   $params   The server's stored params.
     * @param   string  ...$keys  The params that must all be filled in.
     *
     * @return  bool  True when each named param holds a value
     *
     * @since   10.7.16
     */
    protected static function paramsFilled(array $params, string ...$keys): bool
    {
        foreach ($keys as $key) {
            $value = $params[$key] ?? null;

            if (\is_string($value) ? trim($value) === '' : empty($value)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether this addon supports fetching external platform statistics.
     * Override in child class and return true to enable stats sync.
     *
     * @return  bool
     *
     * @since   10.1.0
     */
    public function supportsStats(): bool
    {
        return false;
    }

    /**
     * Fetch platform statistics for media files linked to the given server.
     * Override in child class to implement platform-specific API calls.
     *
     * When $batchLimit > 0, only the N least-recently-synced videos are processed
     * per invocation. Never-synced videos are prioritised. This prevents API quota
     * exhaustion on large libraries; the scheduled task gradually covers all videos
     * over successive runs.
     *
     * @param   int  $serverId    The server record ID
     * @param   int  $batchLimit  Max videos to sync this run (0 = unlimited)
     *
     * @return  array{success: bool, synced: int, remaining: int, errors: string[]}
     *
     * @since   10.1.0
     */
    public function fetchPlatformStats(int $serverId, int $batchLimit = 0): array
    {
        return ['success' => true, 'synced' => 0, 'remaining' => 0, 'errors' => []];
    }

    /**
     * Get all published servers whose addon supports stats retrieval.
     * Used by both the manual sync button and the scheduled task.
     *
     * @return  array
     *
     * @since   10.1.0
     */
    public static function getStatsCapableServers(): array
    {
        $db      = Factory::getContainer()->get(DatabaseInterface::class);
        $columns = $db->getTableColumns('#__bsms_servers');
        $select  = [$db->quoteName('id'), $db->quoteName('server_name'), $db->quoteName('type')];

        if (isset($columns['stats_synced_at'])) {
            $select[] = $db->quoteName('stats_synced_at');
        }

        $query = $db->createQuery()
            ->select($select)
            ->from($db->quoteName('#__bsms_servers'))
            ->where($db->quoteName('published') . ' = 1');
        $servers = $db->setQuery($query)->loadAssocList() ?? [];

        return array_values(array_filter($servers, function ($srv) {
            try {
                return static::getInstance($srv['type'])->supportsStats();
            } catch (\RuntimeException) {
                return false;
            }
        }));
    }

    /**
     * Whether this addon supports the playlist system (import/sync of remote
     * playlists, e.g. YouTube). Override in a child class and return true to
     * make the platform's servers available to the playlist features.
     *
     * This is the single source of truth the playlist system consults so the
     * feature can expand to other platforms without hardcoding "youtube".
     *
     * @return  bool
     *
     * @since   10.3.3
     */
    public function supportsPlaylists(): bool
    {
        return false;
    }

    /**
     * Get all published servers whose addon supports the playlist system.
     *
     * Used by the playlist server picker, the import action and the scheduled
     * sync task so none of them hardcode which platforms can host playlists.
     *
     * @return  array<int, array{id: mixed, server_name: mixed, type: mixed}>
     *
     * @since   10.3.3
     */
    public static function getPlaylistCapableServers(): array
    {
        $db    = Factory::getContainer()->get(DatabaseInterface::class);
        $query = $db->createQuery()
            ->select($db->quoteName(['id', 'server_name', 'type']))
            ->from($db->quoteName('#__bsms_servers'))
            ->where($db->quoteName('published') . ' = 1')
            ->order($db->quoteName('server_name') . ' ASC');
        $servers = $db->setQuery($query)->loadAssocList() ?? [];

        return array_values(array_filter($servers, function ($srv) {
            try {
                return static::getInstance($srv['type'])->supportsPlaylists();
            } catch (\RuntimeException) {
                return false;
            }
        }));
    }

    /**
     * List a server's remote playlists/collections.
     *
     * The platform-neutral contract the playlist engine and the picker call.
     * Override in a playlist-capable addon. Must return:
     *   ['success' => bool, 'error' => ?string,
     *    'playlists' => [ ['playlistId' => string, 'title' => string, 'description' => string, 'thumbnail' => string], ... ]]
     *
     * @param   Input  $input  Request input (expects server_id).
     *
     * @return  array
     *
     * @since   10.3.3
     */
    public function fetchRemotePlaylists(Input $input): array
    {
        return ['success' => false, 'error' => Text::_('JBS_PLAYLIST_NOT_SUPPORTED'), 'playlists' => []];
    }

    /**
     * List the items (videos) inside one remote playlist, paginated.
     *
     * Override in a playlist-capable addon. Must return:
     *   ['success' => bool, 'error' => ?string,
     *    'videos' => [ ['videoId' => string, 'title' => string], ... ],
     *    'nextPageToken' => ?string]
     *
     * @param   Input  $input  Request input (expects server_id, playlist_id, page_token, max_results).
     *
     * @return  array
     *
     * @since   10.3.3
     */
    public function fetchRemotePlaylistItems(Input $input): array
    {
        return ['success' => false, 'error' => Text::_('JBS_PLAYLIST_NOT_SUPPORTED'), 'videos' => [], 'nextPageToken' => null];
    }

    /**
     * Extract this platform's stable media ID from a stored URL/value.
     *
     * Instance-level so the playlist engine never names a platform. Defaults to
     * the addon's static extractMediaId() — which YouTube/Vimeo/Wistia already
     * implement — so playlist reconciliation generalizes for free.
     *
     * @param   string  $text  A media URL or bare ID.
     *
     * @return  string|null  The platform media ID, or null.
     *
     * @since   10.3.3
     */
    public function extractRemoteMediaId(string $text): ?string
    {
        return static::extractMediaId($text);
    }

    /**
     * Whether this addon can push playlist changes back to the platform via its
     * write API (e.g. YouTube playlists.update). Override and return true to opt
     * a platform into write-back; the actual connection/authorisation is checked
     * at call time inside pushPlaylistTitle().
     *
     * Kept separate from supportsPlaylists() (read/import) so a platform can
     * import playlists without necessarily being able to write them back.
     *
     * @return  bool
     *
     * @since   10.3.3
     */
    public function supportsPlaylistWriteback(): bool
    {
        return false;
    }

    /**
     * Push a locally-authoritative playlist title to the remote platform.
     *
     * Called by the sync engine when Proclaim is the source of truth for a
     * playlist whose title diverged from the remote and the playlist is opted in
     * to write-back. Override in a write-back-capable addon. Must return:
     *   ['success' => bool, 'error' => ?string]
     *
     * @param   int     $serverId          The server record ID.
     * @param   string  $remotePlaylistId  The platform playlist ID to update.
     * @param   string  $title             The new title to set on the platform.
     *
     * @return  array{success: bool, error?: string}
     *
     * @since   10.3.3
     */
    public function pushPlaylistTitle(int $serverId, string $remotePlaylistId, string $title): array
    {
        return ['success' => false, 'error' => Text::_('JBS_PLAYLIST_NOT_SUPPORTED')];
    }

    /**
     * Push a locally-authoritative playlist description to the remote platform.
     *
     * Called by the sync engine when Proclaim is the source of truth for a
     * playlist whose description diverged from the remote and the playlist is
     * opted in to write-back. Override in a write-back-capable addon. Must
     * return ['success' => bool, 'error' => ?string].
     *
     * @param   int     $serverId          The server record ID.
     * @param   string  $remotePlaylistId  The platform playlist ID to update.
     * @param   string  $description       The new description to set on the platform.
     *
     * @return  array{success: bool, error?: string}
     *
     * @since   10.3.3
     */
    public function pushPlaylistDescription(int $serverId, string $remotePlaylistId, string $description): array
    {
        return ['success' => false, 'error' => Text::_('JBS_PLAYLIST_NOT_SUPPORTED')];
    }

    /**
     * Add a video to a remote playlist (membership write-back).
     *
     * Called by the sync engine to ensure a video Proclaim considers a member of
     * a playlist (e.g. via the playlist's linked series) is actually in that
     * playlist on the platform. Override in a write-back-capable addon. Must
     * return ['success' => bool, 'error' => ?string, 'fatal' => ?bool]. The engine
     * only calls this for videos not already recorded as members, but a duplicate
     * insert should still fail gracefully.
     *
     * 'fatal' tells the caller this failure is systemic (quota exhausted, OAuth
     * unusable) rather than specific to this one video/playlist — further calls in
     * the same batch would only repeat it, so the caller stops early instead of
     * burning quota on doomed retries. Omit (or false) for a per-item failure that
     * later items may still succeed at.
     *
     * @param   int     $serverId          The server record ID.
     * @param   string  $remotePlaylistId  The platform playlist ID.
     * @param   string  $remoteVideoId     The platform video ID to add.
     *
     * @return  array{success: bool, error?: string, fatal?: bool}
     *
     * @since   10.3.3
     */
    public function addPlaylistMembership(int $serverId, string $remotePlaylistId, string $remoteVideoId): array
    {
        return ['success' => false, 'error' => Text::_('JBS_PLAYLIST_NOT_SUPPORTED'), 'fatal' => true];
    }

    /**
     * Remove a video from a remote playlist (membership write-back).
     *
     * Called by the sync engine when a media file's playlist assignment is removed
     * and the site opted in to platform-side removal. Override in a write-back-capable
     * addon. Must return ['success' => bool, 'error' => ?string, 'fatal' => ?bool]. A
     * video that is already absent from the playlist should be treated as a success
     * (idempotent). See addPlaylistMembership() for the meaning of 'fatal'.
     *
     * @param   int     $serverId          The server record ID.
     * @param   string  $remotePlaylistId  The platform playlist ID.
     * @param   string  $remoteVideoId     The platform video ID to remove.
     *
     * @return  array{success: bool, error?: string, fatal?: bool}
     *
     * @since   10.3.3
     */
    public function removePlaylistMembership(int $serverId, string $remotePlaylistId, string $remoteVideoId): array
    {
        return ['success' => false, 'error' => Text::_('JBS_PLAYLIST_NOT_SUPPORTED'), 'fatal' => true];
    }

    /**
     * Whether this addon can create live broadcasts on its platform.
     *
     * A capable platform is only the first of three gates — a broadcast is
     * created solely when the server is in Direct stream mode AND the
     * administrator explicitly opted the specific media record in. Both of
     * those live with the caller; this answers only "could the platform".
     *
     * @return  bool
     *
     * @since   10.4.0
     */
    public function supportsLiveEvents(): bool
    {
        return false;
    }

    /**
     * Create a scheduled live broadcast on the platform (phase 1).
     *
     * Called from the media-file save path when all three gates pass
     * (capability, server Direct mode, per-record opt-in). Override in a
     * capable addon. Expected input keys:
     *
     *   serverId        int     the server record ID
     *   title           string  broadcast title (the study's title)
     *   description     string  broadcast description (may be empty)
     *   scheduledStart  string  RFC3339 start time (from the media date)
     *   privacy         string  public | unlisted | private
     *
     * Must return ['success' => bool, ...] — on success also
     * 'broadcast_id' (platform ID) and 'watch_url' (public watch URL);
     * on failure 'error' (human-readable). The addon re-checks its own
     * server-mode gate: defence in depth against a caller that forgot one.
     *
     * @param   Input  $input  The request input, see keys above.
     *
     * @return  array{success: bool, broadcast_id?: string, watch_url?: string, error?: string}
     *
     * @since   10.4.0
     */
    public function createLiveEvent(Input $input): array
    {
        return ['success' => false, 'error' => Text::_('JBS_ADDON_LIVE_NOT_SUPPORTED')];
    }

    /**
     * Cancel a platform live broadcast that has not yet gone live
     * (phase 3).
     *
     * Called from the media-file delete path when the record carries a
     * broadcast the platform still lists as upcoming. Override in a capable
     * addon. Expected input keys:
     *
     *   serverId     int     the server record ID
     *   broadcastId  string  the platform broadcast ID
     *
     * Contract the implementation MUST honour: only an upcoming broadcast
     * may be removed. A broadcast that is live or completed is someone's
     * stream or someone's recording — deleting it destroys the video, so a
     * capable addon reports it kept ('kept_reason') rather than touching
     * it. A broadcast already absent is success (idempotent).
     *
     * Must return ['success' => bool, ...] — with 'deleted' => bool, and
     * either 'kept_reason' (left in place, and why) or 'error'.
     *
     * @param   Input  $input  The request input, see keys above.
     *
     * @return  array{success: bool, deleted?: bool, kept_reason?: string, error?: string}
     *
     * @since   10.4.0
     */
    public function cancelLiveEvent(Input $input): array
    {
        return ['success' => false, 'error' => Text::_('JBS_ADDON_LIVE_NOT_SUPPORTED')];
    }

    /**
     * Detect metadata for a file.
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
    public function detectMetadata(Registry $params, object $server, string $set_path, Registry $path, Cwmpodcast $jbspodcast): void
    {
        // Default implementation does nothing
    }

    /**
     * Perform an outbound HTTP request to a server-addon API with debug logging.
     *
     * Centralises HTTP client creation for the server addons (Vimeo, Wistia,
     * Resi, …). Times the request and records it via CwmDebug::logApi when
     * JBSMDEBUG is on; transport failures go through CwmDebug::error (which
     * always writes) before being re-thrown. Zero overhead when debug is off.
     * Callers keep their own status-code / response handling.
     *
     * @param   string       $method   HTTP verb: GET, POST, PUT, PATCH, DELETE
     * @param   string       $url      Request URL
     * @param   array        $headers  Request headers
     * @param   string|null  $body     Request body for POST/PUT/PATCH (null otherwise)
     * @param   string       $label    Caller label for debug output (defaults to addon type)
     *
     * @return  Response  The HTTP response (status left for the caller to check)
     *
     * @throws  \Exception  If the request itself fails (connection, TLS, …)
     * @since   10.3.3
     */
    protected function apiRequest(
        string $method,
        string $url,
        array $headers = [],
        ?string $body = null,
        string $label = '',
        int $timeout = self::HTTP_TIMEOUT
    ): Response {
        $http    = (new HttpFactory())->getHttp();
        $verb    = strtoupper($method);
        $label   = $label !== '' ? $label : $this->getType();
        $startNs = CwmDebug::isEnabled() ? hrtime(true) : null;

        try {
            $response = match ($verb) {
                'GET'    => $http->get($url, $headers, $timeout),
                'DELETE' => $http->delete($url, $headers, $timeout),
                'POST'   => $http->post($url, (string) $body, $headers, $timeout),
                'PUT'    => $http->put($url, (string) $body, $headers, $timeout),
                'PATCH'  => $http->patch($url, (string) $body, $headers, $timeout),
                default  => throw new \InvalidArgumentException('Unsupported HTTP method: ' . $verb),
            };
        } catch (\Exception $e) {
            CwmDebug::error($label . ' ' . $verb . ' request failed', $e, 'api');

            throw $e;
        }

        $elapsed = $startNs !== null ? (hrtime(true) - $startNs) / 1_000_000 : 0.0;
        CwmDebug::logApi($label, $verb, $url, $response->getStatusCode(), $elapsed);

        return $response;
    }

    /**
     * Get MIME type from file extension.
     *
     * @param   string  $filename  Filename or URL
     *
     * @return  string|null
     *
     * @since   10.1.0
     */
    protected function getMimeTypeFromExtension(string $filename): ?string
    {
        return Cwmmime::fromExtension($filename);
    }

    /**
     * Set duration params using FFprobe.
     *
     * @param   Registry    $params      Media params (modified in place)
     * @param   string      $url         File URL or path
     * @param   Cwmpodcast  $jbspodcast  Podcast helper
     *
     * @return  void
     *
     * @since   10.1.0
     */
    protected function setDurationFromFFprobe(Registry $params, string $url, Cwmpodcast $jbspodcast): void
    {
        $durationSeconds = $jbspodcast->getDurationWithFFprobe($url);

        // Fallback to getMediaDuration for local files
        if ($durationSeconds <= 0 && is_file($url)) {
            $durationSeconds = $jbspodcast->getMediaDuration($url);
        }

        if ($durationSeconds > 0) {
            $duration = $jbspodcast->formatTime($durationSeconds);
            $params->set('media_hours', str_pad((string) $duration->hours, 2, '0', STR_PAD_LEFT));
            $params->set('media_minutes', str_pad((string) $duration->minutes, 2, '0', STR_PAD_LEFT));
            $params->set('media_seconds', str_pad((string) $duration->seconds, 2, '0', STR_PAD_LEFT));
        }
    }

    /**
     * Check which metadata fields need detection.
     *
     * @param   Registry  $params  Media params
     *
     * @return  array{needsSize: bool, needsMime: bool, needsDuration: bool}
     *
     * @since   10.1.0
     */
    protected function needsDetection(Registry $params): array
    {
        // Numeric comparison: a duration stored as '0' rather than '00' is still
        // no duration, but a string comparison read it as set and skipped
        // detection for exactly those records.
        $hours   = (int) $params->get('media_hours', '00');
        $minutes = (int) $params->get('media_minutes', '00');
        $seconds = (int) $params->get('media_seconds', '00');

        return [
            'needsSize'     => empty($params->get('size', 0)) || (int) $params->get('size', 0) < 1000,
            'needsMime'     => empty($params->get('mime_type')),
            'needsDuration' => (!$hours && !$minutes && !$seconds),
        ];
    }

    /**
     * Detect metadata for a remote file via HTTP headers and FFprobe.
     *
     * Shared helper for addons that host downloadable remote files (Legacy, etc.).
     * Detects file size via HTTP Content-Length, MIME type from extension, and
     * duration via FFprobe.
     *
     * @param   Registry    $params      Media params (modified in place)
     * @param   string      $remoteUrl   File URL (protocol is added if missing)
     * @param   Cwmpodcast  $jbspodcast  Podcast helper
     *
     * @return  void
     *
     * @since   10.1.0
     */
    protected function detectRemoteMetadata(Registry $params, string $remoteUrl, Cwmpodcast $jbspodcast): void
    {
        if (empty($remoteUrl)) {
            return;
        }

        // Ensure URL has protocol
        if (!str_contains($remoteUrl, '://')) {
            $remoteUrl = 'https://' . ltrim($remoteUrl, '/');
        }

        ['needsSize' => $needsSize, 'needsMime' => $needsMime, 'needsDuration' => $needsDuration] = $this->needsDetection($params);

        if (!$needsSize && !$needsMime && !$needsDuration) {
            return;
        }

        // Get file size via HTTP Content-Length header
        if ($needsSize) {
            $size = Cwmhelper::getRemoteFileSize($remoteUrl);

            if ($size > 0) {
                $params->set('size', $size);
            }
        }

        // MIME type from file extension
        if ($needsMime) {
            $mime = $this->getMimeTypeFromExtension($remoteUrl);

            if ($mime) {
                $params->set('mime_type', $mime);
            }
        }

        // Duration via FFprobe
        if ($needsDuration) {
            $this->setDurationFromFFprobe($params, $remoteUrl, $jbspodcast);
        }
    }

    /**
     * UPSERT a platform stats row. Used by addon fetchPlatformStats() implementations.
     *
     * @param   int     $mediaId     Media file ID
     * @param   int     $serverId    Server ID
     * @param   string  $platform    Platform type (youtube, vimeo, wistia)
     * @param   string  $platformId  Video ID/hash on the platform
     * @param   array   $stats       Associative array of stat columns to set
     *
     * @return  void
     *
     * @since   10.1.0
     */
    protected static function upsertPlatformStats(
        int $mediaId,
        int $serverId,
        string $platform,
        string $platformId,
        array $stats
    ): void {
        $db  = Factory::getContainer()->get(DatabaseInterface::class);
        $now = Factory::getDate()->toSql();

        // Assembled as a raw string, not the builder: this is an
        // INSERT ... ON DUPLICATE KEY UPDATE with a column set that varies per
        // call, which the query builder cannot express — so setQuery() gets a
        // string and there is no query object to bind these values on.
        $columns = ['media_id', 'server_id', 'platform', 'platform_id', 'synced_at'];
        $values  = [
            (int) $mediaId,
            (int) $serverId,
            $db->quote($platform),
            $db->quote($platformId),
            $db->quote($now),
        ];

        $updates = [$db->quoteName('synced_at') . ' = ' . $db->quote($now)];

        $statColumns = [
            'view_count', 'play_count', 'like_count', 'comment_count',
            'load_count', 'hours_watched', 'engagement',
        ];

        foreach ($statColumns as $col) {
            if (isset($stats[$col])) {
                $columns[] = $col;

                if ($stats[$col] === null) {
                    $values[] = 'NULL';
                } elseif (\is_float($stats[$col])) {
                    $values[] = $db->quote(number_format($stats[$col], 2, '.', ''));
                } else {
                    $values[] = (int) $stats[$col];
                }

                $updates[] = $db->quoteName($col) . ' = VALUES(' . $db->quoteName($col) . ')';
            }
        }

        $sql = 'INSERT INTO ' . $db->quoteName('#__bsms_platform_stats')
            . ' (' . implode(', ', array_map([$db, 'quoteName'], $columns)) . ')'
            . ' VALUES (' . implode(', ', $values) . ')'
            . ' ON DUPLICATE KEY UPDATE ' . implode(', ', $updates);

        $db->setQuery($sql)->execute();
    }

    /**
     * Update the stats_synced_at timestamp on a server record.
     *
     * @param   int  $serverId  The server ID
     *
     * @return  void
     *
     * @since   10.1.0
     */
    protected static function updateServerSyncTimestamp(int $serverId): void
    {
        $db    = Factory::getContainer()->get(DatabaseInterface::class);
        $now   = Factory::getDate()->toSql();
        $query = $db->createQuery()
            ->update($db->quoteName('#__bsms_servers'))
            ->set($db->quoteName('stats_synced_at') . ' = :now')
            ->where($db->quoteName('id') . ' = ' . $serverId)
            ->bind(':now', $now, ParameterType::STRING);
        $db->setQuery($query)->execute();
    }

    /**
     * Get media files linked to a server with their video IDs extracted from params.
     *
     * When $batchLimit > 0 and $platform is set, results are ordered by sync
     * priority: never-synced media first, then oldest-synced. This allows
     * incremental syncing over multiple scheduled task runs without hitting
     * API quotas.
     *
     * @param   int     $serverId    The server record ID
     * @param   string  $paramKey    The params key holding the video identifier (default: 'filename')
     * @param   int     $batchLimit  Max rows to return (0 = unlimited)
     * @param   string  $platform    Platform name for sync-priority ordering (e.g. 'youtube')
     *
     * @return  array  Array of [media_id, video_id] pairs
     *
     * @since   10.1.0
     */
    protected static function getMediaVideoIds(
        int $serverId,
        string $paramKey = 'filename',
        int $batchLimit = 0,
        string $platform = '',
        bool $includeArchived = true
    ): array {
        $db    = Factory::getContainer()->get(DatabaseInterface::class);
        $query = $db->createQuery()
            ->select([$db->quoteName('m.id'), $db->quoteName('m.params')])
            ->from($db->quoteName('#__bsms_mediafiles', 'm'))
            ->where($db->quoteName('m.server_id') . ' = ' . (int) $serverId);

        if ($includeArchived) {
            $query->whereIn($db->quoteName('m.published'), [1, 2]);
        } else {
            $query->where($db->quoteName('m.published') . ' = 1');
        }

        // When batching, LEFT JOIN platform_stats for sync-priority ordering
        if ($batchLimit > 0 && $platform !== '') {
            $query->leftJoin(
                $db->quoteName('#__bsms_platform_stats', 'ps')
                . ' ON ' . $db->quoteName('ps.media_id') . ' = ' . $db->quoteName('m.id')
                . ' AND ' . $db->quoteName('ps.platform') . ' = :platform'
            )
                ->bind(':platform', $platform, ParameterType::STRING);

            // Never-synced first (NULL synced_at), then oldest-synced
            $query->order($db->quoteName('ps.synced_at') . ' IS NULL DESC')
                ->order($db->quoteName('ps.synced_at') . ' ASC');

            // Fetch extra rows to account for media with invalid/missing video IDs
            $query->setLimit((int) ceil($batchLimit * 1.5));
        }

        $rows = $db->setQuery($query)->loadAssocList() ?? [];

        $result = [];

        foreach ($rows as $row) {
            $params  = new Registry($row['params'] ?? '');
            $videoId = trim((string) $params->get($paramKey, ''));

            if ($videoId !== '') {
                $result[] = [
                    'media_id' => (int) $row['id'],
                    'video_id' => $videoId,
                ];
            }
        }

        return $result;
    }

    /**
     * Count published (and optionally archived) media files linked to a server.
     *
     * @param   int   $serverId         The server record ID
     * @param   bool  $includeArchived  Include archived media (state 2) — default true
     *
     * @return  int
     *
     * @since   10.1.0
     */
    protected static function getMediaVideoCount(int $serverId, bool $includeArchived = true): int
    {
        $db    = Factory::getContainer()->get(DatabaseInterface::class);
        $query = $db->createQuery()
            ->select('COUNT(*)')
            ->from($db->quoteName('#__bsms_mediafiles'))
            ->where($db->quoteName('server_id') . ' = ' . (int) $serverId);

        if ($includeArchived) {
            $query->whereIn($db->quoteName('published'), [1, 2]);
        } else {
            $query->where($db->quoteName('published') . ' = 1');
        }

        return (int) $db->setQuery($query)->loadResult();
    }

    /**
     * URL regex patterns this addon can render. Override in child classes.
     * Used by resolveForUrl() to find the correct addon for a given URL.
     *
     * @return  string[]
     *
     * @since   10.1.0
     */
    public function getUrlPatterns(): array
    {
        return [];
    }

    /**
     * Migration detection metadata for this addon.
     *
     * Override in child classes to declare the URL patterns, AllVideos tags,
     * and display label used by the server migration helper to classify
     * legacy media files.
     *
     * Return format:
     * [
     *     'type'           => 'youtube',
     *     'label'          => 'YouTube',
     *     'patterns'       => ['/youtu(be\.com|\.be)\//i'],
     *     'allVideosTags'  => ['youtube', 'youtubewide'],
     * ]
     *
     * @return  array  Migration metadata, or empty array if this addon
     *                 does not participate in migration detection.
     *
     * @since   10.1.0
     */
    public function getMigrationPatterns(): array
    {
        return [];
    }

    /**
     * Transform legacy media params into this addon's format during migration.
     *
     * Receives the full legacy params array and the legacy server params.
     * Returns an array with addon-specific keys (filename, player, mediacode,
     * plus any embed option fields).
     *
     * The caller (CwmserverMigrationHelper::transformParams) handles
     * preserving shared display params and merging them with this result.
     *
     * @param   array  $params              Legacy media file params
     * @param   string $mediacode           The raw mediacode value
     * @param   string $filename            The raw filename value
     * @param   string $avContent           Extracted AllVideos content (bare ID between tags)
     * @param   string $combined            Combined "$filename $mediacode" for pattern matching
     * @param   array  $legacyServerParams  Legacy server params (path, protocol)
     *
     * @return  array  Transformed params for this addon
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
        // Default: preserve filename and player settings (local/passthrough behavior)
        return [
            'filename'  => $filename,
            'player'    => $params['player'] ?? '',
            'mediacode' => $mediacode,
        ];
    }

    /**
     * Extract the platform-specific media ID from a URL or embed string.
     *
     * Each addon overrides this to extract its platform's ID
     * (e.g., YouTube video ID, Vimeo numeric ID, Wistia hash).
     *
     * @param   string  $text  URL, embed code, or combined text to search
     *
     * @return  string|null  The extracted ID, or null if not found
     *
     * @since   10.1.0
     */
    public static function extractMediaId(string $text): ?string
    {
        return null;
    }

    /**
     * Normalize a user-entered URL to the canonical embed format for storage.
     * Called on save to ensure consistent URLs in the database.
     * Override in each platform addon.
     *
     * @param   string  $filename  The raw user-entered URL or filename
     *
     * @return  string  The normalized URL (or original if no normalization needed)
     *
     * @since   10.1.0
     */
    public function normalizeFilename(string $filename): string
    {
        return $filename;
    }

    /**
     * Build the complete embed URL with all form field params applied.
     * Override in each platform addon.
     *
     * @param   string    $filename     The raw URL/filename
     * @param   Registry  $mediaParams  Merged template + media params
     *
     * @return  string  The embed-ready URL
     *
     * @since   10.1.0
     */
    public function buildEmbedUrl(string $filename, Registry $mediaParams): string
    {
        return $filename;
    }

    /**
     * Render inline player HTML (responsive iframe/embed).
     * Override in each platform addon.
     *
     * @param   string    $url          The raw URL/filename
     * @param   Registry  $mediaParams  Merged template + media params
     * @param   int       $mediaId      The media file ID (for play tracking)
     *
     * @return  string  Complete player HTML, or empty to fall back to CWMHtml5Inline
     *
     * @since   10.1.0
     */
    public function renderInlinePlayer(string $url, Registry $mediaParams, int $mediaId): string
    {
        return '';
    }

    /**
     * Render fancybox/squeezebox link HTML.
     * The default implementation works for most platforms — only overrides if custom behavior is needed.
     *
     * @param   string    $url          The raw URL/filename
     * @param   Registry  $mediaParams  Merged template + media params
     * @param   int       $mediaId      The media file ID
     * @param   string    $image        The thumbnail image HTML
     * @param   string    $headerText   Popup header text (already escaped)
     * @param   string    $footerText   Popup footer text (already escaped)
     *
     * @return  string  Complete fancybox link HTML
     *
     * @since   10.1.0
     */
    public function renderFancyboxLink(
        string $url,
        Registry $mediaParams,
        int $mediaId,
        string $image,
        string $headerText,
        string $footerText
    ): string {
        $embedUrl = $this->buildEmbedUrl($url, $mediaParams);

        $safeEmbedUrl = htmlspecialchars($embedUrl, ENT_QUOTES, 'UTF-8');

        // href is the embed URL, not a javascript: placeholder. Fancybox reads
        // data-src and intercepts the click, so a Content-Security-Policy does
        // not block the control and the visitor can middle-click or copy it
        // like any other link.
        return '<a class="fancybox_player playhit" data-id="' . $mediaId
            . '" aria-hidden="false" data-src="' . $safeEmbedUrl
            . '" data-header="' . $headerText . '" data-footer="' . $footerText
            . '" data-options=\'{"autoplay":"' . (int) $mediaParams->get('autostart', false)
            . '","controls":"' . (int) $mediaParams->get('controls') . '"}\' href="' . $safeEmbedUrl . '">'
            . $image . '</a>';
    }

    /**
     * Render popup player HTML (iframe with explicit dimensions).
     * Default implementation works for most platforms.
     *
     * @param   string    $url          The raw URL/filename
     * @param   Registry  $mediaParams  Merged template + media params
     * @param   string    $width        Player width
     * @param   string    $height       Player height
     *
     * @return  string  Complete popup player HTML
     *
     * @since   10.1.0
     */
    public function renderPopupPlayer(string $url, Registry $mediaParams, string $width, string $height): string
    {
        $embedUrl = $this->buildEmbedUrl($url, $mediaParams);

        return '<iframe ' . $this->frameTitle() . ' width="' . $width . '" height="' . $height
            . '" src="' . htmlspecialchars($embedUrl, ENT_QUOTES, 'UTF-8')
            . '" style="border:0;" allow="autoplay; encrypted-media" allowfullscreen></iframe>';
    }

    /**
     * The `title` attribute naming an embedded player frame.
     *
     * A frame needs an accessible name (WCAG 4.1.2): a screen reader moving
     * through the page announces "frame" and nothing else without one. It is
     * also the only part of a third-party embed we control — the provider owns
     * everything inside the frame document.
     *
     * @return  string  A ready-to-concatenate `title="…"`, already escaped
     *
     * @since   10.5.8
     */
    protected function frameTitle(): string
    {
        // $name comes from the addon's XML and is empty for a direct URL with no
        // addon behind it, so fall back to the unqualified name rather than
        // announcing a stray space.
        $service = trim((string) $this->name);

        $title = $service === ''
            ? Text::_('JBS_CMN_MEDIA_PLAYER_FRAME_GENERIC')
            : Text::sprintf('JBS_CMN_MEDIA_PLAYER_FRAME', $service);

        return 'title="' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '"';
    }

    /**
     * Render a popup player for a direct media URL (no addon match).
     *
     * Falls back to an HTML5 audio element for direct file links.
     *
     * @param   string  $url  The direct media file URL
     *
     * @return  string  HTML audio element
     *
     * @since   10.3.0
     */
    public static function renderDirectPopupPlayer(string $url): string
    {
        return '<audio controls autoplay><source src="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8')
            . '" type="audio/mpeg"></audio>';
    }

    /**
     * Cached addon instances for URL resolution.
     *
     * @var   array|null
     * @since 10.1.0
     */
    private static ?array $urlAddonCache = null;

    /**
     * Resolve which addon handles a URL by scanning all Servers/ subdirectories
     * and checking getUrlPatterns() on each addon. Results are cached per-request.
     *
     * @param   string  $url  The URL to match against addon patterns
     *
     * @return  static|null  The matching addon instance, or null
     *
     * @since   10.1.0
     */
    public static function resolveForUrl(string $url): ?static
    {
        if (self::$urlAddonCache === null) {
            self::$urlAddonCache = [];
            $serverDir           = BIBLESTUDY_PATH_ADMIN . '/src/Addons/Servers';

            if (is_dir($serverDir)) {
                foreach (scandir($serverDir) as $dir) {
                    if ($dir === '.' || $dir === '..' || !is_dir($serverDir . '/' . $dir)) {
                        continue;
                    }

                    try {
                        $addon    = static::getInstance(strtolower($dir));
                        $patterns = $addon->getUrlPatterns();

                        if (!empty($patterns)) {
                            self::$urlAddonCache[] = ['addon' => $addon, 'patterns' => $patterns];
                        }
                    } catch (\RuntimeException) {
                        continue;
                    }
                }
            }
        }

        foreach (self::$urlAddonCache as $entry) {
            foreach ($entry['patterns'] as $pattern) {
                if (preg_match($pattern, $url)) {
                    return $entry['addon'];
                }
            }
        }

        return null;
    }

    /**
     * Load the addon language file.
     *
     * Loads from Servers/{Type}/language/{tag}/{tag}.jbs_addon_{type}.ini.
     * Falls back to en-GB automatically when the active locale file is missing
     * (Joomla Language::load $default parameter).
     *
     * @return  void
     *
     * @throws \Exception
     * @since   10.0.0
     */
    protected function loadLanguage(): void
    {
        $lang = Factory::getApplication()->getLanguage();
        $path = JPATH_ADMINISTRATOR . '/components/com_proclaim/src/Addons/Servers/' . ucfirst($this->type);
        $lang->load('jbs_addon_' . strtolower($this->type), $path);
    }
}
