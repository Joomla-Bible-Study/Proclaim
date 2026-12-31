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
use CWM\Component\Proclaim\Administrator\Helper\CwmformguardHelper;
use CWM\Component\Proclaim\Administrator\Helper\CwmlocationHelper;
use CWM\Component\Proclaim\Administrator\Model\Trait\CampusScopedModelTrait;
use CWM\Component\Proclaim\Administrator\Table\CwmserverTable;
use Joomla\CMS\Date\Date;
use Joomla\CMS\Factory;
use Joomla\CMS\Filter\InputFilter;
use Joomla\CMS\Form\Form;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\Model\AdminModel;
use Joomla\CMS\Table\Table;
use Joomla\Database\DatabaseInterface;
use Joomla\Filesystem\Path;
use Joomla\Registry\Registry;

/**
 * Server administrator model
 *
 * @package  Proclaim.Admin
 * @since    7.0.0
 */
class CwmserverModel extends AdminModel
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
        return 'server';
    }

    /**
     * The type alias for this content type (for example, 'com_content.article').
     *
     * @var    string
     * @since  3.2
     */
    public $typeAlias = 'com_proclaim.server';
    /**
     * The prefix to use with controller messages.
     *
     * @var    string
     * @since  1.6
     */
    protected $text_prefix = 'COM_PROCLAIM';

    /**
     * Allowed batch commands
     *
     * @var array
     * @since 10.0.0
     */
    protected $batch_commands = [
        'assetgroup_id' => 'batchAccess',
        'location'      => 'batchLocation',
    ];
    /**
     * Data
     *
     * @var object
     * @since   9.0.0
     */
    private object $data;

    /**
     * Reverse look up of id to server_type
     *
     * @param   int   $pk   ID to get
     * @param   bool  $ext  If coming from external
     *
     * @return string
     *
     * @since 9.0.0
     */
    public function getType(int $pk, bool $ext = false): string
    {
        return $this->getItem($pk, $ext)->type;
    }

    /**
     * Method to get a server item.
     *
     * @param   int   $pk   An optional id of the object to get
     * @param   bool  $ext  If coming from external
     *
     * @return false|object|\stdClass Server data object, false on failure
     *
     * @since 9.0.0
     */
    public function getItem($pk = null, bool $ext = false): mixed
    {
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

        if ($this->data) {
            // Convert media field to array
            $registry          = new Registry($this->data->media);
            $this->data->media = $registry->toArray();

            // Set the type from session if available or fall back on the db value
            $server_name             = $this->getState('cwmserver.server_name');
            $this->data->server_name = empty($server_name) ? $this->data->server_name : $server_name;

            $type = null;

            if (!$ext) {
                $type = $this->getState('cwmserver.type');
            }

            $this->data->type = empty($type) ? $this->data->type : $type;

            // Load server type configuration if available
            if ($this->data->type) {
                $this->data->addon = $this->getConfig($this->data->type);
            }
        }

        return $this->data;
    }

    /**
     * Cached server config XML per addon type.
     *
     * @var array<string, \SimpleXMLElement|false>
     * @since 10.2.0
     */
    private static array $configCache = [];

    /**
     * Return the configuration xml of a server
     *
     * @param   string  $addon  Type of server
     *
     * @return \SimpleXMLElement|bool  SimpleXMLElement on success, false on failure
     *
     * @since   9.0.0
     */
    public function getConfig(string $addon): \SimpleXMLElement|bool
    {
        $key = strtolower($addon);

        if (isset(self::$configCache[$key])) {
            return self::$configCache[$key];
        }

        $path = JPATH_ADMINISTRATOR . '/components/com_proclaim/src/Addons/Servers/' . ucfirst(
            $addon
        ) . '/' . $key . '.xml';

        if (!is_file($path)) {
            self::$configCache[$key] = false;

            return false;
        }

        $contents = file_get_contents($path);

        if ($contents === false) {
            self::$configCache[$key] = false;

            return false;
        }

        self::$configCache[$key] = simplexml_load_string($contents);

        return self::$configCache[$key];
    }

    /**
     * Method to save the form data.
     *
     * @param   array  $data  The form data.
     *
     * @return  bool  True on success.
     *
     * @throws \Exception
     * @since   1.6
     */
    public function save($data): bool
    {
        CwmlocationHelper::assertLocationAssignable(
            '#__bsms_servers',
            (int) ($data['id'] ?? 0),
            (int) ($data['location_id'] ?? 0)
        );

        $db         = Factory::getContainer()->get(DatabaseInterface::class);
        $text       = '';

        // Sanitize server_name to prevent XSS attacks
        if (isset($data['server_name'])) {
            $filter    = InputFilter::getInstance();
            $cleanName = $filter->clean($data['server_name'], 'STRING');

            // Check if the name was altered (indicating potentially malicious content)
            if ($cleanName !== $data['server_name']) {
                // Use the sanitized version
                $data['server_name'] = $cleanName;
            }

            // Additional check for HTML/script injection attempts
            if (preg_match('/<[^>]*>|javascript:|on\w+\s*=/i', $data['server_name'])) {
                throw new \RuntimeException(Text::_('JBS_SVR_ILLEGAL_CHARACTERS'));
            }
        }

        if (isset($data['params']['path'])) {
            if (str_contains($data['params']['path'], '//')) {
                $data['params']['path'] = substr($data['params']['path'], strpos($data['params']['path'], '//'));
            } elseif (!str_contains($data['params']['path'], '//')) {
                $data['params']['path'] = '//' . $data['params']['path'];
            }
        }

        $data = $this->keepStoredSecrets($data);

        if (!empty($data) && !empty($data['id'])) {
            $query = $db->createQuery();
            $query->select($db->quoteName(['id', 'params']))
                ->from($db->quoteName('#__bsms_mediafiles'))
                ->where($db->quoteName('server_id') . ' = :serverId')
                ->bind(':serverId', $data['id'], \Joomla\Database\ParameterType::INTEGER);
            $db->setQuery($query);
            $studies = $db->loadObjectList();

            if ($data['published'] == '-2' || $data['published'] == '0') {
                foreach ($studies as $studie) {
                    $registry = new Registry();
                    $registry->loadString($studie->params);
                    $studie->params = $registry;
                    $text .= ' ' . $studie->id . '-"' . $studie->params->get('filename') . '",';
                }

                Factory::getApplication()->enqueueMessage(Text::sprintf('JBS_SVR_CAN_NOT_DELETE', $text));

                return false;
            }
        }

        if (!parent::save($data)) {
            return false;
        }

        // When saving a stats-capable server (YouTube, Vimeo, Wistia),
        // ensure the platform stats scheduled task exists so view counts
        // are synced automatically — even if the wizard was skipped or
        // the server was added after initial setup.
        $serverType = $data['type'] ?? '';

        if ($serverType !== '') {
            try {
                $addon = CWMAddon::getInstance($serverType);

                if ($addon->supportsStats()) {
                    $this->ensurePlatformStatsTask();
                }
            } catch (\Throwable) {
                // Addon not found or not instantiable — skip silently
            }
        }

        return true;
    }

    /**
     * Suffix of the param name that carries a secret's Clear tick.
     *
     * @var    string
     * @since  10.7.21
     */
    public const SECRET_CLEAR_SUFFIX = '_clear';

    /**
     * Names of the params an add-on type stores as secrets (its `ApiKey` fields).
     *
     * @param   string  $type  The server type key.
     *
     * @return  string[]
     *
     * @since   10.7.21
     */
    public function getSecretParamKeys(string $type): array
    {
        $config = $type === '' ? false : $this->getConfig($type);

        if (!$config instanceof \SimpleXMLElement) {
            return [];
        }

        $keys = [];

        foreach ($config->xpath('//field[@name]') ?: [] as $field) {
            if (strcasecmp((string) $field['type'], 'apikey') === 0) {
                $keys[] = (string) $field['name'];
            }
        }

        return $keys;
    }

    /**
     * Validate the form, keeping each secret's ticked Clear marker.
     *
     * The Clear tick posts as `params[<secret>_clear]`, which the form does not
     * define, so the form filter drops it before save() can read it.
     *
     * @param   Form         $form   The form to validate against
     * @param   array        $data   The data to validate
     * @param   string|null  $group  The name of the field group to validate
     *
     * @return  array|bool  The validated data, or false when it is invalid
     *
     * @since   __DEPLOY_VERSION__
     */
    public function validate($form, $data, $group = null)
    {
        $validated = parent::validate($form, $data, $group);

        if (!\is_array($validated)) {
            return $validated;
        }

        $type = (string) ($validated['type'] ?? ($data['type'] ?? ''));

        return self::carryClearMarkers((array) $data, $validated, $this->getSecretParamKeys($type));
    }

    /**
     * Copy each ticked Clear marker for the given secrets from the raw
     * submission into the validated data.
     *
     * @param   array     $raw        The submission before filtering
     * @param   array     $validated  The filtered submission
     * @param   string[]  $secrets    The secret param keys of the server type
     *
     * @return  array  The filtered submission with the ticked markers set to '1'
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function carryClearMarkers(array $raw, array $validated, array $secrets): array
    {
        foreach ($secrets as $key) {
            $marker = $key . self::SECRET_CLEAR_SUFFIX;

            if (!empty($raw['params'][$marker])) {
                $validated['params']          = (array) ($validated['params'] ?? []);
                $validated['params'][$marker] = '1';
            }
        }

        return $validated;
    }

    /**
     * Carry the stored secret params forward when the submission leaves them blank.
     *
     * The edit form never prints a stored secret, so an untouched save submits
     * an empty value for it. A blank value keeps what is stored, unless the
     * `<name>_clear` marker was ticked, which empties it; a typed value replaces
     * it. Only the same server type keeps its own values.
     *
     * @param   array  $data  The submitted form data.
     *
     * @return  array  The data with blank secret params restored from the stored record.
     *
     * @since   10.7.21
     */
    protected function keepStoredSecrets(array $data): array
    {
        if (!isset($data['params']) || !\is_array($data['params'])) {
            return $data;
        }

        $id   = (int) ($data['id'] ?? 0);
        $type = (string) ($data['type'] ?? '');
        $keys = $this->getSecretParamKeys($type);

        // The Clear tick posts beside the secret; it is read here and never saved.
        $clear = [];

        foreach ($keys as $key) {
            $marker = $key . self::SECRET_CLEAR_SUFFIX;

            if (!empty($data['params'][$marker])) {
                $clear[$key] = true;
            }

            unset($data['params'][$marker]);
        }

        if ($id <= 0) {
            return $data;
        }

        $db    = $this->getDatabase();
        $query = $db->createQuery()
            ->select($db->quoteName(['type', 'params']))
            ->from($db->quoteName('#__bsms_servers'))
            ->where($db->quoteName('id') . ' = :sid')
            ->bind(':sid', $id, \Joomla\Database\ParameterType::INTEGER);
        $stored = $db->setQuery($query)->loadObject();

        if (!$stored) {
            return $data;
        }

        if ($type === '') {
            $type = (string) $stored->type;
            $keys = $this->getSecretParamKeys($type);
        } elseif ($type !== (string) $stored->type) {
            return $data;
        }

        $storedParams = (new Registry((string) $stored->params))->toArray();

        foreach ($keys as $key) {
            $submitted = $data['params'][$key] ?? '';

            if ($submitted !== '' && $submitted !== null) {
                continue;
            }

            if (isset($clear[$key])) {
                $data['params'][$key] = '';
            } elseif (!empty($storedParams[$key])) {
                $data['params'][$key] = $storedParams[$key];
            }
        }

        return $data;
    }

    /**
     * Ensure the proclaim.platformstats scheduled task exists.
     *
     * Creates the task if it doesn't already exist. This is called when
     * saving a stats-capable server so users don't have to manually
     * create the task in Joomla's Task Scheduler.
     *
     * @return  void
     *
     * @since   10.3.0
     */
    private function ensurePlatformStatsTask(): void
    {
        try {
            $db = Factory::getContainer()->get(DatabaseInterface::class);

            $query = $db->createQuery()
                ->select('COUNT(*)')
                ->from($db->quoteName('#__scheduler_tasks'))
                ->where($db->quoteName('type') . ' = ' . $db->quote('proclaim.platformstats'));
            $db->setQuery($query);

            if ((int) $db->loadResult() > 0) {
                return;
            }

            $now = (new Date())->toSql();

            $row = (object) [
                'title'           => 'Proclaim Platform Stats Sync',
                'type'            => 'proclaim.platformstats',
                'execution_rules' => json_encode([
                    'rule-type'      => 'interval-hours',
                    'interval-hours' => '24',
                    'exec-day'       => '01',
                    'exec-time'      => '04:00',
                ]),
                'params'         => '{"batch_limit":500}',
                'state'          => 1,
                'created'        => $now,
                'created_by'     => Factory::getApplication()->getIdentity()->id ?? 0,
                'last_execution' => $now,
                'next_execution' => (new Date('tomorrow 04:00:00'))->toSql(),
                'times_executed' => 0,
                'times_failed'   => 0,
                'locked'         => null,
                'priority'       => 0,
                'ordering'       => 0,
                'note'           => 'Auto-created when a stats-capable server was saved',
            ];

            $db->insertObject('#__scheduler_tasks', $row);
        } catch (\Throwable) {
            // Task scheduler table may not exist — fail silently
        }
    }

    /**
     * Get the server form
     *
     * @return \Joomla\CMS\Form\Form|null  Form object on success, null if no server type selected
     *
     * @throws \Exception
     *
     * @since   9.0.0
     */
    public function getAddonServerForm(): ?Form
    {
        // If user hasn't selected a server type yet, return null
        $type = $this->data->type ?? null;

        if (empty($type)) {
            return null;
        }

        $path = Path::clean(JPATH_ADMINISTRATOR . '/components/com_proclaim/src/Addons/Servers/' . ucfirst($type));

        Form::addFormPath($path);
        Form::addFieldPath($path . '/fields');

        // Add language files
        $lang = Factory::getApplication()->getLanguage();
        $lang->load('jbs_addon_' . strtolower($type), $path);

        return $this->loadForm(
            'com_proclaim.server.' . $type,
            $type,
            ['control' => 'jform', 'load_data' => true],
            true,
            "/server"
        );
    }

    /**
     * Abstract method for getting the form from the model.
     *
     * @param   array    $data      Data for the form.
     * @param   bool  $loadData  True if the form is to load its own data (default case), false if not.
     *
     * @return  mixed  A JForm object on success, false on failure
     *
     * @throws \Exception
     * @since 7.0
     */
    public function getForm($data = [], $loadData = true): mixed
    {
        if (empty($data)) {
            $this->getItem();
        }

        // Get the forms.
        $form = $this->loadForm(
            'com_proclaim.cwmserver',
            'server',
            ['control' => 'jform', 'load_data' => $loadData]
        );

        if (!$form) {
            return false;
        }

        CwmformguardHelper::restrictState($form, 'server');
        CwmformguardHelper::restrictOwnership($form, 'server');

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
    public function getTable($name = 'Cwmserver', $prefix = '', $options = []): Table
    {
        return parent::getTable($name, $prefix, $options);
    }

    /**
     * Method to test whether a record can be deleted.
     *
     * @param   object  $record  A record object.
     *
     * @return  bool  True if allowed to delete the record. Defaults to the permission for the component.
     *
     * @throws \Exception
     * @since    1.6
     */
    protected function canDelete($record): bool
    {
        if (!$this->isRecordInUserViewLevel($record)) {
            return false;
        }

        return Factory::getApplication()->getIdentity()->authorise(
            'core.delete',
            'com_proclaim.server.' . (int)$record->id
        );
    }

    /**
     * Method to test whether a state can be edited.
     *
     * @param   object  $record  A record object.
     *
     * @return   bool  True if allowed to change the state of the record. Defaults to the permission set in the
     *                    component.
     *
     * @throws \Exception
     * @since    1.6
     */
    protected function canEditState($record): bool
    {
        if (!$this->isRecordInUserViewLevel($record)) {
            return false;
        }

        $user = Factory::getApplication()->getIdentity();

        // Check for existing server record
        if (!empty($record->id)) {
            return $user->authorise('core.edit.state', 'com_proclaim.server.' . (int)$record->id);
        }

        return parent::canEditState($record);
    }

    /**
     * Batch-update the location for a group of servers.
     *
     * When the location system is enabled, non-admin users may only assign
     * locations they have visibility over. Empty string = no change,
     * 0 = clear (set NULL).
     *
     * @param   string  $value     The new location ID, or '' to clear.
     * @param   array   $pks       An array of primary key IDs.
     * @param   array   $contexts  An array of item contexts.
     *
     * @return  bool  True if successful.
     *
     * @throws  \RuntimeException  When the user lacks edit or location access.
     * @throws  \Exception
     * @since   10.1.0
     */
    protected function batchLocation(string $value, array $pks, array $contexts): bool
    {
        $user       = Factory::getApplication()->getIdentity();
        $locationId = (int) $value;

        // Validate location access when the system is enabled
        if ($locationId > 0 && CwmlocationHelper::isEnabled() && !$user->authorise('core.admin')) {
            $accessible = CwmlocationHelper::getUserLocations((int) $user->id);

            // core.admin already excluded above, so an empty $accessible here
            // means a real zero-access user, not a super admin -- in_array()
            // against an empty array is always false, so this denies rather
            // than silently skipping the check.
            if (!\in_array($locationId, $accessible, true)) {
                throw new \RuntimeException(Text::_('JBS_BAT_LOCATION_ACCESS_DENIED'));
            }
        }

        /** @var CwmserverTable $table */
        $table = $this->getTable();

        foreach ($pks as $pk) {
            if ($user->authorise('core.edit', $contexts[$pk])) {
                $table->reset();
                $table->load($pk);
                $table->location_id = $locationId > 0 ? $locationId : null;

                if (!$table->store()) {
                    throw new \RuntimeException(Text::_('JLIB_APPLICATION_ERROR_SAVE_FAILED'));
                }
            } else {
                throw new \RuntimeException(Text::_('JLIB_APPLICATION_ERROR_BATCH_CANNOT_EDIT'));
            }
        }

        $this->cleanCache();

        return true;
    }

    /**
     * Method to get the data that should be injected in the form.
     *
     * @return  array|object    The default data is an empty array.
     *
     * @throws \Exception
     * @since   9.0.0
     */
    protected function loadFormData(): array|object
    {
        // If the current state has data, use it instead of data from db
        $session = Factory::getApplication()->getUserState('com_proclaim.edit.cwmserver.data', []);

        return empty($session) ? $this->data : $session;
    }

    /**
     * Prepare and sanitise the table prior to saving.
     *
     * @param   CwmserverTable  $table  A reference to a Table object.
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
        } else {
            // Set the values for existing records
            $table->modified    = $date->toSql();
            $table->modified_by = $user->id;
        }
    }

    /**
     * Custom clean the cache of com_proclaim and proclaim modules
     *
     * @param   string  $group      The cache group
     * @param   int     $client_id  The ID of the client
     *
     * @return  void
     *
     * @since    1.6
     */
    protected function cleanCache($group = null, int $client_id = 0): void
    {
        parent::cleanCache('com_proclaim');
        parent::cleanCache('mod_proclaim');
        parent::cleanCache('mod_proclaim_youtube');
        parent::cleanCache('mod_proclaim_podcast');
    }

    /**
     * Auto-populate the model state.
     *
     * @return  void
     *
     * @throws \Exception
     * @since   9.0.0
     */
    protected function populateState(): void
    {
        $app   = Factory::getApplication();
        $input = $app->getInput();

        $pk = $input->get('id', null, 'INTEGER');
        $this->setState('cwmserver.id', $pk);

        $sname = $app->getUserState('com_proclaim.edit.cwmserver.server_name');
        $this->setState('cwmserver.server_name', $sname);

        $type = $app->getUserState('com_proclaim.edit.cwmserver.type');
        $this->setState('cwmserver.type', $type);
    }
}
