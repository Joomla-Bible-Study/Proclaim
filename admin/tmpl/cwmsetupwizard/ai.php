<?php

/**
 * Part of Proclaim Package
 *
 * @package    Proclaim.Admin
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

\defined('_JEXEC') or die;

use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Session\Session;

/**
 * The setup wizard's AI step on its own: the page the control panel's prompt opens
 * on a site updated from an earlier release. It saves only AI Assist's settings.
 *
 * @var \CWM\Component\Proclaim\Administrator\View\Cwmsetupwizard\HtmlView $this
 */
?>
<div class="container-fluid" style="max-width: 900px;">
    <div class="card">
        <div class="card-body">
            <h2 class="h4 mb-2"><?php echo Text::_('JBS_WIZARD_AI_PAGE_TITLE'); ?></h2>
            <p class="text-body-secondary"><?php echo Text::_('JBS_WIZARD_AI_PAGE_DESC'); ?></p>

            <form action="<?php echo Route::_('index.php?option=com_proclaim&task=cwmsetupwizard.applyAi'); ?>"
                  method="post" id="wizard-ai-form">
                <?php echo $this->loadTemplate('aifields'); ?>
                <?php echo HTMLHelper::_('form.token'); ?>

                <div class="d-flex flex-wrap gap-2 mt-4">
                    <button type="submit" class="btn btn-success"><?php echo Text::_('JBS_WIZARD_AI_SAVE'); ?></button>
                    <a class="btn btn-link text-muted"
                       href="<?php echo Route::_('index.php?option=com_proclaim&task=cwmsetupwizard.dismissAi&' . Session::getFormToken() . '=1'); ?>">
                        <?php echo Text::_('JBS_WIZARD_AI_PROMPT_DISMISS'); ?>
                    </a>
                </div>
            </form>
        </div>
    </div>
</div>
