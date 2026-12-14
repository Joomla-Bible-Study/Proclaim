<?php

/**
 * @package    Proclaim.Admin
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 */

namespace CWM\Component\Proclaim\Api\Controller\Trait;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;

// phpcs:enable PSR1.Files.SideEffects

use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\Controller\Exception\ResourceNotFound;
use Joomla\CMS\MVC\Model\ListModel;

/**
 * Reading one record applies the rule its list applies.
 *
 * The list routes show a caller only the records their view levels and
 * locations allow, through each resource's list model. Reading a record by id
 * asks that same list model for the id, so the two routes can't disagree. A
 * record the list wouldn't show reads as not found, which doesn't confirm that
 * it exists either.
 *
 * @since  __DEPLOY_VERSION__
 */
trait ItemVisibilityTrait
{
    /**
     * Return one record, when the resource's list would show it to the caller.
     *
     * @param   int|null  $id  The record id, or null to read it from the request.
     *
     * @return  static  This controller, to support chaining
     *
     * @since   __DEPLOY_VERSION__
     * @throws  ResourceNotFound  When the list wouldn't show the record
     */
    public function displayItem($id = null)
    {
        $recordId = (int) ($id ?? $this->input->get('id', 0, 'int'));

        if ($recordId > 0 && !$this->itemVisible($recordId)) {
            throw new ResourceNotFound(Text::_('JLIB_APPLICATION_ERROR_RECORD'), 404);
        }

        return parent::displayItem($id);
    }

    /**
     * Whether the resource's list returns the record to the caller.
     *
     * Every publish state counts, as the item route never filtered by state.
     *
     * @param   int  $id  The record id.
     *
     * @return  bool  True when the list shows it
     *
     * @since   __DEPLOY_VERSION__
     */
    protected function itemVisible(int $id): bool
    {
        $model = $this->visibilityListModel();

        if (!$model instanceof ListModel) {
            return false;
        }

        $model->setState('filter.search', 'id:' . $id);
        $model->setState('filter.published', '*');

        // The list query's row count; the items themselves aren't needed.
        return (int) $model->getTotal() > 0;
    }

    /**
     * The resource's list model, as the list route loads it but without the
     * request's filters.
     *
     * The API has no models of its own, so the list route's models are the
     * administrator's, named here so another application's model of the same
     * name can't stand in.
     *
     * @return  mixed  The list model, or what getModel() returned instead
     *
     * @since   __DEPLOY_VERSION__
     */
    protected function visibilityListModel(): mixed
    {
        return $this->getModel($this->contentType, 'Administrator', ['ignore_request' => true]);
    }
}
