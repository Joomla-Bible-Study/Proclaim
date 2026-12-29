<?php

/**
 * Part of Proclaim Package
 *
 * @package    Proclaim.Site
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 * */

namespace CWM\Component\Proclaim\Site\Model;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;

// phpcs:enable PSR1.Files.SideEffects

use CWM\Component\Proclaim\Administrator\Helper\Cwmparams;
use Joomla\CMS\Factory;
use Joomla\CMS\MVC\Model\ListModel;

/**
 * Model class for LandingPage
 *
 * @package  Proclaim.Site
 * @since    7.0.0
 */
class CwmlandingpageModel extends ListModel
{
    /**
     * Request filter keys that may not be copied into model state.
     *
     * @var    string[]
     * @since  __DEPLOY_VERSION__
     */
    protected $filterForbiddenList = ['access', 'viewlevels', 'show_archived', 'published'];

    /**
     * Constructor.
     *
     * @param   array  $config  An optional associative array of configuration settings.
     *
     * @throws \Exception
     * @since      1.6
     * @see        ListModel
     */
    public function __construct($config = [])
    {
        if (empty($config['filter_fields'])) {
            $config['filter_fields'] = [
                'id',
                's.id',
                'language',
                's.language',
            ];
        }

        parent::__construct($config);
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
     * @throws \Exception
     * @since   11.1
     */
    protected function populateState($ordering = null, $direction = null): void
    {
        // Load the parameters.
        $template = Cwmparams::getTemplateparams();
        $admin    = Cwmparams::getAdmin();

        $params = $template->params;

        $t = $params->get('sermonsid');

        if (!$t) {
            $t = Factory::getApplication()->getInput()->get('t', 1, 'int');
        }

        $template->id = $t;

        $this->setState('template', $template);
        $this->setState('administrator', $admin);

        // Get show_archived parameter, fall back to template default
        $app          = Factory::getApplication();
        $menuParams   = $app->getParams();
        $showArchived = $menuParams->get('show_archived', '');
        if ($showArchived === '' || $showArchived === null) {
            $showArchived = $params->get('default_show_archived', '0');
        }

        parent::populateState('s.studydate', 'DESC');

        // The archive scope comes from the menu item and the template
        // settings only; a request filter value never reaches it.
        $this->setState('filter.show_archived', $showArchived);
    }
}
