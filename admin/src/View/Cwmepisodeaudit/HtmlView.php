<?php

/**
 * Part of Proclaim Package
 *
 * @package    Proclaim.Admin
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

namespace CWM\Component\Proclaim\Administrator\View\Cwmepisodeaudit;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;

// phpcs:enable PSR1.Files.SideEffects

use CWM\Component\Proclaim\Administrator\Helper\CwmepisodenumberHelper;
use CWM\Component\Proclaim\Administrator\Model\CwmepisodeauditModel;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\View\HtmlView as BaseHtmlView;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Toolbar\ToolbarHelper;
use Joomla\Utilities\ArrayHelper;

/**
 * Episode number audit report, and the renumber preview.
 *
 * @package  Proclaim.Admin
 * @since    10.5.6
 */
class HtmlView extends BaseHtmlView
{
    /**
     * Every series with more than one message sharing the same episode number.
     *
     * @var array
     * @since 10.5.6
     */
    public array $duplicates = [];

    /**
     * The series the renumber preview shows.
     *
     * @var    int[]
     * @since  __DEPLOY_VERSION__
     */
    public array $seriesIds = [];

    /**
     * The options the renumber preview was planned with.
     *
     * @var    array{order: string, start: int, states: int[]}
     * @since  __DEPLOY_VERSION__
     */
    public array $options = [];

    /**
     * The renumber preview per series, from CwmepisodeauditModel::getRenumberPreview().
     *
     * @var    array
     * @since  __DEPLOY_VERSION__
     */
    public array $preview = [];

    /**
     * Execute and display the audit report, or the renumber preview.
     *
     * @param   string  $tpl  Template override name.
     *
     * @return  void
     *
     * @throws \Exception
     * @since   10.5.6
     */
    #[\Override]
    public function display($tpl = null): void
    {
        /** @var CwmepisodeauditModel $model */
        $model = $this->getModel();

        if ($this->getLayout() === 'renumber') {
            $input = Factory::getApplication()->getInput();

            $this->seriesIds = array_values(array_filter(ArrayHelper::toInteger((array) $input->get('series', [], 'array'))));
            $this->options   = CwmepisodenumberHelper::renumberOptions(
                $input->getCmd('order', 'date'),
                $input->getInt('start', 1),
                ArrayHelper::toInteger((array) $input->get('states', [], 'array'))
            );
            $this->preview = $model->getRenumberPreview($this->seriesIds, $this->options);

            ToolbarHelper::title(Text::_('JBS_EPA_RENUMBER'), 'list');
            ToolbarHelper::back('JTOOLBAR_BACK', Route::_('index.php?option=com_proclaim&view=cwmseries'));

            parent::display($tpl);

            return;
        }

        $this->duplicates = $model->getDuplicates();

        ToolbarHelper::title(Text::_('JBS_EPA_EPISODE_AUDIT'), 'list');
        ToolbarHelper::back('JTOOLBAR_BACK', Route::_('index.php?option=com_proclaim'));

        parent::display($tpl);
    }
}
