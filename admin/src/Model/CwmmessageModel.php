<?php

/**
 * Part of Proclaim Package
 *
 * @package    Proclaim.Admin
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 * */

namespace CWM\Component\Proclaim\Administrator\Model;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;

// phpcs:enable PSR1.Files.SideEffects

use CWM\Component\Proclaim\Administrator\Helper\Cwmalias;
use CWM\Component\Proclaim\Administrator\Helper\CwmDebug;
use CWM\Component\Proclaim\Administrator\Helper\CwmepisodenumberHelper;
use CWM\Component\Proclaim\Administrator\Helper\CwmformguardHelper;
use CWM\Component\Proclaim\Administrator\Helper\CwmImageMigration;
use CWM\Component\Proclaim\Administrator\Helper\CwmlocationHelper;
use CWM\Component\Proclaim\Administrator\Helper\Cwmparams;
use CWM\Component\Proclaim\Administrator\Helper\CwmschemaorgHelper;
use CWM\Component\Proclaim\Administrator\Helper\CwmscriptureHelper;
use CWM\Component\Proclaim\Administrator\Helper\CwmstudyteacherHelper;
use CWM\Component\Proclaim\Administrator\Helper\CwmstudytopicHelper;
use CWM\Component\Proclaim\Administrator\Helper\Cwmthumbnail;
use CWM\Component\Proclaim\Administrator\Helper\CwmtopicSuggestionHelper;
use CWM\Component\Proclaim\Administrator\Helper\Cwmtranslated;
use CWM\Component\Proclaim\Administrator\Helper\CwmyoutubeFileCache;
use CWM\Component\Proclaim\Administrator\Model\Trait\CampusScopedModelTrait;
use CWM\Component\Proclaim\Administrator\Table\CwmmessageTable;
use CWM\Library\Scripture\Helper\ScriptureReference;
use Joomla\CMS\Application\ApplicationHelper;
use Joomla\CMS\Application\CMSWebApplicationInterface;
use Joomla\CMS\Date\Date;
use Joomla\CMS\Factory;
use Joomla\CMS\Form\Form;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\Model\AdminModel;
use Joomla\CMS\Plugin\PluginHelper;
use Joomla\CMS\Table\Table;
use Joomla\CMS\Workflow\Workflow;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;
use Joomla\Registry\Registry;

/**
 * Message model class
 *
 * @package  Proclaim.Admin
 * @since    7.0.0
 */
class CwmmessageModel extends AdminModel
{
    use CampusScopedModelTrait;

    /**
     * The access.xml section the records of this model belong to.
     *
     * @return  string
     *
     * @since   __DEPLOY_VERSION__
     */
    protected function assetSection(): string
    {
        return 'message';
    }

    /**
     * Whether every media file of the message may be deleted by the current user.
     *
     * Deleting a message removes its media files and their stored files, so a
     * message whose media files the user may not delete is refused whole
     * rather than deleted in part.
     *
     * @param   object  $record  The message record
     *
     * @return  bool
     *
     * @since   __DEPLOY_VERSION__
     */
    protected function canDeleteChildren(object $record): bool
    {
        $db    = $this->getDatabase();
        $id    = (int) ($record->id ?? 0);
        $query = $db->createQuery()
            ->select($db->quoteName(['id', 'asset_id']))
            ->from($db->quoteName('#__bsms_mediafiles'))
            ->where($db->quoteName('study_id') . ' = :studyId')
            ->bind(':studyId', $id, ParameterType::INTEGER);

        $user = $this->getCurrentUser();

        foreach ($db->setQuery($query)->loadObjectList() as $mediaFile) {
            if (!$user->authorise('core.delete', $this->recordAssetId('mediafile', $mediaFile))) {
                Factory::getApplication()->enqueueMessage(
                    Text::sprintf('JBS_CMN_MESSAGE_DELETE_MEDIA_REFUSED', $id),
                    'warning'
                );

                return false;
            }
        }

        return true;
    }

    /**
     * The type alias for this content type (for example, 'com_content.article').
     *
     * @var      string
     * @since    3.2
     */
    public $typeAlias = 'com_proclaim.cwmmessage';
    /**
     * @var    string  The prefix to use with controller messages.
     * @since  1.6
     */
    protected $text_prefix = 'com_proclaim';

    /**
     * Allowed batch commands
     *
     * @var array
     * @since 10.0.0
     */
    protected $batch_commands = [
        'assetgroup_id' => 'batchAccess',
        'language_id'   => 'batchLanguage',
        'teacher'       => 'batchTeacher',
        'series'        => 'batchSeries',
        'messageType'   => 'batchMessagetype',
        'location'      => 'batchLocation',
    ];

    /**
     * Whether a batched teacher is added to the message's existing teachers
     * ('a') or replaces all of them ('r').
     *
     * @var string
     *
     * @since 10.5.8
     */
    protected string $batchTeacherMode = 'a';

    /**
     * Where Joomla records the messages this session may edit.
     *
     * FormController adds a message's id here only after allowEdit() passes,
     * and keeps it until the edit ends.
     *
     * @var    string
     * @since  10.7.12
     */
    private const string HELD_EDIT_CONTEXT = 'com_proclaim.edit.cwmmessage';

    /**
     * The message a Save as Copy copies, when this session holds it for editing.
     *
     * A new copy has no stored references for an unchanged text to fall back on,
     * so the original's stand in. It is 0 when the save isn't a copy or the
     * original isn't held: the id comes from the request, so it must not open a
     * message the editor couldn't.
     *
     * @var    int
     * @since  10.7.12
     */
    private int $copySourceId = 0;

    /**
     * Runs a batch operation, capturing the teacher mode on the way through.
     *
     * A message can credit several teachers, so the teacher command needs to say
     * whether it adds or replaces. Batch methods are handed only their own value,
     * so the mode is read here, the way core reads tag_addremove for batchTag.
     *
     * @param   array  $commands  The batch commands to perform
     * @param   array  $pks       The rows to perform them on
     * @param   array  $contexts  ACL contexts, keyed by row id
     *
     * @return  bool  True on success
     *
     * @since   10.5.8
     */
    public function batch($commands, $pks, $contexts): bool
    {
        $this->batchTeacherMode = self::resolveTeacherMode($commands);

        return parent::batch($commands, $this->scopePksToUserViewLevel((array) $pks), $contexts);
    }

    /**
     * Reads the teacher mode out of a set of batch commands.
     *
     * Anything other than an explicit 'r' means add, so a request that omits the
     * command — an older form post, a script — cannot reach the branch that
     * discards teachers.
     *
     * @param   array  $commands  The batch commands
     *
     * @return  string  'r' to replace, 'a' to add
     *
     * @since   10.5.8
     */
    protected static function resolveTeacherMode(array $commands): string
    {
        return ($commands['teacher_mode'] ?? 'a') === 'r' ? 'r' : 'a';
    }

    /**
     * Duplicate Check
     *
     * @param   int  $study_id  Study ID
     * @param   int  $topic_id  Topic ID
     *
     * @return bool
     *
     * @since 7.0
     */
    public function isDuplicate(int $study_id, int $topic_id): bool
    {
        $db    = Factory::getContainer()->get(DatabaseInterface::class);
        $query = $db->createQuery();
        $query->select('*')
            ->from($db->quoteName('#__bsms_studytopics'))
            ->where($db->quoteName('study_id') . ' = ' . (int) $study_id)
            ->where($db->quoteName('topic_id') . ' = ' . (int) $topic_id);
        $db->setQuery($query);
        $tresult = $db->loadObject();

        if (empty($tresult)) {
            return false;
        }

        return true;
    }

    /**
     * Gets all the topics associated with a particular study
     *
     * @return string JSON Object containing the topics
     *
     * @throws \Exception
     * @since 7.0.1
     */
    public function getTopics(): string
    {
        // Do search in case of present study only, suppress otherwise
        $input          = Factory::getApplication()->getInput();
        $translatedList = [];
        $id             = $input->get('a_id', 0, 'int');

        if (!$id) {
            $id = $input->get('id', 0, 'int');
        }

        if ($id > 0) {
            $db    = Factory::getContainer()->get(DatabaseInterface::class);
            $query = $db->createQuery();

            $query->select($db->quoteName('topic.id') . ', ' . $db->quoteName('topic.topic_text') . ', ' . $db->quoteName('topic.params', 'topic_params'));
            $query->from($db->quoteName('#__bsms_studytopics', 'studytopics'));

            $query->join('LEFT', $db->quoteName('#__bsms_topics', 'topic') . ' ON ' . $db->quoteName('topic.id') . ' = ' . $db->quoteName('studytopics.topic_id'));
            $query->where($db->quoteName('studytopics.study_id') . ' = ' . (int)$id);

            $db->setQuery($query);
            $topics = $db->loadObjectList();

            if ($topics) {
                foreach ($topics as $topic) {
                    $text             = Cwmtranslated::getTopicItemTranslated($topic);
                    $translatedList[] = [
                        'id'   => $topic->id,
                        'name' => $text,
                    ];
                }
            }
        }

        return json_encode($translatedList, JSON_THROW_ON_ERROR);
    }

    /**
     * Gets all topics available
     *
     * @return string JSON Object containing the topics
     *
     * @throws \Exception
     * @since 7.0.1
     */
    public function getAlltopics(): string
    {
        $db    = Factory::getContainer()->get(DatabaseInterface::class);
        $query = $db->createQuery();

        $query->select($db->quoteName('topic.id') . ', ' . $db->quoteName('topic.topic_text') . ', ' . $db->quoteName('topic.params', 'topic_params'));
        $query->from($db->quoteName('#__bsms_topics', 'topic'));

        $db->setQuery($query);
        $topics         = $db->loadObjectList();
        $translatedList = [];

        if ($topics) {
            foreach ($topics as $topic) {
                $text             = Cwmtranslated::getTopicItemTranslated($topic);
                $translatedList[] = [
                    'id'   => $topic->id,
                    'name' => $text,
                ];
            }
        }

        return json_encode($translatedList, JSON_THROW_ON_ERROR);
    }

    /**
     * Returns a list of media files associated with this study
     *
     * @return array
     * @throws \Exception
     * @since   7.0
     */
    public function getMediaFiles(): array
    {
        $db    = Factory::getContainer()->get(DatabaseInterface::class);
        $query = $db->createQuery();

        $query->select(
            $db->quoteName(
                [
                    'm.id', 'm.language', 'm.published', 'm.createdate',
                    'm.params', 'm.access', 'm.ordering', 'm.metadata',
                    'm.server_id', 'm.hits', 'm.downloads', 'm.plays',
                ]
            )
        );
        $query->from($db->quoteName('#__bsms_mediafiles', 'm'));
        $query->where($db->quoteName('m.study_id') . ' = ' . (int) $this->getItem()->id);
        $query->whereIn($db->quoteName('m.published'), [0, 1, 2]);
        $query->order($db->quoteName('m.ordering') . ' ASC, ' . $db->quoteName('m.createdate') . ' DESC');

        // Join over the asset groups.
        $query->select($db->quoteName('ag.title', 'access_level'));
        $query->join('LEFT', $db->quoteName('#__viewlevels', 'ag') . ' ON ' . $db->quoteName('ag.id') . ' = ' . $db->quoteName('m.access'));

        // Join over the server to get name and type.
        $query->select($db->quoteName(['s.server_name', 's.type'], ['server_name', 'server_type']));
        $query->join('LEFT', $db->quoteName('#__bsms_servers', 's') . ' ON ' . $db->quoteName('s.id') . ' = ' . $db->quoteName('m.server_id'));

        $db->setQuery($query);
        $mediafiles = $db->loadObjectList();

        foreach ($mediafiles as $i => $mediafile) {
            $reg = new Registry();
            $reg->loadString($mediafile->params);
            $mediafiles[$i]->params = $reg;

            $meta = new Registry();
            $meta->loadString($mediafile->metadata);
            $mediafiles[$i]->metadata = $meta;
        }

        return $mediafiles;
    }

    /**
     * Method to get media item
     *
     * @param   int  $pk  int
     *
     * @return  mixed
     *
     * @throws  \Exception
     * @since   9.0.0
     */
    public function getItem($pk = null): mixed
    {
        $input = Factory::getApplication()->getInput();

        // The front end calls this model and uses a_id to avoid id clashes, so we need to check for that first.
        if ($input->get('a_id')) {
            $pk = $input->get('a_id', 0);
        } else {
            // The back end uses id so we use that the rest of the time and set it to 0 by default.
            $pk = $input->get('id', 0);
        }

        if (!empty($this->data)) {
            return $this->data;
        }

        $this->data = parent::getItem($pk);

        // Load scripture references for the subform.
        if ($this->data && !empty($this->data->id)) {
            $refs = CwmscriptureHelper::getScripturesForStudy((int) $this->data->id);

            $subformData = [];

            foreach ($refs as $ref) {
                $subformData[] = [
                    'reference_text' => self::formText($ref),
                    'bible_version'  => $ref->bibleVersion,
                ];
            }

            $this->data->scriptures = $subformData;

            // Load teachers from junction table for the subform
            $teachers = CwmstudyteacherHelper::getTeachersForStudy((int) $this->data->id);

            if (!empty($teachers)) {
                $teacherSubform = [];

                foreach ($teachers as $t) {
                    $teacherSubform[] = [
                        'teacher_id' => (int) $t->teacher_id,
                    ];
                }

                $this->data->teachers = $teacherSubform;
            } elseif (!empty($this->data->teacher_id) && (int) $this->data->teacher_id > 0) {
                // Fallback: build from legacy flat column for pre-migration records
                $this->data->teachers = [
                    ['teacher_id' => (int) $this->data->teacher_id],
                ];
            } else {
                $this->data->teachers = [];
            }
        } elseif ($this->data) {
            // New record — seed teachers subform from admin default if configured
            $admin   = Cwmparams::getAdmin();
            $params  = new Registry($admin->params);
            $default = (int) $params->get('teacher_id', 0);

            if ($default > 0) {
                $this->data->teachers = [
                    ['teacher_id' => $default],
                ];
            }
        }

        return $this->data;
    }

    /**
     * Overrides the AdminModule save routine to save the topics(tags)
     *
     * @param   array  $data  The form data.
     *
     * @return bool
     *
     * @throws \Exception
     * @since 7.0.1
     */
    public function save($data): bool
    {
        /** @var Registry $params */
        $app    = Factory::getApplication();
        $params = Cwmparams::getAdmin()->params;
        $input  = $app->getInput();

        $this->copySourceId = 0;

        // Extract subform data before table binding strips it.
        //
        // Null means the form never submitted the field, which is not the same
        // as submitting it empty. Each of these persists by replacing every
        // existing row for the study, so a field the layout did not render
        // would otherwise read as "the user removed them all" — Simple Mode
        // hides scriptures and topics, and saving there deleted both.
        $scripturesData = $data['scriptures'] ?? null;
        unset($data['scriptures']);

        $teachersData = $data['teachers'] ?? null;
        unset($data['teachers']);

        // topic_ids is a legacy fallback key; the TopicsForm field submits under 'topics'.
        $topicsData = $data['topic_ids'] ?? $data['topics'] ?? null;
        unset($data['topic_ids'], $data['topics']);

        $studyIntro = (string) ($data['studyintro'] ?? '');
        $studyText  = (string) ($data['studytext'] ?? '');
        $language   = (string) ($data['language'] ?? '*');

        $data['image']  = Cwmthumbnail::mediaFieldPath((string) $data['image']);
        $submittedImage = $data['image'];

        // The thumbnail path is always generated here, never taken from the form.
        unset($data['thumbnailm']);
        $this->cleanCache();

        // The front end calls this model and uses a_id to avoid id clashes,
        // so resolve the real record id before validating its location.
        // Site-only: FormController::save() already folds a_id into $data['id']
        // before this is reached, so this only ever needs to run there — an
        // admin-side request carrying its own a_id parameter must not be able
        // to redirect the save to a different row than the one the controller
        // already authorised.
        if ($app->isClient('site') && $input->get('a_id')) {
            $data['id'] = $input->get('a_id');
        }

        // Topics are matched from the text only for a new message. On an existing
        // one, an empty list means the editor removed every topic.
        $matchTopics = empty($data['id']);

        CwmlocationHelper::assertLocationAssignable(
            '#__bsms_studies',
            (int) ($data['id'] ?? 0),
            (int) ($data['location_id'] ?? 0)
        );

        // A copy arrives with the original's title, alias and episode number;
        // give it its own.
        if ($input->get('task') === 'save2copy') {
            $original = $this->getTable();
            $original->load($app->isClient('site') ? $input->getInt('a_id') : $input->getInt('id'));

            $this->copySourceId = self::heldCopySource(
                (int) $original->id,
                $app instanceof CMSWebApplicationInterface ? (array) $app->getUserState(self::HELD_EDIT_CONTEXT . '.id') : []
            );

            [$data['studytitle'], $data['alias']] = Cwmalias::forCopy(
                $this->getDatabase(),
                '#__bsms_studies',
                (string) ($data['studytitle'] ?? ''),
                (string) ($data['alias'] ?? ''),
                (string) $original->studytitle,
                (string) $original->alias
            );

            $data['studynumber'] = CwmepisodenumberHelper::forCopy(
                (string) ($data['studynumber'] ?? ''),
                (int) ($data['series_id'] ?? 0),
                (string) $original->studynumber,
                (int) $original->series_id
            );
        }

        // Correct legacy thumb_ paths submitted from pre-migration records
        $imageBasename = basename($data['image']);
        if (str_starts_with($imageBasename, 'thumb_') && str_contains($data['image'], '/studies/')) {
            $dir            = \dirname(JPATH_ROOT . '/' . $data['image']);
            $strippedName   = pathinfo(substr($imageBasename, 6), PATHINFO_FILENAME);

            foreach (['jpg', 'jpeg', 'png', 'webp', 'gif'] as $ext) {
                if (is_file($dir . '/' . $strippedName . '.' . $ext)) {
                    $data['image'] = \dirname($data['image']) . '/' . $strippedName . '.' . $ext;
                    break;
                }
            }
        }

        // If no image, save without touching thumbnailm (preserve existing thumbnail)
        if (empty($data['image'])) {
            if (!parent::save($data)) {
                return false;
            }

            $this->saveScriptures($scripturesData);
            $this->saveTeachers($teachersData);
            $this->saveTopics($topicsData, $studyIntro, $studyText, $language, $matchTopics);

            return true;
        }

        // Core component images (media/com_proclaim/images/*) — save path as-is
        if (CwmImageMigration::isCoreImage($data['image'])) {
            if (!parent::save($data)) {
                return false;
            }

            $this->saveScriptures($scripturesData);
            $this->saveTeachers($teachersData);
            $this->saveTopics($topicsData, $studyIntro, $studyText, $language, $matchTopics);

            return true;
        }

        // Always regenerate thumbnail + WebP on save (Cwmthumbnail::create skips
        // the file copy when the original is already in the destination folder)

        // Store the original image path for processing after save
        $originalImage = $data['image'];
        $studyTitle    = $data['studytitle'] ?? $data['alias'] ?? null;
        $isNew         = empty($data['id']);

        // Validate image before processing
        $absolutePath = JPATH_ROOT . '/' . $originalImage;
        $validation   = Cwmthumbnail::validate($absolutePath);

        if (!$validation['valid']) {
            // A failed image never replaces or clears the record's own: submitted
            // unchanged it is kept with a warning, and a new one is refused.
            $stored = $isNew ? null : Cwmthumbnail::storedImage($this->getDatabase(), '#__bsms_studies', (int) $data['id']);
            $kept   = Cwmthumbnail::keepsStoredImage($submittedImage, $stored);

            $app->enqueueMessage(...Cwmthumbnail::failedImageMessage($kept, $absolutePath, $validation['error']));

            $data = Cwmthumbnail::withoutImageChange($data, ['image', 'thumbnailm'], $stored);

            if (!parent::save($data)) {
                return false;
            }

            $this->saveScriptures($scripturesData);
            $this->saveTeachers($teachersData);
            $this->saveTopics($topicsData, $studyIntro, $studyText, $language, $matchTopics);

            return true;
        }

        if (!empty($validation['warning']) && $app->isClient('administrator')) {
            $app->enqueueMessage($validation['warning'], 'warning');
        }

        // For new records, save first to get the ID
        if ($isNew) {
            $data['image']      = '';
            $data['thumbnailm'] = '';

            if (!parent::save($data)) {
                return false;
            }

            // Get the new ID from the saved record
            $data['id'] = $this->getState($this->getName() . '.id');
        }

        // Build path with title-ID format
        $alias  = ApplicationHelper::stringURLSafe($studyTitle ?: 'study');
        $path   = 'images/biblestudy/studies/' . $alias . '-' . (int)$data['id'];
        $result = Cwmthumbnail::create(
            $originalImage,
            $path,
            $params->get('thumbnail_study_size', 600),
            $studyTitle
        );

        if ($result === false) {
            $app->enqueueMessage(Text::_('JBS_STY_IMAGE_NOT_FOUND'), 'warning');

            if ($isNew) {
                $this->saveScriptures($scripturesData);
                $this->saveTeachers($teachersData);
                $this->saveTopics($topicsData, $studyIntro, $studyText, $language, $matchTopics);

                return true;
            }

            if (!parent::save($data)) {
                return false;
            }

            $this->saveScriptures($scripturesData);
            $this->saveTeachers($teachersData);
            $this->saveTopics($topicsData, $studyIntro, $studyText, $language, $matchTopics);

            return true;
        }

        // Update paths with new locations
        $data['image']      = $result['image'];
        $data['thumbnailm'] = $result['thumbnail'];

        if (!parent::save($data)) {
            return false;
        }

        $this->saveScriptures($scripturesData);
        $this->saveTeachers($teachersData);
        $this->saveTopics($topicsData, $studyIntro, $studyText, $language, $matchTopics);

        return true;
    }

    /**
     * Process and save scripture references from the subform data.
     *
     * A text that doesn't parse but matches a stored reference's text exactly keeps
     * the book, chapter and verse that reference was saved with. For a copy of a
     * message this session holds for editing, the original's references count.
     *
     * @param   ?array  $scripturesData  Subform array of ['reference_text' => ..., 'bible_version' => ...],
     *                                   or null when the form did not submit the field at all.
     *
     * @return  void
     *
     * @since  10.1.0
     */
    private function saveScriptures(?array $scripturesData): void
    {
        // Not submitted at all — leave the existing references alone.
        // writeScriptures() deletes every row for the study before inserting,
        // so passing an empty set here erases them.
        if ($scripturesData === null) {
            return;
        }

        $studyId = (int) $this->getState($this->getName() . '.id');

        if ($studyId <= 0) {
            return;
        }

        // Read before the rows are replaced below.
        $stored = $this->resolvedReferencesByText($studyId);

        // A copy has no references of its own yet, so the original's stand in.
        if ($this->copySourceId > 0) {
            $stored += $this->resolvedReferencesByText($this->copySourceId);
        }

        $scriptures = [];

        $ordering = 0;

        foreach ($scripturesData as $entry) {
            $text    = trim($entry['reference_text'] ?? '');
            $version = trim($entry['bible_version'] ?? '');

            if ($text === '') {
                continue;
            }

            // A bare book name is the whole book: the book filter and landing page work by book.
            $parsed = CwmscriptureHelper::parseReference($text, allowBookOnly: true);

            // The parser knows English and the editor's language only, so a text typed
            // in another language, or with a since-renamed book, keeps its saved book.
            if ($parsed === null && isset($stored[$text])) {
                $parsed = clone $stored[$text];
            }

            if ($parsed !== null) {
                $parsed->bibleVersion  = $version;
                $parsed->ordering      = $ordering;
                $parsed->referenceText = $text;
            } else {
                // Unparsable — store raw text so user can fix later
                $parsed = new ScriptureReference(
                    booknumber:    0,
                    referenceText: $text,
                    bibleVersion:  $version,
                    ordering:      $ordering,
                );
            }

            $scriptures[] = $parsed;
            $ordering++;
        }

        CwmscriptureHelper::saveScriptures($studyId, $scriptures);
    }

    /**
     * The original of a copy, if this session holds it for editing.
     *
     * @param   int    $originalId  The loaded original's id, or 0 when none loaded
     * @param   array  $heldIds     The message ids this session holds for editing
     *
     * @return  int  The original's id, or 0 when it isn't held
     *
     * @since   10.7.12
     */
    private static function heldCopySource(int $originalId, array $heldIds): int
    {
        return $originalId > 0 && \in_array($originalId, array_map('intval', $heldIds), true) ? $originalId : 0;
    }

    /**
     * The study's stored references that resolved to a book, keyed by the text the form shows.
     *
     * @param   int  $studyId  The study whose references to read
     *
     * @return  array<string, ScriptureReference>  Form text => stored reference
     *
     * @since   10.7.12
     */
    private function resolvedReferencesByText(int $studyId): array
    {
        $byText = [];

        foreach (CwmscriptureHelper::getScripturesForStudy($studyId) as $reference) {
            $text = trim(self::formText($reference));

            if ($reference->booknumber > 0 && $text !== '') {
                $byText[$text] ??= $reference;
            }
        }

        return $byText;
    }

    /**
     * The text the edit form shows for a stored reference.
     *
     * A reference that resolved to a book but was stored without text would submit as
     * empty, and saving drops empty rows. It shows its formatted text instead, or the
     * book's name when it has no chapter.
     *
     * @param   ScriptureReference  $reference  A stored reference
     *
     * @return  string  The stored text, or the text to show in its place
     *
     * @since   10.7.12
     */
    private static function formText(ScriptureReference $reference): string
    {
        if ($reference->booknumber <= 0 || trim($reference->referenceText) !== '') {
            return $reference->referenceText;
        }

        $formatted = CwmscriptureHelper::formatReference(
            $reference->booknumber,
            $reference->chapterBegin,
            $reference->verseBegin,
            $reference->chapterEnd,
            $reference->verseEnd
        );

        return $formatted !== '' ? $formatted : CwmscriptureHelper::getBookName($reference->booknumber);
    }

    /**
     * Save teachers from the subform data to the junction table.
     *
     * @param   ?array  $teachersData  Subform array of ['teacher_id' => int], or null when the form
     *                                 did not submit the field at all.
     *
     * @return  void
     *
     * @since  10.1.0
     */
    private function saveTeachers(?array $teachersData): void
    {
        // Not submitted at all — leave the existing assignments alone. The
        // layout renders this field today, but the helper replaces every row
        // for the study, so hiding it would silently unassign every teacher.
        if ($teachersData === null) {
            return;
        }

        $studyId = (int) $this->getState($this->getName() . '.id');

        if ($studyId <= 0) {
            return;
        }

        CwmstudyteacherHelper::saveTeachers($studyId, $teachersData);

        // schemaorg's onContentAfterSave fires inside parent::save(), before the
        // junction is written here, so the auto-built schema has no author.
        // Backfill it now that teachers are persisted (no-op if user customized).
        CwmschemaorgHelper::ensureSermonAuthor($studyId);
    }

    /**
     * Normalize the TopicsForm field's submitted value into a flat list of
     * tag tokens (topic IDs and/or free text).
     *
     * The field submits a single comma-separated string, but by the time
     * Form::filter() has processed a `multiple="true"` field, the value can
     * arrive here already wrapped in an array — e.g. `['145']` for one tag,
     * or `['1,ClaudeNewTopic']` for two. Flatten to one string first so a
     * multi-tag submission still splits correctly on every comma.
     *
     * @param   array|string  $topicsRaw  Comma-separated string or array of topic IDs/text tags.
     *
     * @return  string[]
     *
     * @since  10.5.6
     */
    private static function normalizeTopicTags(array|string $topicsRaw): array
    {
        if (\is_array($topicsRaw)) {
            $topicsRaw = implode(',', $topicsRaw);
        }

        $tags = $topicsRaw !== '' ? explode(',', $topicsRaw) : [];

        return array_values(array_filter($tags, static fn ($tag) => $tag !== '' && $tag !== null));
    }

    /**
     * Sync the study's topic tags to the `#__bsms_studytopics` junction table.
     *
     * $topicsRaw entries are either numeric (an existing topic ID) or free
     * text (matched against existing topics by name, or created as a new
     * topic if no match exists). When none are given for a new message,
     * existing topics are matched from the study's intro and body text. On an
     * existing message an empty list clears its topics.
     *
     * @param   array|string|null  $topicsRaw      Comma-separated string or array of topic IDs/text tags,
     *                                             or null when the form did not submit the field at all.
     * @param   string             $studyIntro     The study's intro text, used for auto-matching when no tags are given.
     * @param   string             $studyText      The study's body text, used for auto-matching when no tags are given.
     * @param   string             $language       Language code to use when creating a new topic from free text.
     * @param   bool               $matchFromText  Match existing topics from the text when none are given. Only for
     *                                             a new message: on an existing one, no topics means none.
     *
     * @return  void
     *
     * @since  10.5.6
     */
    private function saveTopics(
        array|string|null $topicsRaw,
        string $studyIntro,
        string $studyText,
        string $language,
        bool $matchFromText = false
    ): void {
        // Not submitted at all — leave the existing topics alone. Falling
        // through would reach the auto-match branch with the description and
        // study text also unsubmitted, match nothing, and then replace every
        // row for the study with an empty set.
        if ($topicsRaw === null) {
            return;
        }

        $studyId = (int) $this->getState($this->getName() . '.id');

        if ($studyId <= 0) {
            return;
        }

        $tags = self::normalizeTopicTags($topicsRaw);

        // Auto-match existing topics from text if none manually assigned
        if (empty($tags) && $matchFromText) {
            $text = strip_tags($studyIntro . ' ' . $studyText);

            if (trim($text) !== '') {
                $matched = CwmtopicSuggestionHelper::matchExistingTopics($text);
                $tags    = array_column($matched, 'id');
            }
        }

        $topicIds = [];

        foreach ($tags as $tag) {
            if ($tag === '' || $tag === null) {
                continue;
            }

            if (is_numeric($tag)) {
                $topicIds[] = (int) $tag;

                continue;
            }

            // Text tag — match against existing topics first, then create if new
            $topicId = CwmstudytopicHelper::findTopicIdByText((string) $tag);

            if (!$topicId) {
                /** @var \CWM\Component\Proclaim\Administrator\Model\CwmtopicModel $topicModel */
                $topicModel = Factory::getApplication()->bootComponent('com_proclaim')
                    ->getMVCFactory()->createModel('Cwmtopic', 'Administrator', ['ignore_request' => true]);

                // id=0 forces INSERT (without it, AdminModel reuses the previous state ID and UPDATEs instead)
                if ($topicModel->save(['id' => 0, 'topic_text' => $tag, 'language' => $language])) {
                    $topicId = (int) $topicModel->getState('cwmtopic.id');
                }
            }

            if ($topicId) {
                $topicIds[] = $topicId;
            }
        }

        CwmstudytopicHelper::saveTopics($studyId, $topicIds);
    }

    /**
     * Custom clean the cache of com_proclaim and proclaim modules
     *
     * @param   string  $group      The cache group
     *
     * @return  void
     *
     * @since    1.6
     */
    protected function cleanCache($group = null): void
    {
        parent::cleanCache('com_proclaim');
        parent::cleanCache('mod_proclaim');
        parent::cleanCache('mod_proclaim_youtube');
        parent::cleanCache('mod_proclaim_podcast');

        // Also clear the YouTube module's file-based cache (survives Joomla cache clears)
        if (class_exists(CwmyoutubeFileCache::class)) {
            CwmyoutubeFileCache::clearVideoCache();
        }
    }

    /**
     * Get the form data
     *
     * @param   array  $data      Data for the form.
     * @param   bool   $loadData  True if the form is to load its own data (default case), false if not.
     *
     * @return bool|Form
     *
     * @throws \Exception
     * @since 7.0
     */
    public function getForm($data = [], $loadData = true): bool|Form
    {
        $app = Factory::getApplication();

        // Get the form.
        $form = $this->loadForm(
            'com_proclaim.cwmmessage',
            'message',
            ['control' => 'jform', 'load_data' => $loadData]
        );

        if ($form === null) {
            return false;
        }

        // Object uses for checking edit state permission of article
        $record = new \stdClass();

        // Get ID of the article from input, for frontend, we use a_id while backend uses id
        $messageIdFromInput = $app->isClient('site')
            ? $app->getInput()->getInt('a_id', 0)
            : $app->getInput()->getInt('id', 0);

        // On edit article, we get ID of article from article.id state, but on save, we use data from input
        $id = (int)$this->getState('message.id', $messageIdFromInput);

        $record->id = $id;

        // Check for an existing message.
        // Modify the form based on Edit State access controls.
        if (!$this->canEditState($record)) {
            // Disable fields for display.
            $form->setFieldAttribute('featured', 'disabled', 'true');
            $form->setFieldAttribute('featured_up', 'disabled', 'true');
            $form->setFieldAttribute('featured_down', 'disabled', 'true');
            $form->setFieldAttribute('ordering', 'disabled', 'true');
            $form->setFieldAttribute('publish_up', 'disabled', 'true');
            $form->setFieldAttribute('publish_down', 'disabled', 'true');
            $form->setFieldAttribute('published', 'disabled', 'true');

            // Disable fields while saving.
            // The controller has already verified this is a message you can edit.
            $form->setFieldAttribute('featured', 'filter', 'unset');
            $form->setFieldAttribute('featured_up', 'filter', 'unset');
            $form->setFieldAttribute('featured_down', 'filter', 'unset');
            $form->setFieldAttribute('ordering', 'filter', 'unset');
            $form->setFieldAttribute('publish_up', 'filter', 'unset');
            $form->setFieldAttribute('publish_down', 'filter', 'unset');
            $form->setFieldAttribute('published', 'filter', 'unset');
        }

        CwmformguardHelper::restrictOwnership($form, 'message');

        return $form;
    }

    /**
     * Determine whether a record can be edited by the current user.
     *
     * Checks permissions in priority order:
     *   1. `core.edit`     — standard Joomla edit permission
     *   2. `core.edit.own` — user created the message
     *   3. Teacher check   — user is listed as a teacher on this message
     *
     * The teacher check delegates to CwmlocationHelper::userIsTeacher(), which
     * is currently a stub (returns false) until a user_id column is added to
     * #__bsms_teachers (Phase N). Once that column exists the stub will be
     * replaced with a real DB lookup and this method will automatically work.
     *
     * @param   object  $record  The record to check.
     *
     * @return  bool
     *
     * @since   10.1.0
     */
    protected function canEdit($record): bool
    {
        $user = Factory::getApplication()->getIdentity();

        // Standard edit permission
        if ($user->authorise('core.edit', 'com_proclaim.message.' . (int) $record->id)) {
            return true;
        }

        // Edit-own permission: user created the message
        if ($user->authorise('core.edit.own', 'com_proclaim.message.' . (int) $record->id)) {
            if ((int) ($record->created_by ?? 0) === (int) $user->id) {
                return true;
            }
        }

        // Teacher permission: user is listed as a teacher on this message
        if (CwmlocationHelper::userIsTeacher((int) $user->id, (int) $record->id)) {
            return true;
        }

        return false;
    }

    /**
     * Saves the manually set order of records.
     *
     * @param   array  $pks    An array of primary key ids.
     * @param   int    $order  +1 or -1
     *
     * @return  mixed
     *
     * @throws \Exception
     * @since    11.1
     */
    public function saveorder($pks = null, $order = null): mixed
    {
        $row        = Factory::getApplication()->bootComponent('com_proclaim')
            ->getMVCFactory()->createTable('Cwmmessage', 'Administrator');
        $conditions = [];

        // Update ordering values
        foreach ($pks as $i => $pk) {
            $row->load((int)$pk);

            // Track categories
            $groupings[] = $row->id;

            if ($row->ordering != $order[$i]) {
                $row->ordering = $order[$i];

                if (!$row->store()) {
                    throw new \RuntimeException(Text::_('JLIB_APPLICATION_ERROR_SAVE_FAILED'));
                }

                // Remember to reorder within position and client_id
                $condition = $this->getReorderConditions($row);
                $found     = false;

                foreach ($conditions as $cond) {
                    if ($cond[1] == $condition) {
                        $found = true;
                        break;
                    }
                }

                if (!$found) {
                    $key          = $row->getKeyName();
                    $conditions[] = [$row->$key, $condition];
                }
            }
        }

        foreach ($conditions as $cond) {
            // $row->reorder('id = ' . (int) $group);
            $row->load($cond[0]);
            $row->reorder($cond[1]);
        }

        // Clear the component's cache
        $this->cleanCache();

        return true;
    }

    /**
     * Batch popup changes for a group of media files.
     *
     * @param   string  $value     The new value matching a client.
     * @param   array   $pks       An array of row IDs.
     * @param   array   $contexts  An array of item contexts.
     *
     * @return  bool  True if successful, false otherwise and internal error is set.
     *
     * @throws \Exception
     * @since   2.5
     */
    protected function batchTeacher($value, $pks, $contexts): bool
    {
        // Set the variables
        $user      = Factory::getApplication()->getIdentity();
        /** @var CwmmessageTable $table */
        $table     = $this->getTable();
        $teacherId = (int) $value;
        $replacing = $this->batchTeacherMode === 'r';
        $existing  = CwmstudyteacherHelper::getTeachersForStudies($pks);
        $displaced = 0;

        foreach ($pks as $pk) {
            if ($user->authorise('core.edit', $contexts[$pk])) {
                $table->reset();

                // Storing a table that failed to load would insert a new row.
                if (!$table->load($pk) || !$table->store()) {
                    throw new \RuntimeException(Text::_('JLIB_APPLICATION_ERROR_SAVE_FAILED'));
                }

                $current = array_map(
                    static fn (object $t): int => (int) $t->teacher_id,
                    $existing[(int) $pk] ?? []
                );

                if ($replacing) {
                    // saveTeachers() rewrites the whole set, so anyone already
                    // credited and not re-listed here loses the credit.
                    $wanted = $teacherId > 0 ? [$teacherId] : [];

                    if (array_diff($current, $wanted) !== []) {
                        $displaced++;
                    }
                } else {
                    $wanted = $current;

                    if ($teacherId > 0 && !\in_array($teacherId, $wanted, true)) {
                        $wanted[] = $teacherId;
                    }
                }

                CwmstudyteacherHelper::saveTeachers(
                    (int) $pk,
                    array_map(static fn (int $id): array => ['teacher_id' => $id], $wanted)
                );
            } else {
                throw new \RuntimeException(Text::_('JLIB_APPLICATION_ERROR_BATCH_CANNOT_EDIT'));
            }
        }

        if ($displaced > 0) {
            Factory::getApplication()->enqueueMessage(
                Text::plural('JBS_BAT_TEACHER_REPLACED_N', $displaced),
                'warning'
            );
        }

        // Clean the cache
        $this->cleanCache();

        return true;
    }

    /**
     * Method to get a table object, load it if necessary.
     *
     * @param   string  $name     The table name. Optional.
     * @param   string  $prefix   The class prefix. Optional.
     * @param   array   $options  Configuration array for model. Optional.
     *
     * @return  Table  A Table object
     *
     * @throws  \Exception
     * @since   3.0
     */
    public function getTable($name = 'Cwmmessage', $prefix = '', $options = []): Table
    {
        return parent::getTable($name, $prefix, $options);
    }

    /**
     * Batch popup changes for a group of media files.
     *
     * @param   string  $value     The new value matching a client.
     * @param   array   $pks       An array of row IDs.
     * @param   array   $contexts  An array of item contexts.
     *
     * @return  bool  True if successful, false otherwise and internal error is set.
     *
     * @throws \Exception
     * @since   2.5
     */
    protected function batchSeries($value, $pks, $contexts): bool
    {
        // Set the variables
        $user = Factory::getApplication()->getIdentity();
        /** @var CwmmessageTable $table */
        $table = $this->getTable();

        foreach ($pks as $pk) {
            if ($user->authorise('core.edit', $contexts[$pk])) {
                $table->reset();
                $table->load($pk);
                $table->series_id = (int)$value;

                if (!$table->store()) {
                    throw new \RuntimeException(Text::_('JLIB_APPLICATION_ERROR_SAVE_FAILED'));
                }
            } else {
                throw new \RuntimeException(Text::_('JLIB_APPLICATION_ERROR_BATCH_CANNOT_EDIT'));
            }
        }

        // Clean the cache
        $this->cleanCache();

        return true;
    }

    /**
     * Batch popup changes for a group of media files.
     *
     * @param   string  $value     The new value matching a client.
     * @param   array   $pks       An array of row IDs.
     * @param   array   $contexts  An array of item contexts.
     *
     * @return  bool  True if successful, false otherwise and internal error is set.
     *
     * @throws \Exception
     * @since   2.5
     */
    protected function batchMessageType(string $value, array $pks, array $contexts): bool
    {
        // Set the variables
        $user = Factory::getApplication()->getIdentity();
        /** @var CwmmessageTable $table */
        $table = $this->getTable();

        foreach ($pks as $pk) {
            if ($user->authorise('core.edit', $contexts[$pk])) {
                $table->reset();
                $table->load($pk);
                $table->messagetype = (int)$value;

                if (!$table->store()) {
                    throw new \RuntimeException(Text::_('JLIB_APPLICATION_ERROR_SAVE_FAILED'));
                }
            } else {
                throw new \RuntimeException(Text::_('JLIB_APPLICATION_ERROR_BATCH_CANNOT_EDIT'));
            }
        }

        // Clean the cache
        $this->cleanCache();

        return true;
    }

    /**
     * Batch-update the location for a group of messages.
     *
     * When the location system is enabled, non-admin users may only assign
     * locations they have visibility over. Passing an empty string clears
     * the location_id (set to NULL).
     *
     * @param   string  $value     The new location ID, or '' to clear.
     * @param   array   $pks       An array of primary key IDs.
     * @param   array   $contexts  An array of item contexts.
     *
     * @return  bool  True if successful.
     *
     * @throws  \RuntimeException  When the user lacks edit or location access.
     * @throws  \Exception
     * @since   10.1.0
     */
    protected function batchLocation(string $value, array $pks, array $contexts): bool
    {
        $user       = Factory::getApplication()->getIdentity();
        $locationId = (int) $value;

        // Validate location access when the system is enabled
        if ($locationId > 0 && CwmlocationHelper::isEnabled() && !$user->authorise('core.admin')) {
            $accessible = CwmlocationHelper::getUserLocations((int) $user->id);

            // core.admin already excluded above, so an empty $accessible here
            // means a real zero-access user, not a super admin -- in_array()
            // against an empty array is always false, so this denies rather
            // than silently skipping the check.
            if (!\in_array($locationId, $accessible, true)) {
                throw new \RuntimeException(Text::_('JBS_BAT_LOCATION_ACCESS_DENIED'));
            }
        }

        /** @var CwmmessageTable $table */
        $table = $this->getTable();

        foreach ($pks as $pk) {
            if ($user->authorise('core.edit', $contexts[$pk])) {
                $table->reset();
                $table->load($pk);
                $table->location_id = $locationId > 0 ? $locationId : null;

                if (!$table->store()) {
                    throw new \RuntimeException(Text::_('JLIB_APPLICATION_ERROR_SAVE_FAILED'));
                }
            } else {
                throw new \RuntimeException(Text::_('JLIB_APPLICATION_ERROR_BATCH_CANNOT_EDIT'));
            }
        }

        $this->cleanCache();

        return true;
    }

    /**
     * Preprocess the form to import system plugins (needed for Schema.org tab).
     *
     * Joomla's default preprocessForm only imports the 'content' plugin group.
     * System plugins (like plg_system_schemaorg) need explicit import to
     * participate in form preparation for third-party components.
     *
     * @param   Form    $form   The form to preprocess
     * @param   mixed   $data   The form data
     * @param   string  $group  Plugin group (default: 'content')
     *
     * @return  void
     *
     * @since   10.3.0
     */
    protected function preprocessForm(Form $form, $data, $group = 'content'): void
    {
        PluginHelper::importPlugin('system', null, true, $this->getDispatcher());

        parent::preprocessForm($form, $data, $group);
    }

    /**
     * Import system plugins for data preparation.
     *
     * The system schemaorg plugin listens on onContentPrepareData to load
     * saved schema from #__schemaorg. The base method only imports the
     * 'content' group, so system plugins never hear the event.
     *
     * @param   string  $context  The context identifier
     * @param   mixed   &$data   The data to process
     * @param   string  $group   Plugin group (default: 'content')
     *
     * @return  void
     *
     * @since   10.3.0
     */
    protected function preprocessData($context, &$data, $group = 'content'): void
    {
        PluginHelper::importPlugin('system', null, true, $this->getDispatcher());

        parent::preprocessData($context, $data, $group);
    }

    /**
     * Method to get the data that should be injected in the form.
     *
     * @return  mixed    The default data is an empty array.
     *
     * @throws  \Exception
     * @since   7.0
     */
    protected function loadFormData(): mixed
    {
        $data = Factory::getApplication()->getUserState('com_proclaim.edit.cwmmessage.data', []);

        if (empty($data)) {
            $data = $this->getItem();
        }

        // Auto-populate Schema.org defaults from message data.
        // Always set defaults — Joomla's system plugin onContentPrepareData will
        // overwrite with saved schema data from #__schemaorg if it exists.
        if (\is_object($data) && !empty($data->id)) {
            $hasSchema = !empty($data->schema['schemaType']) && $data->schema['schemaType'] !== 'None';

            if (!$hasSchema) {
                $data->schema               = $data->schema ?? [];
                $data->schema['schemaType'] = 'Sermon';

                $sermon = ['@type' => 'CreativeWork'];

                if (!empty($data->studytitle)) {
                    $sermon['headline'] = $data->studytitle;
                }

                if (!empty($data->studyintro)) {
                    $sermon['description'] = trim(strip_tags(html_entity_decode($data->studyintro, ENT_QUOTES, 'UTF-8')));
                }

                if (!empty($data->studydate)) {
                    $sermon['datePublished'] = $data->studydate;
                }

                // Look up all teachers from junction table
                if (!empty($data->id)) {
                    try {
                        $db    = Factory::getContainer()->get(DatabaseInterface::class);
                        $query = $db->createQuery()
                            ->select($db->quoteName('t.teachername'))
                            ->from($db->quoteName('#__bsms_teachers', 't'))
                            ->innerJoin(
                                $db->quoteName('#__bsms_study_teachers', 'st') . ' ON '
                                . $db->quoteName('st.teacher_id') . ' = ' . $db->quoteName('t.id')
                            )
                            ->where($db->quoteName('st.study_id') . ' = ' . (int) $data->id)
                            ->order($db->quoteName('st.ordering') . ' ASC');
                        $db->setQuery($query);
                        $teacherNames = $db->loadColumn() ?: [];
                    } catch (\Throwable $e) {
                        CwmDebug::error('Schema teacher lookup failed', $e, 'schemaorg');
                        $teacherNames = [];
                    }

                    if (!empty($teacherNames)) {
                        $sermon['author'] = [
                            '@type' => 'person',
                            'name'  => implode(', ', $teacherNames),
                        ];
                    }
                }

                if (!empty($data->modified) && $data->modified !== '0000-00-00 00:00:00') {
                    $sermon['dateModified'] = $data->modified;
                }

                if (!empty($data->image)) {
                    $sermon['image'] = $data->image;
                }

                // Add series and topics as custom schema fields
                $customFields = [];

                // Series as isPartOf
                if (!empty($data->series_id) && (int) $data->series_id > 0) {
                    try {
                        $db    = $db ?? Factory::getContainer()->get(DatabaseInterface::class);
                        $query = $db->createQuery()
                            ->select($db->quoteName('series_text'))
                            ->from($db->quoteName('#__bsms_series'))
                            ->where($db->quoteName('id') . ' = ' . (int) $data->series_id);
                        $db->setQuery($query);
                        $seriesName = $db->loadResult();

                        if ($seriesName) {
                            $customFields[] = ['genericTitle' => 'isPartOf', 'genericValue' => $seriesName];
                        }
                    } catch (\Throwable $e) {
                        CwmDebug::error('Schema DB lookup failed', $e, 'schemaorg');
                    }
                }

                // Topics as about
                if (!empty($data->id)) {
                    try {
                        $db    = $db ?? Factory::getContainer()->get(DatabaseInterface::class);
                        $query = $db->createQuery()
                            ->select($db->quoteName('t.topic_text'))
                            ->from($db->quoteName('#__bsms_topics', 't'))
                            ->innerJoin(
                                $db->quoteName('#__bsms_studytopics', 'st') . ' ON '
                                . $db->quoteName('st.topic_id') . ' = ' . $db->quoteName('t.id')
                            )
                            ->where($db->quoteName('st.study_id') . ' = ' . (int) $data->id);
                        $db->setQuery($query);
                        $topics = $db->loadColumn() ?: [];

                        if (!empty($topics)) {
                            // Translate language keys (e.g., JBS_TOP_APOLOGETICS → Apologetics)
                            $translated     = array_map(static fn ($t) => Text::_($t), $topics);
                            $customFields[] = ['genericTitle' => 'about', 'genericValue' => implode(', ', $translated)];
                        }
                    } catch (\Throwable $e) {
                        CwmDebug::error('Schema DB lookup failed', $e, 'schemaorg');
                    }
                }

                // Message type as genre
                if (!empty($data->messagetype) && (int) $data->messagetype > 0) {
                    try {
                        $db    = $db ?? Factory::getContainer()->get(DatabaseInterface::class);
                        $query = $db->createQuery()
                            ->select($db->quoteName('message_type'))
                            ->from($db->quoteName('#__bsms_message_type'))
                            ->where($db->quoteName('id') . ' = ' . (int) $data->messagetype);
                        $db->setQuery($query);
                        $messageType = $db->loadResult();

                        if ($messageType) {
                            $customFields[] = ['genericTitle' => 'genre', 'genericValue' => Text::_($messageType)];
                        }
                    } catch (\Throwable $e) {
                        CwmDebug::error('Schema DB lookup failed', $e, 'schemaorg');
                    }
                }

                // Location as locationCreated
                if (!empty($data->location_id) && (int) $data->location_id > 0) {
                    try {
                        $db    = $db ?? Factory::getContainer()->get(DatabaseInterface::class);
                        $query = $db->createQuery()
                            ->select($db->quoteName('location_text'))
                            ->from($db->quoteName('#__bsms_locations'))
                            ->where($db->quoteName('id') . ' = ' . (int) $data->location_id);
                        $db->setQuery($query);
                        $location = $db->loadResult();

                        if ($location) {
                            $customFields[] = ['genericTitle' => 'locationCreated', 'genericValue' => $location];
                        }
                    } catch (\Throwable $e) {
                        CwmDebug::error('Schema DB lookup failed', $e, 'schemaorg');
                    }
                }

                // Publisher (org name or site name)
                $orgName = CwmschemaorgHelper::getOrgName();

                if ($orgName !== '') {
                    $customFields[] = ['genericTitle' => 'publisher', 'genericValue' => $orgName];
                }

                if (!empty($customFields)) {
                    $sermon['genericField'] = $customFields;
                }

                $data->schema['Sermon'] = $sermon;
            }
        }

        // Fire onContentPrepareData so the system schemaorg plugin can load
        // saved schema from #__schemaorg, overwriting auto-populated defaults.
        $this->preprocessData('com_proclaim.cwmmessage', $data);

        return $data;
    }

    /**
     * Prepare and sanitise the table prior to saving.
     *
     * @param   CwmmessageTable  $table  A reference to a JTable object.
     *
     * @return    void
     *
     * @throws \Exception
     * @since    1.6
     */
    protected function prepareTable($table): void
    {
        CwmformguardHelper::holdNewRecord($table);

        $date = new Date();
        $user = Factory::getApplication()->getIdentity();

        // Set the publishing date to now
        if ($table->published === Workflow::CONDITION_PUBLISHED && (int)$table->publish_up === 0) {
            $table->publish_up = (new Date())->toSql();
        }

        if ($table->published === Workflow::CONDITION_PUBLISHED && (int)$table->publish_down === 0) {
            $table->publish_down = null;
        }

        $table->studytitle = htmlspecialchars_decode($table->studytitle, ENT_QUOTES);
        $table->alias      = ApplicationHelper::stringURLSafe($table->alias);

        // An alias built from the title takes the next free -2, -3, ... form, as
        // core does for articles. One the user typed is left for check(), which
        // refuses a duplicate rather than quietly changing it.
        if (empty($table->alias)) {
            $base         = ApplicationHelper::stringURLSafe($table->studytitle) ?: $date->format('Y-m-d-H-i-s');
            $table->alias = Cwmalias::makeUniqueAlias($this->getDatabase(), '#__bsms_studies', $base, (int) $table->id);

            if ($table->alias !== $base) {
                Factory::getApplication()->enqueueMessage(
                    Text::sprintf('JBS_STY_ALIAS_NUMBERED', $base, $table->alias),
                    'warning'
                );
            }
        }

        // Always ensure created date is set (handles empty string from form)
        if (empty($table->created) || $table->created === '') {
            $table->created = $date->toSql();
        }

        // Auto-fill the episode number within the series when left blank.
        // Applies to both new and existing records — e.g. adding an existing
        // standalone message to a series for the first time should still get
        // a number. Ignores non-numeric legacy studynumber values when
        // computing the next one;
        if ((int) $table->series_id > 0 && (string) $table->studynumber === '') {
            $db = Factory::getContainer()->get(DatabaseInterface::class);

            $table->studynumber = (string) CwmepisodenumberHelper::nextNumber(
                $db,
                (int) $table->series_id,
                empty($table->id) ? null : (int) $table->id
            );
        }

        if (empty($table->id)) {
            // Set the values for a new record
            if (empty($table->created_by)) {
                $table->created_by = $user->id;
            }

            // Set ordering to the last item if not set
            if (empty($table->ordering)) {
                $db    = Factory::getContainer()->get(DatabaseInterface::class);
                $query = $db->createQuery()
                    ->select('MAX(' . $db->quoteName('ordering') . ')')
                    ->from($db->quoteName('#__bsms_studies'));
                $db->setQuery($query);
                $max = $db->loadResult();

                $table->ordering = $max + 1;
            }
        } else {
            // Set the values for existing records
            $table->modified    = $date->toSql();
            $table->modified_by = $user->id;
        }
    }
}
