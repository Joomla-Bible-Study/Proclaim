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
use CWM\Component\Proclaim\Administrator\Addons\Servers\Youtube\CWMAddonYoutube;
use CWM\Component\Proclaim\Administrator\Helper\CwmdurationHelper;
use CWM\Component\Proclaim\Administrator\Helper\CwmlocationHelper;
use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\MVC\Model\ListModel;
use Joomla\CMS\User\UserFactoryInterface;
use Joomla\Database\ParameterType;
use Joomla\Database\QueryInterface;
use Joomla\Registry\Registry;
use Joomla\Utilities\ArrayHelper;

/**
 * MediaFiles model class
 *
 * @package  Proclaim.Admin
 * @since    7.0.0
 */
class CwmmediafilesModel extends ListModel
{
    /**
     * Constructor.
     *
     * @param   array  $config  An optional associative array of configuration settings.
     *
     * @throws \Exception
     * @since 7.0
     */
    public function __construct($config = [])
    {
        if (empty($config['filter_fields'])) {
            $config['filter_fields'] = [
                'id', 'mediafile.id',
                'published', 'mediafile.published',
                'ordering', 'mediafile.ordering',
                'studytitle', 'study.studytitle',
                'createdate', 'mediafile.createdate',
                'language', 'mediafile.language',
                'access', 'mediafile.access', 'access_level',
                'language', 'mediafile.language',
                'published', 'mediafile.published',
            ];
        }

        parent::__construct($config);
    }

    /**
     * Manually joins items and returns and nested object array
     *
     * @return mixed  Array  Media files array
     *
     * @throws \Exception
     * @since 9.0.0
     */
    public function getItems(): array
    {
        // Get a storage key.
        $store = $this->getStoreId();

        // Try to load the data from internal storage.
        if (isset($this->cache[$store])) {
            return $this->cache[$store];
        }

        try {
            // This is to load the server model into the Media Files Variable.
            /** @var CwmserverModel $serverModel */
            $serverModel = Factory::getApplication()->bootComponent('com_proclaim')
                ->getMVCFactory()->createModel('Cwmserver', 'Administrator');

            $items = $this->_getList($this->_getListQuery(), $this->getStart(), $this->getState('list.limit'));

            if (empty($items)) {
                return [];
            }

            foreach ($items as $item) {
                if (empty($item->serverType)) {
                    $item->serverType = 'legacy';
                }

                $item->serverConfig = $serverModel->getConfig($item->serverType);

                // Convert all JSON strings to Arrays
                $registry = new Registry();
                $registry->loadString($item->params);
                $item->params = $registry;

                $registry2 = new Registry();
                $registry2->loadString($item->metadata);
                $item->metadata = $registry2;
            }

            $this->cache[$store] = $items;
        } catch (\RuntimeException $e) {
            Factory::getApplication()->enqueueMessage($e->getMessage(), 'error');

            return [];
        }

        return $this->cache[$store];
    }

    /**
     * Get Stored ID
     *
     * @param   string  $id  An identifier string to generate the store id.
     *
     * @return  string  A store id.
     *
     * @since 7.0
     */
    protected function getStoreId($id = ''): string
    {
        // Compile the store id.
        $id .= ':' . $this->getState('filter.search');
        $id .= ':' . serialize($this->getState('filter.access'));
        $id .= ':' . $this->getState('filter.published');
        $id .= ':' . $this->getState('filter.mediaYears');
        $id .= ':' . $this->getState('filter.restricted');
        $id .= ':' . serialize($this->getState('filter.study_id'));
        $id .= ':' . $this->getState('filter.language');

        return parent::getStoreId($id);
    }

    /**
     * Get Deletes
     *
     * @return array
     *
     * @since 7.0
     */
    public function getDeletes(): array
    {
        if (empty($this->deletes)) {
            $db    = $this->getDatabase();
            $query = $db->createQuery();
            $query->select($db->quoteName('allow_deletes'))
                ->from($db->quoteName('#__bsms_admin'))
                ->where($db->quoteName('id') . ' = 1');
            $this->deletes = $this->_getList($query);
        }

        return $this->deletes;
    }

    /**
     * Method to auto-populate the model state.
     *
     * This method should only be called once per instantiation and is designed
     * to be called on the first call to the getState() method unless the model
     * configuration flag to ignore the request is set.
     *
     * Note. Calling getState in this method will result in recursion.
     *
     * @param   string  $ordering   An optional ordering field.
     * @param   string  $direction  An optional direction (asc|desc).
     *
     * @return  void
     *
     * @throws  \Exception
     * @since   7.0
     */
    protected function populateState($ordering = 'mediafile.createdate', $direction = 'desc'): void
    {
        $app = Factory::getApplication();

        // Force a language
        $forcedLanguage = $app->getInput()->get('forcedLanguage', '', 'cmd');

        // Adjust the context to support modal layouts.
        if ($layout = $app->getInput()->get('layout')) {
            $this->context .= '.' . $layout;
        }

        // Adjust the context to support forced languages.
        if ($forcedLanguage) {
            $this->context .= '.' . $forcedLanguage;
        }

        // Load the parameters.
        $params = ComponentHelper::getParams('com_proclaim');
        $this->setState('params', $params);

        $access = $this->getUserStateFromRequest($this->context . '.filter.access', 'filter_access', '');
        $this->setState('filter.access', $access);

        $search = $this->getUserStateFromRequest($this->context . '.filter.search', 'filter_search', '');
        $this->setState('filter.search', $search);

        $published = $this->getUserStateFromRequest($this->context . '.filter.published', 'filter_published', '');
        $this->setState('filter.published', $published);

        $mediaYears = $this->getUserStateFromRequest($this->context . '.filter.mediaYears', 'filter_mediaYears', '');
        $this->setState('filter.mediaYears', $mediaYears);

        $language = $this->getUserStateFromRequest($this->context . '.filter.language', 'filter_language', '');
        $this->setState('filter.language', $language);

        $formSubmitted = $app->getInput()->post->get('form_submitted');

        // Gets the value of a user state variable and sets it in the session
        $this->getUserStateFromRequest($this->context . '.filter.access', 'filter_access', '');
        $this->getUserStateFromRequest($this->context . '.filter.author_id', 'filter_author_id', '');

        if ($formSubmitted) {
            $access = $app->getInput()->post->get('access');
            $this->setState('filter.access', $access);

            $authorId = $app->getInput()->post->get('author_id');
            $this->setState('filter.author_id', $authorId);
        }

        parent::populateState($ordering, $direction);

        if (!empty($forcedLanguage)) {
            $this->setState('filter.language', $forcedLanguage);
            $this->setState('filter.forcedLanguage', $forcedLanguage);
        }
    }

    /**
     * Build an SQL query to load the list data
     *
     * @return QueryInterface|string
     *
     * @throws \Exception
     * @since   7.0
     */
    protected function getListQuery(): QueryInterface|string
    {
        $db    = $this->getDatabase();
        $query = $db->createQuery();
        $user  = $this->getCurrentUser();

        $query->select(
            $this->getState(
                'list.select',
                $db->quoteName('mediafile') . '.*'
            )
        );

        $query->from($db->quoteName('#__bsms_mediafiles', 'mediafile'));

        // Join over the language
        $query->select($db->quoteName('l.title', 'language_title'));
        $query->join(
            'LEFT',
            $db->quoteName('#__languages', 'l') . ' ON ' . $db->quoteName('l.lang_code') . ' = ' . $db->quoteName('mediafile.language')
        );

        // Join over the studies. The access level comes along because a media
        // file inherits its visibility from its message, so the row cannot
        // explain why a visitor is refused without it — the media's own level
        // often reads Public while the message is what restricts.
        $query->select($db->quoteName('study.studytitle', 'studytitle'));
        $query->select($db->quoteName('study.access', 'study_access'));
        $query->join(
            'LEFT',
            $db->quoteName('#__bsms_studies', 'study') . ' ON ' . $db->quoteName('study.id') . ' = ' . $db->quoteName('mediafile.study_id')
        );

        // Join over the series, through the study. Only the restricted filter
        // reads it, but a media file inherits its visibility from the series as
        // well as the study, so a predicate that omits it would miss files
        // restricted only at that level.
        $query->select($db->quoteName('series.access', 'series_access'));
        $query->join(
            'LEFT',
            $db->quoteName('#__bsms_series', 'series') . ' ON '
            . $db->quoteName('series.id') . ' = ' . $db->quoteName('study.series_id')
        );

        // Join over servers
        $query->select($db->quoteName('server.type', 'serverType'));
        $query->select($db->quoteName('server.server_name', 'server_name'));
        $query->join(
            'LEFT',
            $db->quoteName('#__bsms_servers', 'server') . ' ON ' . $db->quoteName('server.id') . ' = ' . $db->quoteName('mediafile.server_id')
        );

        // Join over the asset groups.
        $query->select($db->quoteName('ag.title', 'access_level'));
        $query->join(
            'LEFT',
            $db->quoteName('#__viewlevels', 'ag') . ' ON ' . $db->quoteName('ag.id') . ' = ' . $db->quoteName('mediafile.access')
        );

        // Join over the users for the checked out user.
        $query->select($db->quoteName('uc.name', 'editor'))
            ->join(
                'LEFT',
                $db->quoteName('#__users', 'uc') . ' ON ' . $db->quoteName('uc.id') . ' = ' . $db->quoteName('mediafile.checked_out')
            );

        // Show only media a guest cannot already see.
        //
        // ⚠️ The set the protected-storage and restricted-media findings are
        // about. Their exact reachability test needs each file's resolved URL
        // and cannot be written in SQL, but the restriction half can — and when
        // the protected folder is being served, every restricted file is
        // reachable, so this is the list worth acting on. Without it a finding
        // that names a handful of files sends the administrator into thousands.
        if ((int) $this->getState('filter.restricted') === 1) {
            $guest  = Factory::getContainer()->get(UserFactoryInterface::class)->loadUserById(0);
            $levels = array_map('intval', $guest->getAuthorisedViewLevels() ?: [0]);
            $list   = implode(',', $levels) ?: '0';

            // One bracketed group: where() glues with AND and adds no brackets,
            // so a top-level OR would bind looser than every condition already
            // added. Written inline because WhereClauseContractTest reads the
            // argument at the call site.
            $query->where(
                '(' . $db->quoteName('mediafile.access') . ' NOT IN (' . $list . ')'
                . ' OR ' . $db->quoteName('study.access') . ' NOT IN (' . $list . ')'
                . ' OR ' . $db->quoteName('series.access') . ' NOT IN (' . $list . '))'
            );
        }

        // Filter by published state
        $published = $this->getState('filter.published');

        if (\is_array($published)) {
            $query->whereIn($db->quoteName('mediafile.published'), array_map('intval', $published));
        } elseif (is_numeric($published = (string) $published)) {
            $state = (int) $published;
            $query->where($db->quoteName('mediafile.published') . ' = :state')
                ->bind(':state', $state, ParameterType::INTEGER);
        } elseif ($published === '') {
            // By default, exclude trashed items (-2), show published (1), unpublished (0), and archived (2)
            $query->whereIn($db->quoteName('mediafile.published'), [0, 1, 2]);
        }

        // Filter by access level.
        $access = $this->getState('filter.access');

        if (is_numeric($access)) {
            $access = (int) $access;
            $query->where($db->quoteName('mediafile.access') . ' = :access')
                ->bind(':access', $access, ParameterType::INTEGER);
        } elseif (\is_array($access)) {
            $access = ArrayHelper::toInteger($access);
            $query->whereIn($db->quoteName('mediafile.access'), $access);
        }

        // Restrict non-admin users to their authorised view levels
        if (!$user->authorise('core.admin')) {
            $query->whereIn($db->quoteName('mediafile.access'), $user->getAuthorisedViewLevels());
        }

        // Restrict by parent study's location + access (multi-campus security)
        CwmlocationHelper::applySecurityFilter($query, 'study');

        // Filter by study (sermon) ID
        $studyId = $this->getState('filter.study_id');

        if (is_numeric($studyId)) {
            $query->where($db->quoteName('mediafile.study_id') . ' = ' . (int) $studyId);
        }

        // Filter by media years
        $mediaYears = $this->getState('filter.mediaYears');

        if (!empty($mediaYears)) {
            $query->where('YEAR(' . $db->quoteName('mediafile.createdate') . ') = ' . (int) $mediaYears);
        }

        // Filter by search in title.
        $search = $this->getState('filter.search');

        if (!empty($search)) {
            if (stripos($search, 'id:') === 0) {
                $search = (int) substr($search, 3);
                $query->where($db->quoteName('mediafile.id') . ' = :search')
                    ->bind(':search', $search, ParameterType::INTEGER);
            } else {
                $search = '%' . str_replace(' ', '%', trim($search)) . '%';
                $query->where(
                    '(' . $db->quoteName('study.studytitle') . ' LIKE :search1 OR ' . $db->quoteName('study.alias') . ' LIKE :search2)'
                )
                    ->bind([':search1', ':search2'], $search);
            }
        }

        // Filter on the language.
        if ($language = $this->getState('filter.language')) {
            $query->where($db->quoteName('mediafile.language') . ' = :language')
                ->bind(':language', $language);
        }

        // populateState() checks list.ordering against filter_fields, but a caller that builds
        // this model with ignore_request skips it, so check it again. A few names map to the
        // composite sort the grid needs; only an explicit DESC sorts descending.
        $orderCol  = (string) $this->state->get('list.ordering', 'mediafile.createdate');
        $orderDirn = strtoupper((string) $this->state->get('list.direction', 'DESC')) === 'DESC' ? 'DESC' : 'ASC';

        if ($orderCol !== 'study_id' && !\in_array($orderCol, $this->filter_fields, true)) {
            $orderCol = 'mediafile.createdate';
        }

        $query->order(match ($orderCol) {
            'study_id'           => $db->quoteName('mediafile.study_id') . ' ' . $orderDirn,
            'ordering'           => $db->quoteName('mediafile.study_id') . ', ' . $db->quoteName('mediafile.ordering') . ' ' . $orderDirn,
            'mediafile.ordering' => $db->quoteName('mediafile.study_id') . ' ' . $orderDirn . ', ' . $db->quoteName('mediafile.ordering') . ' ' . $orderDirn,
            'published'          => $db->quoteName('mediafile.published') . ' ' . $orderDirn,
            'id'                 => $db->quoteName('mediafile.id') . ' ' . $orderDirn,
            default              => $db->quoteName($orderCol) . ' ' . $orderDirn,
        });

        return $query;
    }

    /**
     * Give YouTube media files their duration from YouTube, where they have
     * none.
     *
     * Only files the user can see in this list and may edit are considered,
     * newest first and up to the limit; the rest wait for another run. Each
     * server's videos are read with its own key and quota, 50 to a request,
     * and only the three duration keys of a file are written.
     *
     * @param   int  $limit  The most files one run looks at.
     *
     * @return  array{filled: int, missing: int, noVideoId: int, noKey: int, unavailable: int, quotaStopped: bool, failed: bool, remaining: int}  Files given a duration; files that had none; files naming no video, on a server with no API key, or whose video YouTube gave no duration for; whether the quota ran out; whether a request to YouTube failed; files left for another run
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    public function fillMissingYoutubeDurations(int $limit = 500): array
    {
        $db    = $this->getDatabase();
        $user  = $this->getCurrentUser();
        $query = $db->createQuery()
            ->select($db->quoteName(['mediafile.id', 'mediafile.server_id', 'mediafile.access', 'mediafile.asset_id', 'mediafile.params']))
            ->from($db->quoteName('#__bsms_mediafiles', 'mediafile'))
            ->join('INNER', $db->quoteName('#__bsms_servers', 'server'), $db->quoteName('server.id') . ' = ' . $db->quoteName('mediafile.server_id'))
            ->join('LEFT', $db->quoteName('#__bsms_studies', 'study'), $db->quoteName('study.id') . ' = ' . $db->quoteName('mediafile.study_id'))
            ->where($db->quoteName('server.type') . ' = ' . $db->quote('youtube'))
            ->where($db->quoteName('mediafile.published') . ' <> -2')
            ->order($db->quoteName('mediafile.id') . ' DESC');

        // The list's own visibility rule.
        if (!$user->authorise('core.admin')) {
            $query->whereIn($db->quoteName('mediafile.access'), $user->getAuthorisedViewLevels());
        }

        CwmlocationHelper::applySecurityFilter($query, 'study');

        $missing = [];

        foreach ($db->setQuery($query)->loadObjectList() ?: [] as $row) {
            $params = new Registry($row->params);

            if (
                CwmdurationHelper::isMissing($params)
                && CwmdurationHelper::mayFill($user, (int) $row->access, (int) $row->id, (int) $row->asset_id)
            ) {
                $missing[] = ['id' => (int) $row->id, 'server' => (int) $row->server_id, 'filename' => (string) $params->get('filename', '')];
            }
        }

        $result = [
            'filled'       => 0,
            'missing'      => \count($missing),
            'noVideoId'    => 0,
            'noKey'        => 0,
            'unavailable'  => 0,
            'quotaStopped' => false,
            'failed'       => false,
            'remaining'    => max(0, \count($missing) - $limit),
        ];

        // Video id => the media files showing it, per server.
        $byServer = [];

        foreach (\array_slice($missing, 0, $limit) as $file) {
            $videoId = CWMAddonYoutube::extractMediaId($file['filename']);

            if ($videoId === null || preg_match('/^[A-Za-z0-9_-]{11}$/', $videoId) !== 1) {
                $result['noVideoId']++;

                continue;
            }

            $byServer[$file['server']][$videoId][] = $file['id'];
        }

        foreach ($byServer as $serverId => $videos) {
            // An all-digit id comes back from array_keys() as an int.
            $fetched = $this->fetchYoutubeDurations($serverId, array_map('strval', array_keys($videos)));

            foreach ($videos as $videoId => $mediaIds) {
                $videoId = (string) $videoId;

                if ($fetched['noKey']) {
                    $result['noKey'] += \count($mediaIds);
                } elseif (isset($fetched['durations'][$videoId])) {
                    $result['filled'] += \count(CwmdurationHelper::fill($db, $mediaIds, $fetched['durations'][$videoId]));
                } elseif (\in_array($videoId, $fetched['asked'], true)) {
                    $result['unavailable'] += \count($mediaIds);
                } else {
                    // Not reached: the quota ran out or the request failed.
                    $result['remaining'] += \count($mediaIds);
                }
            }

            $result['quotaStopped'] = $result['quotaStopped'] || $fetched['quotaStopped'];
            $result['failed']       = $result['failed'] || $fetched['failed'] > 0;
        }

        if ($result['filled'] > 0) {
            $this->cleanDurationCaches();
        }

        return $result;
    }

    /**
     * Clean the caches a duration shows through.
     *
     * Apart from fillMissingYoutubeDurations() so a test can leave a real
     * site's cache alone.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    protected function cleanDurationCaches(): void
    {
        CwmdurationHelper::cleanCache();
    }

    /**
     * The durations YouTube gives for one server's videos.
     *
     * Apart from fillMissingYoutubeDurations() so a test can answer it without
     * YouTube.
     *
     * @param   int       $serverId  The YouTube server.
     * @param   string[]  $videoIds  The video ids.
     *
     * @return  array{durations: array<string, int>, asked: string[], noKey: bool, quotaStopped: bool, failed: int}  As CWMAddonYoutube::fetchDurations() gives it
     *
     * @since   __DEPLOY_VERSION__
     */
    protected function fetchYoutubeDurations(int $serverId, array $videoIds): array
    {
        $addon = CWMAddon::getInstance('youtube');

        if (!$addon instanceof CWMAddonYoutube) {
            return ['durations' => [], 'asked' => [], 'noKey' => false, 'quotaStopped' => false, 'failed' => 0];
        }

        return $addon->fetchDurations($serverId, $videoIds);
    }
}
