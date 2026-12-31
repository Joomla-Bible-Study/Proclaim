<?php

/**
 * Part of Proclaim Package
 *
 * @package    Proclaim.Admin
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 * */

namespace CWM\Component\Proclaim\Administrator\Model;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;

// phpcs:enable PSR1.Files.SideEffects

use CWM\Component\Proclaim\Administrator\Addons\CWMAddon;
use CWM\Component\Proclaim\Administrator\Field\MediaFileImagesField;
use CWM\Component\Proclaim\Administrator\Helper\CwmcampusAccess;
use CWM\Component\Proclaim\Administrator\Helper\CwmformguardHelper;
use CWM\Component\Proclaim\Administrator\Helper\CwmImageCleanup;
use CWM\Component\Proclaim\Administrator\Helper\CwmmediaCredit;
use CWM\Component\Proclaim\Administrator\Helper\Cwmparams;
use CWM\Component\Proclaim\Administrator\Helper\CwmplaylistSyncHelper;
use CWM\Component\Proclaim\Administrator\Model\Trait\CampusScopedModelTrait;
use CWM\Component\Proclaim\Administrator\Table\CwmmediafileTable;
use CWM\Component\Proclaim\Site\Helper\Cwmmedia;
use CWM\Component\Proclaim\Site\Helper\Cwmpodcast;
use Joomla\CMS\Date\Date;
use Joomla\CMS\Factory;
use Joomla\CMS\Form\Form;
use Joomla\CMS\Language\LanguageHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\Model\AdminModel;
use Joomla\CMS\Table\Table;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;
use Joomla\Filesystem\Path;
use Joomla\Input\Input;
use Joomla\Registry\Registry;

/**
 * MediaFile model class
 *
 * @property mixed _id
 * @package  Proclaim.Admin
 * @since    7.0.0
 */
class CwmmediafileModel extends AdminModel
{
    use CampusScopedModelTrait;

    /**
     * The access.xml section the records of this model belong to.
     *
     * @return  string
     *
     * @since   10.7.21
     */
    protected function assetSection(): string
    {
        return 'mediafile';
    }

    /**
     * The type alias for this content type (for example, 'com_content.article').
     *
     * @var    string
     * @since  3.2
     */
    public $typeAlias = 'com_proclaim.mediafile';
    /**
     * @var    string  The prefix to use with controller messages.
     * @since  1.6
     */
    protected $text_prefix = 'com_proclaim';
    /**
     * Data
     *
     * @var object
     * @since   9.0.0
     */
    private object $data;


    /**
     * Allowed batch commands
     *
     * @var array
     * @since 10.0.0
     */
    protected $batch_commands = [
        'assetgroup_id' => 'batchAccess',
        'player'        => 'batchPlayer',
        'linkType'      => 'batchLinkType',
        'mimetype'      => 'batchMimetype',
        'mediaType'     => 'batchMediatype',
        'popup'         => 'batchPopup',
    ];

    /**
     * The batch value that stands for the Direct link player, whose own value
     * is 0. AdminModel::batch() skips a command whose value is empty.
     *
     * @var    string
     * @since  10.7.10
     */
    private const string BATCH_DIRECT_LINK = 'direct';

    /**
     * Runs the batch commands. A player of 0, Direct link, is passed on as
     * BATCH_DIRECT_LINK, since AdminModel::batch() would skip it as empty.
     *
     * @param   array  $commands  The batch commands and their values
     * @param   array  $pks       The selected media file IDs
     * @param   array  $contexts  The asset context of each selected media file
     *
     * @return  bool  True on success, false with an error set on failure
     *
     * @since   10.7.10
     * @throws  \Exception
     */
    #[\Override]
    public function batch($commands, $pks, $contexts): bool
    {
        return parent::batch(
            self::markDirectLinkPlayer((array) $commands),
            $this->scopePksToUserViewLevel((array) $pks),
            $contexts
        );
    }

    /**
     * The batch commands with a player of 0, Direct link, replaced by
     * BATCH_DIRECT_LINK, which AdminModel::batch() doesn't skip as empty.
     *
     * @param   array  $commands  The batch commands and their values
     *
     * @return  array  The same commands, the player marked if it was 0
     *
     * @since   10.7.10
     */
    private static function markDirectLinkPlayer(array $commands): array
    {
        if (isset($commands['player']) && (string) $commands['player'] === '0') {
            $commands['player'] = self::BATCH_DIRECT_LINK;
        }

        return $commands;
    }

    /**
     * Method to move a mediafile listing
     *
     * @param   string  $direction  ?
     *
     * @access    public
     * @return    bool    True on success
     *
     * @throws \Exception
     * @since     1.5
     */
    public function move(string $direction): bool
    {
        $row = $this->getTable();

        if (!$row->load($this->_id)) {
            return false;
        }

        $db = Factory::getContainer()->get(DatabaseInterface::class);

        if (!$row->move($direction, $db->quoteName('study_id') . ' = ' . (int)$row->study_id . ' AND ' . $db->quoteName('published') . ' >= 0')) {
            return false;
        }

        return true;
    }

    /**
     * Whether the current user may attach a media file to a server.
     *
     * A media file may keep the server it already has. Any other server has
     * to be at a view level the user holds.
     *
     * @param   int  $recordId  The media file primary key, 0 for a new one
     * @param   int  $serverId  The server the file is to use
     *
     * @return  bool  True when the server is allowed
     *
     * @since   10.7.21
     */
    protected function mayUseServer(int $recordId, int $serverId): bool
    {
        if ($serverId <= 0 || CwmcampusAccess::userMaySeeRecord('#__bsms_servers', $serverId)) {
            return true;
        }

        if ($recordId <= 0) {
            return false;
        }

        $db = Factory::getContainer()->get(DatabaseInterface::class);
        $db->setQuery(
            $db->createQuery()
                ->select($db->quoteName('server_id'))
                ->from($db->quoteName('#__bsms_mediafiles'))
                ->where($db->quoteName('id') . ' = :serverCheckId')
                ->bind(':serverCheckId', $recordId, ParameterType::INTEGER)
        );

        return (int) $db->loadResult() === $serverId;
    }

    /**
     * Method to get a table object, load it if necessary.
     *
     * @param   string  $name     The table name. Optional.
     * @param   string  $prefix   The class prefix. Optional.
     * @param   array   $options  Configuration array for model. Optional.
     *
     * @return  Table  A Table object
     *
     * @throws  \Exception
     * @since   3.0
     */
    public function getTable($name = 'Cwmmediafile', $prefix = '', $options = []): Table
    {
        return parent::getTable($name, $prefix, $options);
    }

    /**
     * Overrides the AdminModel save routine to implode the podcast_id
     *
     * @param   array  $data  The form data.
     *
     * @return  bool True on successful save
     *
     * @since   7.0
     */
    public function save($data, bool $allowLegacyServer = false): bool
    {
        if ($data) {
            // Implode only if they selected at least one podcast. Otherwise, just clear the podcast_id field
            $data['podcast_id'] = empty($data['podcast_id']) ? '' : implode(",", $data['podcast_id']);

            // Registry::loadArray() has a strict `array` type hint, so it throws
            // a TypeError -- not an \Exception, and so invisible to every
            // catch (\Exception) between here and the API dispatcher -- the
            // moment $data['params'] is anything else. That happens on every
            // API PATCH that omits params: the core ApiController backfills
            // every unset column from the raw table row before this runs, and
            // the stored params column is a JSON string, not a decoded array.
            // The Registry constructor dispatches on the value's actual shape
            // (array, JSON string, or empty), so it takes both cleanly.
            $params = new Registry($data['params'] ?? []);

            $table = Factory::getApplication()->bootComponent('com_proclaim')
                ->getMVCFactory()->createTable('Cwmserver', 'Administrator');
            $table->load($data['server_id']);

            // Legacy servers (CWMAddon::getInstance('legacy')) stay reachable
            // for already-migrated 9.x data (see CwmserverMigrationHelper),
            // but a NEW assignment onto one works against the migration
            // runway this is building. "New assignment" means a new record,
            // or an existing one being pointed at a different server than it
            // already had -- re-saving an already-legacy-attached record
            // unchanged (editing its title, say) is not a new assignment and
            // must keep working: legacy servers still work normally until
            // migrated.
            // $allowLegacyServer is a method parameter, not a $data key,
            // specifically so it can never be set by anything reachable from
            // form or API input -- only a trusted internal caller can opt in.
            // Core has none: the content importer brings its own servers.
            // A record can stay on the server it has, but a user can only point
            // it at a server whose view level they hold.
            if (!$allowLegacyServer && !$this->mayUseServer((int) ($data['id'] ?? 0), (int) $data['server_id'])) {
                $this->setError(Text::_('JLIB_APPLICATION_ERROR_EDIT_NOT_PERMITTED'));

                return false;
            }

            if (!$allowLegacyServer && $table->type === 'legacy') {
                $recordId    = (int) ($data['id'] ?? 0);
                $oldServerId = 0;

                if ($recordId > 0) {
                    $db = Factory::getContainer()->get(DatabaseInterface::class);
                    $db->setQuery(
                        $db->createQuery()
                            ->select($db->quoteName('server_id'))
                            ->from($db->quoteName('#__bsms_mediafiles'))
                            ->where($db->quoteName('id') . ' = :legacyCheckId')
                            ->bind(':legacyCheckId', $recordId, ParameterType::INTEGER)
                    );
                    $oldServerId = (int) $db->loadResult();
                }

                if ($oldServerId !== (int) $data['server_id']) {
                    $this->setError(Text::_('JBS_MED_SERVER_LEGACY_NOT_SELECTABLE'));

                    return false;
                }
            }

            $path = new Registry();
            $path->loadString($table->params);
            $set_path = '';

            if ($path->get('path')) {
                $set_path = $path->get('path') . '/';
            }

            // Normalize FA5 icon classes to FA6 canonical on save
            $iconType = $params->get('media_icon_type', '');

            if ($iconType !== '' && $iconType !== '1') {
                $params->set('media_icon_type', Cwmmedia::normalizeIconClass($iconType));
            }

            // Normalize the duration parts to the zero-padded form every automated
            // writer already stores. The edit form's fields are plain text with no
            // filter, so a hand-typed "7" persisted as "7" — reaching the feed as
            // an invalid 00:27:7, and reading as "already set" to the repair and
            // detection routines, which compare against '00'.
            // A blank field is left blank: clearing it is how an administrator
            // marks a duration as unknown, and the detection routines read blank
            // and '00' alike as "not set".
            foreach (['media_hours', 'media_minutes', 'media_seconds'] as $durationPart) {
                $value = trim((string) $params->get($durationPart, ''));

                if ($value !== '') {
                    $params->set($durationPart, str_pad((string) (int) $value, 2, '0', STR_PAD_LEFT));
                }
            }

            // Normalize URLs to canonical embed format on save
            $addon = CWMAddon::getInstance($table->type);

            if ($addon) {
                $filename   = $params->get('filename', '');
                $normalized = $addon->normalizeFilename($filename);

                if ($normalized !== $filename) {
                    $params->set('filename', $normalized);
                }
            }

            // Create a platform live broadcast when all three gates pass
            // (phase 1): the addon is capable, the server streams
            // Direct, and the administrator opted this record in. Platform-
            // agnostic here — the addon owns the API. The opt-in is a
            // transient trigger, not a setting: it is consumed on success
            // and never persisted.
            $wantsBroadcast = (int) $params->get('create_live_broadcast', 0) === 1
                && empty($data['id'])
                && $addon
                && $addon->supportsLiveEvents()
                && $path->get('stream_mode', 'external') === 'direct';

            if ($wantsBroadcast) {
                $privacy = (string) $params->get('live_privacy', '');

                if ($privacy === '') {
                    $privacy = (string) $path->get('live_default_privacy', 'unlisted');
                }

                $liveInput = new Input([
                    'serverId'       => (int) $data['server_id'],
                    'title'          => $this->getStudyTitle((int) ($data['study_id'] ?? 0)),
                    'description'    => '',
                    'scheduledStart' => (new Date($data['createdate'] ?? 'now'))->toISO8601(),
                    'privacy'        => $privacy,
                ]);

                $result = $addon->createLiveEvent($liveInput);

                if (empty($result['success'])) {
                    // The administrator asked for a broadcast; a record
                    // saved without one would report success while quietly
                    // not doing the thing. Fail loudly instead.
                    $this->setError(Text::sprintf(
                        'JBS_MED_LIVE_BROADCAST_FAILED',
                        $result['error'] ?? Text::_('JERROR_AN_ERROR_HAS_OCCURRED')
                    ));

                    return false;
                }

                // The broadcast IS this record's media: watch URL becomes
                // the filename, the platform ID rides along for phases 2-3.
                $params->set('filename', $result['watch_url']);
                $params->set('live_broadcast_id', $result['broadcast_id']);

                Factory::getApplication()->enqueueMessage(
                    Text::sprintf('JBS_MED_LIVE_BROADCAST_CREATED', $result['watch_url']),
                    'message'
                );

                // Phase 2: the ingestion stream is bound and the encoder
                // details (RTMP URL + stream key) live on the server's Live
                // Streaming settings — point there rather than splashing a
                // secret into a status message.
                if (!empty($result['stream_key'])) {
                    Factory::getApplication()->enqueueMessage(
                        Text::_('JBS_MED_LIVE_BROADCAST_ENCODER_HINT'),
                        'message'
                    );
                }

                // Stream/bind trouble degrades to a warning: the broadcast
                // exists, the administrator can bind in YouTube Studio.
                if (!empty($result['warning'])) {
                    Factory::getApplication()->enqueueMessage($result['warning'], 'warning');
                }
            }

            // Consumed or not applicable either way — never persist the trigger.
            $params->remove('create_live_broadcast');
            $params->remove('live_privacy');

            // Load old params once — used for both change detection and image cleanup
            $recordId      = (int) ($data['id'] ?? 0);
            $oldParams     = null;
            $oldParamsJson = null;

            if ($recordId > 0) {
                $db       = Factory::getContainer()->get(DatabaseInterface::class);
                $oldQuery = $db->createQuery()
                    ->select($db->quoteName(['params', 'server_id']))
                    ->from($db->quoteName('#__bsms_mediafiles'))
                    ->where($db->quoteName('id') . ' = ' . $recordId);
                $db->setQuery($oldQuery);
                $oldRecord = $db->loadObject();

                if ($oldRecord) {
                    $oldParamsJson = $oldRecord->params;
                    $oldParams     = new Registry($oldParamsJson);
                }
            }

            // Only run metadata detection if filename or server changed (avoids redundant API calls)
            $filenameChanged = true;

            if ($oldParams !== null) {
                $oldFilename = $oldParams->get('filename', '');
                $newFilename = $params->get('filename', '');
                $oldServerId = isset($oldRecord) ? (int) $oldRecord->server_id : 0;
                $newServerId = (int) $data['server_id'];

                $filenameChanged = ($oldFilename !== $newFilename) || ($oldServerId !== $newServerId);
            }

            // Clearing a detected field is how an administrator asks for it to
            // be worked out again. Detecting the clear itself (rather than "is
            // anything missing?") keeps this to the one save that cleared it, so
            // platforms that can never supply a value do not re-hit their API on
            // every subsequent save.
            $clearedForRedetect = $oldParams !== null
                && $this->metadataWasCleared($oldParams, $params);

            if ($filenameChanged || $clearedForRedetect) {
                $this->autoDetectMetadata($params, $table, $set_path, $path);
            }

            // Parse chapter time strings into seconds for frontend use
            $chapters = $params->get('chapters', []);

            if (!empty($chapters)) {
                $chapters = (array) $chapters;

                foreach ($chapters as &$ch) {
                    $ch            = (array) $ch;
                    $ch['seconds'] = self::timeToSeconds($ch['time'] ?? '0:00');
                }

                unset($ch);
                $params->set('chapters', $chapters);
            }

            // Auto-fill empty label / srclang on subtitle tracks from site default language
            $subtitleTracks = $params->get('subtitle_tracks', []);

            if (!empty($subtitleTracks)) {
                $defaultLang = Factory::getLanguage()->getTag();
                $shortLang   = strtolower(substr($defaultLang, 0, 2));
                $known       = LanguageHelper::getKnownLanguages();
                $rawName     = $known[$defaultLang]['name'] ?? $defaultLang;
                // Strip trailing parenthetical so "English (en-GB)" becomes "English"
                $nativeName  = trim((string) preg_replace('/\s*\([^)]*\)\s*$/', '', $rawName));

                $subtitleTracks = (array) $subtitleTracks;

                foreach ($subtitleTracks as &$track) {
                    $track = (array) $track;

                    if (empty($track['src'])) {
                        continue;
                    }

                    if (empty($track['srclang'])) {
                        $track['srclang'] = $shortLang;
                    }

                    if (empty($track['label'])) {
                        $track['label'] = $nativeName;
                    }
                }

                unset($track);
                $params->set('subtitle_tracks', $subtitleTracks);
            }

            // The credit shown with the player: plain text, and a link only when it is https
            $credit = CwmmediaCredit::cleanText($params->get('credit', ''));

            if ($credit === '') {
                $params->remove('credit');
            } else {
                $params->set('credit', $credit);
            }

            $creditUrl = trim((string) $params->get('credit_url', ''));

            if ($creditUrl === '') {
                $params->remove('credit_url');
            } elseif (!CwmmediaCredit::isValidUrl($creditUrl)) {
                $params->remove('credit_url');
                Factory::getApplication()->enqueueMessage(Text::_('JBS_MED_CREDIT_URL_INVALID'), 'warning');
            } else {
                $params->set('credit_url', $creditUrl);
            }

            $data['params'] = $params->toArray();

            // Capture the desired playlist assignments and keep them off the Table bind. A save
            // that doesn't send playlist_id, such as an API PATCH, leaves them as they are; the
            // form always sends it, with an empty value when no playlist is chosen.
            $playlistsSent    = \array_key_exists('playlist_id', $data);
            $desiredPlaylists = array_map('intval', (array) ($data['playlist_id'] ?? []));
            unset($data['playlist_id']);

            // Clean up old image file when filename changes on an existing record
            if ($oldParams !== null) {
                $oldFilename = $oldParams->get('filename', '');
                $newFilename = $params->get('filename', '');

                CwmImageCleanup::cleanupOldMediaImage(
                    $oldFilename,
                    $newFilename,
                    (int) $data['server_id'],
                    $recordId
                );
            }

            if (parent::save($data)) {
                // Reconcile manual playlist assignments to the junction now the row
                // has an ID. Local-only; the video reaches (or leaves) the platform
                // via the write-back push path, not this save. When the site opts in
                // to platform-side removal, de-selections are queued for removal.
                if ($playlistsSent) {
                    $deleteSync = (int) Cwmparams::getAdmin()->params->get('playlist_delete_sync', 0) === 1;

                    CwmplaylistSyncHelper::setManualPlaylistAssignments(
                        (int) $this->getState($this->getName() . '.id'),
                        $desiredPlaylists,
                        $params->toString(),
                        $deleteSync
                    );
                }

                return true;
            }
        }

        return false;
    }

    /**
     * Auto-detect missing metadata for a media file.
     * The study's title, for naming a live broadcast after its sermon
     * . Empty string when the study cannot be found — the addon
     * treats a missing title as invalid input rather than creating an
     * unnamed broadcast.
     *
     * @param   int  $studyId  The study record ID.
     *
     * @return  string
     *
     * @since   10.4.0
     */
    protected function getStudyTitle(int $studyId): string
    {
        if ($studyId === 0) {
            return '';
        }

        $db    = Factory::getContainer()->get(DatabaseInterface::class);
        $query = $db->createQuery()
            ->select($db->quoteName('studytitle'))
            ->from($db->quoteName('#__bsms_studies'))
            ->where($db->quoteName('id') . ' = :studyId')
            ->bind(':studyId', $studyId, ParameterType::INTEGER);
        $db->setQuery($query);

        return (string) $db->loadResult();
    }

    /**
     * Whether this save emptied a metadata field that previously held a value.
     *
     * Only the fields the addons can detect are considered, and only the
     * populated → empty transition counts: a field that was already empty stays
     * empty without re-triggering detection.
     *
     * @param   Registry  $oldParams  Params as stored before this save.
     * @param   Registry  $newParams  Params being saved.
     *
     * @return  bool  True when a detected value was cleared.
     *
     * @since   10.5.0
     */
    protected function metadataWasCleared(Registry $oldParams, Registry $newParams): bool
    {
        // size and the duration parts read as empty at zero as well as blank;
        // mime_type is a string, where only blank means absent.
        $numeric = ['size', 'media_hours', 'media_minutes', 'media_seconds'];

        foreach ([...$numeric, 'mime_type'] as $field) {
            $isNumeric = \in_array($field, $numeric, true);
            $old       = trim((string) $oldParams->get($field, ''));
            $new       = trim((string) $newParams->get($field, ''));

            $wasSet = $isNumeric ? ($old !== '' && (int) $old !== 0) : $old !== '';
            $nowSet = $isNumeric ? ($new !== '' && (int) $new !== 0) : $new !== '';

            if ($wasSet && !$nowSet) {
                return true;
            }
        }

        return false;
    }

    /**
     * Detects file size, MIME type, and duration when not already set.
     *
     * @param   Registry  $params    Media file params (modified in place)
     * @param   object    $server    Server table object
     * @param   string    $set_path  Server path prefix
     * @param   Registry  $path      Server params
     *
     * @return  void
     *
     * @since 10.1.0
     */
    protected function autoDetectMetadata(Registry $params, object $server, string $set_path, Registry $path): void
    {
        $filename = $params->get('filename');
        if (empty($filename)) {
            return;
        }

        $jbspodcast = new Cwmpodcast();

        // Load the Addon for this server type
        $addon = CWMAddon::getInstance($server->type);

        if ($addon) {
            // Delegate metadata detection to the addon
            $addon->detectMetadata($params, $server, $set_path, $path, $jbspodcast);
        }
    }

    /**
     * Get the media form
     *
     * @return bool|mixed
     *
     * @throws \Exception
     *
     * @since   9.0.0
     */
    public function getMediaForm(): mixed
    {
        // server_id is now set by getItem() (including admin default for new items)
        $server_id = $this->data->server_id;

        // No server selected yet — nothing to load
        if (empty($server_id)) {
            return null;
        }

        // Reverse lookup server_id to server type
        /** @var CwmserverModel $model */
        $model       = Factory::getApplication()->bootComponent('com_proclaim')
            ->getMVCFactory()->createModel('Cwmserver', 'Administrator');
        $s_item = $model->getItem($server_id);

        // A deleted server leaves the media file pointing at nothing.
        if ($s_item === false) {
            return null;
        }

        $server_type = $s_item->type;

        if (empty($server_type)) {
            return null;
        }

        // Load server params (stored as JSON string in database)
        $reg = new Registry();

        if (\is_string($s_item->params)) {
            $reg->loadString($s_item->params);
        } elseif (\is_array($s_item->params)) {
            $reg->loadArray($s_item->params);
        }

        // Load server media defaults (already converted to array by CwmserverModel::getItem)
        $reg1 = new Registry();

        if (\is_array($s_item->media)) {
            $reg1->loadArray($s_item->media);
        } elseif (\is_string($s_item->media)) {
            $reg1->loadString($s_item->media);
        }

        $reg1->merge($reg);

        $path = Path::clean(
            JPATH_ADMINISTRATOR . '/components/com_proclaim/src/Addons/Servers/' . ucfirst($server_type)
        );

        Form::addFormPath($path);
        Form::addFieldPath($path . '/Field');

        // Add language files
        $lang = Factory::getApplication()->getLanguage();
        $path = \Joomla\Filesystem\Path::clean(
            JPATH_ADMINISTRATOR . '/components/com_proclaim/src/Addons/Servers/' . ucfirst($server_type)
        );

        if (!$lang->load('jbs_addon_' . strtolower($server_type), $path)) {
            Factory::getApplication()->enqueueMessage(Text::_('JBS_CMN_ERROR_ADDON_LANGUAGE_NOT_LOADED'), 'error');
        }

        $form = $this->loadForm(
            'com_proclaim.mediafile.media',
            "media",
            ['control' => 'jform', 'load_data' => true],
            true,
            "/media"
        );

        if (empty($form)) {
            return null;
        }

        // Pass server params through state for use by view/addons when setting defaults
        $this->setState('s_params', $reg1->toArray());
        $this->setState('type', $server_type);

        return $form;
    }

    /**
     * Get the tracks form (chapters and subtitle tracks).
     *
     * Loads the shared mediafile_tracks form XML for chapters and subtitle fields.
     *
     * @return  ?\Joomla\CMS\Form\Form  The tracks form, or null if not loaded.
     *
     * @throws  \Exception
     *
     * @since   10.2.0
     */
    public function getTracksForm(): ?\Joomla\CMS\Form\Form
    {
        $form = $this->loadForm(
            'com_proclaim.mediafile.tracks',
            'mediafile_tracks',
            ['control' => 'jform', 'load_data' => true],
            true,
            '/form'
        );

        return $form ?: null;
    }

    /**
     * Get the credit form: the text and link shown with the player, the same
     * for every server type.
     *
     * @return  ?\Joomla\CMS\Form\Form  The credit form, or null if not loaded.
     *
     * @throws  \Exception
     *
     * @since   11.0.0-beta1
     */
    public function getCreditForm(): ?\Joomla\CMS\Form\Form
    {
        $form = $this->loadForm(
            'com_proclaim.mediafile.credit',
            'mediafile_credit',
            ['control' => 'jform', 'load_data' => true],
            true,
            '/form'
        );

        return $form ?: null;
    }

    /**
     * Parse a time string (MM:SS or H:MM:SS) into total seconds.
     *
     * @param   string  $time  Time string like "2:30" or "1:05:30"
     *
     * @return  int  Total seconds
     *
     * @since   10.2.0
     */
    public static function timeToSeconds(string $time): int
    {
        $parts = array_map('intval', explode(':', $time));

        return match (\count($parts)) {
            3       => $parts[0] * 3600 + $parts[1] * 60 + $parts[2],
            2       => $parts[0] * 60 + $parts[1],
            default => (int) $time,
        };
    }

    /**
     * Method to get media item
     *
     * @param   int  $pk  int
     *
     * @return  mixed
     *
     * @throws  \Exception
     * @since   9.0.0
     */
    public function getItem($pk = null): mixed
    {
        $jinput = Factory::getApplication()->getInput();

        // The front end calls this model and uses a_id to avoid id clashes so we need to check for that first.
        if ($jinput->get('a_id')) {
            $pk = $jinput->get('a_id', 0);
        } else {
            // The back end uses id so we use that the rest of the time and set it to 0 by default.
            $pk = $jinput->get('id', 0);
        }

        if (!empty($this->data)) {
            return $this->data;
        }

        $item = parent::getItem($pk);

        // A missing record comes back as false, which $data's object type refuses;
        // returning it lets the API's view answer 404 instead of a 500.
        if ($item === false) {
            return false;
        }

        $this->data = $item;

        if (!empty($this->data)) {
            // Make PodCast Id to be array for view
            if (!empty($this->data->podcast_id)) {
                $this->data->podcast_id = explode(',', $this->data->podcast_id);
            }

            // Playlist assignments are derived from the junction (any source), not
            // a column. For a NEW media file with a known Message, auto-fill from
            // the Message's Series so the field is pre-populated rather than blank;
            // on an existing file we show its real memberships and never re-suggest
            // (so a deliberately-cleared assignment stays cleared).
            $mediaId   = (int) ($this->data->id ?? 0);
            $playlists = CwmplaylistSyncHelper::getMediafilePlaylistIds($mediaId);

            if ($playlists === [] && $mediaId === 0 && !empty($this->data->study_id)) {
                $playlists = CwmplaylistSyncHelper::getSeriesPlaylistIdsForStudy((int) $this->data->study_id);
            }

            $this->data->playlist_id = $playlists;

            // Convert metadata field to array if not null
            if ($this->data->metadata !== null) {
                $registry             = new Registry($this->data->metadata);
                $this->data->metadata = $registry->toArray();
            }

            // Set the server_id from session if available or fall back on the db value
            $server_id             = $this->getState('mediafile.server_id');
            $this->data->server_id = empty($server_id) ? $this->data->server_id : $server_id;

            // For new items with no server, apply admin default -- unless that
            // default is itself a legacy server, which save() would then
            // refuse. A stale default pointing at a since-deprecated server
            // is exactly the unmigrated-config case the picker (ServerList-
            // Field) already excludes from selection for new records.
            if (empty($this->data->server_id) && empty($this->data->id)) {
                $defaultServer = Cwmparams::getAdmin()->params->get('server');

                if ($defaultServer !== null && $defaultServer !== '-1' && $defaultServer !== '') {
                    $defaultServerId = (int) $defaultServer;
                    $db              = Factory::getContainer()->get(DatabaseInterface::class);
                    $db->setQuery(
                        $db->createQuery()
                            ->select($db->quoteName('type'))
                            ->from($db->quoteName('#__bsms_servers'))
                            ->where($db->quoteName('id') . ' = :defaultServerId')
                            ->bind(':defaultServerId', $defaultServerId, ParameterType::INTEGER)
                    );

                    if ($db->loadResult() !== 'legacy') {
                        $this->data->server_id = $defaultServerId;
                    }
                }
            }

            $study_id             = $this->getState('mediafile.study_id');
            $this->data->study_id = empty($study_id) ? $this->data->study_id : $study_id;

            $createdate             = $this->getState('mediafile.createdate');
            $this->data->createdate = empty($createdate) ? $this->data->createdate : $createdate;
        }

        return $this->data;
    }

    /**
     * Get the form data
     *
     * @param   array  $data      Data for the form.
     * @param   bool   $loadData  True if the form is to load its own data (default case), false if not.
     *
     * @return bool|object
     *
     * @throws \Exception
     * @since 7.0
     */
    public function getForm($data = [], $loadData = true): object|bool
    {
        if (empty($data)) {
            $this->getItem();
        }

        // Get the form.
        $form = $this->loadForm(
            'com_proclaim.mediafile',
            'mediafile',
            ['control' => 'jform', 'load_data' => $loadData]
        );

        if ($form === null) {
            return false;
        }

        $input = Factory::getApplication()->getInput();

        // The front end calls this model and uses a_id to avoid id clashes, so we need to check for that first.
        if ($input->get('a_id')) {
            $id = $input->get('a_id', 0);
        } else {
            // The back end uses id so we use that the rest of the time and set it to 0 by default.
            $id = $input->get('id', 0);
        }

        $user = Factory::getApplication()->getIdentity();

        // Check for existing article.
        // Modify the form based on Edit State access controls.
        if (
            ($id !== 0 && (!$user->authorise('core.edit.state', 'com_proclaim.mediafile.' . (int)$id)))
            || ($id === 0 && !$user->authorise('core.edit.state', 'com_proclaim'))
        ) {
            // Disable fields for display.
            $form->setFieldAttribute('ordering', 'disabled', 'true');
            $form->setFieldAttribute('published', 'disabled', 'true');

            // Disable fields while saving.
            // The controller has already verified this is an article you can edit.
            $form->setFieldAttribute('ordering', 'filter', 'unset');
            $form->setFieldAttribute('published', 'filter', 'unset');
        }

        CwmformguardHelper::restrictOwnership($form, 'mediafile');

        return $form;
    }

    /**
     * Batch Player changes for a group of mediafiles. The player lives in the
     * media file's params, as a whole number.
     *
     * @param   string  $value     The player's number, or BATCH_DIRECT_LINK for Direct link.
     * @param   array   $pks       An array of row IDs.
     * @param   array   $contexts  An array of item contexts.
     *
     * @return  bool  True if successful, false otherwise, and an internal error is set.
     *
     * @throws \Exception
     * @since   2.5
     */
    protected function batchPlayer($value, $pks, $contexts): bool
    {
        $player = (string) $value === self::BATCH_DIRECT_LINK
            ? 0
            : filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);

        if ($player === false) {
            $this->setError(Text::_('JBS_BAT_PLAYER_INVALID'));

            return false;
        }

        // Set the variables
        $user = Factory::getApplication()->getIdentity();
        /** @type CwmmediafileTable $table */
        $table = $this->getTable();

        foreach ($pks as $pk) {
            if ($user->authorise('core.edit', $contexts[$pk])) {
                $table->reset();
                $table->load($pk);
                $reg = new Registry();
                $reg->loadString($table->params);
                $reg->set('player', $player);
                $table->params = $reg->toString();

                if (!$table->store()) {
                    throw new \RuntimeException(Text::_('JLIB_APPLICATION_ERROR_SAVE_FAILED'));
                }
            } else {
                throw new \RuntimeException(Text::_('JLIB_APPLICATION_ERROR_BATCH_CANNOT_EDIT'));
            }
        }

        // Clean the cache
        $this->cleanCache();

        return true;
    }

    /**
     * Custom clean the cache of the com_proclaim and Proclaim modules
     *
     * @param   string  $group      The cache group
     * @param   int     $client_id  The ID of the client
     *
     * @return  void
     *
     * @since 7.0.0
     */
    protected function cleanCache($group = null, $client_id = 0): void
    {
        parent::cleanCache('com_proclaim');
        parent::cleanCache('mod_proclaim');
        parent::cleanCache('mod_proclaim_youtube');
        parent::cleanCache('mod_proclaim_podcast');
    }

    /**
     * Batch pop-up changes for a group of media files.
     *
     * @param   string  $value     The new value matching a client.
     * @param   array   $pks       An array of row IDs.
     * @param   array   $contexts  An array of item contexts.
     *
     * @return  bool  True if successful, false otherwise, and an internal error is set.
     *
     * @throws \Exception
     * @since   2.5
     */
    protected function batchLinkType($value, $pks, $contexts): bool
    {
        // Set the variables
        $user = Factory::getApplication()->getIdentity();
        /** @type CwmmediafileTable $table */
        $table = $this->getTable();

        foreach ($pks as $pk) {
            if ($user->authorise('core.edit', $contexts[$pk])) {
                $table->reset();
                $table->load($pk);
                $reg = new Registry();
                $reg->loadString($table->params);
                $reg->set('link_type', (int)$value);
                $table->params = $reg->toString();

                if (!$table->store()) {
                    throw new \RuntimeException(Text::_('JLIB_APPLICATION_ERROR_SAVE_FAILED'));
                }
            } else {
                throw new \RuntimeException(Text::_('JLIB_APPLICATION_ERROR_BATCH_CANNOT_EDIT'));
            }
        }

        // Clean the cache
        $this->cleanCache();

        return true;
    }

    /**
     * Batch MIME type changes for a group of media files. The MIME type lives
     * in the media file's params, as text written type/subtype.
     *
     * @param   string  $value     The MIME type, such as audio/mpeg.
     * @param   array   $pks       An array of row IDs.
     * @param   array   $contexts  An array of item contexts.
     *
     * @return  bool  True if successful, false otherwise, and an internal error is set.
     *
     * @throws \Exception
     * @since   2.5
     */
    protected function batchMimetype($value, $pks, $contexts): bool
    {
        $mimeType = trim((string) $value);

        // type/subtype, each in the characters RFC 6838 allows in a name
        if (!preg_match('~^[a-z0-9][a-z0-9!#$&^_.+-]{0,126}/[a-z0-9][a-z0-9!#$&^_.+-]{0,126}\z~i', $mimeType)) {
            $this->setError(Text::_('JBS_BAT_MIMETYPE_INVALID'));

            return false;
        }

        // Set the variables
        $user = Factory::getApplication()->getIdentity();
        /** @type CwmmediafileTable $table */
        $table = $this->getTable();

        foreach ($pks as $pk) {
            if ($user->authorise('core.edit', $contexts[$pk])) {
                $table->reset();
                $table->load($pk);
                $reg = new Registry();
                $reg->loadString($table->params);
                $reg->set('mime_type', $mimeType);
                $table->params = $reg->toString();

                if (!$table->store()) {
                    throw new \RuntimeException(Text::_('JLIB_APPLICATION_ERROR_SAVE_FAILED'));
                }
            } else {
                throw new \RuntimeException(Text::_('JLIB_APPLICATION_ERROR_BATCH_CANNOT_EDIT'));
            }
        }

        // Clean the cache
        $this->cleanCache();

        return true;
    }

    /**
     * Batch display changes (image, button or icon) for a group of media files.
     *
     * $value is the JSON blob Cwmhtml::mediaType() offers, describing one whole
     * display configuration. Applying it to a media file means writing every
     * key in it: setting media_use_button_icon to "button" while leaving the
     * previous button type and text behind would produce a configuration the
     * administrator never chose.
     *
     * The same change Image Tools makes to every file sharing a configuration,
     * scoped instead to the selected rows.
     *
     * @param   string  $value     JSON display configuration from the batch widget.
     * @param   array   $pks       An array of row IDs.
     * @param   array   $contexts  An array of item contexts.
     *
     * @return  bool  True if successful, false otherwise, and an internal error is set.
     *
     * @throws \Exception
     * @since   2.5
     */
    protected function batchMediatype($value, $pks, $contexts): bool
    {
        try {
            $decoded = json_decode((string) $value, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            $decoded = null;
        }

        if (!\is_array($decoded)) {
            $this->setError(Text::_('JBS_BAT_MEDIATYPE_INVALID'));

            return false;
        }

        // $value arrives from the request, so take only the keys that describe
        // a display configuration and ignore anything else the payload carries.
        // These params are rendered into the page, so writing arbitrary keys
        // from a hand-edited POST would be an injection surface.
        $settings = [];

        foreach (MediaFileImagesField::DISPLAY_KEYS as $key) {
            if (\array_key_exists($key, $decoded) && \is_scalar($decoded[$key])) {
                $settings[$key] = (string) $decoded[$key];
            }
        }

        if ($settings === []) {
            $this->setError(Text::_('JBS_BAT_MEDIATYPE_INVALID'));

            return false;
        }

        $user  = Factory::getApplication()->getIdentity();
        $table = $this->getTable();

        foreach ($pks as $pk) {
            if (!$user->authorise('core.edit', $contexts[$pk])) {
                throw new \RuntimeException(Text::_('JLIB_APPLICATION_ERROR_BATCH_CANNOT_EDIT'));
            }

            $table->reset();
            $table->load($pk);
            $reg = new Registry();
            $reg->loadString($table->params);

            foreach ($settings as $key => $setting) {
                $reg->set($key, $setting);
            }

            $table->params = $reg->toString();

            if (!$table->store()) {
                throw new \RuntimeException(Text::_('JLIB_APPLICATION_ERROR_SAVE_FAILED'));
            }
        }

        // Clean the cache
        $this->cleanCache();

        return true;
    }

    /**
     * Batch popup changes for a group of media files.
     *
     * @param   string  $value     The new value matching a client.
     * @param   array   $pks       An array of row IDs.
     * @param   array   $contexts  An array of item contexts.
     *
     * @return  bool  True if successful, false otherwise, and an internal error is set.
     *
     * @throws \Exception
     * @since   2.5
     */
    protected function batchPopup($value, $pks, $contexts): bool
    {
        // Set the variables
        $user  = Factory::getApplication()->getIdentity();
        $table = $this->getTable();

        foreach ($pks as $pk) {
            if ($user->authorise('core.edit', $contexts[$pk])) {
                $table->reset();
                $table->load($pk);
                $reg = new Registry();
                $reg->loadString($table->params);
                $reg->set('popup', (int)$value);
                $table->params = $reg->toString();

                if (!$table->store()) {
                    throw new \RuntimeException(Text::_('JLIB_APPLICATION_ERROR_SAVE_FAILED'));
                }
            } else {
                throw new \RuntimeException(Text::_('JLIB_APPLICATION_ERROR_BATCH_CANNOT_EDIT'));
            }
        }

        // Clean the cache
        $this->cleanCache();

        return true;
    }

    /**
     * Method to test whether a record can be deleted.
     *
     * @param   object  $record  A record object.
     *
     * @return    bool    True if allowed to delete the record. Defaults to the permission set in the component.
     *
     * @throws \Exception
     * @since    1.6
     */
    protected function canDelete($record): bool
    {
        if (!$this->isRecordInUserViewLevel($record)) {
            return false;
        }

        if (!empty($record->id)) {
            if ($record->published !== -2) {
                return false;
            }

            return Factory::getApplication()->getIdentity()->authorise(
                'core.delete',
                'com_proclaim.mediafile.' . (int)$record->id
            );
        }

        return false;
    }

    /**
     * Load Form Data
     *
     * @return object
     *
     * @throws  \Exception
     * @since   7.0
     */
    protected function loadFormData(): object
    {
        $session = Factory::getApplication()->getUserState('com_proclaim.mediafile.edit.data', []);

        return empty($session) ? $this->data : $session;
    }

    /**
     * Prepare and sanitise the table prior to saving.
     *
     * @param   CwmmediafileTable  $table  A reference to a Table object.
     *
     * @return  void
     *
     * @throws \Exception
     * @since   10.0.0
     */
    protected function prepareTable($table): void
    {
        CwmformguardHelper::holdNewRecord($table);

        $date = new Date();
        $user = Factory::getApplication()->getIdentity();

        // Always ensure created date is set (handles empty string from form)
        if (empty($table->created) || $table->created === '') {
            $table->created = $date->toSql();
        }

        if (empty($table->id)) {
            // Set the values for a new record
            if (empty($table->created_by)) {
                $table->created_by = $user->id;
            }

            // Set ordering to the last item if not set
            if (empty($table->ordering)) {
                $db    = Factory::getContainer()->get(DatabaseInterface::class);
                $query = $db->createQuery();
                $query->select('MAX(' . $db->quoteName('ordering') . ')')->from($db->quoteName('#__bsms_mediafiles'));
                $db->setQuery($query);
                $max = $db->loadResult();

                $table->ordering = $max + 1;
            }
        } else {
            // Set the values for existing records
            $table->modified    = $date->toSql();
            $table->modified_by = $user->id;
        }
    }

    /**
     * Auto-populate the model state
     *
     * @return  void
     *
     * @throws  \Exception
     * @since   9.0.0
     */
    protected function populateState(): void
    {
        $app   = Factory::getApplication('administrator');
        $input = $app->getInput();

        // Load the Admin settings
        $admin    = Cwmparams::getAdmin();
        $registry = new Registry();
        $registry->loadString($admin->params);
        $this->setState('administrator', $registry);

        $pk = $input->get('id', null, 'INTEGER');
        $this->setState('mediafile.id', $pk);

        $server_id = $app->getUserState('com_proclaim.edit.mediafile.server_id');
        $this->setState('mediafile.server_id', $server_id);

        $study_id = $app->getUserState('com_proclaim.edit.mediafile.study_id');
        $this->setState('mediafile.study_id', $study_id);

        $createdate = $app->getUserState('com_proclaim.edit.mediafile.createdate');
        $this->setState('mediafile.createdate', $createdate);
    }

    /**
     * A protected method to get a set of ordering conditions.
     *
     * @param   object  $table  A record object.
     *
     * @return    array    An array of conditions to add to ordering queries.
     *
     * @since    1.6
     */
    protected function getReorderConditions($table): array
    {
        $db          = Factory::getContainer()->get(DatabaseInterface::class);
        $condition   = [];
        $condition[] = $db->quoteName('study_id') . ' = ' . (int)$table->study_id;

        return $condition;
    }
}
