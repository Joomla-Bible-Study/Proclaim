<?php

/**
 * Default
 *
 * @package    Proclaim.Admin
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;

// phpcs:enable PSR1.Files.SideEffects

use CWM\Component\Proclaim\Administrator\Helper\CwmcountHelper;
use CWM\Component\Proclaim\Administrator\Helper\CwmguidedtourHelper;
use CWM\Component\Proclaim\Administrator\Helper\Cwmhelper;
use CWM\Component\Proclaim\Administrator\Helper\CwmlocationHelper;
use CWM\Component\Proclaim\Administrator\Helper\CwmsetupwizardHelper;
use CWM\Component\Proclaim\Administrator\Helper\CwmupgradeHelper;
use CWM\Component\Proclaim\Administrator\Helper\CwmyoutubeQuota;
use CWM\Component\Proclaim\Administrator\Lib\Cwmstats;
use Joomla\CMS\Component\ComponentHelper;
use Joomla\Database\DatabaseInterface;
use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Session\Session;
use Joomla\CMS\Factory;

/** @var CWM\Component\Proclaim\Administrator\View\Cwmcpanel\HtmlView $this */

// Load the tooltip behavior.
$wa = $this->getDocument()->getWebAssetManager();
$wa->useScript('core')
    ->useScript('bootstrap.dropdown')
    ->useScript('bootstrap.alert')
    ->useStyle('com_proclaim.general');

$msg   = '';
$input = Factory::getApplication()->getInput();
$msg   = $input->getString('msg', '');

if ($msg) {
    echo htmlspecialchars($msg, ENT_QUOTES, 'UTF-8');
}

$simple = Cwmhelper::getSimpleView();

// Offer the tour only while Joomla's Guided Tours plugin can run it
$tourHelper = new CwmguidedtourHelper();
$hasTour    = $tourHelper->canStartTours() && $tourHelper->getTourId('com_proclaim_whats_new_10_1') > 0;

// A post-install link names the tour to start, e.g. startTour=getting_started
$startTourId = $tourHelper->resolveStartTour($input->getCmd('startTour', ''));
if ($startTourId > 0) {
    $this->getDocument()->addScriptOptions('com_proclaim.cpanel', ['startTour' => $startTourId]);
}

$wa->useScript('com_proclaim.cwmcpanel');
?>
<!-- Header -->
<form action="<?php
echo Route::_('index.php?option=com_proclaim&view=cpanel'); ?>" method="post" name="adminForm"
      id="adminForm">
    <div class="row">
        <?php
        if ($this->hasPostInstallationMessages) : ?>
            <div class="alert alert-info">
                <h3>
                    <?php
                    echo Text::_('JBS_CPL_PIM_TITLE'); ?>
                </h3>

                <p>
                    <?php
                    echo Text::_('JBS_CPL_PIM_DESC'); ?>
                </p>
                <a href="<?php
                echo Route::_('index.php?option=com_postinstall&eid=' . $this->extension_id); ?>"
                   class="btn btn-primary btn-large">
                    <?php
                    echo Text::_('JBS_CPL_PIM_BUTTON'); ?>
                </a>
            </div>
            <?php elseif ($this->hasPostInstallationMessages === null) : ?>
            <div class="alert alert-error">
                <h3>
                    <?php
                    echo Text::_('JBS_CPL_PIM_ERROR_TITLE'); ?>
                </h3>

                <p>
                    <?php
                    echo Text::_('JBS_CPL_PIM_ERROR_DESC'); ?>
                </p>
                <a href="https://www.christianwebministries.org/jbs-documentation.html"
                   class="btn btn-primary btn-large">
                    <?php
                    echo Text::_('JBS_CPL_PIM_ERROR_BUTTON'); ?>
                </a>
            </div>
            <?php
            endif; ?>

        <?php
            if ($simple->mode === 1 && $simple->display === 1) {
                ?>
            <?php
            // The list is only useful to someone hunting a field that is not
            // there, so it stays collapsed. Bootstrap's collapse rather than
            // <details>, which Atum renders as a full-width bordered box.
            $simpleHidden = [
                'JBS_STY_STUDY_TEXT',
                'JBS_CMN_SECONDARY_REFERENCES',
                'JBS_CMN_TOPICS',
                'JBS_CMN_LOCATIONS',
                'JBS_CMN_COMMENTS',
                'JBS_CMN_MESSAGETYPES',
                'JBS_CMN_TEMPLATES',
                'JBS_CMN_TEMPLATECODE',
            ];
            ?>
            <div class="alert alert-info py-2">
                <div class="d-flex flex-wrap align-items-center gap-2">
                    <span class="icon-info-circle" aria-hidden="true"></span>
                    <span class="me-auto">
                        <strong><?php echo Text::_('JBS_CPANEL_SIMPLE_MODE_ON'); ?></strong>
                        <?php echo Text::_('JBS_CPANEL_SIMPLE_MODE_DESC'); ?>
                        <?php // ⚠️ Two classes, and each earns its place.
                            // text-info-emphasis is what actually changes the colour: .alert-link
                            // and .btn are both single-class selectors, so .btn wins on order and
                            // adding .alert-link alone left the contrast exactly where it was
                            // (measured 4.29 either way, against 4.5 required at this size).
                            // The utility carries !important, so it wins, and it resolves through
                            // the template's own --info-text-emphasis — which flips in dark mode,
                            // where a literal would not.
                            // .alert-link is kept for its underline: without it this control is
                            // distinguished from the sentence around it by colour alone. ?>
                        <button type="button"
                                class="btn btn-link btn-sm p-0 align-baseline alert-link text-info-emphasis"
                                data-bs-toggle="collapse" data-bs-target="#simpleModeHidden"
                                aria-expanded="false" aria-controls="simpleModeHidden">
                            <?php echo Text::_('JBS_CPANEL_SIMPLE_MODE_WHAT'); ?>
                        </button>
                    </span>

                    <a href="<?php echo Route::_('index.php?option=com_proclaim&view=cwmadmin'); ?>"
                       class="btn btn-sm btn-primary">
                        <?php echo Text::_('JBS_CPANEL_SIMPLE_MODE_LINK'); ?>
                    </a>

                    <a href="<?php echo Route::_('index.php?option=com_proclaim&task=cwmcpanel.hideSimpleNotice&' . Session::getFormToken() . '=1'); ?>"
                       class="btn btn-sm btn-outline-secondary"
                       title="<?php echo Text::_('JBS_CPANEL_SIMPLE_MODE_HIDE_DESC'); ?>">
                        <?php echo Text::_('JBS_CPANEL_SIMPLE_MODE_HIDE'); ?>
                    </a>
                </div>

                <div class="collapse mt-2" id="simpleModeHidden">
                    <p class="small mb-1">
                        <strong><?php echo Text::_('JBS_CPANEL_SIMPLE_MODE_HIDDEN'); ?></strong>
                        <?php echo implode(', ', array_map(static fn($k) => Text::_($k), $simpleHidden)); ?>
                    </p>
                    <p class="small mb-0"><?php echo Text::_('JBS_CPANEL_SIMPLE_MODE_KEPT'); ?></p>
                </div>
            </div>
            <?php
            }

            // Podcast task warning — only show when published podcasts exist and task is not enabled
            if (Cwmstats::hasPublishedPodcasts() && Cwmstats::getPodcastTaskRawState() !== 1) :
?>
            <div class="col-12 d-none" id="proclaim-podcast-task-notice">
                <div class="alert alert-warning alert-dismissible" role="alert">
                    <span class="icon-warning-circle" aria-hidden="true"></span>
                    <?php echo Text::_('JBS_CMN_PODCAST_TASK_WARNING'); ?>
                    <a href="<?php echo Route::_('index.php?option=com_scheduler&view=tasks'); ?>" class="alert-link" target="_blank">
                        <?php echo Text::_('JBS_CMN_PODCAST_TASK_STATUS'); ?>
                    </a>
                    <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="<?php echo Text::_('JCLOSE'); ?>"></button>
                </div>
            </div>
            <?php endif; ?>
        <?php
            // Setup wizard — shown on first install until completed or dismissed
            if (CwmsetupwizardHelper::shouldShowWizard()) :
        ?>
            <div class="col-12">
                <div class="alert alert-success">
                    <span class="icon-cog" aria-hidden="true"></span>
                    <strong><?php echo Text::_('JBS_CPL_SETUP_WIZARD_TITLE'); ?></strong>
                    <p class="mb-1"><?php echo Text::_('JBS_CPL_SETUP_WIZARD_DESC'); ?></p>
                    <a href="<?php echo Route::_('index.php?option=com_proclaim&view=cwmsetupwizard'); ?>"
                       class="btn btn-success btn-sm">
                        <i class="fa-solid fa-wand-magic-sparkles me-1"></i>
                        <?php echo Text::_('JBS_CPL_SETUP_WIZARD_BUTTON'); ?>
                    </a>
                </div>
            </div>
        <?php endif; ?>
        <?php if (CwmsetupwizardHelper::shouldShowAiPrompt()) : ?>
            <div class="col-12">
                <div class="alert alert-info d-flex flex-wrap align-items-center gap-2" id="cpanel-ai-prompt">
                    <i class="fa-solid fa-wand-magic-sparkles" aria-hidden="true"></i>
                    <div class="flex-grow-1">
                        <strong><?php echo Text::_('JBS_WIZARD_AI_PROMPT_TITLE'); ?></strong>
                        <?php echo Text::_('JBS_WIZARD_AI_PROMPT_DESC'); ?>
                    </div>
                    <a class="btn btn-primary btn-sm"
                       href="<?php echo Route::_('index.php?option=com_proclaim&view=cwmsetupwizard&layout=ai'); ?>">
                        <?php echo Text::_('JBS_WIZARD_AI_PROMPT_SETUP'); ?>
                    </a>
                    <a class="btn btn-outline-secondary btn-sm"
                       href="<?php echo Route::_('index.php?option=com_proclaim&task=cwmsetupwizard.dismissAi&' . Session::getFormToken() . '=1'); ?>">
                        <?php echo Text::_('JBS_WIZARD_AI_PROMPT_DISMISS'); ?>
                    </a>
                </div>
            </div>
        <?php endif; ?>
        <?php
            // Post-wizard "Getting Started" checklist — shown after wizard completes
            if (CwmsetupwizardHelper::shouldShowChecklist()) :
                $checklistItems = CwmsetupwizardHelper::getChecklistItems();
                $completedCount = count(array_filter($checklistItems, fn($item) => $item['done']));
                $totalCount = count($checklistItems);

                // Auto-dismiss when all actionable items are complete (exclude "view site" which is always unchecked)
                $actionableItems = array_filter($checklistItems, fn($item) => ($item['key'] ?? '') !== 'view_site');
                $actionableDone  = count(array_filter($actionableItems, fn($item) => $item['done']));

                if ($actionableDone === count($actionableItems) && count($actionableItems) > 0) :
        ?>
            <div class="col-12">
                <div class="alert alert-success">
                    <i class="fa-solid fa-circle-check me-2"></i>
                    <strong><?php echo Text::_('JBS_CHECKLIST_ALL_DONE'); ?></strong>
                    <?php echo Text::_('JBS_CHECKLIST_ALL_DONE_DESC'); ?>
                    <a href="<?php echo Route::_('index.php?option=com_proclaim&task=cwmsetupwizard.dismissChecklist&' . Session::getFormToken() . '=1'); ?>"
                       class="btn btn-success btn-sm ms-2"><?php echo Text::_('JBS_CHECKLIST_DISMISS'); ?></a>
                </div>
            </div>
        <?php else : ?>
            <div class="col-12">
                <div class="card border-success mb-3">
                    <div class="card-header bg-success text-white d-flex justify-content-between align-items-center">
                        <span>
                            <i class="fa-solid fa-list-check me-2"></i>
                            <strong><?php echo Text::_('JBS_CHECKLIST_TITLE'); ?></strong>
                            <span class="badge bg-white text-success ms-2"><?php echo $completedCount; ?>/<?php echo $totalCount; ?></span>
                        </span>
                        <a href="<?php echo Route::_('index.php?option=com_proclaim&task=cwmsetupwizard.dismissChecklist&' . Session::getFormToken() . '=1'); ?>"
                           class="btn btn-sm btn-outline-light"
                           onclick="return confirm('<?php echo Text::_('JBS_CHECKLIST_DISMISS_CONFIRM'); ?>')">
                            <?php echo Text::_('JBS_CHECKLIST_DISMISS'); ?>
                        </a>
                    </div>
                    <div class="card-body">
                        <p class="text-muted mb-3"><?php echo Text::_('JBS_CHECKLIST_DESC'); ?></p>
                        <div class="list-group list-group-flush">
                            <?php foreach ($checklistItems as $item) : ?>
                                <div class="list-group-item d-flex align-items-center px-0 <?php echo $item['done'] ? 'text-muted' : ''; ?>">
                                    <i class="fa-solid <?php echo $item['done'] ? 'fa-circle-check text-success' : 'fa-circle text-secondary'; ?> me-3 fa-lg"></i>
                                    <?php if ($item['done']) : ?>
                                        <span class="text-decoration-line-through"><?php echo Text::_($item['label']); ?></span>
                                    <?php else : ?>
                                        <a href="<?php echo Route::_($item['link']); ?>"
                                           <?php echo !empty($item['external']) ? 'target="_blank"' : ''; ?>
                                           class="text-decoration-none fw-semibold">
                                            <?php echo Text::_($item['label']); ?>
                                            <i class="fa-solid fa-arrow-right ms-1 small"></i>
                                        </a>
                                    <?php endif; ?>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </div>
            </div>
        <?php endif; ?>
        <?php endif; ?>
        <?php
            // Location system wizard opt-in card — shown to super admins when wizard has not been configured
            $cpanelUser = Factory::getApplication()->getIdentity();
            if ($cpanelUser->authorise('core.admin') && CwmlocationHelper::shouldShowWizard()) :
        ?>
            <div class="col-12">
                <div class="alert alert-primary">
                    <span class="icon-location" aria-hidden="true"></span>
                    <strong><?php echo Text::_('JBS_CPL_WIZARD_TITLE'); ?></strong>
                    <p class="mb-1"><?php echo Text::_('JBS_CPL_WIZARD_DESC'); ?></p>
                    <a href="<?php echo Route::_('index.php?option=com_proclaim&view=cwmlocationwizard'); ?>"
                       class="btn btn-primary btn-sm">
                        <?php echo Text::_('JBS_CPL_WIZARD_BUTTON'); ?>
                    </a>
                </div>
            </div>
        <?php endif; ?>
        <?php
            // Submitted through the API and awaiting review — publishers only.
            if ($this->pendingReview > 0) :
        ?>
            <div class="col-12">
                <div class="alert alert-info d-flex align-items-center gap-2 py-2">
                    <span class="icon-pencil-2" aria-hidden="true"></span>
                    <span class="flex-grow-1">
                        <?php echo Text::plural('JBS_CPL_PENDING_REVIEW_DESC_N', $this->pendingReview); ?>
                    </span>
                    <?php // btn-primary, not btn-info: inside an .alert Atum's link
                          // colour overrides the button text and lands dark-on-blue
                          // at 1.68:1. The PIM alert above uses btn-primary and
                          // passes; match it. ?>
                    <a href="<?php echo Route::_('index.php?option=com_proclaim&view=cwmmessages&filter[published]=0'); ?>"
                       class="btn btn-primary btn-sm flex-shrink-0">
                        <?php echo Text::_('JBS_CPL_PENDING_REVIEW_BUTTON'); ?>
                    </a>
                </div>
            </div>
        <?php endif; ?>
        <?php
            // Servers still awaiting migration.
            //
            // A restored backup from a site that never migrated its 9.x servers
            // has them typed `legacy`, and until they are migrated most media
            // will not resolve. Nothing
            // used to say so: the restore reported success and left the site
            // looking finished.
            //
            // Clearing it is safe now that System Health lists the same
            // finding permanently -- the banner is the nag, that view is the
            // record. It stays clear only while the counts stay the same.
            if ($this->pendingServerMigration['servers'] > 0 && !$this->serverMigrationQuiet) :
        ?>
            <div class="col-12">
                <div class="alert alert-warning">
                    <span class="icon-warning-circle" aria-hidden="true"></span>
                    <strong><?php echo Text::_('JBS_CPL_SERVER_MIGRATION_PENDING'); ?></strong>
                    <p class="mb-1">
                        <?php
                        // The `_N` belongs to the key passed in: Text::plural()
                        // appends only the suffix, so the keys it looks for are
                        // ..._DESC_N_1 and ..._DESC_N_MORE.
                        echo Text::plural(
                            'JBS_CPL_SERVER_MIGRATION_PENDING_DESC_N',
                            $this->pendingServerMigration['servers'],
                            $this->pendingServerMigration['media']
                        );
                        ?>
                    </p>
                    <?php // btn-primary for the same contrast reason as the schema notice below. ?>
                    <a href="<?php echo Route::_('index.php?option=com_proclaim&task=cwmadmin.edit&id=1#servermigration'); ?>"
                       class="btn btn-primary btn-sm">
                        <?php echo Text::_('JBS_CPL_SERVER_MIGRATION_BUTTON'); ?>
                    </a>
                    <a href="<?php echo Route::_(
                        'index.php?option=com_proclaim&task=cwmhealth.quieten&check=content.legacy-servers&'
                        . Session::getFormToken() . '=1'
                    ); ?>"
                       class="btn btn-secondary btn-sm"
                       title="<?php echo Text::_('JBS_HEALTH_QUIETEN_DESC'); ?>">
                        <?php echo Text::_('JBS_HEALTH_QUIETEN'); ?>
                    </a>
                    <?php // Clearing is only safe because the finding stays on
                          // record. Say where. ?>
                    <a href="<?php echo Route::_('index.php?option=com_proclaim&task=cwmadmin.edit&id=1'); ?>"
                       class="btn btn-secondary btn-sm">
                        <?php echo Text::_('JBS_HEALTH_SEE_DETAILS'); ?>
                    </a>
                </div>
            </div>
        <?php endif; ?>
        <?php if ($this->demoContent !== null) :
            $demoTypes = [
                '#__bsms_teachers'   => 'JBS_CMN_TEACHERS',
                '#__bsms_series'     => 'JBS_CMN_SERIES',
                '#__bsms_studies'    => 'JBS_CMN_MESSAGES',
                '#__bsms_locations'  => 'JBS_CMN_LOCATIONS',
                '#__bsms_mediafiles' => 'JBS_CMN_MEDIA_FILES',
                '#__bsms_servers'    => 'JBS_CMN_SERVERS',
                'files'              => 'JBS_CPL_DEMO_CONTENT_FILES',
            ];
            ?>
            <div class="col-12">
                <div class="alert alert-info">
                    <span class="icon-info-circle" aria-hidden="true"></span>
                    <strong><?php echo Text::_('JBS_CPL_DEMO_CONTENT_TITLE'); ?></strong>
                    <p class="mb-2"><?php echo Text::_('JBS_CPL_DEMO_CONTENT_DESC'); ?></p>
                    <?php // A details element, not a script: the plan shows before the button that acts on it. ?>
                    <details>
                        <summary class="btn btn-secondary btn-sm"><?php echo Text::_('JBS_CPL_DEMO_CONTENT_REVIEW'); ?></summary>
                        <div class="mt-2">
                            <?php if ($this->demoContent['delete'] !== []) : ?>
                                <p class="mb-1"><?php echo Text::_('JBS_CPL_DEMO_CONTENT_DELETES'); ?></p>
                                <ul class="mb-2">
                                    <?php foreach ($this->demoContent['delete'] as $type => $count) : ?>
                                        <li><?php echo Text::_($demoTypes[$type] ?? 'JBS_CPL_DEMO_CONTENT_FILES'); ?>: <?php echo (int) $count; ?></li>
                                    <?php endforeach; ?>
                                </ul>
                            <?php endif; ?>
                            <?php
                            // Records only: a kept record's image files are kept with it.
                            $keptRecords = array_filter($this->demoContent['keep'], static fn (array $kept): bool => $kept['type'] !== 'files');
                            ?>
                            <?php if ($keptRecords !== []) : ?>
                                <p class="mb-1"><?php echo Text::_('JBS_CPL_DEMO_CONTENT_KEEPS'); ?></p>
                                <ul class="mb-2">
                                    <?php foreach ($keptRecords as $kept) : ?>
                                        <li><?php echo htmlspecialchars($kept['name'], ENT_QUOTES, 'UTF-8'); ?>
                                            <span class="text-body-secondary">(<?php echo htmlspecialchars($kept['reason'], ENT_QUOTES, 'UTF-8'); ?>)</span></li>
                                    <?php endforeach; ?>
                                </ul>
                            <?php endif; ?>
                            <?php // This card sits inside adminForm, and a form cannot hold a form, so the button targets the task itself; adminForm carries the token. ?>
                            <button type="submit" class="btn btn-danger btn-sm" formmethod="post"
                                    formaction="<?php echo Route::_('index.php?option=com_proclaim&task=cwmsetupwizard.removeDemoContent'); ?>">
                                <?php echo Text::_('JBS_CPL_DEMO_CONTENT_REMOVE'); ?>
                            </button>
                        </div>
                    </details>
                </div>
            </div>
        <?php endif; ?>
        <?php
            // Database schema out-of-sync warning
            $schemaGap = CwmupgradeHelper::isSchemaOutOfDate();
            if ($schemaGap) :
        ?>
            <div class="col-12">
                <div class="alert alert-warning">
                    <span class="icon-warning-circle" aria-hidden="true"></span>
                    <strong><?php echo Text::_('JBS_CPL_SCHEMA_OUT_OF_SYNC'); ?></strong>
                    <p class="mb-1">
                        <?php echo Text::sprintf('JBS_CPL_SCHEMA_OUT_OF_SYNC_DESC', $schemaGap['current'], $schemaGap['expected']); ?>
                    </p>
                    <?php
                        // btn-primary, not btn-warning: Atum's warning yellow (#ffb514) with
                        // Bootstrap's derived text colour (#996901) is 2.71:1, which fails WCAG
                        // AA at this size — @a11y catches it. The alert already carries the
                        // warning semantics, so the action inside it does not need to repeat
                        // them, and core uses primary the same way.
                    ?>
                    <a href="<?php echo Route::_('index.php?option=com_installer&view=database'); ?>"
                       class="btn btn-primary btn-sm">
                        <?php echo Text::_('JBS_CPL_SCHEMA_FIX_BUTTON'); ?>
                    </a>
                </div>
            </div>
        <?php endif; ?>
        <div class="col-lg-2 rounded">
            <div class="cpanel-logo">
                <a href="<?php echo Route::_('index.php?option=com_proclaim&view=cpanel'); ?>">
                    <img src="../media/com_proclaim/images/proclaim.jpg"
                         alt="<?php echo Text::_('JBS_CMN_JOOMLA_BIBLE_STUDY'); ?>" />
                </a>
            </div>
            <div class="cpanel-version">
                <strong><?php echo Text::_('JBS_CPL_VERSION_INFORMATION'); ?></strong>
                <div><?php echo $this->xml->version . ' (' . $this->xml->creationDate . ')'; ?></div>
                <?php if ($hasTour) : ?>
                    <div class="mt-2">
                        <button class="btn btn-info btn-sm button-start-guidedtour" type="button" data-gt-uid="com_proclaim_whats_new_10_1">
                            <span class="icon-location" aria-hidden="true"></span>
                            <?php echo Text::_('COM_PROCLAIM_TOUR_START_BUTTON'); ?>
                        </button>
                    </div>
                <?php endif; ?>
            </div>
        </div>
        <div class="col-lg-8 cpanel-intro">
            <h3><?php echo Text::_('JBS_CMN_JOOMLA_BIBLE_STUDY'); ?></h3>
            <p><?php echo Text::_('JBS_CPL_INTRO'); ?></p>
            <p>
                <a href="https://www.christianwebministries.org/documentation/8-proclaim.html" target="_blank">
                    <?php echo Text::_('JBS_CPL_ONLINE_DOCUMENTATION'); ?>
                </a> -
                <a href="https://github.com/Joomla-Bible-Study/Proclaim/discussions/categories/q-a" target="_blank">
                    <?php echo Text::_('JBS_CPL_VISIT_FAQ'); ?>
                </a>
            </p>
        </div>
        <div class="clearfix" style="margin:10px;"></div>
        <div class="cpanel-buttons">
            <h2 class="text-center">
                <?php echo Text::_('JBS_CPL_MENUE_LINKS'); ?>
            </h2>
            <?php
            $isAdmin = $cpanelUser->authorise('core.admin');

            // One rule for every tile: show a destination only to someone who
            // could do something once they arrive. access.xml defines a section
            // per entity, so each tile asks about its own.
            $canSee = static fn (string $section): bool =>
                $cpanelUser->authorise('core.edit', 'com_proclaim.' . $section)
                || $cpanelUser->authorise('core.create', 'com_proclaim.' . $section)
                || $cpanelUser->authorise('core.edit.own', 'com_proclaim.' . $section);

            // Message types, topics, templates, template files and the action
            // log configure how Proclaim works rather than what it holds.
            // Simple mode hides them, and anyone below Super User gets that same
            // reduced set whatever the site setting says -- a manager runs the
            // content, an administrator configures the component.
            $advanced = !$simple->mode && $isAdmin;
            ?>
            <div class="container">
                <div class="row row-cols-2 row-cols-sm-3 row-cols-md-4 row-cols-lg-5 row-cols-xl-6 g-3 justify-content-center">
                    <?php if ($isAdmin) : ?>
                    <div class="col">
                        <a href="<?php echo Route::_('index.php?option=com_proclaim&amp;view=cwmadmin'); ?>"
                           title="<?php echo Text::_('JBS_CMN_ADMINISTRATION'); ?>" class="cpanel-btn">
                            <i class="icon-options fa-3x"></i>
                            <span><?php echo Text::_('JBS_CMN_ADMINISTRATION'); ?></span>
                        </a>
                    </div>
                    <?php endif; ?>
                    <?php if ($canSee('message')) : ?>
                    <div class="col">
                        <a href="<?php echo Route::_('index.php?option=com_proclaim&amp;view=cwmmessages'); ?>"
                           title="<?php echo Text::_('JBS_CMN_STUDIES'); ?>" class="cpanel-btn">
                            <i class="icon-book fa-3x"></i>
                            <span><?php echo Text::_('JBS_CMN_STUDIES'); ?></span>
                        </a>
                    </div>
                    <?php endif; ?>
                    <?php if ($canSee('mediafile')) : ?>
                    <div class="col">
                        <a href="<?php echo Route::_('index.php?option=com_proclaim&amp;view=cwmmediafiles'); ?>"
                           title="<?php echo Text::_('JBS_CMN_MEDIA_FILES'); ?>" class="cpanel-btn">
                            <i class="icon-video fa-3x"></i>
                            <span><?php echo Text::_('JBS_CMN_MEDIA_FILES'); ?></span>
                        </a>
                    </div>
                    <?php endif; ?>
                    <?php if ($canSee('teacher')) : ?>
                    <div class="col">
                        <a href="<?php echo Route::_('index.php?option=com_proclaim&amp;view=cwmteachers'); ?>"
                           title="<?php echo Text::_('JBS_CMN_TEACHERS'); ?>" class="cpanel-btn">
                            <i class="icon-user fa-3x"></i>
                            <span><?php echo Text::_('JBS_CMN_TEACHERS'); ?></span>
                        </a>
                    </div>
                    <?php endif; ?>
                    <?php if ($canSee('serie')) : ?>
                    <div class="col">
                        <a href="<?php echo Route::_('index.php?option=com_proclaim&amp;view=cwmseries'); ?>"
                           title="<?php echo Text::_('JBS_CMN_SERIES'); ?>" class="cpanel-btn">
                            <i class="icon-tree-2 fa-3x"></i>
                            <span><?php echo Text::_('JBS_CMN_SERIES'); ?></span>
                        </a>
                    </div>
                    <?php endif; ?>
                    <?php if ($advanced && $canSee('messagetype')) : ?>
                    <div class="col">
                        <a href="<?php echo Route::_('index.php?option=com_proclaim&amp;view=cwmmessagetypes'); ?>"
                           title="<?php echo Text::_('JBS_CMN_MESSAGETYPES'); ?>" class="cpanel-btn">
                            <i class="icon-list-2 fa-3x"></i>
                            <span><?php echo Text::_('JBS_CMN_MESSAGETYPES'); ?></span>
                        </a>
                    </div>
                    <?php endif; ?>
                    <?php if ($advanced && $canSee('location')) : ?>
                    <div class="col">
                        <a href="<?php echo Route::_('index.php?option=com_proclaim&amp;view=cwmlocations'); ?>"
                           title="<?php echo Text::_('JBS_CMN_LOCATIONS'); ?>" class="cpanel-btn">
                            <i class="icon-home fa-3x"></i>
                            <span><?php echo Text::_('JBS_CMN_LOCATIONS'); ?></span>
                        </a>
                    </div>
                    <?php endif; ?>
                    <?php if ($advanced && $canSee('topic')) : ?>
                    <div class="col">
                        <a href="<?php echo Route::_('index.php?option=com_proclaim&amp;view=cwmtopics'); ?>"
                           title="<?php echo Text::_('JBS_CMN_TOPICS'); ?>" class="cpanel-btn">
                            <i class="icon-tags fa-3x"></i>
                            <span><?php echo Text::_('JBS_CMN_TOPICS'); ?></span>
                        </a>
                    </div>
                    <?php if ($advanced && $canSee('comment')) : ?>
                    <div class="col">
                        <a href="<?php echo Route::_('index.php?option=com_proclaim&amp;view=cwmcomments'); ?>"
                           title="<?php echo Text::_('JBS_CMN_COMMENTS'); ?>" class="cpanel-btn">
                            <i class="icon-comments-2 fa-3x"></i>
                            <span><?php echo Text::_('JBS_CMN_COMMENTS'); ?></span>
                        </a>
                    </div>
                    <?php endif; ?>
                    <?php endif; ?>
                    <?php if ($canSee('server')) : ?>
                    <div class="col">
                        <a href="<?php echo Route::_('index.php?option=com_proclaim&amp;view=cwmservers'); ?>"
                           title="<?php echo Text::_('JBS_CMN_SERVERS'); ?>" class="cpanel-btn">
                            <i class="icon-database fa-3x"></i>
                            <span><?php echo Text::_('JBS_CMN_SERVERS'); ?></span>
                        </a>
                    </div>
                    <?php endif; ?>
                    <?php if ($canSee('podcast')) : ?>
                    <div class="col">
                        <a href="<?php echo Route::_('index.php?option=com_proclaim&amp;view=cwmpodcasts'); ?>"
                           title="<?php echo Text::_('JBS_CMN_PODCASTS'); ?>" class="cpanel-btn">
                            <i class="fa-solid fa-podcast fa-3x"></i>
                            <span><?php echo Text::_('JBS_CMN_PODCASTS'); ?></span>
                        </a>
                    </div>
                    <?php endif; ?>
                    <?php if ($cpanelUser->authorise('core.manage', 'com_proclaim')) : ?>
                    <div class="col">
                        <a href="<?php echo Route::_('index.php?option=com_proclaim&amp;view=cwmanalytics'); ?>"
                           title="<?php echo Text::_('JBS_ANA_ANALYTICS'); ?>" class="cpanel-btn">
                            <i class="fa-solid fa-chart-bar fa-3x"></i>
                            <span><?php echo Text::_('JBS_ANA_ANALYTICS'); ?></span>
                        </a>
                    </div>
                    <?php endif; ?>
                    <?php if ($advanced) : ?>
                    <?php if ($canSee('template')) : ?>
                    <div class="col">
                        <a href="<?php echo Route::_('index.php?option=com_proclaim&amp;view=cwmtemplates'); ?>"
                           title="<?php echo Text::_('JBS_CMN_TEMPLATES'); ?>" class="cpanel-btn">
                            <i class="icon-grid fa-3x"></i>
                            <span><?php echo Text::_('JBS_CMN_TEMPLATES'); ?></span>
                        </a>
                    </div>
                    <?php endif; ?>
                    <?php if ($canSee('templatecode')) : ?>
                    <div class="col">
                        <a href="<?php echo Route::_('index.php?option=com_proclaim&amp;view=cwmtemplatecodes'); ?>"
                           title="<?php echo Text::_('JBS_CMN_TEMPLATECODE'); ?>" class="cpanel-btn">
                            <i class="fa-solid fa-file-code fa-3x"></i>
                            <span><?php echo Text::_('JBS_CMN_TEMPLATECODE'); ?></span>
                        </a>
                    </div>
                    <?php endif; ?>
                    <?php
                    // The action log lives in com_actionlogs, so the permission
                    // that matters is that component's -- the dispatcher refuses
                    // anyone without core.manage on it, and a Proclaim-only
                    // editor has no reason to hold that.
                    if (ComponentHelper::isEnabled('com_actionlogs')
                        && $cpanelUser->authorise('core.manage', 'com_actionlogs')) : ?>
                    <div class="col">
                        <a href="<?php echo Route::_('index.php?option=com_actionlogs&view=actionlogs&filter[extension]=com_proclaim'); ?>"
                           title="<?php echo Text::_('JBS_CPANEL_ACTIONLOG_TITLE'); ?>" class="cpanel-btn">
                            <i class="icon-list-2 fa-3x"></i>
                            <span><?php echo Text::_('JBS_CPANEL_ACTIONLOG_TITLE'); ?></span>
                        </a>
                    </div>
                    <?php endif; ?>
                    <?php endif; ?>
                </div>
            </div>
        </div>
        <div class="clearfix" style="margin:10px;"></div>
        <!-- BEGIN: YOUTUBE API HEALTH -->
        <?php
        if ($isAdmin) :
            $ytServers = [];

            try {
                $cpDb    = Factory::getContainer()->get(DatabaseInterface::class);
                $cpQuery = $cpDb->createQuery()
                    ->select([$cpDb->quoteName('id'), $cpDb->quoteName('server_name'), $cpDb->quoteName('params')])
                    ->from($cpDb->quoteName('#__bsms_servers'))
                    ->where($cpDb->quoteName('type') . ' = ' . $cpDb->quote('youtube'))
                    ->where($cpDb->quoteName('published') . ' = 1');
                $cpDb->setQuery($cpQuery);
                $cpServers = $cpDb->loadObjectList();

                foreach ($cpServers as $cpSrv) {
                    $cpParams   = new \Joomla\Registry\Registry($cpSrv->params);
                    $cpSrvId    = (int) $cpSrv->id;
                    $cpBudget   = max(1, (int) $cpParams->get('youtube_daily_quota', 10000));
                    $cpUsed     = CwmyoutubeQuota::getUsedToday($cpSrvId);
                    $cpPctUsed  = $cpBudget > 0 ? round(($cpUsed / $cpBudget) * 100) : 0;

                    $ytServers[] = [
                        'id'      => $cpSrvId,
                        'name'    => $cpSrv->server_name,
                        'budget'  => $cpBudget,
                        'used'    => $cpUsed,
                        'pctUsed' => min(100, $cpPctUsed),
                    ];
                }
            } catch (\Exception $e) {
                // DB not available
            }

            if (!empty($ytServers)) :
        ?>
        <div class="col-12 mb-3">
            <div class="card">
                <div class="card-body">
                    <div class="d-flex justify-content-between align-items-center mb-2">
                        <h5 class="card-title mb-0">
                            <i class="fa-brands fa-youtube text-danger me-1" aria-hidden="true"></i>
                            <?php echo Text::_('JBS_ADM_YOUTUBE_QUOTA_STATUS'); ?>
                        </h5>
                        <a href="<?php echo Route::_('index.php?option=com_proclaim&view=cwmadmin'); ?>#youtubelog"
                           class="btn btn-sm btn-outline-secondary">
                            <?php echo Text::_('JBS_CPL_YT_VIEW_DETAILS'); ?>
                        </a>
                    </div>
                    <div class="row g-3">
                        <?php foreach ($ytServers as $ytS) :
                            $barClass = $ytS['pctUsed'] >= 90 ? 'bg-danger' : ($ytS['pctUsed'] >= 70 ? 'bg-warning' : 'bg-success');
                        ?>
                        <div class="col-md-6 col-lg-4">
                            <div class="d-flex justify-content-between small mb-1">
                                <span><?php echo htmlspecialchars($ytS['name'], ENT_QUOTES, 'UTF-8'); ?></span>
                                <span class="<?php echo $ytS['pctUsed'] >= 80 ? 'text-danger fw-bold' : 'text-body-secondary'; ?>">
                                    <?php echo $ytS['pctUsed']; ?>%
                                    <?php if ($ytS['pctUsed'] >= 80) : ?>
                                        <i class="icon-warning-circle" aria-hidden="true"></i>
                                    <?php endif; ?>
                                </span>
                            </div>
                            <div class="progress" style="height: 8px;" role="progressbar"
                                 aria-valuenow="<?php echo $ytS['pctUsed']; ?>" aria-valuemin="0" aria-valuemax="100"
                                 aria-label="<?php echo htmlspecialchars($ytS['name'], ENT_QUOTES, 'UTF-8'); ?>">
                                <div class="progress-bar <?php echo $barClass; ?>"
                                     style="width: <?php echo $ytS['pctUsed']; ?>%"></div>
                            </div>
                            <div class="text-body-secondary" style="font-size: 0.75rem;">
                                <?php echo Text::sprintf('JBS_ADM_YOUTUBE_QUOTA_USED', number_format($ytS['used']), number_format($ytS['budget'])); ?>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>
        </div>
        <?php
            endif; // !empty($ytServers)
        endif; // $isAdmin
        ?>
        <!-- BEGIN: STATS -->
        <?php if ($isAdmin) : ?>
        <div class="fbstatscover d-none d-md-block">
            <h1 class="text-center"><?php echo Text::_('JBS_CPL_GENERAL_STAT'); ?></h1>
            <table class="table table-striped table-responsive table-hover">
                <colgroup>
                    <col class="col1">
                    <col class="col2">
                    <col class="col2">
                    <col class="col2">
                </colgroup>
                <thead class="thead-light">
                <tr>
                    <th><?php echo Text::_('JBS_CPL_STATISTIC'); ?></th>
                    <th><?php echo Text::_('JBS_CPL_PUBLISHED'); ?></th>
                    <th><?php echo Text::_('JBS_CPL_ARCHIVED'); ?></th>
                    <th><?php echo Text::_('JBS_CPL_TOTAL'); ?></th>
                </tr>
                </thead>
                <?php
        $yesterday = mktime(0, 0, 0, date("m"), date("d") - 1, date("Y"));
$lastmonth         = mktime(0, 0, 0, date("m") - 1, date("d"), date("Y") - 1);
$today             = mktime(0, 0, 0, date("m"), date("d"), date("Y"));

// Entity state counts
$entityStats = [
    ['label' => 'JBS_CPL_TOTAL_MESSAGES', 'table' => '#__bsms_studies'],
    ['label' => 'JBS_CPL_TOTAL_MEDIA_FILES', 'table' => '#__bsms_mediafiles'],
    ['label' => 'JBS_CPL_TOTAL_COMMENTS', 'table' => '#__bsms_comments'],
    ['label' => 'JBS_CPL_TOTAL_TOPICS', 'table' => '#__bsms_topics'],
];
?>
                <tbody>
                <?php foreach ($entityStats as $entity) : ?>
                <tr>
                    <td><?php echo Text::_($entity['label']); ?></td>
                    <td><strong><?php echo CwmcountHelper::getCountByState($entity['table'], 1); ?></strong></td>
                    <td><strong><?php echo CwmcountHelper::getCountByState($entity['table'], 2); ?></strong></td>
                    <td><strong><?php echo CwmcountHelper::getTotalCount($entity['table']); ?></strong></td>
                </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <table class="table table-striped table-responsive table-hover mt-3">
                <colgroup>
                    <col class="col1">
                    <col class="col2">
                    <col class="col1">
                    <col class="col2">
                </colgroup>
                <thead class="thead-light">
                <tr>
                    <th><?php echo Text::_('JBS_CPL_STATISTIC'); ?></th>
                    <th><?php echo Text::_('JBS_CPL_VALUE'); ?></th>
                    <th><?php echo Text::_('JBS_CPL_STATISTIC'); ?></th>
                    <th><?php echo Text::_('JBS_CPL_VALUE'); ?></th>
                </tr>
                </thead>
                <tbody>
                <tr>
                    <td><?php echo Text::_('JBS_CPL_TOP5_STUDIES_HITS'); ?></td>
                    <td><strong><?php echo Cwmstats::getTopStudies(); ?></strong></td>
                    <td><?php echo Text::_('JBS_CPL_TOP5_STUDIES_HITS_90DAYS'); ?></td>
                    <td><strong><?php echo Cwmstats::getTopThirtyDays(); ?></strong></td>
                </tr>
                <tr>
                    <td><?php echo Text::_('JBS_CPL_TOTAL_DOWNLOADS'); ?></td>
                    <td><strong><?php echo Cwmstats::getTotalDownloads(); ?></strong></td>
                    <td><?php echo Text::_('JBS_CPL_TOP5_DOWNLOADS'); ?></td>
                    <td><strong><?php echo Cwmstats::getTopDownloads(); ?></strong></td>
                </tr>
                <tr>
                    <td><?php echo Text::_('JBS_CPL_TOP5_DOWNLOADS_LAST_90DAYS'); ?></td>
                    <td><strong><?php echo Cwmstats::getDownloadsLastThreeMonths(); ?></strong></td>
                    <td></td>
                    <td></td>
                </tr>
                <tr>
                    <td><?php echo Text::_('JBS_CPL_TOP_STUDIES_HITS_PLAYS_DOWNLOADS'); ?></td>
                    <td><strong><?php echo Cwmstats::getTopScore(); ?></strong></td>
                    <td></td>
                    <td></td>
                </tr>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
        <div style="clear: both;"></div>
    </div>
    <?php
    echo HTMLHelper::_('form.token'); ?>
</form>
