<?php
/**
 * Default
 *
 * @package    Proclaim.Admin
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 * */

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;

// phpcs:enable PSR1.Files.SideEffects

use Joomla\CMS\Button\PublishedButton;
use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Layout\LayoutHelper;
use Joomla\CMS\Router\Route;
use CWM\Component\Proclaim\Administrator\Helper\CwmlocationHelper;

/** @var CWM\Component\Proclaim\Administrator\View\Cwmservers\HtmlView $this */

$wa = $this->getDocument()->getWebAssetManager();
$wa->useScript('table.columns')
    ->useScript('multiselect');

$app       = Factory::getApplication();
$user      = $app->getIdentity();
$userId    = $user->id;
$listOrder = $this->escape($this->state->get('list.ordering'));
$listDirn  = $this->escape($this->state->get('list.direction'));
$archived  = $this->state->get('filter.published') == 2;
$trashed   = $this->state->get('filter.published') == -2;
$locationEnabled = CwmlocationHelper::isEnabled();
$columns         = $locationEnabled ? 7 : 6;

$sortFields = $this->getSortFields();
?>
<form action="<?php
echo Route::_('index.php?option=com_proclaim&view=cwmservers'); ?>" method="post" name="adminForm"
      id="adminForm">
    <div class="row">
        <div class="col-md-12">
            <div id="j-main-container" class="j-main-container">
                <?php
                echo LayoutHelper::render('joomla.searchtools.default', ['view' => $this]); ?>
                <?php
                if (empty($this->items)) : ?>
                    <?php echo LayoutHelper::render('html.empty_state'); ?>
                <?php else : ?>
                    <table class="table itemList" id="messagesList">
                        <caption class="visually-hidden">
                            <?php
                            echo Text::_('JBS_STY_TABLE_CAPTION'); ?>,
                            <span id="orderedBy"><?php
                                echo Text::_('JGLOBAL_SORTED_BY'); ?> </span>,
                            <span id="filteredBy"><?php
                                echo Text::_('JGLOBAL_FILTERED_BY'); ?></span>
                        </caption>
                        <thead>
                        <tr>
                            <th class="w-1 text-center d-none d-md-table-cell">
                                <?php
                                echo HTMLHelper::_('grid.checkall'); ?>
                            </th>
                            <th scope="col" class="w-1 text-center d-none d-md-table-cell">
                                <?php
                                echo HTMLHelper::_(
                                    'searchtools.sort',
                                    'JPUBLISHED',
                                    'server.published',
                                    $listDirn,
                                    $listOrder
                                ); ?>
                            </th>
                            <th scope="col" style="min-width:100px">
                                <?php
                                echo HTMLHelper::_(
                                    'searchtools.sort',
                                    'JBS_CMN_SERVERS',
                                    'server.server_name',
                                    $listDirn,
                                    $listOrder
                                ); ?>
                            </th>
                            <th scope="col" class="w-10 d-none d-md-table-cell">
                                <?php echo Text::_('JBS_CMN_SERVER_TYPE'); ?>
                            </th>
                            <th scope="col" class="w-10 d-none d-md-table-cell">
                                <?php echo Text::_('JBS_SVR_CONNECTION'); ?>
                            </th>
                            <?php if ($locationEnabled) : ?>
                            <th scope="col" class="w-10 d-none d-md-table-cell">
                                <?php echo Text::_('JBS_CMN_LOCATION'); ?>
                            </th>
                            <?php endif; ?>
                            <th scope="col" class="w-3 d-none d-lg-table-cell">
                                <?php
                                echo HTMLHelper::_(
                                    'searchtools.sort',
                                    'JGRID_HEADING_ID',
                                    'server.id',
                                    $listDirn,
                                    $listOrder
                                ); ?>
                            </th>
                        </tr>
                        </thead>
                        <tfoot>
                        <tr>
                            <td colspan="<?php
                            echo $columns; ?>">
                            </td>
                        </tr>
                        </tfoot>
                        <tbody>
                        <?php
                        foreach ($this->items as $i => $item) :
                            $item->max_ordering = 0;
                            $canCheckin          = $user->authorise('core.manage', 'com_checkin')
                                || $item->checked_out == $userId || \is_null($item->checked_out);
                            $canCreate          = $user->authorise('core.create', 'com_proclaim.server');
                            $canEdit            = $user->authorise('core.edit', 'com_proclaim.server.' . $item->id);
                            $canEditOwn         = $user->authorise('core.edit.own', 'com_proclaim.server.' . $item->id);
                            $canChange          = $user->authorise('core.edit.state', 'com_proclaim.server.' . $item->id);
                            ?>
                            <tr class="row<?php
                            echo $i % 2; ?>">
                                <td class="center d-none d-md-table-cell">
                                    <?php
                                    echo HTMLHelper::_('grid.id', $i, $item->id); ?>
                                </td>
                                <td class="text-center d-none d-md-table-cell">
                                    <?php
                                    $options = [
                                        // ⚠️ The PLURAL controller, as every other list uses.
                                        // 'server.' resolves to no controller at all, so the
                                        // status button dispatched task=server.publish and the
                                        // dispatcher answered "Invalid controller class: server".
                                        'task_prefix' => 'cwmservers.',
                                        'disabled'    => !$canChange,
                                        'id'          => 'state-' . $item->id,
                                    ];

                            echo (new PublishedButton())->render((int)$item->published, $i, $options, '', '');
                            ?>
                                </td>
                                <td class="nowrap has-context">
                                    <div class="float-left">
                                        <?php if ($item->checked_out) : ?>
                                            <?php echo HTMLHelper::_('jgrid.checkedout', $i, $item->editor,
                                                $item->checked_out_time, 'cwmservers.', $canCheckin); ?>
                                        <?php endif; ?>
                                        <?php
                                if ($canEdit || $canEditOwn) : ?>
                                            <a href="<?php
                                    echo Route::_(
                                        'index.php?option=com_proclaim&task=cwmserver.edit&id=' . (int)$item->id
                                    ); ?>"
                                               title="<?php
                                       echo Text::_('JACTION_EDIT'); ?>">
                                                <?php
                                        echo $this->escape($item->server_name); ?></a>
                                        <?php else : ?>
                                            <span
                                                    title="<?php
                                            echo Text::sprintf(
                                                'JFIELD_ALIAS_LABEL',
                                                $this->escape($item->server_name)
                                            ); ?>"><?php
                                                echo $this->escape($item->server_name); ?></span>
                                        <?php
                                        endif; ?>
                                    </div>
                                </td>
                                <td class="small d-none d-md-table-cell">
                                    <?php
                                    // Friendly addon name for the raw type key. A legacy server is
                                    // flagged, because it is the one to migrate before 11.0 removes it.
                                    $typeKey  = strtolower((string) $item->type);
                                    $typeName = $this->typeNames[$typeKey]
                                        ?? ($item->type !== '' ? $item->type : Text::_('JBS_SVR_TYPE_UNKNOWN'));
                                    ?>
                                    <?php if ($typeKey === 'legacy') : ?>
                                        <span class="badge bg-warning text-dark"
                                              title="<?php echo $this->escape(Text::_('JBS_SVR_TYPE_LEGACY_DEPRECATED')); ?>">
                                            <?php echo $this->escape($typeName); ?>
                                        </span>
                                    <?php else : ?>
                                        <?php echo $this->escape($typeName); ?>
                                    <?php endif; ?>
                                </td>
                                <td class="small d-none d-md-table-cell">
                                    <?php // Only credentials that are filled in, by name; never a value. ?>
                                    <?php foreach ($this->connections[(int) $item->id] ?? [] as $badgeKey) : ?>
                                        <span class="badge bg-success"><?php echo Text::_($badgeKey); ?></span>
                                    <?php endforeach; ?>
                                </td>
                                <?php if ($locationEnabled) : ?>
                                <td class="small d-none d-md-table-cell">
                                    <?php if (isset($item->location_id) && $item->location_id > 0) : ?>
                                        <?php echo $this->escape($item->location_text ?? ''); ?>
                                    <?php else : ?>
                                        <span class="badge bg-secondary"><?php echo Text::_('JBS_SVR_SHARED'); ?></span>
                                    <?php endif; ?>
                                </td>
                                <?php endif; ?>
                                <td class="center d-none d-md-table-cell">
                                    <?php
                                    echo (int)$item->id; ?>
                                </td>
                            </tr>
                        <?php
                        endforeach; ?>
                        </tbody>
                    </table>
                <?php
                endif; ?>
                <?php
                // Load the batch processing form.?>
                <?php
                if ($user->authorise('core.create', 'com_proclaim.server')
                    && $user->authorise('core.edit', 'com_proclaim.server')
                    && $user->authorise('core.edit.state', 'com_proclaim.server')
                ) : ?>
                    <?php
                    echo HTMLHelper::_(
                        'bootstrap.renderModal',
                        'collapseModal',
                        [
                                'title'  => Text::_('JBS_CMN_BATCH_OPTIONS'),
                                'footer' => $this->loadTemplate('batch_footer'),
                            ],
                        $this->loadTemplate('batch_body')
                    ); ?>
                <?php
                endif; ?>
                <?php
                echo $this->pagination->getListFooter(); ?>
                <input type="hidden" name="task" value=""/>
                <input type="hidden" name="boxchecked" value="0"/>
                <?php
                echo HTMLHelper::_('form.token'); ?>
            </div>
        </div>
    </div>
</form>
