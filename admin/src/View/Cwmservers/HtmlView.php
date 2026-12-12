<?php

/**
 * Part of Proclaim Package
 *
 * @package    Proclaim.Admin
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 * */

namespace CWM\Component\Proclaim\Administrator\View\Cwmservers;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;

// phpcs:enable PSR1.Files.SideEffects

use CWM\Component\Proclaim\Administrator\Helper\CwmserverMigrationHelper;
use CWM\Component\Proclaim\Administrator\Lib\Cwmassets;
use CWM\Component\Proclaim\Administrator\Model\CwmserversModel;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\View\GenericDataException;
use Joomla\CMS\MVC\View\HtmlView as BaseHtmlView;
use Joomla\CMS\Toolbar\Button\DropdownButton;
use Joomla\CMS\Toolbar\ToolbarHelper;

/**
 * View class for Servers
 *
 * @package  Proclaim.Admin
 * @since    7.0
 */
class HtmlView extends BaseHtmlView
{
    /**
     * Items
     *
     * @var ?array
     * @since    7.0.0
     */
    protected ?array $items = null;

    /**
     * @var mixed
     * @since 7.0.0
     */
    protected mixed $types = null;

    /**
     * Type key to friendly addon name, for the Type column.
     *
     * @var    array
     * @since  10.7.2
     */
    protected array $typeNames = [];

    /**
     * Server id to the language keys of its filled-in credentials, for the
     * Connection column.
     *
     * @var    array<int, string[]>
     * @since  __DEPLOY_VERSION__
     */
    protected array $connections = [];

    /**
     * Pagination
     *
     * @var ?object
     * @since    7.0.0
     */
    protected ?object $pagination = null;

    /**
     * State
     *
     * @var ?object
     * @since    7.0.0
     */
    protected ?object $state = null;

    /**
     * Can Do
     *
     * @var ?object
     * @since    7.0.0
     */
    protected ?object $canDo = null;

    /**
     * Filter Form
     *
     * @var ?\Joomla\CMS\Form\Form
     * @since    7.0.0
     */
    public ?\Joomla\CMS\Form\Form $filterForm = null;

    /**
     * Active Filters
     *
     * @var ?array
     * @since    7.0.0
     */
    public ?array $activeFilters = null;

    /**
     * Execute and display a template script.
     *
     * @param   string  $tpl  The name of the template file to parse; automatically searches through the template paths.
     *
     * @return  void  A string if successful, otherwise a JError object.
     *
     * @throws  \Exception
     * @since   11.1
     * @see     fetch()
     */
    #[\Override]
    public function display($tpl = null): void
    {
        /** @var CwmserversModel $model */
        $model = $this->getModel();
        $model->setUseExceptions(true);

        $this->items         = $model->getItems();
        $this->pagination    = $model->getPagination();
        $this->state         = $model->getState();
        $this->canDo         = Cwmassets::sectionActions('server');
        $this->types         = $model->getServerOptions();
        // type key -> friendly addon name, for the Type column. Built by
        // getServerOptions() above; legacy is included (it is skipped only from
        // the create picker), so a legacy server shows as such.
        $this->typeNames     = $model->getTypeReverseLookup();
        $this->connections   = $model->getConnectionBadges($this->items ?: []);
        $this->filterForm    = $model->getFilterForm();
        $this->activeFilters = $model->getActiveFilters();

        // Check for errors.
        if (\count($errors = $model->getErrors())) {
            throw new GenericDataException(implode("\n", $errors), 500);
        }

        // We don't need toolbar in the modal window.
        if ($this->getLayout() !== 'modal') {
            $this->addToolbar();
        }

        // Display the template
        parent::display($tpl);
    }

    /**
     * Add the page title and toolbar
     *
     * @return void
     *
     * @throws \Exception
     * @since 7.0
     */
    protected function addToolbar(): void
    {
        $user = Factory::getApplication()->getIdentity();

        // Get the toolbar object instance
        $toolbar = $this->getDocument()->getToolbar();

        ToolbarHelper::title(Text::_('JBS_CMN_SERVERS'), 'database database');

        if ($this->canDo->get('core.create')) {
            $toolbar->addNew('cwmserver.add');
        }

        if ($this->canDo->get('core.edit', 'com_proclaim')) {
            /** @var  DropdownButton $dropdown */
            $dropdown = $toolbar->dropdownButton('status-group', 'JTOOLBAR_CHANGE_STATUS')
                ->toggleSplit(false)
                ->icon('icon-ellipsis-h')
                ->buttonClass('btn btn-action')
                ->listCheck(true);

            $childBar = $dropdown->getChildToolbar();

            $childBar->publish('cwmservers.publish')->listCheck(true);
            $childBar->unpublish('cwmservers.unpublish')->listCheck(true);
            $childBar->archive('cwmservers.archive')->listCheck(true);
            $childBar->checkin('cwmservers.checkin')->listCheck(true);

            if ($this->state->get('filter.published') != -2) {
                $childBar->trash('cwmservers.trash')->listCheck(true);
            }

            // Add a batch button
            if (
                $user->authorise('core.create', 'com_proclaim.server')
                && $user->authorise('core.edit', 'com_proclaim.server')
                && $user->authorise('core.edit.state', 'com_proclaim.server')
            ) {
                $childBar->popupButton('batch')
                    ->text('JTOOLBAR_BATCH')
                    ->selector('collapseModal')
                    ->listCheck(true);
            }
        }

        // Trash lives inside the status dropdown above (as core does). At the
        // top level only Empty Trash belongs, and only while the trash is what
        // is on screen — a standalone Trash button here duplicated the one in
        // the dropdown on every other filter.
        if ($this->state->get('filter.published') == -2 && $this->canDo->get('core.delete')) {
            ToolbarHelper::deleteList('', 'cwmservers.delete', 'JTOOLBAR_EMPTY_TRASH');
        }

        // A direct path from where legacy servers are now visible (the Type
        // column) to the migration wizard on the settings screen. Shown only
        // when there is something to migrate.
        if ($this->canDo->get('core.edit', 'com_proclaim')) {
            $pending = CwmserverMigrationHelper::countPendingMigration();

            if ($pending['servers'] > 0) {
                $toolbar->linkButton('migrate-legacy', 'JBS_SVR_MIGRATE_LEGACY')
                    ->url('index.php?option=com_proclaim&task=cwmadmin.edit&id=1#servermigration')
                    ->icon('icon-refresh')
                    ->buttonClass('btn btn-warning');
            }
        }

        ToolbarHelper::help('servers', true);
    }

    /**
     * Returns an array of fields the table can be sorted by
     *
     * @return  array  Array containing the field name to sort by as the key and display text as value
     *
     * @since   3.0
     */
    protected function getSortFields(): array
    {
        return [
            'servers.server_name' => Text::_('JGRID_HEADING_ORDERING'),
            'servers.published'   => Text::_('JSTATUS'),
            'servers.id'          => Text::_('JGRID_HEADING_ID'),
        ];
    }
}
