<?php

/**
 * @package    Proclaim.Admin
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 */

namespace CWM\Component\Proclaim\Administrator\Model;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;

// phpcs:enable PSR1.Files.SideEffects

use CWM\Component\Proclaim\Administrator\Helper\CwmaiHelper;
use CWM\Component\Proclaim\Administrator\Helper\Cwmalias;
use CWM\Component\Proclaim\Administrator\Helper\CwmDebug;
use CWM\Component\Proclaim\Administrator\Helper\CwmsetupwizardHelper;
use CWM\Component\Proclaim\Administrator\Helper\CwmstudyteacherHelper;
use CWM\Component\Proclaim\Administrator\Lib\Cwmdemocontent;
use CWM\Component\Proclaim\Administrator\Lib\Cwmdemocontentfetcher;
use CWM\Component\Proclaim\Administrator\Lib\Cwmimportmanifest;
use Joomla\CMS\Date\Date;
use Joomla\CMS\Factory;
use Joomla\CMS\Log\Log;
use Joomla\CMS\MVC\Model\BaseDatabaseModel;
use Joomla\CMS\Uri\Uri;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;
use Joomla\Registry\Registry;

/**
 * Setup Wizard model — applies wizard configuration to admin settings,
 * creates default servers, optional sample content, and scheduled tasks.
 *
 * @since  10.3.0
 */
class CwmsetupwizardModel extends BaseDatabaseModel
{
    /**
     * The manifest tag {@see createSampleContent()} records its rows under —
     * a fixed tag, not a per-run one, because the wizard's sample content is
     * a single, one-time set rather than something created repeatedly under
     * distinct tags the way an imported demo set would be.
     *
     * @var string
     * @since  __DEPLOY_VERSION__
     */
    private const string SAMPLE_CONTENT_TAG = 'wizard-sample';

    /**
     * The manifest tag {@see fetchRemoteDemoContent()} records its rows
     * under — fixed, for the same reason as {@see SAMPLE_CONTENT_TAG}, and
     * deliberately distinct from both that tag and from
     * `build/seed-demo-content.php`'s `proclaim-demo-content` tag (a
     * different, thinner, locally-fixtured import used only for E2E
     * seeding) — sharing either would make this import refuse itself on a
     * site the other path already touched.
     *
     * @var string
     * @since  __DEPLOY_VERSION__
     */
    private const string DEMO_CONTENT_TAG = Cwmdemocontent::TAG;

    /**
     * The AI providers the wizard offers, the first being the default.
     *
     * @since  10.7.16
     */
    public const array AI_PROVIDERS = ['claude', 'openai', 'gemini'];

    /**
     * The AI Assist writing voices the wizard offers, the first being the default.
     *
     * @since  10.7.16
     */
    public const array AI_VOICES = ['third_person', 'first_person', 'conversational', 'summary'];

    /**
     * Load the current admin params as a Registry.
     *
     * @return  Registry
     *
     * @since   10.3.0
     */
    private function loadAdminParams(): Registry
    {
        $db    = Factory::getContainer()->get(DatabaseInterface::class);
        $query = $db->createQuery()
            ->select($db->quoteName('params'))
            ->from($db->quoteName('#__bsms_admin'))
            ->where($db->quoteName('id') . ' = 1');
        $db->setQuery($query, 0, 1);
        $json = $db->loadResult();

        return new Registry($json ?: '{}');
    }

    /**
     * Save admin params back to the database.
     *
     * @param   Registry  $params  The params to save.
     *
     * @return  void
     *
     * @since   10.3.0
     */
    private function saveAdminParams(Registry $params): void
    {
        $db         = Factory::getContainer()->get(DatabaseInterface::class);
        $paramsJson = $params->toString();
        $query      = $db->createQuery()
            ->update($db->quoteName('#__bsms_admin'))
            ->set($db->quoteName('params') . ' = :params')
            ->where($db->quoteName('id') . ' = 1')
            ->bind(':params', $paramsJson, ParameterType::STRING);
        $db->setQuery($query);
        $db->execute();
    }

    /**
     * Set a value in the Joomla component params (#__extensions).
     *
     * Some settings (like enable_location_filtering) are read from
     * ComponentHelper::getParams() which uses #__extensions, not #__bsms_admin.
     *
     * @param   string  $key    Parameter key
     * @param   mixed   $value  Parameter value
     *
     * @return  void
     *
     * @since   10.3.0
     */
    private function setComponentParam(string $key, mixed $value): void
    {
        $db    = Factory::getContainer()->get(DatabaseInterface::class);
        $query = $db->createQuery()
            ->select($db->quoteName('params'))
            ->from($db->quoteName('#__extensions'))
            ->where($db->quoteName('element') . ' = ' . $db->quote('com_proclaim'))
            ->where($db->quoteName('type') . ' = ' . $db->quote('component'));
        $db->setQuery($query, 0, 1);
        $json = $db->loadResult();

        $params = new Registry($json ?: '{}');
        $params->set($key, $value);

        $paramsJson = $params->toString();
        $query      = $db->createQuery()
            ->update($db->quoteName('#__extensions'))
            ->set($db->quoteName('params') . ' = :params')
            ->where($db->quoteName('element') . ' = ' . $db->quote('com_proclaim'))
            ->where($db->quoteName('type') . ' = ' . $db->quote('component'))
            ->bind(':params', $paramsJson, ParameterType::STRING);
        $db->setQuery($query);
        $db->execute();
    }

    /**
     * Get the current wizard state for pre-filling steps.
     *
     * @return  array  Current settings relevant to the wizard.
     *
     * @since   10.3.0
     */
    public function getCurrentState(): array
    {
        $params = $this->loadAdminParams();

        return [
            'setup_wizard_complete' => (int) $params->get('setup_wizard_complete', 0),
            'simple_mode'           => (int) $params->get('simple_mode', 0),
            'org_name'              => $params->get('org_name', '')
                ?: Factory::getApplication()->get('sitename', ''),
            'default_bible_version' => $params->get('default_bible_version', 'kjv'),
            'provider_getbible'     => (int) $params->get('provider_getbible', 1),
            'provider_api_bible'    => (int) $params->get('provider_api_bible', 0),
            'uploadpath'            => $params->get('uploadpath', '/images/biblestudy/media/'),
            'analytics_enabled'     => (int) $params->get('analytics_enabled', 1),
            // Whether a key is saved, never the key: this state goes into the page.
            'ai_provider'  => (string) $params->get('ai_provider', self::AI_PROVIDERS[0]),
            'ai_key_set'   => trim((string) $params->get('ai_api_key', '')) !== '',
            'ai_voice'     => (string) $params->get('ai_voice', self::AI_VOICES[0]),
            'ai_tradition' => (string) $params->get('ai_tradition', ''),
            'ai_sources'   => (string) $params->get('ai_sources', ''),
        ];
    }

    /**
     * Apply all wizard settings at once.
     *
     * @param   array  $data  Wizard form data from all steps.
     *
     * @return  array  Summary of what was configured.
     *
     * @throws  \RuntimeException  On failure.
     *
     * @since   10.3.0
     */
    public function applyWizard(array $data): array
    {
        $params  = $this->loadAdminParams();
        $preset  = CwmsetupwizardHelper::getPreset($data['ministry_style'] ?? 'simple');
        $summary = [];

        // Step 1: Ministry style
        if ($preset) {
            $params->set('simple_mode', $preset['simple_mode']);
            $summary['ministry_style'] = $data['ministry_style'];
        }

        // Step 2: Essential settings
        if (!empty($data['org_name'])) {
            $params->set('org_name', trim($data['org_name']));
        }

        if (!empty($data['default_bible_version'])) {
            $params->set('default_bible_version', $data['default_bible_version']);
        }

        $params->set('provider_getbible', (int) ($data['provider_getbible'] ?? 1));
        $params->set('provider_api_bible', (int) ($data['provider_api_bible'] ?? 0));

        if (!empty($data['api_bible_api_key'])) {
            $params->set('api_bible_api_key', $data['api_bible_api_key']);
        }

        if (!empty($data['uploadpath'])) {
            $params->set('uploadpath', trim($data['uploadpath']));
        }

        if (!empty($data['metadesc'])) {
            $params->set('metadesc', trim($data['metadesc']));
        }

        // Default placeholder images
        if (!empty($data['use_default_images'])) {
            $params->set('default_study_image', 'media/com_proclaim/images/proclaim.jpg');
            $params->set('default_series_image', 'media/com_proclaim/images/proclaim.jpg');
            $params->set('default_teacher_image', 'media/com_proclaim/images/speaker24.png');
            $params->set('default_main_image', 'media/com_proclaim/images/proclaim.jpg');
        }

        // Download/media button defaults — ensure media is actually playable
        if (!$params->get('download_show')) {
            $params->set('download_show', 1);
            $params->set('download_use_button_icon', '3');
            $params->set('download_button_type', 'btn-primary');
            $params->set('download_icon_type', 'fa-solid fa-download');
            $params->set('download_icon_text_size', '24');
        }

        // Download button text from wizard choice
        $buttonText = trim($data['download_button_text'] ?? 'Listen');

        if (\in_array($buttonText, ['Listen', 'Download', 'Watch'], true)) {
            $params->set('download_button_text', $buttonText);
        }

        // Study list limit
        $limit = (int) ($data['studylistlimit'] ?? 20);
        $params->set('studylistlimit', \in_array($limit, [10, 20, 30, 50], true) ? $limit : 20);

        // GDPR privacy mode
        $params->set('gdpr_mode', (int) ($data['gdpr_mode'] ?? 0));

        // Step 3: Simple mode template choice
        if (($data['ministry_style'] ?? '') === 'simple') {
            if (!empty($data['simple_mode_template'])) {
                $params->set('simple_mode_template', $data['simple_mode_template']);
            }

            $params->set('simplegridtextoverlay', (int) ($data['simplegridtextoverlay'] ?? 1));
        }

        // Step 4: Media & integrations
        if (!empty($data['primary_media'])) {
            $serversCreated             = $this->createDefaultServers($data['primary_media'], $data);
            $summary['servers_created'] = $serversCreated;

            // Set the first created server as default
            if (!empty($serversCreated)) {
                $params->set('server', $serversCreated[0]['id']);
            }
        }

        if (!empty($data['enable_ai'])) {
            $summary['ai'] = self::applyAiSettings($params, $data);
        }

        // The full wizard asks about AI Assist, so the prompt shown after an update isn't needed.
        $params->set('ai_setup_prompted', 1);

        $params->set('analytics_enabled', (int) ($data['analytics_enabled'] ?? 1));

        // Create essential defaults (teacher, location) so users can start immediately
        $defaults                = $this->createEssentialDefaults($data, $params);
        $summary['defaults']     = $defaults;

        // Sample content (uses the defaults created above)
        if (!empty($data['create_sample_content'])) {
            $sampleIds                 = $this->createSampleContent($data, $defaults);
            $summary['sample_content'] = $sampleIds;
        }

        // Create podcast record if podcast is enabled and details were provided
        if (!empty($data['enable_podcast'])) {
            $podcastId                = $this->createPodcastRecord($data);
            $summary['podcast_id']    = $podcastId;
        }

        // Scheduled tasks — start with preset tasks, add optional ones if toggled
        $tasks = $preset ? $preset['tasks'] : [];

        if (!empty($data['enable_podcast'])) {
            $tasks[] = 'podcast';
        }

        if (!empty($data['enable_backup'])) {
            $tasks[] = 'backup';
        }

        // Auto-register platform stats sync when using YouTube or Vimeo
        $media = $data['primary_media'] ?? 'local';

        if (\in_array($media, ['youtube', 'vimeo'], true)) {
            $tasks[] = 'platformstats';
        }

        if (!empty($tasks)) {
            $tasksRegistered             = $this->registerScheduledTasks($tasks);
            $summary['tasks_registered'] = $tasksRegistered;
        }

        // Multi-campus: enable location filtering in both admin and component params
        if (($data['ministry_style'] ?? '') === 'multi_campus') {
            $params->set('enable_location_filtering', 1);
            $this->setComponentParam('enable_location_filtering', 1);
        }

        // Ensure default template is published and has working params
        $this->ensureDefaultTemplate();

        // Create frontend menu items so the site has entry points
        $menuItems                 = $this->createMenuItems($data);
        $summary['menu_items']     = $menuItems;

        // Update template filter visibility based on ministry style
        $this->updateTemplateFilters($data);

        // Remote demo content — run last, after everything essential above
        // has already been created/saved, and never let it stop the wizard:
        // an admin who cannot reach the internet (or whose pinned release
        // has gone stale) must still finish setup. See
        // Cwmdemocontentfetcher::fetchAndImport()'s own docblock for why it
        // already can't throw; the try/catch here is deliberate
        // defense-in-depth on top of that, not reliance on it.
        if (!empty($data['fetch_demo_content'])) {
            try {
                $summary['demo_content'] = $this->fetchRemoteDemoContent();
            } catch (\Throwable $e) {
                CwmDebug::error('Remote demo content step raised unexpectedly', $e, 'democontent');
                $summary['demo_content'] = ['status' => 'failed', 'reason' => 'unexpected_error'];
            }
        }

        // Mark wizard complete
        $params->set('setup_wizard_complete', 1);

        // Save everything
        $this->saveAdminParams($params);

        // Clear caches
        parent::cleanCache('com_proclaim');
        parent::cleanCache('mod_proclaim');

        return $summary;
    }

    /**
     * Dismiss the wizard without applying changes.
     *
     * @return  void
     *
     * @since   10.3.0
     */
    public function dismiss(): void
    {
        $params = $this->loadAdminParams();
        $params->set('setup_wizard_complete', 1);
        $this->saveAdminParams($params);
    }

    /**
     * Save AI Assist's settings from the wizard's AI step on its own, as the prompt
     * shown after an update does, and mark that prompt done.
     *
     * @param   array  $data  The step's sanitized fields
     *
     * @return  array  What was saved, as applyAiSettings() reports it
     *
     * @since   10.7.16
     */
    public function applyAi(array $data): array
    {
        $params  = $this->loadAdminParams();
        $summary = self::applyAiSettings($params, $data);
        $params->set('ai_setup_prompted', 1);
        $this->saveAdminParams($params);

        return $summary;
    }

    /**
     * Dismiss the AI Assist prompt shown after an update, without changing any setting.
     *
     * @return  void
     *
     * @since   10.7.16
     */
    public function dismissAiPrompt(): void
    {
        $params = $this->loadAdminParams();
        $params->set('ai_setup_prompted', 1);
        $this->saveAdminParams($params);
    }

    /**
     * Apply the AI step's fields to the component settings: the provider and voice,
     * the API key when one was entered, and the faith tradition and other sources,
     * trimmed and capped as AI Assist reads them. A blank key keeps the one already
     * saved; the tradition and sources are saved as given, since the step shows the
     * current values.
     *
     * @param   Registry  $params  The component settings to update
     * @param   array     $data    The step's sanitized fields: ai_provider, ai_voice, ai_api_key, ai_tradition and ai_sources
     *
     * @return  array{provider: string, voice: string, key_set: bool, tradition: string, sources: string}  What was saved, never the key itself
     *
     * @since   10.7.16
     */
    public static function applyAiSettings(Registry $params, array $data): array
    {
        $provider = \in_array($data['ai_provider'] ?? '', self::AI_PROVIDERS, true) ? $data['ai_provider'] : self::AI_PROVIDERS[0];
        $voice    = \in_array($data['ai_voice'] ?? '', self::AI_VOICES, true) ? $data['ai_voice'] : self::AI_VOICES[0];

        $params->set('ai_provider', $provider);
        $params->set('ai_voice', $voice);

        $key = trim((string) ($data['ai_api_key'] ?? ''));

        if ($key !== '') {
            $params->set('ai_api_key', $key);
        }

        foreach (['tradition', 'sources'] as $name) {
            $params->set('ai_' . $name, mb_substr(trim((string) ($data['ai_' . $name] ?? '')), 0, CwmaiHelper::MINISTRY_MAX[$name]));
        }

        return [
            'provider'  => $provider,
            'voice'     => $voice,
            'key_set'   => trim((string) $params->get('ai_api_key', '')) !== '',
            'tradition' => (string) $params->get('ai_tradition', ''),
            'sources'   => (string) $params->get('ai_sources', ''),
        ];
    }

    /**
     * Dismiss the post-wizard checklist.
     *
     * @return  void
     *
     * @since   10.3.0
     */
    public function dismissChecklist(): void
    {
        $params = $this->loadAdminParams();
        $params->set('setup_checklist_dismissed', 1);
        $this->saveAdminParams($params);
    }

    /**
     * Create default server entries based on media source selection.
     *
     * Only creates servers that don't already exist (checks by type).
     *
     * @param   string  $primaryMedia  Primary media type: local, youtube, vimeo, direct
     * @param   array   $wizardData    Full wizard data (for API keys, channel IDs, etc.)
     *
     * @return  array  Array of created server info [{id, name, type}, ...]
     *
     * @since   10.3.0
     */
    private function createDefaultServers(string $primaryMedia, array $wizardData = []): array
    {
        $serverMap = [
            'local'   => ['Local Uploads', 'local'],
            'youtube' => ['YouTube', 'youtube'],
            'vimeo'   => ['Vimeo', 'vimeo'],
            'direct'  => ['Direct Links', 'direct'],
        ];

        // Always include local, plus the selected type
        $toCreate = ['local'];

        if ($primaryMedia !== 'local' && isset($serverMap[$primaryMedia])) {
            $toCreate[] = $primaryMedia;
        }

        $db      = Factory::getContainer()->get(DatabaseInterface::class);
        $now     = (new Date())->toSql();
        $userId  = Factory::getApplication()->getIdentity()->id ?? 0;
        $created = [];

        // A server an import created, such as the demo content's, doesn't
        // count: the site still needs its own, with the key given here.
        $imported = Cwmimportmanifest::allRowIds('#__bsms_servers');

        foreach ($toCreate as $type) {
            // Check if a server of this type already exists
            $query = $db->createQuery()
                ->select('COUNT(*)')
                ->from($db->quoteName('#__bsms_servers'))
                ->where($db->quoteName('type') . ' = :type')
                ->where($db->quoteName('published') . ' >= 0')
                ->bind(':type', $type, ParameterType::STRING);

            if ($imported !== []) {
                $query->whereNotIn($db->quoteName('id'), $imported);
            }

            $db->setQuery($query);

            if ((int) $db->loadResult() > 0) {
                continue;
            }

            [$name, $serverType] = $serverMap[$type];

            // Build platform-specific server params from wizard data
            $serverParams = [];

            if ($type === 'youtube') {
                if (!empty($wizardData['youtube_api_key'])) {
                    $serverParams['api_key'] = $wizardData['youtube_api_key'];
                }

                if (!empty($wizardData['youtube_channel_id'])) {
                    $serverParams['channel_id'] = $wizardData['youtube_channel_id'];
                }
            }

            if ($type === 'vimeo' && !empty($wizardData['vimeo_access_token'])) {
                $serverParams['access_token'] = $wizardData['vimeo_access_token'];
            }

            $row = (object) [
                'server_name' => $name,
                'type'        => $serverType,
                'published'   => 1,
                'access'      => 1,
                'params'      => json_encode($serverParams) ?: '{}',
                'media'       => '{}',
                'created'     => $now,
                'created_by'  => $userId,
                'modified'    => $now,
                'modified_by' => $userId,
                'checked_out' => 0,
            ];

            $db->insertObject('#__bsms_servers', $row);
            $created[] = [
                'id'   => (int) $db->insertid(),
                'name' => $name,
                'type' => $serverType,
            ];
        }

        return $created;
    }

    /**
     * Create essential default records so the system is immediately usable.
     *
     * Creates a default teacher and (for full/multi-campus) a default location
     * if none exist yet. Sets the admin params to reference these defaults.
     *
     * @param   array     $data    Wizard data
     * @param   Registry  $params  Admin params (modified in place)
     *
     * @return  array  IDs of created defaults.
     *
     * @since   10.3.0
     */
    private function createEssentialDefaults(array $data, Registry $params): array
    {
        $db      = Factory::getContainer()->get(DatabaseInterface::class);
        $now     = (new Date())->toSql();
        $userId  = Factory::getApplication()->getIdentity()->id ?? 0;
        $ids     = [];
        $orgName = trim($data['org_name'] ?? 'My Church');

        // Create default teacher if none exist
        $query = $db->createQuery()->select('COUNT(*)')->from($db->quoteName('#__bsms_teachers'));
        $db->setQuery($query);

        if ((int) $db->loadResult() === 0) {
            $teacherName = !empty($data['teacher_name']) ? $data['teacher_name'] : 'Pastor';
            $teacher     = (object) [
                'teachername' => $teacherName,
                'alias'       => strtolower(preg_replace('/[^a-z0-9]+/i', '-', $teacherName)),
                'title'       => '',
                'short'       => '',
                'published'   => 1,
                'access'      => 1,
                'language'    => '*',
                'ordering'    => 1,
                'address'     => '',
                'list_show'   => 1,
                'created'     => $now,
                'created_by'  => $userId,
                'modified'    => $now,
                'modified_by' => $userId,
                'checked_out' => 0,
            ];
            $db->insertObject('#__bsms_teachers', $teacher);
            $ids['teacher_id'] = (int) $db->insertid();
            $params->set('teacher_id', $ids['teacher_id']);
        }

        // Create default location for full_media and multi_campus styles
        $style = $data['ministry_style'] ?? 'simple';

        if ($style !== 'simple') {
            $query = $db->createQuery()->select('COUNT(*)')->from($db->quoteName('#__bsms_locations'));
            $db->setQuery($query);

            if ((int) $db->loadResult() === 0) {
                $location = (object) [
                    'location_text' => $orgName,
                    'address'       => trim($data['location_address'] ?? ''),
                    'suburb'        => trim($data['location_city'] ?? ''),
                    'state'         => trim($data['location_state'] ?? ''),
                    'postcode'      => trim($data['location_postcode'] ?? ''),
                    'telephone'     => trim($data['location_phone'] ?? ''),
                    'published'     => 1,
                    'access'        => 1,
                    'language'      => '*',
                    'ordering'      => 1,
                    'params'        => '{}',
                    'metakey'       => '',
                    'metadesc'      => '',
                    'metadata'      => '{}',
                    'xreference'    => '',
                    'sortname1'     => '',
                    'sortname2'     => '',
                    'sortname3'     => '',
                    'mobile'        => '',
                    'webpage'       => '',
                    'created'       => $now,
                    'created_by'    => $userId,
                    'modified'      => $now,
                    'modified_by'   => $userId,
                    'checked_out'   => 0,
                ];
                $db->insertObject('#__bsms_locations', $location);
                $ids['location_id'] = (int) $db->insertid();
                $params->set('location_id', $ids['location_id']);
            }
        }

        return $ids;
    }

    /**
     * Whether the setup wizard should offer the "download rich demo
     * content" option at all — hidden, not shown-but-inert, when no
     * `proclaim-demo-content` release is pinned yet (see
     * {@see Cwmdemocontentfetcher::PINNED_RELEASE}).
     *
     * @return  bool
     *
     * @since  __DEPLOY_VERSION__
     */
    public function isRemoteDemoContentAvailable(): bool
    {
        return (new Cwmdemocontentfetcher())->isReleaseAvailable();
    }

    /**
     * Fetch and import the hosted `proclaim-demo-content` release.
     *
     * @return  array{status: string, reason?: string, counts?: array}  See
     *          {@see Cwmdemocontentfetcher::fetchAndImport()}.
     *
     * @since  __DEPLOY_VERSION__
     */
    private function fetchRemoteDemoContent(): array
    {
        return (new Cwmdemocontentfetcher())->fetchAndImport(self::DEMO_CONTENT_TAG);
    }

    /**
     * Create sample content: one teacher, one series, one message.
     *
     * @param   array  $data      Wizard data (for org_name, defaults)
     * @param   array  $defaults  IDs from createEssentialDefaults
     *
     * @return  array  IDs of created content.
     *
     * @since   10.3.0
     */
    private function createSampleContent(array $data, array $defaults = []): array
    {
        $db     = Factory::getContainer()->get(DatabaseInterface::class);
        $now    = (new Date())->toSql();
        $userId = Factory::getApplication()->getIdentity()->id ?? 0;
        $ids    = [];

        // Use the default teacher created by createEssentialDefaults, or find existing
        $teacherId = $defaults['teacher_id'] ?? 0;

        if ($teacherId === 0) {
            $query = $db->createQuery()
                ->select($db->quoteName('id'))
                ->from($db->quoteName('#__bsms_teachers'))
                ->where($db->quoteName('published') . ' = 1')
                ->order($db->quoteName('id') . ' ASC');
            $db->setQuery($query, 0, 1);
            $teacherId = (int) $db->loadResult();
        }

        $ids['teacher_id'] = $teacherId;

        // Create sample series
        //
        // 'modified'/'modified_by' are deliberately absent — every entity's
        // own prepareTable() only sets them on an UPDATE, leaving a freshly
        // created row at the column defaults (see the identical branch in
        // CwmteacherModel/CwmserieModel/CwmmessageModel). Manifest-driven
        // removal reads modified_by != 0 as "edited by a person since
        // creation"; setting it here on insert would make this row look
        // permanently edited and therefore permanently unremovable.
        $series = (object) [
            'series_text'  => 'Sample Series',
            'alias'        => Cwmalias::makeUniqueAlias($db, '#__bsms_series', 'sample-series', 0),
            'description'  => '<p>This is a sample series. Edit or replace it with your real series.</p>',
            'published'    => 1,
            'access'       => 1,
            'language'     => '*',
            'ordering'     => 1,
            'pc_show'      => 1,
            'created'      => $now,
            'created_by'   => $userId,
            'checked_out'  => 0,
            'publish_up'   => $now,
            'publish_down' => '0000-00-00 00:00:00',
        ];
        $db->insertObject('#__bsms_series', $series);
        $ids['series_id'] = (int) $db->insertid();
        Cwmimportmanifest::recordRow(self::SAMPLE_CONTENT_TAG, '#__bsms_series', $ids['series_id']);

        // Create sample message using the default teacher.
        //
        // 'modified'/'modified_by' are omitted for the same reason as the
        // series above — see that comment.
        $locationId = $defaults['location_id'] ?? 0;
        $message    = (object) [
            'studytitle'  => 'Welcome to Proclaim',
            'alias'       => Cwmalias::makeUniqueAlias($db, '#__bsms_studies', 'welcome-to-proclaim', 0),
            'studydate'   => $now,
            'studyintro'  => '<p>This is a sample message created by the setup wizard to help you see how content appears on your site.</p>',
            'series_id'   => $ids['series_id'],
            'location_id' => $locationId,
            'messagetype' => 1,
            'published'   => 1,
            'access'      => 1,
            'language'    => '*',
            'ordering'    => 1,
            'hits'        => 0,
            'checked_out' => 0,
            'asset_id'    => 0,
            'created'     => $now,
            'created_by'  => $userId,
        ];
        $db->insertObject('#__bsms_studies', $message);
        $ids['message_id'] = (int) $db->insertid();
        Cwmimportmanifest::recordRow(self::SAMPLE_CONTENT_TAG, '#__bsms_studies', $ids['message_id']);

        // A message's teacher is a junction row, written as a real save writes it.
        // It needs no manifest record: deleting the message deletes it too.
        CwmstudyteacherHelper::saveTeachers($ids['message_id'], [['teacher_id' => $teacherId]]);

        return $ids;
    }

    /**
     * Register Joomla scheduled tasks based on the ministry preset.
     *
     * Only creates tasks that don't already exist.
     *
     * @param   array  $taskKeys  Task keys from the preset (e.g., ['backup', 'podcast', 'analytics'])
     *
     * @return  array  Names of tasks registered.
     *
     * @since   10.3.0
     */
    private function registerScheduledTasks(array $taskKeys): array
    {
        $db = Factory::getContainer()->get(DatabaseInterface::class);

        $taskMap = [
            'backup' => [
                'title'  => 'Proclaim Backup',
                'type'   => 'proclaim.backup',
                'params' => '{}',
                'rules'  => ['rule-type' => 'interval-days', 'interval-days' => '7', 'exec-day' => '01', 'exec-time' => '02:00'],
            ],
            'podcast' => [
                'title'  => 'Proclaim Podcast Feed',
                'type'   => 'proclaim.podcast',
                'params' => '{}',
                'rules'  => ['rule-type' => 'interval-hours', 'interval-hours' => '6', 'exec-day' => '01', 'exec-time' => '00:00'],
            ],
            'analytics' => [
                'title'  => 'Proclaim Analytics',
                'type'   => 'proclaim.analytics',
                'params' => '{}',
                'rules'  => ['rule-type' => 'interval-hours', 'interval-hours' => '24', 'exec-day' => '01', 'exec-time' => '03:00'],
            ],
            'platformstats' => [
                'title'  => 'Proclaim Platform Stats Sync',
                'type'   => 'proclaim.platformstats',
                'params' => '{"batch_limit":500}',
                'rules'  => ['rule-type' => 'interval-hours', 'interval-hours' => '24', 'exec-day' => '01', 'exec-time' => '04:00'],
            ],
        ];

        $registered = [];

        foreach ($taskKeys as $key) {
            if (!isset($taskMap[$key])) {
                continue;
            }

            $task = $taskMap[$key];

            // Check if this task type already exists
            $taskType = $task['type'];
            $query    = $db->createQuery()
                ->select('COUNT(*)')
                ->from($db->quoteName('#__scheduler_tasks'))
                ->where($db->quoteName('type') . ' = :type')
                ->bind(':type', $taskType, ParameterType::STRING);
            $db->setQuery($query);

            if ((int) $db->loadResult() > 0) {
                continue;
            }

            $now = (new Date())->toSql();

            $row = (object) [
                'title'           => $task['title'],
                'type'            => $task['type'],
                'execution_rules' => json_encode($task['rules']),
                'params'          => $task['params'],
                'state'           => 1,
                'created'         => $now,
                'created_by'      => Factory::getApplication()->getIdentity()->id ?? 0,
                'last_execution'  => $now,
                'next_execution'  => (new Date('tomorrow 03:00:00'))->toSql(),
                'times_executed'  => 0,
                'times_failed'    => 0,
                'locked'          => null,
                'priority'        => 0,
                'ordering'        => 0,
                'note'            => 'Created by Proclaim Setup Wizard',
            ];

            try {
                $db->insertObject('#__scheduler_tasks', $row);
                $registered[] = $task['title'];
            } catch (\Throwable) {
                // Task scheduler table may not exist or schema differs
            }
        }

        return $registered;
    }

    /**
     * Ensure the default template (ID 1) exists and is published.
     *
     * The install SQL creates it, but this is a safety check.
     *
     * @return  void
     *
     * @since   10.3.0
     */
    private function ensureDefaultTemplate(): void
    {
        $db    = Factory::getContainer()->get(DatabaseInterface::class);
        $query = $db->createQuery()
            ->select('COUNT(*)')
            ->from($db->quoteName('#__bsms_templates'))
            ->where($db->quoteName('id') . ' = 1');
        $db->setQuery($query);

        if ((int) $db->loadResult() > 0) {
            // Ensure it's published
            $query = $db->createQuery()
                ->update($db->quoteName('#__bsms_templates'))
                ->set($db->quoteName('published') . ' = 1')
                ->where($db->quoteName('id') . ' = 1');
            $db->setQuery($query);
            $db->execute();

            return;
        }

        // Create a minimal default template
        $row = (object) [
            'id'          => 1,
            'type'        => 'tmplList',
            'title'       => 'Default',
            'tmpl'        => '',
            'published'   => 1,
            'params'      => '{}',
            'access'      => 1,
            'created'     => (new Date())->toSql(),
            'created_by'  => Factory::getApplication()->getIdentity()->id ?? 0,
            'checked_out' => 0,
        ];
        $db->insertObject('#__bsms_templates', $row);
    }

    /**
     * Create frontend menu items so the site has entry points.
     *
     * Creates items in the site's main menu. Only creates if no Proclaim
     * menu items exist yet.
     *
     * @param   array  $data  Wizard data (ministry_style determines which views)
     *
     * @return  array  List of created menu item titles.
     *
     * @since   10.3.0
     */
    private function createMenuItems(array $data): array
    {
        $db = Factory::getContainer()->get(DatabaseInterface::class);

        // Check if any Proclaim menu items already exist
        $query = $db->createQuery()
            ->select('COUNT(*)')
            ->from($db->quoteName('#__menu'))
            ->where($db->quoteName('link') . ' LIKE ' . $db->quote('%option=com_proclaim%'))
            ->where($db->quoteName('client_id') . ' = 0');
        $db->setQuery($query);

        if ((int) $db->loadResult() > 0) {
            return [];
        }

        // Find the main menu type
        $query = $db->createQuery()
            ->select($db->quoteName('menutype'))
            ->from($db->quoteName('#__menu_types'))
            ->order($db->quoteName('id') . ' ASC');
        $db->setQuery($query, 0, 1);
        $menuType = $db->loadResult() ?: 'mainmenu';

        // Get component ID for com_proclaim
        $query = $db->createQuery()
            ->select($db->quoteName('extension_id'))
            ->from($db->quoteName('#__extensions'))
            ->where($db->quoteName('element') . ' = ' . $db->quote('com_proclaim'))
            ->where($db->quoteName('type') . ' = ' . $db->quote('component'));
        $db->setQuery($query, 0, 1);
        $componentId = (int) $db->loadResult();

        if ($componentId === 0) {
            return [];
        }

        // Find the root menu item for parent_id
        $query = $db->createQuery()
            ->select($db->quoteName('id'))
            ->from($db->quoteName('#__menu'))
            ->where($db->quoteName('menutype') . ' = :menutype')
            ->where($db->quoteName('level') . ' = 0')
            ->bind(':menutype', $menuType, ParameterType::STRING);
        $db->setQuery($query, 0, 1);
        $parentId = (int) $db->loadResult() ?: 1;

        $style = $data['ministry_style'] ?? 'simple';

        // Define menu items per style
        $items = [
            [
                'title' => 'Sermons',
                'alias' => 'sermons',
                'link'  => 'index.php?option=com_proclaim&view=cwmsermons&t=1',
            ],
        ];

        if ($style !== 'simple') {
            $items[] = [
                'title' => 'Teachers',
                'alias' => 'teachers',
                'link'  => 'index.php?option=com_proclaim&view=cwmteachers&t=1',
            ];
            $items[] = [
                'title' => 'Series',
                'alias' => 'series',
                'link'  => 'index.php?option=com_proclaim&view=cwmseriesdisplays&t=1',
            ];
        }

        $created  = [];
        $ordering = 0;

        foreach ($items as $item) {
            $ordering++;

            try {
                // Use Joomla's Table class for proper nested set handling
                $table               = new \Joomla\CMS\Table\Menu($db);
                $table->menutype     = $menuType;
                $table->title        = $item['title'];
                $table->alias        = $item['alias'];
                $table->link         = $item['link'];
                $table->type         = 'component';
                $table->published    = 1;
                $table->parent_id    = $parentId;
                $table->component_id = $componentId;
                $table->access       = 1;
                $table->language     = '*';
                $table->params       = '{}';
                $table->img          = '';
                $table->home         = 0;
                $table->ordering     = $ordering;

                $table->setLocation($parentId, 'last-child');

                if ($table->check() && $table->store()) {
                    $created[] = $item['title'];
                }
            } catch (\Throwable) {
                // Menu creation failed — non-fatal, user can create manually
            }
        }

        return $created;
    }

    /**
     * Create a podcast record from wizard data.
     *
     * Only creates if no podcast exists yet and at least a title was provided.
     *
     * @param   array  $data  Wizard data
     *
     * @return  int  Created podcast ID, or 0 if skipped
     *
     * @since   10.3.0
     */
    private function createPodcastRecord(array $data): int
    {
        $db = Factory::getContainer()->get(DatabaseInterface::class);

        // Check if a podcast already exists
        $query = $db->createQuery()
            ->select('COUNT(*)')
            ->from($db->quoteName('#__bsms_podcast'));
        $db->setQuery($query);

        if ((int) $db->loadResult() > 0) {
            return 0;
        }

        $orgName = trim($data['org_name'] ?? 'My Church');
        $title   = trim($data['podcast_title'] ?? '') ?: $orgName . ' Podcast';
        $author  = trim($data['podcast_author'] ?? '') ?: $orgName;
        $now     = (new Date())->toSql();
        $userId  = Factory::getApplication()->getIdentity()->id ?? 0;

        $row = (object) [
            'title'        => $title,
            'description'  => trim($data['podcast_description'] ?? '') ?: '<p>Sermons from ' . $orgName . '</p>',
            'website'      => Factory::getApplication()->get('live_site', '') ?: Uri::root(),
            'author'       => $author,
            'editor_name'  => $author,
            'editor_email' => trim($data['podcast_email'] ?? ''),
            // Legacy feed-link column. Sites upgraded through the era when it
            // was added carry it NOT NULL with no default, so omitting it makes
            // the insert fail on exactly the installs most likely to run this.
            'podcastlink'            => '',
            'filename'               => 'podcast',
            'podcastlimit'           => 50,
            'published'              => 1,
            'access'                 => 1,
            'language'               => '*',
            'itunes_category'        => 'Religion & Spirituality',
            'itunes_subcategory'     => 'Christianity',
            'itunes_explicit'        => 'false',
            'itunes_type'            => 'episodic',
            'episodetitle'           => 0,
            'linktype'               => 0,
            'podcast_subscribe_show' => 1,
            'asset_id'               => 0,
            'created'                => $now,
            'created_by'             => $userId,
            // The wizard asks for no artwork. Left out, the column is NULL, which
            // the feed can't be built with; blank, it builds, and System Health
            // names the missing artwork.
            'podcastimage' => '',
        ];

        try {
            $db->insertObject('#__bsms_podcast', $row);

            return (int) $db->insertid();
        } catch (\Throwable $e) {
            // Returning 0 leaves the wizard reporting no podcast; without this
            // line the reason never surfaced anywhere.
            Log::add('Setup wizard could not create the podcast: ' . $e->getMessage(), Log::ERROR, 'com_proclaim');

            return 0;
        }
    }

    /**
     * Update the default template's filter visibility based on ministry style.
     *
     * Simple mode hides topic, message type, and location filters.
     * Full/Multi-Campus shows everything.
     *
     * @param   array  $data  Wizard data
     *
     * @return  void
     *
     * @since   10.3.0
     */
    private function updateTemplateFilters(array $data): void
    {
        $db = Factory::getContainer()->get(DatabaseInterface::class);

        // Load current template params
        $query = $db->createQuery()
            ->select($db->quoteName('params'))
            ->from($db->quoteName('#__bsms_templates'))
            ->where($db->quoteName('id') . ' = 1');
        $db->setQuery($query, 0, 1);
        $json = $db->loadResult();

        $params = new Registry($json ?: '{}');
        $style  = $data['ministry_style'] ?? 'simple';

        // Common filters for all styles
        $params->set('show_book_search', 1);
        $params->set('show_teacher_search', 1);
        $params->set('show_series_search', 1);
        $params->set('show_year_search', 1);
        $params->set('show_limit_search', 1);
        $params->set('show_fullordering_search', 1);

        // Style-specific filters
        $params->set('show_topic_search', $style !== 'simple' ? 1 : 0);
        $params->set('show_messagetype_search', $style !== 'simple' ? 1 : 0);
        $params->set('show_location_search', $style === 'multi_campus' ? 1 : 0);

        // Social sharing: 0=hidden, 1=AddToAny, 2=local
        $params->set('socialnetworking', !empty($data['social_sharing']) ? 1 : 0);
        $params->set('embedshare', !empty($data['social_sharing']) ? 1 : 0);

        // Comments: set show_comments access level (1=Public when enabled, empty when disabled)
        $params->set('show_comments', !empty($data['enable_comments']) ? '1' : '');

        // Save
        $paramsJson = $params->toString();
        $query      = $db->createQuery()
            ->update($db->quoteName('#__bsms_templates'))
            ->set($db->quoteName('params') . ' = :params')
            ->where($db->quoteName('id') . ' = 1')
            ->bind(':params', $paramsJson, ParameterType::STRING);
        $db->setQuery($query);
        $db->execute();
    }
}
