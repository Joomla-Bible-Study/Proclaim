<?php

/**
 * @package    Proclaim.Admin
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 */

namespace CWM\Component\Proclaim\Administrator\Controller;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;

// phpcs:enable PSR1.Files.SideEffects

use CWM\Component\Proclaim\Administrator\Controller\Trait\CwmJsonResponseTrait;
use CWM\Component\Proclaim\Administrator\Helper\CwmproclaimHelper;
use CWM\Component\Proclaim\Administrator\Lib\Cwmdemocontent;
use CWM\Component\Proclaim\Administrator\Lib\Cwmimportremover;
use CWM\Component\Proclaim\Administrator\Model\CwmsetupwizardModel;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\Controller\BaseController;
use Joomla\CMS\Session\Session;

/**
 * Setup Wizard controller — multi-step first-run configuration.
 *
 * Non-AJAX tasks render the wizard page; AJAX tasks return JSON.
 *
 * @since  10.3.0
 */
class CwmsetupwizardController extends BaseController
{
    use CwmJsonResponseTrait;

    /**
     * The language keys for demo content refused over a duplicate, one for
     * each importer section and the field the existing record shares.
     *
     * @var    list<string>
     * @since  11.0.0-beta1
     */
    private const array DEMO_CONFLICT_KEYS = [
        'JBS_WIZARD_DEMO_CONTENT_CONFLICT_SERVERS_TITLE',
        'JBS_WIZARD_DEMO_CONTENT_CONFLICT_TEACHERS_TITLE',
        'JBS_WIZARD_DEMO_CONTENT_CONFLICT_TEACHERS_ALIAS',
        'JBS_WIZARD_DEMO_CONTENT_CONFLICT_SERIES_TITLE',
        'JBS_WIZARD_DEMO_CONTENT_CONFLICT_SERIES_ALIAS',
        'JBS_WIZARD_DEMO_CONTENT_CONFLICT_MESSAGES_TITLE',
        'JBS_WIZARD_DEMO_CONTENT_CONFLICT_MESSAGES_ALIAS',
        'JBS_WIZARD_DEMO_CONTENT_CONFLICT_LOCATIONS_TITLE',
        'JBS_WIZARD_DEMO_CONTENT_CONFLICT_FILES_DEST',
    ];

    /**
     * @var    string
     * @since  10.3.0
     */
    protected string $view_list = 'cwmsetupwizard';

    /**
     * @var    string
     * @since  10.3.0
     */
    protected $default_view = 'cwmsetupwizard';

    /**
     * Route tasks — allow only known tasks.
     *
     * @param   string  $task  Task name.
     *
     * @return  mixed
     *
     * @throws  \Exception
     * @since   10.3.0
     */
    public function execute($task): mixed
    {
        $allowed = ['display', 'apply', 'applyAi', 'dismiss', 'dismissAi', 'dismissChecklist', 'getStepData', 'removeDemoContent'];

        if (!\in_array($task, $allowed, true)) {
            $task = 'display';
        }

        return parent::execute($task);
    }

    /**
     * Display the wizard page.
     *
     * @param   bool   $cachable   Whether the view output can be cached.
     * @param   array  $urlparams  URL parameters.
     *
     * @return  static
     *
     * @throws  \Exception
     * @since   10.3.0
     */
    public function display($cachable = false, $urlparams = []): static
    {
        Factory::getApplication()->getInput()->set('view', 'cwmsetupwizard');

        return parent::display($cachable, $urlparams);
    }

    /**
     * Apply the wizard configuration (AJAX).
     *
     * @return  void
     *
     * @throws  \Exception
     * @since   10.3.0
     */
    public function apply(): void
    {
        if (!Session::checkToken()) {
            $this->sendJsonResponse(false, Text::_('JINVALID_TOKEN'));
        }

        $app = Factory::getApplication();

        if (!$app->getIdentity()->authorise('core.admin', 'com_proclaim')) {
            $this->sendJsonResponse(false, Text::_('JERROR_ALERTNOAUTHOR'));
        }

        $rawData = $app->getInput()->post->get('wizard_data', '{}', 'raw');

        try {
            $data = json_decode($rawData, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            $this->sendJsonResponse(false, Text::_('JINVALID_TOKEN'));

            return;
        }

        if (!\is_array($data)) {
            $this->sendJsonResponse(false, 'Invalid wizard data.');

            return;
        }

        // Sanitize inputs
        $sanitized = [
            'ministry_style' => \in_array($data['ministry_style'] ?? '', ['simple', 'full_media', 'multi_campus'], true)
                ? $data['ministry_style'] : 'simple',
            'org_name'              => trim((string) ($data['org_name'] ?? '')),
            'teacher_name'          => trim((string) ($data['teacher_name'] ?? '')),
            'default_bible_version' => preg_replace('/[^a-zA-Z0-9_-]/', '', (string) ($data['default_bible_version'] ?? 'kjv')),
            'provider_getbible'     => (int) ($data['provider_getbible'] ?? 1),
            'provider_api_bible'    => (int) ($data['provider_api_bible'] ?? 0),
            'api_bible_api_key'     => preg_replace('/[^a-zA-Z0-9_-]/', '', (string) ($data['api_bible_api_key'] ?? '')),
            'uploadpath'            => trim((string) ($data['uploadpath'] ?? '/images/biblestudy/media/')),
            'metadesc'              => trim((string) ($data['metadesc'] ?? '')),
            'primary_media'         => \in_array($data['primary_media'] ?? '', ['local', 'youtube', 'vimeo', 'direct'], true)
                ? $data['primary_media'] : 'local',
            'create_sample_content' => !empty($data['create_sample_content']),
            'fetch_demo_content'    => !empty($data['fetch_demo_content']),
            'use_default_images'    => !empty($data['use_default_images']),
            'enable_ai'             => !empty($data['enable_ai']),
            'enable_podcast'        => !empty($data['enable_podcast']),
            'enable_backup'         => !empty($data['enable_backup']),
            'enable_comments'       => !empty($data['enable_comments']),
            'social_sharing'        => !empty($data['social_sharing']),
            'analytics_enabled'     => (int) ($data['analytics_enabled'] ?? 1),
            'studylistlimit'        => (int) ($data['studylistlimit'] ?? 20),
            'download_button_text'  => trim((string) ($data['download_button_text'] ?? 'Listen')),
            'gdpr_mode'             => (int) ($data['gdpr_mode'] ?? 0),
            // Podcast details
            'podcast_title'       => trim((string) ($data['podcast_title'] ?? '')),
            'podcast_description' => trim((string) ($data['podcast_description'] ?? '')),
            'podcast_author'      => trim((string) ($data['podcast_author'] ?? '')),
            'podcast_email'       => filter_var(trim((string) ($data['podcast_email'] ?? '')), FILTER_SANITIZE_EMAIL),
            // Simple mode template
            'simple_mode_template' => \in_array($data['simple_mode_template'] ?? '', ['simple_mode1', 'simple_mode2'], true)
                ? $data['simple_mode_template'] : 'simple_mode1',
            'simplegridtextoverlay' => (int) ($data['simplegridtextoverlay'] ?? 1),
            // Platform API keys
            'youtube_api_key'    => preg_replace('/[^a-zA-Z0-9_-]/', '', (string) ($data['youtube_api_key'] ?? '')),
            'youtube_channel_id' => preg_replace('/[^a-zA-Z0-9_-]/', '', (string) ($data['youtube_channel_id'] ?? '')),
            'vimeo_access_token' => preg_replace('/[^a-zA-Z0-9_-]/', '', (string) ($data['vimeo_access_token'] ?? '')),
            // Location details
            'location_address'  => trim((string) ($data['location_address'] ?? '')),
            'location_city'     => trim((string) ($data['location_city'] ?? '')),
            'location_state'    => trim((string) ($data['location_state'] ?? '')),
            'location_postcode' => trim((string) ($data['location_postcode'] ?? '')),
            'location_phone'    => trim((string) ($data['location_phone'] ?? '')),
        ];

        // The AI step's fields count only with AI Assist switched on.
        if ($sanitized['enable_ai']) {
            $ai = self::sanitizeAi($data);

            if ($ai['ai_key_invalid']) {
                $this->sendJsonResponse(false, Text::_('JBS_WIZARD_AI_KEY_INVALID'));

                return;
            }

            unset($ai['ai_key_invalid']);
            $sanitized += $ai;
        }

        /** @var CwmsetupwizardModel $model */
        $model = $this->getModel('Cwmsetupwizard');

        try {
            $summary = $model->applyWizard($sanitized);

            // Multi-Campus: redirect to Location Access Wizard for group mapping
            $redirect = ($sanitized['ministry_style'] === 'multi_campus')
                ? 'index.php?option=com_proclaim&view=cwmlocationwizard'
                : 'index.php?option=com_proclaim&view=cwmcpanel';

            $message = ($sanitized['ministry_style'] === 'multi_campus')
                ? Text::_('JBS_WIZARD_SETUP_SUCCESS_CAMPUS')
                : Text::_('JBS_WIZARD_SETUP_SUCCESS');

            // Soft-failure has to be visible, not just non-fatal — an admin
            // who asked for the demo content and didn't get it needs to know,
            // even though the rest of setup succeeded regardless.
            $demoStatus = $summary['demo_content']['status'] ?? null;
            $warning    = null;

            if ($demoStatus === 'failed') {
                $warning = $this->demoConflictWarning($summary['demo_content']['conflict'] ?? null)
                    ?? Text::sprintf('JBS_WIZARD_DEMO_CONTENT_FAILED', $summary['demo_content']['reason'] ?? 'unknown');
            } elseif ($demoStatus === 'skipped' && ($summary['demo_content']['reason'] ?? '') === 'already_imported') {
                $warning = Text::_('JBS_WIZARD_DEMO_CONTENT_ALREADY');
            }

            $this->sendJsonResponse(true, $message, [
                'summary'  => $summary,
                'redirect' => $redirect,
                'warning'  => $warning,
            ]);
        } catch (\RuntimeException $e) {
            $this->sendJsonResponse(false, $e->getMessage() ?: Text::_('JERROR_AN_ERROR_HAS_OCCURRED'));
        }
    }

    /**
     * The warning for demo content refused because the site already has a
     * record or file one of its entries would duplicate: what it is, its
     * name, and how to clear it.
     *
     * @param   mixed  $conflict  The fetcher's `conflict`: section, field and value.
     *
     * @return  ?string  The warning, or null when there is no conflict this
     *                   method can describe.
     *
     * @since   11.0.0-beta1
     */
    private function demoConflictWarning(mixed $conflict): ?string
    {
        if (!\is_array($conflict) || !\is_string($conflict['value'] ?? null)) {
            return null;
        }

        $key = 'JBS_WIZARD_DEMO_CONTENT_CONFLICT_'
            . strtoupper((string) ($conflict['section'] ?? '') . '_' . (string) ($conflict['field'] ?? ''));

        if (!\in_array($key, self::DEMO_CONFLICT_KEYS, true)) {
            return null;
        }

        return Text::sprintf($key, htmlspecialchars($conflict['value'], ENT_QUOTES, 'UTF-8'));
    }

    /**
     * Save AI Assist's settings from the AI step on its own, the page the prompt shown
     * after an update opens, then return to the control panel.
     *
     * @return  void
     *
     * @throws  \Exception
     * @since   10.7.16
     */
    public function applyAi(): void
    {
        $this->checkToken();

        $app = Factory::getApplication();

        if (!$app->getIdentity()->authorise('core.admin', 'com_proclaim')) {
            $this->setRedirect('index.php?option=com_proclaim&view=cwmcpanel', Text::_('JERROR_ALERTNOAUTHOR'), 'error');

            return;
        }

        $ai = self::sanitizeAi((array) $app->getInput()->post->get('ai', [], 'array'));

        if ($ai['ai_key_invalid']) {
            $this->setRedirect(
                'index.php?option=com_proclaim&view=cwmsetupwizard&layout=ai',
                Text::_('JBS_WIZARD_AI_KEY_INVALID'),
                'error'
            );

            return;
        }

        unset($ai['ai_key_invalid']);

        /** @var CwmsetupwizardModel $model */
        $model = $this->getModel('Cwmsetupwizard');
        $model->applyAi($ai);

        $this->setRedirect('index.php?option=com_proclaim&view=cwmcpanel', Text::_('JBS_WIZARD_AI_SAVED'));
    }

    /**
     * Dismiss the AI Assist prompt shown after an update, then return to the control panel.
     *
     * @return  void
     *
     * @throws  \Exception
     * @since   10.7.16
     */
    public function dismissAi(): void
    {
        $this->checkToken('get');

        if (!Factory::getApplication()->getIdentity()->authorise('core.admin', 'com_proclaim')) {
            $this->setRedirect('index.php?option=com_proclaim&view=cwmcpanel', Text::_('JERROR_ALERTNOAUTHOR'), 'error');

            return;
        }

        /** @var CwmsetupwizardModel $model */
        $model = $this->getModel('Cwmsetupwizard');
        $model->dismissAiPrompt();

        $this->setRedirect('index.php?option=com_proclaim&view=cwmcpanel');
    }

    /**
     * The AI step's fields, checked. The provider and voice come from their lists, and
     * the tradition and sources are plain text. The API key is kept only when it holds
     * just the characters provider keys use, at a key's length, so a key mangled in
     * copying, or a password the browser filled in, is refused rather than saved.
     *
     * @param   array  $data  The submitted fields
     *
     * @return  array  The fields, with ai_key_invalid true when a key was refused
     *
     * @since   10.7.16
     */
    public static function sanitizeAi(array $data): array
    {
        $key   = trim((string) ($data['ai_api_key'] ?? ''));
        $valid = $key === '' || preg_match('/^[A-Za-z0-9_-]{20,256}$/', $key) === 1;

        return [
            'ai_provider' => \in_array($data['ai_provider'] ?? '', CwmsetupwizardModel::AI_PROVIDERS, true)
                ? $data['ai_provider'] : CwmsetupwizardModel::AI_PROVIDERS[0],
            'ai_voice' => \in_array($data['ai_voice'] ?? '', CwmsetupwizardModel::AI_VOICES, true)
                ? $data['ai_voice'] : CwmsetupwizardModel::AI_VOICES[0],
            'ai_api_key'     => $valid ? $key : '',
            'ai_key_invalid' => !$valid,
            'ai_tradition'   => CwmproclaimHelper::stripMarkup(trim((string) ($data['ai_tradition'] ?? ''))),
            'ai_sources'     => CwmproclaimHelper::stripMarkup(trim((string) ($data['ai_sources'] ?? ''))),
        ];
    }

    /**
     * Dismiss the wizard without applying changes (AJAX).
     *
     * @return  void
     *
     * @throws  \Exception
     * @since   10.3.0
     */
    public function dismiss(): void
    {
        if (!Session::checkToken()) {
            $this->sendJsonResponse(false, Text::_('JINVALID_TOKEN'));
        }

        if (!Factory::getApplication()->getIdentity()->authorise('core.admin', 'com_proclaim')) {
            $this->sendJsonResponse(false, Text::_('JERROR_ALERTNOAUTHOR'));
        }

        /** @var CwmsetupwizardModel $model */
        $model = $this->getModel('Cwmsetupwizard');

        try {
            $model->dismiss();
            $this->sendJsonResponse(true, Text::_('JBS_WIZARD_DISMISSED'));
        } catch (\RuntimeException $e) {
            $this->sendJsonResponse(false, $e->getMessage() ?: Text::_('JERROR_AN_ERROR_HAS_OCCURRED'));
        }
    }

    /**
     * Dismiss the post-wizard checklist (non-AJAX, redirects to cpanel).
     *
     * @return  void
     *
     * @throws  \Exception
     * @since   10.3.0
     */
    public function dismissChecklist(): void
    {
        if (!Session::checkToken('get') && !Session::checkToken()) {
            $this->setRedirect('index.php?option=com_proclaim&view=cwmcpanel', Text::_('JINVALID_TOKEN'), 'error');

            return;
        }

        if (!Factory::getApplication()->getIdentity()->authorise('core.admin', 'com_proclaim')) {
            throw new \RuntimeException(Text::_('JERROR_ALERTNOAUTHOR'));
        }

        /** @var CwmsetupwizardModel $model */
        $model = $this->getModel('Cwmsetupwizard');
        $model->dismissChecklist();

        $this->setRedirect('index.php?option=com_proclaim&view=cwmcpanel');
    }

    /**
     * Remove the demo content the wizard imported, then return to the control
     * panel with what was deleted and what was kept.
     *
     * The removal works out its own plan; nothing from the request names what
     * to delete.
     *
     * @return  void
     *
     * @throws  \Exception
     * @since   11.0.0-beta1
     */
    public function removeDemoContent(): void
    {
        $this->checkToken();

        $app = Factory::getApplication();

        if (!$app->getIdentity()->authorise('core.admin', 'com_proclaim')) {
            throw new \RuntimeException(Text::_('JERROR_ALERTNOAUTHOR'), 403);
        }

        $this->setRedirect('index.php?option=com_proclaim&view=cwmcpanel');

        if (!Cwmdemocontent::isInstalled()) {
            $app->enqueueMessage(Text::_('JBS_CPL_DEMO_CONTENT_NONE'), 'info');

            return;
        }

        try {
            $result = Cwmdemocontent::remove();
        } catch (\Throwable $e) {
            $app->enqueueMessage(Text::sprintf('JBS_CPL_DEMO_CONTENT_FAILED', htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8')), 'error');

            return;
        }

        $app->enqueueMessage(Text::plural('JBS_CPL_DEMO_CONTENT_REMOVED_N', $result['removed']), 'message');

        $refused = [];
        $kept    = [];

        foreach ($result['kept'] as $entry) {
            // A kept record's image files are kept with it; name the records.
            if ($entry['type'] === 'files') {
                continue;
            }

            $line = htmlspecialchars($entry['name'], ENT_QUOTES, 'UTF-8') . ' (' . htmlspecialchars($entry['reason'], ENT_QUOTES, 'UTF-8') . ')';

            if (\in_array($entry['reason'], [Cwmimportremover::REASON_REFUSED, Cwmimportremover::REASON_NOT_IMPORTED], true)) {
                $refused[] = $line;
            } else {
                $kept[] = $line;
            }
        }

        if ($kept !== []) {
            $app->enqueueMessage(Text::sprintf('JBS_CPL_DEMO_CONTENT_KEPT', implode('; ', $kept)), 'info');
        }

        if ($result['retry']) {
            $app->enqueueMessage(Text::sprintf('JBS_CPL_DEMO_CONTENT_RETRY', implode('; ', $refused)), 'warning');
        }
    }

    /**
     * Return current wizard state as JSON (AJAX).
     *
     * @return  void
     *
     * @throws  \Exception
     * @since   10.3.0
     */
    public function getStepData(): void
    {
        if (!Session::checkToken('get') && !Session::checkToken()) {
            $this->sendJsonResponse(false, Text::_('JINVALID_TOKEN'));
        }

        /** @var CwmsetupwizardModel $model */
        $model = $this->getModel('Cwmsetupwizard');
        $data  = $model->getCurrentState();

        $this->sendJsonResponse(true, '', $data);
    }
}
