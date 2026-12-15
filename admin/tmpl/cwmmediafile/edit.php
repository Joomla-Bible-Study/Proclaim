<?php

/**
 * Edit
 *
 * @package    Proclaim.Admin
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 * */

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;

// phpcs:enable PSR1.Files.SideEffects

use Joomla\CMS\Factory;
use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Layout\LayoutHelper;
use Joomla\CMS\Session\Session;

/** @var CWM\Component\Proclaim\Administrator\View\Cwmmediafile\HtmlView $this */

$input = Factory::getApplication()->getInput();

// Set up defaults
if ($input->getInt('id')) {
    $study_id   = $this->item->study_id;
    $createdate = $this->item->createdate;
    $podcast_id = $this->item->podcast_id;
} else {
    $study_id   = $this->options->study_id;
    $createdate = $this->options->createdate;
    $podcast_id = $this->admin_params->get('podcast');
}

// Playlist memberships are derived from the junction by the model (and may be
// auto-filled from the Message's Series on a new file) — an array either way.
$playlist_id = !empty($this->item->playlist_id) ? $this->item->playlist_id : [];

$new = ($this->item->id === '0' || empty($this->item->id));

// Determine if we should show the server picker modal
$showServerPicker = $new && $this->addon === null;

$wa = $this->getDocument()->getWebAssetManager();
$wa->useScript('keepalive')
    ->useScript('form.validate')
    ->useScript('com_proclaim.mediafile-edit');

// Pass config to JavaScript
$this->getDocument()->addScriptOptions('com_proclaim.mediafile', [
    'token'                 => Session::getFormToken(),
    'isNew'                 => $new,
    'showServerPicker'      => $showServerPicker,
    'validationFailed'      => Text::_('JGLOBAL_VALIDATION_FORM_FAILED'),
    'switchWarning'         => Text::_('JBS_MED_SERVER_TYPE_CHANGE_WARNING'),
    'loadingAddon'          => Text::_('JBS_MED_LOADING_ADDON'),
    'switchLoading'         => Text::_('JBS_MED_SERVER_SWITCH_LOADING'),
    'selectServerTitle'     => Text::_('JBS_MED_SELECT_SERVER_TITLE'),
    'selectServerDesc'      => Text::_('JBS_MED_SELECT_SERVER_DESC'),
    'serverTypeLocalDesc'   => Text::_('JBS_MED_SERVER_TYPE_LOCAL_DESC'),
    'serverTypeDirectDesc'  => Text::_('JBS_MED_SERVER_TYPE_DIRECT_DESC'),
    'serverTypeYoutubeDesc' => Text::_('JBS_MED_SERVER_TYPE_YOUTUBE_DESC'),
    'serverTypeLegacyDesc'  => Text::_('JBS_MED_SERVER_TYPE_LEGACY_DESC'),
    'selectLabel'           => Text::_('JSELECT'),
    'clearLabel'            => Text::_('JCLEAR'),
    'redetectUrl'           => 'index.php?option=com_proclaim&task=cwmpodcasts.fixSingleMetadata'
        . '&media_id=' . (int) $this->item->id . '&force=1&' . Session::getFormToken() . '=1',
    'redetectWorking' => Text::_('JBS_MED_REDETECT_METADATA_WORKING'),
    'redetectFailed'  => Text::_('JBS_MED_REDETECT_METADATA_FAILED'),
]);

$this->useCoreUI = true;

// Platform integration for Chapters & Tracks tab (addon-driven)
$addonSupportsChapters = $this->addon !== null && $this->addon->supportsChapters();
$addonSupportsCaptions = $this->addon !== null && $this->addon->supportsCaptions();
$serverType            = $this->state ? strtolower($this->state->get('type', '')) : '';

if (($addonSupportsChapters || $addonSupportsCaptions) && !$new) {
    $wa->useScript('com_proclaim.cwm-youtube-tracks');

    // Check if OAuth is connected (for platforms that need it for write operations)
    $sParams        = $this->state->get('s_params', []);
    $oauthConnected = !empty($sParams['access_token']);

    $this->getDocument()->addScriptOptions('com_proclaim.youtubeTracks', [
        'isYouTube'         => $serverType === 'youtube',
        'supportsChapters'  => $addonSupportsChapters,
        'supportsCaptions'  => $addonSupportsCaptions,
        'addonName'         => ucfirst($serverType),
        'mediaId'           => (int) $this->item->id,
        'oauthConnected'    => $oauthConnected,
        'baseUrl'           => \Joomla\CMS\Uri\Uri::base(),
        'token'             => Session::getFormToken(),
        'toolbarTitle'      => Text::sprintf('JBS_MED_PLATFORM_INTEGRATION', ucfirst($serverType)),
        'importChaptersBtn' => Text::sprintf('JBS_MED_IMPORT_CHAPTERS_PLATFORM', ucfirst($serverType)),
        'listCaptionsBtn'   => Text::sprintf('JBS_MED_DOWNLOAD_CAPTIONS_PLATFORM', ucfirst($serverType)),
        'importing'         => Text::_('JBS_MED_IMPORTING_CHAPTERS'),
        'importSuccess'     => Text::_('JBS_MED_IMPORT_CHAPTERS_SUCCESS'),
        'importFailed'      => Text::_('JBS_MED_IMPORT_CHAPTERS_NONE'),
        'importError'       => Text::_('JBS_MED_IMPORT_CHAPTERS_ERROR'),
        'loadingCaptions'   => Text::_('JBS_MED_LOADING_CAPTIONS'),
        'noCaptions'        => Text::_('JBS_MED_NO_CAPTIONS_FOUND'),
        'captionError'      => Text::_('JBS_MED_CAPTION_ERROR'),
        'downloadBtn'       => Text::_('JBS_MED_DOWNLOAD_VTT'),
        'downloaded'        => Text::_('JBS_MED_CAPTION_ADDED'),
        'oauthRequired'     => Text::_('JBS_MED_OAUTH_REQUIRED_CAPTIONS'),
    ]);
}
?>
<form action="<?php
echo 'index.php?option=com_proclaim&view=cwmmediafile&layout=edit&id=' . (int)$this->item->id; ?>"
      method="post"
      name="adminForm"
      id="adminForm"
      class="form-validate"
      <?php if ($showServerPicker) : ?>data-show-server-picker="true"<?php endif; ?>>
    <div>
        <?php
        echo HTMLHelper::_('uitab.startTabSet', 'myTab', ['active' => 'general']); ?>

        <!-- Begin Content -->
        <?php
        echo HTMLHelper::_('uitab.addTab', 'myTab', 'general', Text::_('JBS_CMN_GENERAL')); ?>
        <div class="row">
            <div class="col-lg-7">
                <?php echo $this->form->renderField('study_id', null, $study_id); ?>
                <?php echo $this->form->renderField('server_id', null, $this->item->server_id); ?>
                <?php echo $this->form->renderField('podcast_id', null, $podcast_id); ?>

                <?php
                // Playlists exist only for platforms whose addon reports the capability
                // (YouTube, Vimeo) — elsewhere the picker can only ever come up empty.
                // Rendered hidden rather than omitted so an existing assignment still
                // posts back instead of being silently cleared, and so the server-change
                // handler can reveal it without a page reload.
                $supportsPlaylists = $this->addon !== null && $this->addon->supportsPlaylists();
                ?>
                <div id="playlist-field-container"<?php echo $supportsPlaylists ? '' : ' class="d-none"'; ?>>
                    <?php echo $this->form->renderField('playlist_id', null, $playlist_id); ?>
                </div>

                <div id="addon-general-container">
                    <?php if ($this->addon !== null) : ?>
                        <?php echo $this->addon->renderGeneral($this->media_form, $new); ?>
                    <?php elseif (!$showServerPicker) : ?>
                        <div class="alert alert-info">
                            <?php echo Text::_('JBS_MED_SELECT_SERVER_FIRST'); ?>
                        </div>
                    <?php endif; ?>
                </div>

                <?php if ($this->credit_form !== null) : ?>
                    <?php echo $this->credit_form->renderFieldset('credit'); ?>
                <?php endif; ?>

                <?php // Re-reads size, MIME type and duration from the file. Needs a
                      // saved record to act on, and something to read them from.?>
                <?php if (!$new && $this->addon !== null) : ?>
                    <div class="mb-3" id="proclaim-redetect-wrap">
                        <button type="button" class="btn btn-secondary btn-sm" id="proclaim-redetect-btn">
                            <span class="icon-refresh" aria-hidden="true"></span>
                            <span id="proclaim-redetect-label"><?php echo Text::_('JBS_MED_REDETECT_METADATA'); ?></span>
                        </button>
                        <div class="form-text"><?php echo Text::_('JBS_MED_REDETECT_METADATA_DESC'); ?></div>
                        <div id="proclaim-redetect-result" class="mt-2" role="status" aria-live="polite"></div>
                    </div>
                <?php endif; ?>

            </div>
            <div class="col-lg-5">
                <?php echo $this->form->renderField('createdate', null, $createdate); ?>
                <?php echo $this->form->renderField('published'); ?>
                <?php echo $this->form->renderField('access'); ?>
                <?php echo $this->form->renderField('language'); ?>
                <?php echo $this->form->renderField('comment'); ?>
            </div>
        </div>
        <?php
        echo HTMLHelper::_('uitab.endTab'); ?>

        <?php echo HTMLHelper::_('uitab.addTab', 'myTab', 'options', Text::_('JBS_ADDON_MEDIA_OPTIONS_LABEL')); ?>
        <div id="addon-options-content">
            <?php if ($this->addon !== null) : ?>
                <?php echo $this->addon->renderOptionsFields($this->media_form, $new); ?>
            <?php endif; ?>
        </div>
        <?php echo HTMLHelper::_('uitab.endTab'); ?>

        <?php echo HTMLHelper::_('uitab.addTab', 'myTab', 'tracks', Text::_('JBS_MED_CHAPTERS_AND_TRACKS')); ?>
        <div id="tracks-content">
            <?php if ($this->tracks_form !== null) : ?>
                <?php foreach ($this->tracks_form->getFieldsets('params') as $name => $fieldset) : ?>
                    <h3><?php echo Text::_($fieldset->label); ?></h3>
                    <?php foreach ($this->tracks_form->getFieldset($name) as $field) : ?>
                        <?php echo $field->renderField(); ?>
                    <?php endforeach; ?>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
        <?php echo HTMLHelper::_('uitab.endTab'); ?>

        <?php echo LayoutHelper::render('edit.publish_tab', $this); ?>

        <?php echo LayoutHelper::render('edit.permissions_tab', ['form' => $this->form, 'canDo' => $this->canDo, 'tabName' => 'myTab']); ?>

        <?php
        echo HTMLHelper::_('uitab.endTabSet'); ?>

        <?php
        // Load the batch processing form.?>
        <?php
        echo HTMLHelper::_(
            'bootstrap.renderModal',
            'collapseModal',
            [
                'title'  => Text::_('JBS_CMN_BATCH_OPTIONS'),
                'footer' => $this->loadTemplate('converter_footer'),
            ],
            $this->loadTemplate('converter_body')
        ); ?>
    </div>
    <?php
    echo $this->form->getInput('asset_id'); ?>
    <input type="hidden" name="task" value=""/>
    <input type="hidden" name="return" value="<?php
    echo $input->getBase64('return'); ?>"/>
    <?php
    echo HTMLHelper::_('form.token'); ?>
</form>
