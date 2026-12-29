<?php

/**
 * Part of Proclaim Package
 *
 * @package    Proclaim.Admin
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 * */

namespace CWM\Component\Proclaim\Administrator\Controller;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;

// phpcs:enable PSR1.Files.SideEffects

use CWM\Component\Proclaim\Administrator\Controller\Trait\ModalFormTrait;
use CWM\Component\Proclaim\Administrator\Controller\Trait\MultiCampusAccessTrait;
use CWM\Component\Proclaim\Administrator\Controller\Trait\SectionAccessTrait;
use CWM\Component\Proclaim\Administrator\Helper\CwmactionlogHelper;
use CWM\Component\Proclaim\Administrator\Helper\CwmaiHelper;
use CWM\Component\Proclaim\Administrator\Helper\CwmaiJobHelper;
use CWM\Component\Proclaim\Administrator\Helper\CwmdurationHelper;
use CWM\Component\Proclaim\Administrator\Helper\CwmlocationHelper;
use CWM\Component\Proclaim\Administrator\Helper\CwmtopicSuggestionHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\Controller\FormController;
use Joomla\CMS\MVC\Model\BaseDatabaseModel;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Session\Session;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;

/**
 * Controller for Message
 *
 * @package  Proclaim.Admin
 * @since    7.0.0
 */
class CwmmessageController extends FormController
{
    use MultiCampusAccessTrait;
    use SectionAccessTrait;
    use ModalFormTrait;

    /**
     * Prevents Joomla's pluralization mechanism from altering the view name.
     *
     * @var   string
     * @since 7.0
     */
    protected $view_list = 'cwmmessages';

    /**
     * The database table for access level checks.
     *
     * @var    string
     * @since  10.3.0
     */
    protected string $accessTable = '#__bsms_studies';

    /**
     * The access.xml section these records belong to.
     *
     * @var    string
     * @since  10.5.8
     */
    protected string $aclSection = 'message';

    /**
     * Reset Hits
     *
     * @return void
     *
     * @throws \Exception
     * @since 1.5
     */
    public function resetHits(): void
    {
        // Check for request forgeries.
        if (!Session::checkToken()) {
            $this->setRedirect('index.php?option=com_proclaim&view=cwmmessages', Text::_('JINVALID_TOKEN'), 'error');

            return;
        }

        $msg   = null;
        $input = $this->input;
        $id    = $input->get('id', 0, 'int');

        if (
            $this->checkRecordAccessLevel($id) === false
            || !Factory::getApplication()->getIdentity()->authorise('core.edit.state', $this->sectionAsset($id))
        ) {
            $this->setRedirect('index.php?option=com_proclaim&view=cwmmessages', Text::_('JERROR_ALERTNOAUTHOR'), 'error');

            return;
        }

        $db    = Factory::getContainer()->get(DatabaseInterface::class);
        $query = $db->createQuery();
        $query->update($db->quoteName('#__bsms_studies'))
            ->set($db->quoteName('hits') . ' = ' . $db->q('0'))
            ->where($db->quoteName('id') . ' = ' . (int)$id);
        $db->setQuery($query);

        if (!$db->execute()) {
            $msg = Text::_('JBS_CMN_ERROR_RESETTING_HITS');
            $this->setRedirect(
                'index.php?option=com_proclaim&view=cwmmessage&controller=administrator&layout=form&cid[]=' . $id,
                $msg
            );
        } else {
            $updated = $db->getAffectedRows();
            $msg     = Text::_('JBS_CMN_RESET_SUCCESSFUL') . ' ' . $updated . ' ' . Text::_('JBS_CMN_ROWS_RESET');
            $this->setRedirect(
                'index.php?option=com_proclaim&view=cwmmessage&controller=message&layout=form&cid[]=' . $id,
                $msg
            );
        }
    }

    /**
     * Method to run batch operations.
     *
     * @param   BaseDatabaseModel  $model  The model.
     *
     * @return  bool     True if successful, false otherwise, and an internal error is set.
     *
     * @throws \Exception
     * @since   1.6
     */
    public function batch($model = null): bool
    {
        $this->checkToken();

        // Set the model
        if ($model === null) {
            $model = $this->getModel('Cwmmessage', 'Administrator', []);
        }

        // Preset the redirect
        $this->setRedirect(Route::_('index.php?option=com_proclaim&view=cwmmessages' . $this->getRedirectToListAppend(), false));

        return parent::batch($model);
    }

    /**
     * Method to save a record.
     *
     * @param   string  $key     The name of the primary key of the URL variable.
     * @param   string  $urlVar  The name of the URL variable if different from the primary key (sometimes required to avoid router collisions).
     *
     * @return  bool  True if successful, false otherwise.
     *
     * @throws \Exception
     * @since 1.5
     */
    public function save($key = null, $urlVar = null): bool
    {
        // Check for request forgeries.
        if (!Session::checkToken()) {
            throw new \Exception(Text::_('JINVALID_TOKEN'));
        }

        return parent::save($key, $urlVar);
    }

    /**
     * AJAX endpoint: suggest topics from sermon text
     *
     * Reads studyintro and studytext from POST, returns matched existing topics
     * and keyword suggestions as JSON.
     *
     * @return  void
     *
     * @throws  \Exception
     * @since   10.1.0
     */
    public function suggestTopics(): void
    {
        if (!Session::checkToken('get') && !Session::checkToken('post')) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['error' => Text::_('JINVALID_TOKEN')]);
            Factory::getApplication()->close();

            return;
        }

        $user = Factory::getApplication()->getIdentity();

        if (!$user->authorise('core.edit', 'com_proclaim.message') && !$user->authorise('core.create', 'com_proclaim.message')) {
            header('Content-Type: application/json; charset=utf-8');
            http_response_code(403);
            echo json_encode(['error' => Text::_('JERROR_ALERTNOAUTHOR')]);
            Factory::getApplication()->close();

            return;
        }

        $input     = $this->input;
        $introText = $input->post->getString('studyintro', '');
        $studyText = $input->post->getString('studytext', '');
        $text      = strip_tags($introText . ' ' . $studyText);

        $existing  = CwmtopicSuggestionHelper::matchExistingTopics($text);
        $excludes  = array_column($existing, 'text');
        $suggested = CwmtopicSuggestionHelper::extractKeywordSuggestions($text, $excludes);

        header('Content-Type: application/json; charset=utf-8');
        echo json_encode([
            'existing'  => $existing,
            'suggested' => $suggested,
        ]);

        Factory::getApplication()->close();
    }

    /**
     * AJAX endpoint: generate sermon content using AI
     *
     * Gathers sermon context (title, scripture, media metadata) and calls the
     * configured AI provider to generate topics, description, and study text.
     *
     * @return  void
     *
     * @throws  \Exception
     * @since   10.1.0
     */
    public function aiAssist(): void
    {
        header('Content-Type: application/json; charset=utf-8');

        if (!Session::checkToken('get') && !Session::checkToken('post')) {
            echo json_encode(['error' => Text::_('JINVALID_TOKEN')]);
            Factory::getApplication()->close();

            return;
        }

        $user = Factory::getApplication()->getIdentity();

        if (!$user->authorise('core.edit', 'com_proclaim.message') && !$user->authorise('core.create', 'com_proclaim.message')) {
            http_response_code(403);
            echo json_encode(['error' => Text::_('JERROR_ALERTNOAUTHOR')]);
            Factory::getApplication()->close();

            return;
        }

        $input = $this->input;

        // Build context from POST data
        $context = [
            'title'             => $input->post->getString('title', ''),
            'scripture'         => $input->post->getString('scripture', ''),
            'existing_intro'    => $input->post->getString('studyintro', ''),
            'existing_text'     => $input->post->getString('studytext', ''),
            'existing_topics'   => $input->post->getString('topics', ''),
            'video_title'       => '',
            'video_description' => '',
            'video_tags'        => [],
            'video_chapters'    => [],
            'generate_topics'   => (bool) $input->post->getInt('generate_topics', 1),
            'generate_intro'    => (bool) $input->post->getInt('generate_intro', 1),
            'generate_text'     => (bool) $input->post->getInt('generate_text', 1),
            'generate_chapters' => (bool) $input->post->getInt('generate_chapters', 1),
            'language'          => $input->post->getString('language', ''),
            'bible_version'     => $input->post->getCmd('bible_version', ''),
        ];

        // Look up teacher name for AI voice context
        $teacherId = $input->post->getInt('teacher_id', 0);

        if ($teacherId > 0) {
            $db    = Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
            $query = $db->createQuery()
                ->select($db->quoteName('teachername'))
                ->from($db->quoteName('#__bsms_teachers'))
                ->where($db->quoteName('id') . ' = ' . (int) $teacherId);
            $db->setQuery($query);
            $context['teacher_name'] = (string) $db->loadResult();
        }

        // Video metadata from the attached media file is fetched with the content,
        // since the lookup makes an HTTP call of its own.
        $mediaFileId = $input->post->getInt('media_file_id', 0);
        $app         = Factory::getApplication();
        $finish      = self::finishRequestFunction();

        $context['media_file_id'] = $mediaFileId;

        // Without a way to keep PHP running after the reply, generate within this
        // request, as AI Assist always did.
        if ($finish === null) {
            try {
                if ($mediaFileId > 0) {
                    $context = array_merge($context, CwmaiHelper::getVideoContext($mediaFileId));
                }

                echo json_encode(CwmaiHelper::generateSermonContent($context));
            } catch (\Exception $e) {
                echo json_encode(['error' => $e->getMessage()]);
            }

            $app->close();

            return;
        }

        $jobs = CwmaiJobHelper::create();

        try {
            $job = $jobs->start(
                (int) $app->getIdentity()->id,
                CwmaiHelper::requestKey($context)
            );
        } catch (\Exception $e) {
            echo json_encode(['error' => $e->getMessage()]);
            $app->close();

            return;
        }

        $reply = json_encode([
            'job'      => $job['id'],
            'poll'     => CwmaiJobHelper::POLL_INTERVAL_MS,
            'deadline' => CwmaiJobHelper::STALLED_AFTER * 1000,
        ]);

        // The same request is running or has just finished: the browser polls that
        // job rather than starting another.
        if (!$job['isNew']) {
            echo $reply;
            $app->close();

            return;
        }

        // Answer now, then generate. The session closes before the reply goes: once
        // the headers are out it can't be read or written, and a late write would
        // undo whatever the user's other requests changed in the meantime.
        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        echo $reply;
        $app->getSession()->close();
        ignore_user_abort(true);

        if (\function_exists('set_time_limit')) {
            set_time_limit(CwmaiJobHelper::STALLED_AFTER);
        }

        $finish();

        try {
            if ($mediaFileId > 0) {
                $context = array_merge($context, CwmaiHelper::getVideoContext($mediaFileId));
            }

            $jobs->complete($job['id'], CwmaiHelper::generateSermonContentUncached($context));
        } catch (\Throwable $e) {
            // Nothing printed now reaches anyone, so the job carries the error.
            try {
                $jobs->fail($job['id'], $e->getMessage());
            } catch (\Throwable) {
                // The store itself failed; the browser's poll reports the job as stalled.
            }
        }

        $app->close();
    }

    /**
     * AJAX endpoint: report on an AI Assist job started by aiAssist()
     *
     * Answers ['pending' => true] while the job runs, then the generated content
     * or ['error' => string]. Only the user who started a job can read it.
     *
     * @return  void
     *
     * @since   10.7.15
     * @throws  \Exception
     */
    public function aiAssistStatus(): void
    {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');

        $app = Factory::getApplication();

        if (!Session::checkToken('get') && !Session::checkToken('post')) {
            echo json_encode(['error' => Text::_('JINVALID_TOKEN')]);
            $app->close();

            return;
        }

        echo json_encode(CwmaiJobHelper::create()->status($this->input->getCmd('job', ''), (int) $app->getIdentity()->id));
        $app->close();
    }

    /**
     * The function that sends the reply and lets PHP carry on, when the server
     * has one: PHP-FPM's fastcgi_finish_request() or LiteSpeed's equivalent.
     *
     * @return  ?string  The function's name, or null when neither is available
     *
     * @since   10.7.15
     */
    private static function finishRequestFunction(): ?string
    {
        foreach (['fastcgi_finish_request', 'litespeed_finish_request'] as $function) {
            if (\function_exists($function)) {
                return $function;
            }
        }

        return null;
    }

    /**
     * AJAX endpoint: sync metadata from YouTube for a media file
     *
     * Fetches raw YouTube metadata (tags, description, chapters) and matches
     * tags against existing topics. No AI is involved.
     *
     * @return  void
     *
     * @throws  \Exception
     * @since   10.1.0
     */
    public function syncFromYouTube(): void
    {
        header('Content-Type: application/json; charset=utf-8');

        if (!Session::checkToken('get') && !Session::checkToken('post')) {
            echo json_encode(['error' => Text::_('JINVALID_TOKEN')], JSON_THROW_ON_ERROR);
            Factory::getApplication()->close();

            return;
        }

        $mediaFileId = $this->input->post->getInt('media_file_id', 0);

        if (!$this->mayEditMediaFile($mediaFileId)) {
            http_response_code(403);
            echo json_encode(['error' => Text::_('JERROR_ALERTNOAUTHOR')], JSON_THROW_ON_ERROR);
            Factory::getApplication()->close();

            return;
        }

        try {
            $result = CwmaiHelper::syncFromYouTube($mediaFileId);

            if (empty($result['error']) && (int) ($result['video_duration'] ?? 0) > 0) {
                $result += $this->saveSyncedDuration($mediaFileId, (int) $result['video_duration']);
            }

            echo json_encode($result, JSON_THROW_ON_ERROR);
        } catch (\Exception $e) {
            echo json_encode(['error' => $e->getMessage()], JSON_THROW_ON_ERROR);
        }

        Factory::getApplication()->close();
    }

    /**
     * Whether the current user may edit a media file and sees its view level.
     *
     * @param   int  $mediaFileId  The media file id.
     *
     * @return  bool  True when the media file exists and the user may edit it
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    private function mayEditMediaFile(int $mediaFileId): bool
    {
        if ($mediaFileId <= 0) {
            return false;
        }

        $db    = Factory::getContainer()->get(DatabaseInterface::class);
        $query = $db->createQuery()
            ->select($db->quoteName(['id', 'access', 'asset_id']))
            ->from($db->quoteName('#__bsms_mediafiles'))
            ->where($db->quoteName('id') . ' = :id')
            ->bind(':id', $mediaFileId, ParameterType::INTEGER);

        $row = $db->setQuery($query)->loadObject();

        return $row && CwmdurationHelper::mayFill(Factory::getApplication()->getIdentity(), (int) $row->access, (int) $row->id, (int) $row->asset_id);
    }

    /**
     * Give the synced media file YouTube's duration, when it has none.
     *
     * Saving is a write, so it needs the form token in the POST body or header,
     * not only in the URL. The user must see the media file in the Media Files
     * list and be allowed to edit it. Otherwise the duration is reported
     * without being saved.
     *
     * @param   int  $mediaFileId  The media file the sync read.
     * @param   int  $seconds      YouTube's duration, in seconds.
     *
     * @return  array{duration: string, duration_saved: bool}  The duration as shown, and whether it was saved
     *
     * @since   10.7.16
     * @throws  \Exception
     */
    private function saveSyncedDuration(int $mediaFileId, int $seconds): array
    {
        $result = ['duration' => CwmdurationHelper::format($seconds), 'duration_saved' => false];

        if (!Session::checkToken('post')) {
            return $result;
        }

        $db    = Factory::getContainer()->get(DatabaseInterface::class);
        $query = $db->createQuery()
            ->select($db->quoteName(['mediafile.id', 'mediafile.access', 'mediafile.asset_id']))
            ->from($db->quoteName('#__bsms_mediafiles', 'mediafile'))
            ->join('LEFT', $db->quoteName('#__bsms_studies', 'study'), $db->quoteName('study.id') . ' = ' . $db->quoteName('mediafile.study_id'))
            ->where($db->quoteName('mediafile.id') . ' = :id')
            ->bind(':id', $mediaFileId, ParameterType::INTEGER);

        // The Media Files list's rule, as Fill missing durations applies it.
        CwmlocationHelper::applySecurityFilter($query, 'study');

        $row = $db->setQuery($query)->loadObject();

        if (!$row || !CwmdurationHelper::mayFill(Factory::getApplication()->getIdentity(), (int) $row->access, (int) $row->id, (int) $row->asset_id)) {
            return $result;
        }

        if (CwmdurationHelper::fill($db, [$mediaFileId], $seconds) !== []) {
            CwmdurationHelper::cleanCache();
            $result['duration_saved'] = true;
        }

        return $result;
    }

    /**
     * Method to cancel an edit — redirects to modalreturn when in modal layout.
     *
     * @param   string  $key  The name of the primary key of the URL variable.
     *
     * @return  bool  True if access level checks pass, false otherwise.
     *
     * @since   10.2.0
     */
    #[\Override]
    public function cancel($key = null): bool
    {
        $result = parent::cancel($key);
        $this->handleModalCancel($result);

        return $result;
    }

    protected function postSaveHook(BaseDatabaseModel $model, $validData = []): void
    {
        $id    = (int) $model->getState('cwmmessage.id');
        $isNew = (bool) $validData['id'] === 0 || empty($validData['id']);
        $key   = $isNew ? 'COM_PROCLAIM_ACTION_LOG_ITEM_ADDED' : 'COM_PROCLAIM_ACTION_LOG_ITEM_UPDATED';
        $title = $validData['studytitle'] ?? '';

        CwmactionlogHelper::log($key, $title, 'message', $id);

        if ($this->handleModalPostSave($id)) {
            return;
        }

        // Wizard flow: redirect to the full edit form after save
        if ($this->input->getInt('wizard_return', 0) === 1 && $id > 0) {
            $this->setRedirect(
                Route::_('index.php?option=com_proclaim&task=cwmmessage.edit&id=' . $id, false),
                Text::_('JLIB_APPLICATION_SAVE_SUCCESS')
            );
        }
    }

    /**
     * Method overrides to check if you can edit an existing record.
     *
     * @param   array   $data  An array of input data.
     * @param   string  $key   The name of the key for the primary key.
     *
     * @return  bool
     *
     * @throws \Exception
     * @since   1.6
     */
    protected function allowEdit($data = [], $key = 'id'): bool
    {
        $recordId = (int) ($data[$key] ?? 0);

        $denied = $this->checkRecordAccessLevel($recordId);
        if ($denied === false) {
            return false;
        }

        $user   = Factory::getApplication()->getIdentity();
        $userId = $user->id;

        // Check general edit permission first.
        if ($user->authorise('core.edit', 'com_proclaim.message.' . $recordId)) {
            return true;
        }

        // Fallback on edit.own.
        // First test if the permission is available.
        if ($user->authorise('core.edit.own', 'com_proclaim.message.' . $recordId)) {
            // Now test the owner is the user.
            // A new record has no stored owner; an existing one is read from the
            // database, never from the submitted form.
            $ownerId = 0;

            if ($recordId) {
                // Need to do a lookup from the model.
                $record = $this->getModel()->getItem($recordId);

                if (empty($record)) {
                    return false;
                }

                $ownerId = (int) $record->created_by;
            }

            // If the owner matches 'me' then do the test.
            if ($ownerId === (int) $userId) {
                return true;
            }
        }

        // Since there is no asset tracking, revert to the component permissions.
        return $this->allowSectionEdit((int) ($data[$key] ?? 0));
    }
}
