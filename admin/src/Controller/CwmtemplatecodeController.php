<?php

/**
 * Part of Proclaim Package
 *
 * @package    Proclaim.Admin
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 * */

namespace CWM\Component\Proclaim\Administrator\Controller;

use CWM\Component\Proclaim\Administrator\Controller\Trait\MultiCampusAccessTrait;
use CWM\Component\Proclaim\Administrator\Controller\Trait\SectionAccessTrait;
use CWM\Component\Proclaim\Administrator\Helper\CwmactionlogHelper;
use CWM\Component\Proclaim\Administrator\Helper\CwmlocationHelper;
use CWM\Component\Proclaim\Administrator\Table\CwmtemplatecodeTable;
use Joomla\CMS\Factory;
use Joomla\CMS\MVC\Controller\FormController;
use Joomla\CMS\MVC\Model\BaseDatabaseModel;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * Template Code controller class
 *
 * @package  Proclaim.Admin
 * @since    7.0.0
 */
class CwmtemplatecodeController extends FormController
{
    use MultiCampusAccessTrait;
    use SectionAccessTrait;

    /**
     * The database table for access level checks.
     *
     * @var    string
     * @since  10.3.0
     */
    protected string $accessTable = '#__bsms_templatecode';

    /**
     * The access.xml section these records belong to.
     *
     * @var    string
     * @since  10.5.8
     */
    protected string $aclSection = 'templatecode';

    /**
     * Protect the view
     *
     * @var string
     *
     * @since 1.5
     */
    protected $view_list = 'cwmtemplatecodes';

    /**
     * The URL option for the component.
     *
     * @var    string
     * @since  7.0.0
     */
    protected $option = 'com_proclaim';

    /**
     * Method to run after a successful save — records the action in Joomla's logs.
     *
     * @param   BaseDatabaseModel  $model      The model.
     * @param   array              $validData  The validated data.
     *
     * @return  void
     *
     * @since   10.3.3
     */
    protected function postSaveHook(BaseDatabaseModel $model, $validData = []): void
    {
        $id    = (int) $model->getState('cwmtemplatecode.id');
        $isNew = empty($validData['id']);
        $key   = $isNew ? 'COM_PROCLAIM_ACTION_LOG_ITEM_ADDED' : 'COM_PROCLAIM_ACTION_LOG_ITEM_UPDATED';

        CwmactionlogHelper::log($key, $validData['filename'] ?? '', 'templatecode', $id);
    }

    /**
     * Whether the user may create template code.
     *
     * Template code is PHP the front end runs, so creating it takes a Super
     * User rather than the section's create action.
     *
     * @param   array  $data  An array of input data.
     *
     * @return  bool
     *
     * @throws  \Exception
     * @since   __DEPLOY_VERSION__
     */
    protected function allowAdd($data = []): bool
    {
        return CwmtemplatecodeTable::userMayWriteCode(Factory::getApplication()->getIdentity());
    }

    /**
     * Method override to check if you can edit an existing record.
     *
     * @param   array   $data  An array of input data.
     * @param   string  $key   The name of the key for the primary key.
     *
     * @return  bool
     *
     * @throws \Exception
     * @since   10.1.0
     */
    protected function allowEdit($data = [], $key = 'id'): bool
    {
        $recordId = (int) ($data[$key] ?? 0);

        // Template code is PHP the front end runs: Super User only.
        if (!CwmtemplatecodeTable::userMayWriteCode(Factory::getApplication()->getIdentity())) {
            return false;
        }

        $denied = $this->checkRecordAccessLevel($recordId);
        if ($denied === false) {
            return false;
        }

        $user    = Factory::getApplication()->getIdentity();
        $isAdmin = $user->authorise('core.admin');

        // Location-based access check: non-admins can only edit template
        // codes assigned to their campus. Global codes are read-only.
        if (!$isAdmin && $recordId > 0 && CwmlocationHelper::isEnabled()) {
            $db    = Factory::getContainer()->get(DatabaseInterface::class);
            $query = $db->createQuery()
                ->select($db->quoteName('location_id'))
                ->from($db->quoteName('#__bsms_templatecode'))
                ->where($db->quoteName('id') . ' = :rid')
                ->bind(':rid', $recordId, ParameterType::INTEGER);
            $db->setQuery($query);
            $locationId = (int) $db->loadResult();

            if ($locationId === 0) {
                return false;
            }

            $accessible = CwmlocationHelper::getUserLocations((int) $user->id);

            if (!empty($accessible) && !\in_array($locationId, $accessible, true)) {
                return false;
            }
        }

        return $this->allowSectionEdit((int) ($data[$key] ?? 0));
    }
}
