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
use CWM\Component\Proclaim\Administrator\Table\CwmtemplateTable;
use Joomla\CMS\Date\Date;
use Joomla\CMS\Factory;
use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\Model\AdminModel;
use Joomla\CMS\Table\Table;

/**
 * Template model class
 *
 * @package  Proclaim.Admin
 * @since    7.0.0
 */
class CwmtemplateModel extends AdminModel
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
        return 'template';
    }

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
     * Method to save the form data.
     *
     * @param   array  $data  The form data.
     *
     * @return  bool  True on success, False on error.
     *
     * @throws \Exception
     * @since   12.2
     */
    public function save($data): bool
    {
        CwmlocationHelper::assertLocationAssignable(
            '#__bsms_templates',
            (int) ($data['id'] ?? 0),
            (int) ($data['location_id'] ?? 0)
        );

        // Make sure we cannot unpublished default template.
        if (($data['id'] ?? 0) == '1' && isset($data['published']) && $data['published'] != '1') {
            Factory::getApplication()->enqueueMessage(Text::_('JBS_TPL_DEFAULT_ERROR'), 'error');

            return false;
        }

        // The series page image is a params field. Store its plain URL, as the
        // admin options do for their images.
        if (!empty($data['params']['show_page_image_series']) && \is_string($data['params']['show_page_image_series'])) {
            $data['params']['show_page_image_series'] = HTMLHelper::cleanImageURL($data['params']['show_page_image_series'])->url;
        }

        return parent::save($data);
    }

    /**
     * Copy Template
     *
     * @param   array  $cid  ID of template
     *
     * @return bool
     *
     * @throws \Exception
     * @since 7.0
     */
    public function copy(array $cid): bool
    {
        $user   = Factory::getApplication()->getIdentity();
        $userId = (int) $user->id;

        // Only templates at a view level the user holds can be copied
        $cid = $this->scopePksToUserViewLevel($cid);

        // Non-admin users get their first accessible location assigned to copies
        $copyLocationId = null;

        if (!$user->authorise('core.admin') && CwmlocationHelper::isEnabled()) {
            $userLocations  = CwmlocationHelper::getUserLocations($userId);
            $copyLocationId = !empty($userLocations) ? (int) $userLocations[0] : null;
        }

        foreach ($cid as $id) {
            $tmplCurr = Factory::getApplication()->bootComponent('com_proclaim')
                ->getMVCFactory()->createTable('Cwmtemplate', 'Administrator');

            $tmplCurr->load($id);
            $tmplCurr->id               = 0;
            $tmplCurr->title .= ' - copy';
            $tmplCurr->created_by        = $userId;
            $tmplCurr->created_by_alias  = '';
            $tmplCurr->created           = null;
            $tmplCurr->modified          = null;
            $tmplCurr->modified_by       = null;
            $tmplCurr->checked_out       = null;
            $tmplCurr->checked_out_time  = null;
            $tmplCurr->asset_id          = null;

            // Assign the cloner's campus location so they own the copy
            if ($copyLocationId !== null) {
                $tmplCurr->location_id = $copyLocationId;
            }

            if (!$tmplCurr->store()) {
                throw new \RuntimeException(Text::_('JLIB_APPLICATION_ERROR_SAVE_FAILED'));
            }
        }

        return true;
    }

    /**
     * Method to change the published state of one or more records.
     *
     * @param   array  $pks    A list of the primary keys to change.
     * @param   int    $value  The value of the published state.
     *
     * @return  bool  True on success.
     *
     * @throws \Exception
     * @since   12.2
     */
    public function publish(&$pks, $value = 1): bool
    {
        foreach ($pks as $i => $pk) {
            if ($pk == 1 && $value != 1) {
                Factory::getApplication()->enqueueMessage(Text::_('JBS_TPL_DEFAULT_ERROR'), 'error');
                unset($pks[$i]);
            }
        }

        return parent::publish($pks, $value);
    }

    /**
     * Get the form data
     *
     * @param   array  $data      Data for the form.
     * @param   bool   $loadData  True if the form is to load its own data (default case), false if not.
     *
     * @return  mixed  A JForm object on success, false on failure
     *
     * @throws \Exception
     * @since  7.0
     */
    public function getForm($data = [], $loadData = true): mixed
    {
        // Get the form.
        $form = $this->loadForm(
            'com_proclaim.template',
            'template',
            ['control' => 'jform', 'load_data' => $loadData]
        );

        if (!$form) {
            return false;
        }

        CwmformguardHelper::restrictState($form, 'template');
        CwmformguardHelper::restrictOwnership($form, 'template');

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
    public function getTable($name = 'Cwmtemplate', $prefix = '', $options = []): Table
    {
        return parent::getTable($name, $prefix, $options);
    }

    /**
     * Load Form Date
     *
     * @return  array    The default data is an empty array.
     *
     * @throws \Exception
     * @since   7.0
     */
    protected function loadFormData(): mixed
    {
        $data = Factory::getApplication()->getUserState('com_proclaim.edit.cwmtemplate.data', []);

        if (empty($data)) {
            // ⚠️ The item itself, not `[$this->getItem()]`. Wrapped, Form::bind()
            // sees a numeric key holding an object and binds it as a *group*, so
            // every param lands somewhere no field reads and several arrive as
            // arrays. A later bind() of the real item repairs any param the item
            // actually has -- which is why this only broke a fresh install, where
            // `landing_layout` is absent and the wreckage survived. Rendering it
            // through a hidden field then reached htmlspecialchars(array) and
            // took the whole Layout Editor tab down.
            //
            // The wrap was there to satisfy the `: array` return type this
            // override declared; Joomla declares none, and nine of this
            // component's models say `mixed`, which is what the value is.
            $data = $this->getItem();
        }

        return $data;
    }

    /**
     * Prepare and sanitise the table prior to saving.
     *
     * @param   CwmtemplateTable  $table  A reference to a Table object.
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

        // The form has no access field, so the column default of 0 would stay.
        // 0 is not a view level; store Public.
        if (empty($table->access)) {
            $table->access = 1;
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
     * Batch set location for a list of templates.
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
     * Custom clean the cache of COM_Proclaim and Proclaim modules
     *
     * @param   string  $group      The cache group
     * @param   int     $client_id  The ID of the client
     *
     * @return  void
     *
     * @since    1.6
     */
    protected function cleanCache($group = null, $client_id = 0): void
    {
        parent::cleanCache('com_proclaim');
        parent::cleanCache('mod_proclaim');
    }
}
