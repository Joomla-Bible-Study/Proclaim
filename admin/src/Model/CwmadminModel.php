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

use CWM\Component\Proclaim\Administrator\Helper\Cwmalias;
use CWM\Component\Proclaim\Administrator\Helper\CwmDebug;
use CWM\Component\Proclaim\Administrator\Helper\Cwmparams;
use CWM\Component\Proclaim\Administrator\Helper\CwmyoutubeFileCache;
use CWM\Component\Proclaim\Administrator\Table\CwmadminTable;
use CWM\Component\Proclaim\Site\Helper\Cwmmedia;
use CWM\Library\Scripture\Helper\ScriptureParamsHelper;
use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\Form\Form;
use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\Model\AdminModel;
use Joomla\CMS\Schema\ChangeSet;
use Joomla\CMS\Session\Session;
use Joomla\CMS\Table\Extension as ExtensionTable;
use Joomla\CMS\Table\Table;
use Joomla\CMS\Versioning\VersionableModelTrait;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;
use Joomla\Registry\Registry;

/**
 * Admin administrator model class
 *
 * @package  Proclaim.Admin
 * @since    7.0.0
 */
class CwmadminModel extends AdminModel
{
    use VersionableModelTrait;

    /**
     * The type alias for this content type (for example, 'com_content.article').
     *
     * @var    string
     * @since  3.2
     */
    public $typeAlias = 'com_proclaim.cwmadmin';
    /**
     * @var        string    The prefix to use with controller messages.
     * @since    1.6
     */
    protected $text_prefix = 'com_proclaim';
    /**
     * The context used for the associations table
     *
     * @var    string
     * @since  3.4.4
     */
    protected $associationsContext = 'com_proclaim.item';

    /**
     * Name of the form
     *
     * @var string
     * @since  4.0.0
     */
    protected string $formName = 'cwmcpanel';

    /**
     * @var null
     * @since 7.0
     */
    protected mixed $changeSet = null;

    /**
     * Gets the form from the XML file.
     *
     * @param   array  $data      Data for the form.
     * @param   bool   $loadData  True if the form is to load its own data (default case), false if not.
     *
     * @return  mixed  A JForm object on success, false on failure
     *
     * @throws \Exception
     * @since 7.0
     */
    public function getForm($data = [], $loadData = true): mixed
    {
        // No eager getItem() — loadFormData() handles it and AdminModel caches the result.
        // Get the form.
        $form = $this->loadForm('com_proclaim.admin', 'admin', ['control' => 'jform', 'load_data' => $loadData]);

        if ($form === null) {
            return false;
        }

        return $form;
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
    public function getTable($name = 'Cwmadmin', $prefix = '', $options = []): Table
    {
        return parent::getTable($name, $prefix, $options);
    }

    /**
     * Method to save the form data.
     *
     * @param   array  $data  The form data.
     *
     * @return    bool    True on success.
     *
     * @since    1.6
     */
    /**
     * Scripture param keys that belong to the plugin, not the component.
     * These are stripped from component params on save and written to plugin params.
     *
     * Note: gdpr_mode is NOT in this list — it's shared. Proclaim keeps its own
     * copy for analytics/privacy, and also syncs it to the plugin for scripture.
     *
     * @var  string[]
     * @since  10.3.0
     */
    private const SCRIPTURE_KEYS = [
        'provider_getbible',
        'provider_api_bible',
        'api_bible_api_key',
        'scripture_cache_days',
        'default_bible_version',
    ];

    /**
     * Keys that are synced to the plugin but also kept in component params.
     *
     * @var  string[]
     * @since  10.3.0
     */
    private const SHARED_KEYS = [
        'gdpr_mode',
    ];

    /**
     * The single `#__bsms_admin` row the component's settings live in.
     *
     * @var  int
     * @since  10.7.1
     */
    private const SETTINGS_ROW_ID = 1;

    /**
     * Params the Settings form never prints: a blank submission keeps the
     * stored value, and the `<name>_clear` tick empties it.
     *
     * @var  string[]
     * @since  __DEPLOY_VERSION__
     */
    public const MASKED_KEYS = [
        'ai_api_key',
        'api_bible_api_key',
    ];

    /**
     * Validate the form, carrying each masked key's Clear tick across.
     *
     * `Form::filter()` returns only the fields the form defines, and the tick
     * is not one, so without this it never reaches `save()`.
     *
     * @param   Form         $form   The form to validate against.
     * @param   array        $data   The data to validate.
     * @param   string|null  $group  The name of the field group to validate.
     *
     * @return  array|bool  Array of filtered data if valid, false otherwise.
     *
     * @since   __DEPLOY_VERSION__
     */
    public function validate($form, $data, $group = null): bool|array
    {
        $validated = parent::validate($form, $data, $group);

        if (!\is_array($validated)) {
            return $validated;
        }

        return self::carryClearMarkers((array) $data, $validated);
    }

    /**
     * Copy each masked key's ticked Clear marker from the raw submission into
     * the validated data.
     *
     * @param   array  $raw        The submission before filtering.
     * @param   array  $validated  The filtered submission.
     *
     * @return  array  The filtered submission with the ticked markers, as `'1'`.
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function carryClearMarkers(array $raw, array $validated): array
    {
        foreach (self::MASKED_KEYS as $key) {
            $marker = $key . CwmserverModel::SECRET_CLEAR_SUFFIX;

            if (!empty($raw['params'][$marker])) {
                $validated['params']           = (array) ($validated['params'] ?? []);
                $validated['params'][$marker]  = '1';
            }
        }

        return $validated;
    }

    /**
     * Remove the Clear markers from the submitted params.
     *
     * @param   array  $params  Submitted params (modified in place).
     *
     * @return  string[]  The masked keys whose Clear tick was set.
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function takeClearMarkers(array &$params): array
    {
        $clear = [];

        foreach (self::MASKED_KEYS as $key) {
            $marker = $key . CwmserverModel::SECRET_CLEAR_SUFFIX;

            if (!empty($params[$marker])) {
                $clear[] = $key;
            }

            unset($params[$marker]);
        }

        return $clear;
    }

    /**
     * The value a masked key takes on save.
     *
     * A typed value replaces the stored one. A blank keeps the stored value,
     * unless the Clear tick was set, which empties it.
     *
     * @param   mixed  $submitted  The submitted value; null when not submitted.
     * @param   mixed  $stored     The stored value.
     * @param   bool   $clear      Whether the Clear tick was set.
     *
     * @return  string
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function resolveMaskedValue(mixed $submitted, mixed $stored, bool $clear): string
    {
        $submitted = trim((string) $submitted);

        if ($submitted !== '') {
            return $submitted;
        }

        return $clear ? '' : (string) $stored;
    }

    /**
     * The stored AI key a blank submission may keep.
     *
     * A key belongs to the provider it was saved with, so a submission that
     * switches provider keeps none. One that posts no provider, as Simple
     * Mode does, keeps it.
     *
     * @param   array          $submitted  The submitted params.
     * @param   Registry|null  $stored     The stored params, or null when there are none.
     *
     * @return  string
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function storedAiKeyFor(array $submitted, ?Registry $stored): string
    {
        if ($stored === null) {
            return '';
        }

        $provider = (string) ($submitted['ai_provider'] ?? '');

        if ($provider !== '' && $provider !== (string) $stored->get('ai_provider', 'claude')) {
            return '';
        }

        return (string) $stored->get('ai_api_key', '');
    }

    /**
     * Save the settings, sending the scripture keys to the plugin's params.
     *
     * A masked key submitted blank keeps its stored value; its Clear tick
     * empties it. The ticks themselves are never stored.
     *
     * @param   array  $data  The form data.
     *
     * @return  bool  True on success.
     *
     * @since   1.6
     */
    public function save($data): bool
    {
        $submitted = (array) ($data['params'] ?? []);
        $clear     = self::takeClearMarkers($submitted);

        $data['params'] = $submitted;

        $params = new Registry();
        $params->loadArray($this->paramsToStore($data));
        $params->set(
            'ai_api_key',
            self::resolveMaskedValue(
                $submitted['ai_api_key'] ?? null,
                self::storedAiKeyFor($submitted, $this->storedParams($data)),
                \in_array('ai_api_key', $clear, true)
            )
        );

        // Intercept scripture settings and redirect them to the plugin params
        $this->saveScriptureParams($params, $clear);

        // Load the image, then turn it into an array because Joomla's mediafield
        // attaches metadata to the end. Then grab the URL from the array and save it.
        $image = HTMLHelper::cleanImageURL($params->get('media_image'));
        $params->set('media_image', $image->url);
        $image = HTMLHelper::cleanImageURL($params->get('default_study_image'));
        $params->set('default_study_image', $image->url);
        $image = HTMLHelper::cleanImageURL($params->get('default_showHide_image'));
        $params->set('default_showHide_image', $image->url);
        $image = HTMLHelper::cleanImageURL($params->get('default_download_image'));
        $params->set('default_download_image', $image->url);
        $image = HTMLHelper::cleanImageURL($params->get('default_teacher_image'));
        $params->set('default_teacher_image', $image->url);
        $image = HTMLHelper::cleanImageURL($params->get('default_series_image'));
        $params->set('default_series_image', $image->url);
        $image = HTMLHelper::cleanImageURL($params->get('default_main_image'));
        $params->set('default_main_image', $image->url);

        $data['params'] = $params->toArray();

        return parent::save($data);
    }

    /**
     * The params to persist: everything submitted, plus the stored keys the
     * form does not define.
     *
     * A save re-serialises the whole `#__bsms_admin.params` column, so a key
     * the form never renders is lost unless it is carried across. `health_quiet`
     * -- the map of dismissed System Health findings that HealthQuietStore
     * writes -- is one of those, and a dismissal has to outlive a settings save.
     *
     * The form is the authority on what a submission can express. A key it
     * defines comes from the submission alone, so emptying a `multiple` field,
     * which posts no key at all, still clears it.
     *
     * @param   array  $data  The form data.
     *
     * @return  array  The params array to store.
     *
     * @since   10.7.1
     */
    private function paramsToStore(array $data): array
    {
        $submitted = (array) ($data['params'] ?? []);
        $stored    = $this->storedParams($data);

        if ($stored === null) {
            return $submitted;
        }

        // The form the controller already validated this submission against,
        // not a new one: loadForm() caches by a signature that deliberately
        // excludes load_data, and FormController::save() calls getForm() before
        // it calls save(). That matters -- a plugin that adds or removes a
        // field in onContentPrepareForm changed what the submission could
        // express, and this has to judge it by the same form.
        $form = $this->getForm([], false);

        // Without the form there is no way to tell a key nobody edited from one
        // the user cleared, and carrying everything across would make the
        // clearable fields unclearable. Prefer the old behaviour to that.
        if (!$form instanceof Form) {
            return $submitted;
        }

        return self::mergeStoredParams(
            $stored->toArray(),
            $submitted,
            self::formParamNames($form)
        );
    }

    /**
     * The params currently stored in the settings row.
     *
     * @param   array  $data  The form data.
     *
     * @return  Registry|null  Null when the row cannot be loaded.
     *
     * @since   __DEPLOY_VERSION__
     */
    private function storedParams(array $data): ?Registry
    {
        // A fresh Table instance -- getTable() calls _createTable() every time --
        // so reading here cannot disturb the one parent::save() binds and stores.
        $table = $this->getTable();

        if (!$table->load(self::settingsRowId($data))) {
            return null;
        }

        return new Registry($table->params);
    }

    /**
     * The row the settings live in.
     *
     * ⚠️ The edit form posts an empty `id`, so the submitted value cannot be
     * relied on. `#__bsms_admin` holds one row and the rest of the component
     * addresses it by number -- `Cwmparams::getAdmin()`, `HealthQuietStore`
     * and the dashboard's notice toggle all read and write `id = 1`.
     *
     * @param   array  $data  The form data.
     *
     * @return  int
     *
     * @since   10.7.1
     */
    private static function settingsRowId(array $data): int
    {
        return (int) ($data['id'] ?? 0) ?: self::SETTINGS_ROW_ID;
    }

    /**
     * The bare param names the settings form defines.
     *
     * ⚠️ `Form::getGroup()` keys its return by the field *id* (`jform_params_x`),
     * not by name, so the keys are not usable here -- read `fieldname` off each
     * field instead.
     *
     * @param   Form  $form  The settings form.
     *
     * @return  string[]  Bare field names, e.g. `simple_mode`.
     *
     * @since   10.7.1
     */
    private static function formParamNames(Form $form): array
    {
        $names = [];

        foreach ($form->getGroup('params') as $field) {
            $names[] = $field->fieldname;
        }

        return $names;
    }

    /**
     * Submitted params laid over the stored ones, minus every stored key the
     * form defines.
     *
     * @param   array     $stored     Params currently in the column.
     * @param   array     $submitted  Params from the form.
     * @param   string[]  $formNames  Bare names the form defines.
     *
     * @return  array
     *
     * @since   10.7.1
     */
    private static function mergeStoredParams(array $stored, array $submitted, array $formNames): array
    {
        // array_replace, not array_merge: merge renumbers numeric-string keys
        // instead of overwriting them.
        return array_replace(array_diff_key($stored, array_flip($formNames)), $submitted);
    }

    /**
     * Extract scripture-related params and save them to the plugin's row.
     *
     * Also strips them from the component Registry so they don't get
     * persisted in `#__bsms_admin.params`.
     *
     * A masked key submitted blank keeps the plugin's stored value; its Clear
     * tick empties it.
     *
     * @param   Registry  $params  Component params (modified in place)
     * @param   string[]  $clear   Masked keys whose Clear tick was set.
     *
     * @return  void
     *
     * @since  10.3.0
     */
    private function saveScriptureParams(Registry $params, array $clear = []): void
    {
        try {
            $pluginParams = ScriptureParamsHelper::getParams();
            $changed      = self::applyScriptureParams($params, $pluginParams, $clear);

            // Shared keys: sync to plugin but keep in component params
            foreach (self::SHARED_KEYS as $key) {
                $value = $params->get($key);

                if ($value === null) {
                    continue;
                }

                $pluginParams->set($key, $value);
                // Do NOT remove — Proclaim needs its own copy
                $changed = true;
            }

            if ($changed) {
                ScriptureParamsHelper::save($pluginParams);
            }
        } catch (\Exception $e) {
            // Plugin may not be installed — silently skip
        }
    }

    /**
     * Move the scripture-only keys from the component params to the plugin's.
     *
     * A masked key submitted blank keeps the plugin's stored value; its Clear
     * tick empties it.
     *
     * @param   Registry  $params        Component params (modified in place).
     * @param   Registry  $pluginParams  The scripture plugin's params (modified in place).
     * @param   string[]  $clear         Masked keys whose Clear tick was set.
     *
     * @return  bool  Whether any plugin param was set.
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function applyScriptureParams(Registry $params, Registry $pluginParams, array $clear = []): bool
    {
        $changed = false;

        foreach (self::SCRIPTURE_KEYS as $key) {
            // ⚠️ Registry::get() reports a stored '' as null, so a blank masked
            // key is found with exists() instead.
            $value     = $params->get($key);
            $masked    = \in_array($key, self::MASKED_KEYS, true);
            $cleared   = \in_array($key, $clear, true);
            $pluginKey = match ($key) {
                'scripture_cache_days'  => 'cache_days',
                'default_bible_version' => 'default_version',
                default                 => $key,
            };

            if ($masked) {
                if (!$params->exists($key) && !$cleared) {
                    continue;
                }

                $value = self::resolveMaskedValue($value, $pluginParams->get($pluginKey, ''), $cleared);
            } elseif ($value === null) {
                continue;
            }

            $pluginParams->set($pluginKey, $value);
            $params->remove($key);
            $changed = true;
        }

        return $changed;
    }

    /**
     * Fixes database problems
     *
     * @return bool
     *
     * @throws \Exception
     * @since 7.0
     */
    public function fix(): bool
    {
        if (!$changeSet = $this->getItems()) {
            return false;
        }

        $changeSet->fix();
        $this->fixSchemaVersion($changeSet);
        $this->fixUpdateVersion();
        /** @var CwminstallModel $installer */
        $installer = Factory::getApplication()->bootComponent('com_proclaim')
            ->getMVCFactory()->createModel('Cwminstall', 'Administrator');
        $installer->fixMenus();
        $installer->fixemptyaccess();
        $installer->fixemptylanguage();
        $this->fixDefaultTextFilters();

        // The ChangeSet knows only the update SQL, and the unique alias index is
        // added from PHP, so Fix would never restore it by itself.
        try {
            Cwmalias::reportRenames($this->getDatabase(), Cwmalias::ensureAllUniqueAliases($this->getDatabase()));
        } catch (\RuntimeException $e) {
            Factory::getApplication()->enqueueMessage($e->getMessage(), 'warning');
        }

        return true;
    }

    /**
     * Gets the ChangeSet object
     *
     * @return ChangeSet|bool|null JSchema  ChangeSet
     *
     * @throws \Exception
     * @since 7.0
     */
    public function getItems(): ChangeSet|bool|null
    {
        $folder = JPATH_ADMINISTRATOR . '/components/com_proclaim/sql/updates/';

        if ($this->changeSet !== null) {
            return $this->changeSet;
        }

        try {
            $this->changeSet = ChangeSet::getInstance(Factory::getContainer()->get(DatabaseInterface::class), $folder);
        } catch (\RuntimeException $e) {
            Factory::getApplication()->enqueueMessage($e->getMessage(), 'warning');

            return false;
        }

        return $this->changeSet;
    }

    /**
     * Fix a schema version if wrong.
     *
     * @param   ChangeSet  $changeSet  Schema change set.
     *
     * @return   mixed  string schema version of success, false if fail
     *
     * @throws \Exception
     * @since 7.0
     */
    public function fixSchemaVersion(ChangeSet $changeSet): mixed
    {
        // Get a correct schema version -- last file in array.
        $schema          = $changeSet->getSchema();
        $extensionresult = $this->getExtentionId();

        if ($schema === $this->getSchemaVersion()) {
            return $schema;
        }

        // Delete old row
        $db    = Factory::getContainer()->get(DatabaseInterface::class);
        $query = $db->createQuery()
            ->delete($db->quoteName('#__schemas'))
            ->where($db->quoteName('extension_id') . ' = ' . $db->q($extensionresult));
        $db->setQuery($query);
        $db->execute();

        // Add new row
        $query->clear()
            ->insert($db->quoteName('#__schemas'))
            ->columns($db->quoteName('extension_id') . ',' . $db->quoteName('version_id'))
            ->values($db->quote($extensionresult) . ', ' . $db->quote($schema));
        $db->setQuery($query);

        try {
            $db->execute();
        } catch (\Exception $e) {
            return false;
        }

        return $schema;
    }

    /**
     * To retrieve component extension_id
     *
     * @return string extension_id
     *
     * @throws \Exception
     * @since 7.1.0
     */
    public function getExtentionId(): string
    {
        $db    = Factory::getContainer()->get(DatabaseInterface::class);
        $query = $db->createQuery();
        $query->select($db->quoteName('extension_id'))->from($db->quoteName('#__extensions'))
            ->where($db->quoteName('element') . ' = ' . $db->q('com_proclaim'));
        $db->setQuery($query);
        $result = $db->loadResult();

        if (!$result) {
            throw new \RuntimeException('Database error - getExtentionId');
        }

        return $result;
    }

    /**
     * Get a version from #__schemas table
     *
     * @return  mixed  the return value from the query, or null if the query fails
     *
     * @throws \Exception
     * @since 7.0
     */
    public function getSchemaVersion(): mixed
    {
        $db              = Factory::getContainer()->get(DatabaseInterface::class);
        $query           = $db->createQuery();
        $extensionresult = $this->getExtentionId();
        $query->select($db->quoteName('version_id'))->from($db->quoteName('#__schemas'))
            ->where($db->quoteName('extension_id') . ' = ' . $db->q($extensionresult));
        $db->setQuery($query);

        return $db->loadResult();
    }

    /**
     * Fix a Joomla version in #__extensions table if wrong (doesn't equal JVersion short version)
     *
     * @return   mixed  string update version if success, false if fail
     *
     * @throws \Exception
     * @since 7.0
     */
    public function fixUpdateVersion(): mixed
    {
        $db    = Factory::getContainer()->get(DatabaseInterface::class);
        $table = new ExtensionTable($db);
        $table->load($this->getExtentionId());
        $cache         = new Registry($table->manifest_cache);
        $updateVersion = $cache->get('version');

        if ($updateVersion === $this->getCompVersion()) {
            return $updateVersion;
        }

        $cache->set('version', $this->getCompVersion());
        $table->manifest_cache = $cache->toString();

        if ($table->store()) {
            return $this->getCompVersion();
        }

        return false;
    }

    /**
     * To retrieve component version
     *
     * @return string Version of component
     *
     * @since 1.7.3
     */
    public function getCompVersion(): string
    {
        $version  = '';
        $file     = JPATH_ADMINISTRATOR . '/components/com_proclaim/proclaim.xml';
        $xml      = simplexml_load_string(file_get_contents($file));

        if ($xml) {
            $version = (string)$xml->version;
        }

        return $version;
    }

    /**
     * Check if com_proclaim parameters are blank. If so, populate with com_content text filters.
     *
     * @return  mixed  bool true if params are updated, null otherwise
     *
     * @since 7.0
     */
    public function fixDefaultTextFilters(): mixed
    {
        $db    = Factory::getContainer()->get(DatabaseInterface::class);
        $table = new ExtensionTable($db);
        $table->load($table->find(['name' => 'com_proclaim']));

        // Check for empty $config and non-empty content filters
        if (!$table->params) {
            // Get filters from com_content and store if you find them
            $contentParams = ComponentHelper::getParams('com_proclaim');

            if ($contentParams->get('filters')) {
                $newParams = new Registry();
                $newParams->set('filters', $contentParams->get('filters'));
                $table->params = (string)$newParams;
                $table->store();

                return true;
            }
        }

        return false;
    }

    /**
     * Get Pagination state but is hard coded to be true right now.
     *
     * @return bool
     *
     * @since 7.0
     */
    public function getPagination(): bool
    {
        return true;
    }

    /**
     * Get current version from #__extensions table
     *
     * @return  mixed   version if successful, false if fail
     *
     * @throws \Exception
     * @since 7.0
     */
    public function getUpdateVersion(): mixed
    {
        $db    = Factory::getContainer()->get(DatabaseInterface::class);
        $table = new ExtensionTable($db);
        $table->load($this->getExtentionId());

        return (new Registry($table->manifest_cache))->get('version');
    }

    /**
     * Check if com_proclaim parameters are blank.
     *
     * @return  Registry  default text filters (if any)
     *
     * @throws \Exception
     * @since 7.0
     */
    public function getDefaultTextFilters(): Registry
    {
        return Cwmparams::getAdmin()->params;
    }

    /**
     * Check for SermonSpeaker and PreachIt
     *
     * @return mixed The return value or null if the query failed.
     *
     * @since 7.0
     */
    public function getSSorPI(): mixed
    {
        $db    = Factory::getContainer()->get(DatabaseInterface::class);
        $query = $db->createQuery()
            ->select($db->quoteName(['extension_id', 'name', 'element']))
            ->from($db->quoteName('#__extensions'))
            ->whereIn($db->quoteName('element'), ['com_sermonspeaker', 'com_preachit']);
        $db->setQuery($query);

        return $db->loadObjectList();
    }

    /**
     * Change Player based off MimeType or Extension of File Name
     *
     * @return string
     *
     * @throws \Exception
     * @since 9.0.12
     */
    public function playerByMediaType(): string
    {
        // Check for request forgeries.
        if (!Session::checkToken()) {
            throw new \Exception(Text::_('JINVALID_TOKEN'));
        }

        $db   = Factory::getContainer()->get(DatabaseInterface::class);
        $msg  = Text::_('JBS_CMN_OPERATION_SUCCESSFUL');
        $post = Factory::getApplication()->getInput()->post->get('jform', [], 'array');
        $reg  = new Registry();
        $reg->loadArray($post['params']);
        $from    = $reg->get('mtFrom', 'x');
        $to      = $reg->get('mtTo', 'x');
        $account = 0;
        $count   = 0;

        $MediaHelper = new Cwmmedia();
        $mimetypes   = $MediaHelper->getMimetypes();

        if ($from !== 'x') {
            $key = array_search($from, $mimetypes);
        } else {
            return 'No Selection Made';
        }

        $query = $db->createQuery();
        $query->select($db->quoteName(['id', 'params']))
            ->from($db->quoteName('#__bsms_mediafiles'))
            ->where($db->quoteName('published') . ' = ' . $db->q('1'));
        $db->setQuery($query);

        foreach ($db->loadObjectList() as $media) {
            $count++;
            $search = false;
            $from   = '';
            $reg    = new Registry();
            $reg->loadString($media->params);
            $filename  = $reg->get('filename', '');
            $mediaCode = $reg->get('mediacode');

            $extension = substr($filename, strrpos($filename, '.') + 1);

            if ($from === 'http' && str_contains($filename, 'http')) {
                $reg->set('mime_type', ' ');
                $from   = 'http';
                $search = true;
            }

            if (!empty($mediaCode) && $from === 'mediacode') {
                $reg->set('mime_type', ' ');
                $from   = 'mediacode';
                $search = true;
            }

            if (str_contains($key, $extension) || $reg->get('mime_type', 0) == $from) {
                $reg->set('mime_type', $from);
                $from   = 'Extenstion';
                $search = true;
            }

            if ($search && !empty($from)) {
                $account++;

                CwmDebug::log(
                    'MIME from=' . $from . ' mime=' . $reg->get('mime_type', '') . ' file=' . $filename,
                    'mime'
                );

                $reg->set('player', $to);

                $query = $db->createQuery();
                $query->update($db->quoteName('#__bsms_mediafiles'))
                    ->set($db->quoteName('params') . ' = ' . $db->q($reg->toString()))
                    ->where($db->quoteName('id') . ' = ' . (int)$media->id);
                $db->setQuery($query);

                if (!$db->execute()) {
                    return Text::_('JBS_ADM_ERROR_OCCURED');
                }
            }
        }

        return $msg . ' ' . $account;
    }

    /**
     * Bulk-change the player used by all media files currently set to $from.
     *
     * Uses a single batch UPDATE ... REPLACE() rather than a per-row PHP loop.
     * Live params data always stores 'player' as a quoted JSON string value
     * (verified against j5-dev: all Server addons write it via Registry::set()
     * with a string), so the LIKE/REPLACE substring match is equivalent to the
     * legacy loose-compare ($reg->get('player', 0) == $from) it replaces.
     *
     * @param   string  $from  The player value to match.
     * @param   string  $to    The player value to change matching rows to.
     *
     * @return  int  Number of rows updated.
     *
     * @since 10.5.6
     */
    public function changePlayer(string $from, string $to): int
    {
        $db = $this->getDatabase();

        $query = $db->createQuery()
            ->update($db->quoteName('#__bsms_mediafiles'))
            ->set($db->quoteName('params') . ' = REPLACE(' . $db->quoteName('params') . ', '
                . $db->quote('"player":"' . $from . '"') . ', '
                . $db->quote('"player":"' . $to . '"') . ')')
            ->where($db->quoteName('params') . ' LIKE ' . $db->quote('%"player":"' . $from . '"%'));

        $db->setQuery($query);
        $db->execute();

        return $db->getAffectedRows();
    }

    /**
     * Bulk-change the popup setting used by all media files currently set to $from.
     *
     * Value '100' is a legacy alias: as a "from" it also matches rows still
     * storing the old '0' popup value, and as a "to" it maps to an empty
     * string. The from/to normalization is resolved once up front (matching
     * the batch pattern), not re-evaluated per row.
     *
     * @param   string  $from  The popup value to match ('100' also matches '0').
     * @param   string  $to    The popup value to change matching rows to ('100' maps to '').
     *
     * @return  int  Number of rows updated.
     *
     * @since 10.5.6
     */
    public function changePopup(string $from, string $to): int
    {
        $db = $this->getDatabase();

        $searchFrom  = $from;
        $searchFrom2 = null;

        if ($from === '100') {
            $searchFrom  = '0';
            $searchFrom2 = '100';
        }

        $replaceTo = $to === '100' ? '' : $to;

        $query = $db->createQuery()
            ->update($db->quoteName('#__bsms_mediafiles'))
            ->set($db->quoteName('params') . ' = REPLACE(' . $db->quoteName('params') . ', '
                . $db->quote('"popup":"' . $searchFrom . '"') . ', '
                . $db->quote('"popup":"' . $replaceTo . '"') . ')')
            ->where($db->quoteName('params') . ' LIKE ' . $db->quote('%"popup":"' . $searchFrom . '"%'));

        $db->setQuery($query);
        $db->execute();
        $count = $db->getAffectedRows();

        if ($searchFrom2 !== null) {
            $query = $db->createQuery()
                ->update($db->quoteName('#__bsms_mediafiles'))
                ->set($db->quoteName('params') . ' = REPLACE(' . $db->quoteName('params') . ', '
                    . $db->quote('"popup":"' . $searchFrom2 . '"') . ', '
                    . $db->quote('"popup":"' . $replaceTo . '"') . ')')
                ->where($db->quoteName('params') . ' LIKE ' . $db->quote('%"popup":"' . $searchFrom2 . '"%'));

            $db->setQuery($query);
            $db->execute();
            $count += $db->getAffectedRows();
        }

        return $count;
    }

    /**
     * Determine which media_* params key(s) identify the matching rows for a
     * mediaimages() bulk update, based on $decoded->media_use_button_icon.
     *
     * Pure decision logic (no DB access), split out so it can be unit tested
     * without a database. Returns null for an unrecognized mode.
     *
     * @param   object  $decoded  Decoded 'mediaimage' JSON payload from the request.
     *
     * @return  array{keys: string[], values: array<int, mixed>}|null
     *
     * @since 10.5.6
     */
    private static function resolveMediaImageMatcher(object $decoded): ?array
    {
        return match ((int) $decoded->media_use_button_icon) {
            1       => ['keys' => ['media_button_type', 'media_button_text'], 'values' => [$decoded->media_button_type, $decoded->media_button_text]],
            2       => ['keys' => ['media_button_type', 'media_icon_type'], 'values' => [$decoded->media_button_type, $decoded->media_icon_type]],
            3       => ['keys' => ['media_icon_type'], 'values' => [$decoded->media_icon_type]],
            0       => ['keys' => ['media_image'], 'values' => [$decoded->media_image]],
            default => null,
        };
    }

    /**
     * Bulk-update the button/icon/image display params of all media files
     * matching the mode described by $decoded (see resolveMediaImageMatcher()).
     *
     * Replaces mediaimages()'s four near-identical switch-case blocks (one
     * per media_use_button_icon mode) with a single parameterized loop.
     *
     * @param   object  $decoded  Decoded 'mediaimage' JSON payload from the request.
     * @param   array   $post     The raw 'jform' POST array with the new display values.
     *
     * @return  array{added: int, error: int, errortext: string, matched: bool}
     *
     * @since 10.5.6
     */
    public function changeMediaImages(object $decoded, array $post): array
    {
        $matcher = self::resolveMediaImageMatcher($decoded);

        if ($matcher === null) {
            return ['added' => 0, 'error' => 0, 'errortext' => '', 'matched' => false];
        }

        $post['media_icon_type']   = $post['media_icon_type'] ?? 0;
        $post['media_button_type'] = $post['media_button_type'] ?? 0;

        $db    = $this->getDatabase();
        $query = $db->createQuery();
        $query->select($db->quoteName(['id', 'params']))
            ->from($db->quoteName('#__bsms_mediafiles'));
        $db->setQuery($query);
        $images = $db->loadObjectList();

        $added     = 0;
        $error     = 0;
        $errortext = '';

        foreach ($images as $media) {
            $reg = new Registry();
            $reg->loadString($media->params);

            $matches = true;

            foreach ($matcher['keys'] as $i => $key) {
                if ($reg->get($key) != $matcher['values'][$i]) {
                    $matches = false;

                    break;
                }
            }

            if (!$matches) {
                continue;
            }

            $reg->set('media_button_color', $post['media_button_color']);
            $reg->set('media_button_text', $post['media_button_text']);
            $reg->set('media_button_type', $post['media_button_type']);
            $reg->set('media_custom_icon', $post['media_custom_icon']);
            $reg->set('media_icon_type', $post['media_icon_type']);
            $reg->set('media_image', $post['media_image']);
            $reg->set('media_use_button_icon', $post['media_use_button_icon']);

            try {
                $paramsJson  = $reg->toString();
                $updateQuery = $db->createQuery();
                $updateQuery->update($db->quoteName('#__bsms_mediafiles'))
                    ->set($db->quoteName('params') . ' = :params')
                    ->where($db->quoteName('id') . ' = ' . (int) $media->id)
                    ->bind(':params', $paramsJson, ParameterType::STRING);
                $db->setQuery($updateQuery);
                $db->execute();
                $added += $db->getAffectedRows();
            } catch (\RuntimeException $e) {
                $errortext .= $e->getMessage() . '<br />';
                $error++;
            }
        }

        return ['added' => $added, 'error' => $error, 'errortext' => $errortext, 'matched' => true];
    }

    /**
     * Method to test whether a record can be deleted.
     *
     * @param   object  $record  A record object.
     *
     * @return  bool  True if allowed to delete the record. Defaults to the permission set in the component.
     *
     * @throws \Exception
     * @since   1.6
     */
    protected function canDelete($record): bool
    {
        if (empty($record->id) || $record->published !== -2) {
            return false;
        }

        return Factory::getApplication()->getIdentity()->authorise('core.delete');
    }

    /**
     * Method to test whether a record can have its state edited.
     *
     * @param   object  $record  A record object.
     *
     * @return  bool  True if allowed to change the state of the record. Defaults to the permission set in the component.
     *
     * @throws \Exception
     * @since   1.6
     */
    protected function canEditState($record): bool
    {
        // Check against the category.
        if (!empty($record->catid)) {
            return Factory::getApplication()->getIdentity()->authorise('core.edit.state');
        }

        // Default to component settings if category not known.
        return parent::canEditState($record);
    }

    /**
     * Method to auto-populate the model state.
     *
     * Note. Calling getState in this method will result in recursion.
     *
     * @param   ?string  $ordering   ?
     * @param   ?string  $direction  ?
     *
     * @return  void
     *
     * @throws \Exception
     * @since    1.7.2
     */
    protected function populateState(?string $ordering = null, ?string $direction = null): void
    {
        $app = Factory::getApplication();
        $this->setState('message', $app->getUserState('com_proclaim.message'));
        $this->setState('extension_message', $app->getUserState('com_proclaim.extension_message'));
        $app->setUserState('com_proclaim.message', '');
        $app->setUserState('com_proclaim.extension_message', '');
        parent::populateState();

        // Singleton settings page — always use id=1.
        // Use $this->state directly to avoid getState() re-triggering populateState().
        if (!$this->state->get($this->getName() . '.id')) {
            $this->setState($this->getName() . '.id', 1);
        }
    }

    /**
     * Prepare and sanitise the table data prior to saving.
     *
     * @param   CwmadminTable  $table  A Table object.
     *
     * @return   void
     *
     * @since    1.6
     */
    protected function prepareTable($table): void
    {
        // Reorder the articles within the category so the new article is first
        if (empty($table->id)) {
            $table->id = 1;
        }
    }

    /**
     * Load Form Date
     *
     * @return object
     *
     * @throws \Exception
     * @since 7.0
     */
    protected function loadFormData(): object
    {
        $data = Factory::getApplication()->getUserState('com_proclaim.edit.cwmadmin.data', []);

        if (empty($data)) {
            $data = $this->getItem();
        }

        // Inject scripture plugin params into the form so the Scripture tab
        // fields display the current plugin values (not stale component params).
        try {
            $pluginParams = ScriptureParamsHelper::getParams();
            // gdpr_mode is NOT injected — Proclaim keeps its own copy in component params
            $keyMap       = [
                'provider_getbible'  => 'provider_getbible',
                'provider_api_bible' => 'provider_api_bible',
                'api_bible_api_key'  => 'api_bible_api_key',
                'cache_days'         => 'scripture_cache_days',
                'default_version'    => 'default_bible_version',
            ];

            if (\is_object($data) && isset($data->params)) {
                $params = $data->params instanceof Registry
                    ? $data->params
                    : new Registry($data->params);

                foreach ($keyMap as $pluginKey => $formKey) {
                    $params->set($formKey, $pluginParams->get($pluginKey));
                }

                $data->params = $params;
            }
        } catch (\Exception $e) {
            // Plugin not installed — fields will show defaults
        }

        return $data;
    }

    /**
     * Custom clean the cache of com_proclaim and proclaim modules
     *
     * @param   string  $group      The cache group
     *
     * @return  void
     *
     * @since    1.6
     */
    protected function cleanCache($group = null): void
    {
        parent::cleanCache('com_proclaim');
        parent::cleanCache('mod_proclaim');
        parent::cleanCache('mod_proclaim_youtube');
        parent::cleanCache('mod_proclaim_podcast');

        // Also clear the YouTube module's file-based cache
        if (class_exists(CwmyoutubeFileCache::class)) {
            CwmyoutubeFileCache::clearVideoCache();
        }
    }
}
