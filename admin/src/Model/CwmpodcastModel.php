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

use CWM\Component\Proclaim\Administrator\Helper\CwmformguardHelper;
use CWM\Component\Proclaim\Administrator\Helper\CwmlocationHelper;
use CWM\Component\Proclaim\Administrator\Model\Trait\CampusScopedModelTrait;
use CWM\Component\Proclaim\Administrator\Table\CwmpodcastTable;
use CWM\Component\Proclaim\Site\Helper\Cwmpodcast;
use Joomla\CMS\Date\Date;
use Joomla\CMS\Factory;
use Joomla\CMS\Form\Form;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Log\Log;
use Joomla\CMS\MVC\Model\AdminModel;
use Joomla\CMS\Table\Table;
use Joomla\CMS\Uri\Uri;

/**
 * Podcast model class
 *
 * @package  Proclaim.Admin
 * @since    7.0.0
 */
class CwmpodcastModel extends AdminModel
{
    use CampusScopedModelTrait;

    /**
     * The access.xml section the records of this model belong to.
     *
     * @return  string
     *
     * @since   __DEPLOY_VERSION__
     */
    protected function assetSection(): string
    {
        return 'podcast';
    }

    /**
     * Protect prefix
     *
     * @var      string    The prefix to use with controller messages.
     * @since    1.6
     */
    protected $text_prefix = 'com_proclaim';

    /**
     * Allowed batch commands
     *
     * @var array
     * @since 10.0.0
     */
    protected $batch_commands = [
        'assetgroup_id' => 'batchAccess',
        'language_id'   => 'batchLanguage',
        'linkType'      => 'batchLinkType',
        'location'      => 'batchLocation',
    ];

    /**
     * Get the form data
     *
     * @param   array  $data      Data for the form.
     * @param   bool   $loadData  True if the form is to load its own data (default case), false if not.
     *
     * @return  Form  A JForm object on success, false on failure
     *
     * @throws \Exception
     * @since 7.0
     */
    public function getForm($data = [], $loadData = true): Form
    {
        // Get the form.
        $form = $this->loadForm('com_proclaim.podcast', 'podcast', ['control' => 'jform', 'load_data' => $loadData]);

        CwmformguardHelper::restrictState($form, 'podcast');
        CwmformguardHelper::restrictOwnership($form, 'podcast');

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
    public function getTable($name = 'Cwmpodcast', $prefix = '', $options = []): Table
    {
        return parent::getTable($name, $prefix, $options);
    }

    /**
     * Method to get the data that should be injected into the form.
     *
     * @return  object|array   The default data is an empty array.
     *
     * @throws \Exception
     * @since   7.0
     */
    protected function loadFormData(): mixed
    {
        $data = Factory::getApplication()->getUserState('com_proclaim.edit.cwmpodcast.data', []);

        if (empty($data)) {
            $data = $this->getItem();

            // Auto-populate website with site URL for new podcasts
            if ((int) ($data->id ?? 0) === 0 && empty($data->website)) {
                $data->website = rtrim(Uri::root(), '/');
            }
        }

        return $data;
    }

    /**
     * Save the podcast, then regenerate its RSS feed so settings changes
     * (image, category, explicit flag, etc.) take effect immediately instead
     * of waiting for the next manual "Generate Feeds" click or scheduled task run.
     *
     * @param   array  $data  The form data.
     *
     * @return  bool  True on success.
     *
     * @since   10.5.6
     */
    public function save($data): bool
    {
        CwmlocationHelper::assertLocationAssignable(
            '#__bsms_podcast',
            (int) ($data['id'] ?? 0),
            (int) ($data['location_id'] ?? 0)
        );

        if (!parent::save($data)) {
            return false;
        }

        try {
            (new Cwmpodcast())->makePodcasts();
        } catch (\Throwable $e) {
            Log::add('Podcast feed regeneration after save failed: ' . $e->getMessage(), Log::WARNING, 'com_proclaim');
        }

        return true;
    }

    /**
     * Prepare and sanitise the table prior to saving.
     *
     * @param   CwmpodcastTable  $table  A reference to a Table object.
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
     * Batch link type changes for a group of podcasts.
     *
     * @param   string  $value     The new value matching a link type.
     * @param   array   $pks       An array of row IDs.
     * @param   array   $contexts  An array of item contexts.
     *
     * @return  bool  True if successful, false otherwise, and an internal error is set.
     *
     * @throws \Exception
     * @since   10.0.0
     */
    protected function batchLinkType($value, $pks, $contexts): bool
    {
        // Set the variables
        $user = Factory::getApplication()->getIdentity();
        /** @var CwmpodcastTable $table */
        $table = $this->getTable();

        foreach ($pks as $pk) {
            if ($user->authorise('core.edit', $contexts[$pk])) {
                $table->reset();
                $table->load($pk);
                $table->linktype = (int)$value;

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
     * Batch set location for a list of podcasts.
     *
     * @param   string  $value     The location ID (or 0/empty to clear).
     * @param   array   $pks       An array of row IDs.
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

        /** @var CwmpodcastTable $table */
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
    }
}
