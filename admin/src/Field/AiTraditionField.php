<?php

/**
 * Part of Proclaim Package
 *
 * @package    Proclaim.Admin
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 * */

namespace CWM\Component\Proclaim\Administrator\Field;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;

// phpcs:enable PSR1.Files.SideEffects

use CWM\Component\Proclaim\Administrator\Helper\CwmaiHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\Form\Field\TextField;
use Joomla\CMS\HTML\HTMLHelper;

/**
 * The Faith tradition setting: a text box that suggests common traditions.
 * The Admin Center's AI script uses the same list to fill in a picked
 * tradition's usual writings.
 *
 * @package  Proclaim.Admin
 * @since    __DEPLOY_VERSION__
 */
class AiTraditionField extends TextField
{
    /**
     * The form field type.
     *
     * @var    string
     * @since  __DEPLOY_VERSION__
     */
    protected $type = 'AiTradition';

    /**
     * The traditions to suggest, escaped for the datalist, which Joomla's
     * text layout prints as given.
     *
     * @return  object[]  The options
     *
     * @since   __DEPLOY_VERSION__
     */
    protected function getOptions(): array
    {
        $options = [];

        foreach (CwmaiHelper::traditions() as $tradition) {
            $name      = htmlspecialchars($tradition['name'], ENT_QUOTES, 'UTF-8');
            $options[] = HTMLHelper::_('select.option', $name, $name, 'value', 'text');
        }

        return $options;
    }

    /**
     * The input, with the traditions and their writings passed to the page's
     * script.
     *
     * @return  string  The field input markup
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    protected function getInput(): string
    {
        Factory::getApplication()->getDocument()->addScriptOptions('com_proclaim.aiTraditions', CwmaiHelper::traditions());

        return parent::getInput();
    }
}
