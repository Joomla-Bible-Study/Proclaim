<?php

/**
 * Renumber preview
 *
 * @package    Proclaim.Admin
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 * */

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;

// phpcs:enable PSR1.Files.SideEffects

/** @var CWM\Component\Proclaim\Administrator\View\Cwmepisodeaudit\HtmlView $this */

use CWM\Component\Proclaim\Administrator\Helper\CwmepisodenumberHelper;
use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Router\Route;

$stateLabels = [1 => 'JPUBLISHED', 0 => 'JUNPUBLISHED', 2 => 'JARCHIVED', -2 => 'JTRASHED'];

// Only series nothing blocks, and whose numbers would change, go to the apply form.
$applicable = array_filter(
    $this->preview,
    static fn (array $series): bool => $series['blockers'] === [] && $series['changes'] > 0
);
?>

<div class="card mb-3">
    <div class="card-body">
        <p><?php echo Text::_('JBS_EPA_RENUMBER_DESC'); ?></p>

        <form action="<?php echo Route::_('index.php'); ?>" method="get" class="row g-3 align-items-end">
            <input type="hidden" name="option" value="com_proclaim">
            <input type="hidden" name="view" value="cwmepisodeaudit">
            <input type="hidden" name="layout" value="renumber">
            <?php foreach ($this->seriesIds as $seriesId) : ?>
                <input type="hidden" name="series[]" value="<?php echo (int) $seriesId; ?>">
            <?php endforeach; ?>

            <div class="col-auto">
                <label for="renumber-order" class="form-label"><?php echo Text::_('JBS_EPA_RENUMBER_ORDER'); ?></label>
                <select id="renumber-order" name="order" class="form-select">
                    <option value="date"<?php echo $this->options['order'] === 'date' ? ' selected' : ''; ?>>
                        <?php echo Text::_('JBS_EPA_RENUMBER_ORDER_DATE'); ?>
                    </option>
                    <option value="ordering"<?php echo $this->options['order'] === 'ordering' ? ' selected' : ''; ?>>
                        <?php echo Text::_('JBS_EPA_RENUMBER_ORDER_ORDERING'); ?>
                    </option>
                </select>
            </div>

            <div class="col-auto">
                <label for="renumber-start" class="form-label"><?php echo Text::_('JBS_EPA_RENUMBER_START'); ?></label>
                <input type="number" min="1" id="renumber-start" name="start" class="form-control"
                       value="<?php echo (int) $this->options['start']; ?>">
            </div>

            <fieldset class="col-auto">
                <legend class="form-label fs-6 mb-2"><?php echo Text::_('JBS_EPA_RENUMBER_STATES'); ?></legend>
                <?php foreach (CwmepisodenumberHelper::RENUMBER_STATES as $state) : ?>
                    <div class="form-check form-check-inline">
                        <input class="form-check-input" type="checkbox" name="states[]"
                               id="renumber-state-<?php echo (int) $state; ?>" value="<?php echo (int) $state; ?>"
                            <?php echo \in_array($state, $this->options['states'], true) ? ' checked' : ''; ?>>
                        <label class="form-check-label" for="renumber-state-<?php echo (int) $state; ?>">
                            <?php echo Text::_($stateLabels[$state]); ?>
                        </label>
                    </div>
                <?php endforeach; ?>
            </fieldset>

            <div class="col-auto">
                <button type="submit" class="btn btn-secondary"><?php echo Text::_('JBS_EPA_RENUMBER_UPDATE_PREVIEW'); ?></button>
            </div>
        </form>
    </div>
</div>

<?php if ($this->preview === []) : ?>
    <div class="alert alert-info"><?php echo Text::_('JBS_EPA_RENUMBER_NO_SERIES'); ?></div>
<?php endif; ?>

<?php foreach ($this->preview as $seriesId => $series) : ?>
    <div class="card mb-3">
        <div class="card-body">
            <h2 class="h4"><?php echo $this->escape($series['title']); ?></h2>

            <?php if ($series['blockers'] !== []) : ?>
                <div class="alert alert-warning">
                    <?php foreach ($series['blockers'] as $blocker) : ?>
                        <p class="mb-1"><?php echo $this->escape($blocker); ?></p>
                    <?php endforeach; ?>
                </div>
            <?php elseif ($series['changes'] === 0) : ?>
                <p class="text-success">
                    <span class="icon-ok" aria-hidden="true"></span>
                    <?php echo Text::_('JBS_EPA_RENUMBER_NO_CHANGES'); ?>
                </p>
            <?php else : ?>
                <p><?php echo Text::plural('JBS_EPA_RENUMBER_CHANGES', $series['changes']); ?></p>
            <?php endif; ?>

            <?php if ($series['plan'] !== []) : ?>
                <table class="table table-sm">
                    <caption class="visually-hidden"><?php echo Text::sprintf('JBS_EPA_RENUMBER_CAPTION', $this->escape($series['title'])); ?></caption>
                    <thead>
                        <tr>
                            <th scope="col"><?php echo Text::_('JBS_CMN_MESSAGE_TITLE'); ?></th>
                            <th scope="col"><?php echo Text::_('JBS_EPA_RENUMBER_DATE'); ?></th>
                            <th scope="col"><?php echo Text::_('JSTATUS'); ?></th>
                            <th scope="col"><?php echo Text::_('JBS_EPA_RENUMBER_CURRENT'); ?></th>
                            <th scope="col"><?php echo Text::_('JBS_EPA_RENUMBER_NEW'); ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($series['plan'] as $step) :
                            $message = $series['messages'][$step['id']] ?? [];
                            $changed = $step['old'] !== $step['new'];
                            ?>
                            <tr<?php echo $changed ? ' class="table-warning"' : ''; ?>>
                                <th scope="row"><?php echo $this->escape($message['studytitle'] ?? ''); ?></th>
                                <td><?php echo $this->escape(substr((string) ($message['studydate'] ?? ''), 0, 16)); ?></td>
                                <td><?php echo Text::_($stateLabels[(int) ($message['published'] ?? 0)] ?? 'JUNPUBLISHED'); ?></td>
                                <td><?php echo $this->escape($step['old']); ?></td>
                                <td>
                                    <?php if ($step['new'] === '' && $step['old'] !== '') : ?>
                                        <em><?php echo Text::_('JBS_EPA_RENUMBER_CLEARED'); ?></em>
                                    <?php else : ?>
                                        <?php echo $this->escape($step['new']); ?>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>
    </div>
<?php endforeach; ?>

<?php if ($applicable !== []) : ?>
    <form action="<?php echo Route::_('index.php?option=com_proclaim&task=cwmepisodeaudit.renumber'); ?>" method="post">
        <?php foreach ($applicable as $seriesId => $series) : ?>
            <input type="hidden" name="series[]" value="<?php echo (int) $seriesId; ?>">
            <input type="hidden" name="fingerprint[<?php echo (int) $seriesId; ?>]" value="<?php echo $this->escape($series['fingerprint']); ?>">
        <?php endforeach; ?>
        <input type="hidden" name="order" value="<?php echo $this->escape($this->options['order']); ?>">
        <input type="hidden" name="start" value="<?php echo (int) $this->options['start']; ?>">
        <?php foreach ($this->options['states'] as $state) : ?>
            <input type="hidden" name="states[]" value="<?php echo (int) $state; ?>">
        <?php endforeach; ?>
        <?php echo HTMLHelper::_('form.token'); ?>
        <button type="submit" class="btn btn-primary"><?php echo Text::plural('JBS_EPA_RENUMBER_APPLY', \count($applicable)); ?></button>
    </form>
<?php endif; ?>
