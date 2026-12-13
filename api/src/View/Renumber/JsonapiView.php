<?php

/**
 * @package    Proclaim.Admin
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 */

namespace CWM\Component\Proclaim\Api\View\Renumber;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;

// phpcs:enable PSR1.Files.SideEffects

use Joomla\CMS\MVC\View\JsonApiView as BaseApiView;

/**
 * JSON:API view for a series renumber, previewed or applied.
 *
 * Its item is built by SeriesController::renumber() rather than read from a
 * table: the series, the options used, the plan's fingerprint, what stops the
 * caller, and one row per message with its old and new number.
 *
 * @since  __DEPLOY_VERSION__
 */
class JsonapiView extends BaseApiView
{
    /**
     * The fields to render in the item response.
     *
     * @var    array
     * @since  __DEPLOY_VERSION__
     */
    protected $fieldsToRenderItem = [
        'id',
        'title',
        'preview',
        'options',
        'fingerprint',
        'changes',
        'renumbered',
        'blockers',
        'messages',
    ];
}
