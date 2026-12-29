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
use CWM\Component\Proclaim\Administrator\Table\CwmtemplatecodeTable;
use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Date\Date;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\Model\AdminModel;
use Joomla\CMS\Table\Table;

/**
 * HelloWorld Model
 *
 * @package  Proclaim.Admin
 * @since    7.1.0
 */
class CwmtemplatecodeModel extends AdminModel
{
    /**
     * The type alias for this content type (for example, 'com_content.article').
     *
     * @var      string
     * @since    3.2
     */
    public $typeAlias = 'com_proclaim.cwmtemplatecode';
    /**
     * Controller Prefix
     *
     * @var        string    The prefix to use with controller messages.
     * @since    1.6
     */
    protected $text_prefix = 'com_proclaim';
    /**
     * Name of the form
     *
     * @var string
     * @since  4.0.0
     */
    protected string $formName = 'templatecode';

    /**
     * Method to get the record form.
     *
     * @param   array  $data      Data for the form.
     * @param   bool   $loadData  True if the form is to load its own data (default case), false if not.
     *
     * @return  mixed  A JForm object on success, false on failure
     *
     * @throws \Exception
     * @since    2.5
     */
    public function getForm($data = [], $loadData = true): mixed
    {
        // Get the form.
        $form = $this->loadForm(
            'com_proclaim.' . $this->formName,
            $this->formName,
            ['control' => 'jform', 'load_data' => $loadData]
        );

        if (empty($form)) {
            return false;
        }

        CwmformguardHelper::restrictState($form, 'templatecode');
        CwmformguardHelper::restrictOwnership($form, 'templatecode');

        return $form;
    }

    /**
     * Get Type Language String
     *
     * @return ?string
     *
     * @since 7.0
     */
    public function getType(): ?string
    {
        $item  = $this->getItem();
        $type2 = $item->type;
        $type  = null;

        switch ($type2) {
            case 1:
                $type = Text::_('JBS_TPLCODE_SERMONLIST');
                break;

            case 2:
                $type = Text::_('JBS_TPLCODE_SERMON');
                break;

            case 3:
                $type = Text::_('JBS_TPLCODE_TEACHERS');
                break;

            case 4:
                $type = Text::_('JBS_TPLCODE_TEACHER');
                break;

            case 5:
                $type = Text::_('JBS_TPLCODE_SERIESDISPLAYS');
                break;

            case 6:
                $type = Text::_('JBS_TPLCODE_SERIESDISPLAY');
                break;
            case 7:
                $type = Text::_('JBS_TPLCODE_MODULE');
                break;
        }

        return $type;
    }

    /**
     * Method to get a single record.
     *
     * @param   int  $pk  The id of the primary key.
     *
     * @return  mixed    Object on success, false on failure.
     *
     * @since    1.6
     */
    public function getItem($pk = null): mixed
    {
        return parent::getItem($pk);
    }

    /**
     * Method to auto-populate the model state.
     *
     * Note. Calling getState in this method will result in recursion.
     *
     * @return  void
     *
     * @throws \Exception
     * @since    1.6
     */
    protected function populateState(): void
    {
        $app = Factory::getApplication('administrator');

        // Save the syntax for later use
        $app->setUserState('editor.source.syntax', 'php');

        // Initialise variables.
        $table = $this->getTable();
        $key   = $table->getKeyName();

        // Get the pk of the record from the request.
        $input = Factory::getApplication()->getInput();
        $pk    = $input->get($key, '', 'int');
        $this->setState($this->getName() . '.id', $pk);

        // Load the parameters.
        $value = ComponentHelper::getParams($this->option);
        $this->setState('params', $value);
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
    public function getTable($name = 'Cwmtemplatecode', $prefix = '', $options = []): Table
    {
        return parent::getTable($name, $prefix, $options);
    }

    /**
     * Method to get the data that should be injected in the form.
     *
     * @return    mixed    The data for the form.
     *
     * @throws \Exception
     * @since    2.5
     */
    protected function loadFormData(): mixed
    {
        // Check the session for previously entered form data.
        $data = Factory::getApplication()->getUserState('com_proclaim.edit.cwmtemplatecode.data', []);

        if (empty($data)) {
            $data = $this->getItem();
        }

        return $data;
    }

    /**
     * Whether the record may be deleted by the current user.
     *
     * Template code is PHP the front end runs, so only a Super User may remove
     * it.
     *
     * @param   object  $record  A record object
     *
     * @return  bool
     *
     * @throws  \Exception
     * @since   __DEPLOY_VERSION__
     */
    protected function canDelete($record): bool
    {
        return CwmtemplatecodeTable::userMayWriteCode(Factory::getApplication()->getIdentity()) && parent::canDelete($record);
    }

    /**
     * Whether the record's state may be changed by the current user.
     *
     * Publishing template code switches PHP on for the front end, so it takes a
     * Super User as well.
     *
     * @param   object  $record  A record object
     *
     * @return  bool
     *
     * @throws  \Exception
     * @since   __DEPLOY_VERSION__
     */
    protected function canEditState($record): bool
    {
        return CwmtemplatecodeTable::userMayWriteCode(Factory::getApplication()->getIdentity()) && parent::canEditState($record);
    }

    /**
     * Prepare and sanitise the table prior to saving.
     *
     * @param   CwmtemplatecodeTable  $table  A reference to a Table object.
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
}
