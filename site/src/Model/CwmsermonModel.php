<?php

/**
 * Part of Proclaim Package
 *
 * @package    Proclaim.Site
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 * */

namespace CWM\Component\Proclaim\Site\Model;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;

// phpcs:enable PSR1.Files.SideEffects

use CWM\Component\Proclaim\Administrator\Helper\Cwmparams;
use CWM\Component\Proclaim\Administrator\Helper\CwmproclaimHelper;
use CWM\Component\Proclaim\Administrator\Helper\CwmscriptureHelper;
use CWM\Component\Proclaim\Administrator\Helper\Cwmtranslated;
use Joomla\CMS\Captcha\Captcha;
use Joomla\CMS\Date\Date;
use Joomla\CMS\Factory;
use Joomla\CMS\Form\Form;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Mail\MailHelper;
use Joomla\CMS\MVC\Model\FormModel;
use Joomla\CMS\Plugin\PluginHelper;
use Joomla\CMS\User\User;
use Joomla\Database\ParameterType;
use Joomla\Registry\Registry;

/**
 * Model class for Sermon
 *
 * @package  Proclaim.Site
 * @since    7.0.0
 */
class CwmsermonModel extends FormModel
{
    /**
     * Name of the comment form, which is also the namespace of its captcha.
     *
     * @var    string
     *
     * @since  10.7.9
     */
    private const string COMMENT_FORM = 'com_proclaim.comment';

    /**
     * Model context string.
     *
     * @var        string
     *
     * @since 7.0
     */
    protected $context = 'com_proclaim.sermon';

    /**
     * Method to increment the hit counter for the study
     *
     * @param   ?int  $pk  ID
     *
     * @return    bool    True on success
     *
     * @since     1.5
     */
    public function hit(?int $pk = null): bool
    {
        $pk    = $pk ?? (int) $this->getState('study.id');
        $db    = $this->getDatabase();
        $query = $db->createQuery();
        $query->update($db->quoteName('#__bsms_studies'))
            ->set($db->quoteName('hits') . ' = ' . $db->quoteName('hits') . ' + 1')
            ->where($db->quoteName('id') . ' = :id')
            ->bind(':id', $pk, ParameterType::INTEGER);
        $db->setQuery($query);
        $db->execute();

        return true;
    }

    /**
     * Method to get study data.
     *
     * @param   ?int  $pk  The ID of the study.
     *
     * @return    mixed    Returns the Sermon Record, false on failure.
     *
     * @throws \Exception
     * @since 7.1.0
     */
    public function getItem(?int $pk = null): mixed
    {
        /** @var User $user */
        $user = Factory::getApplication()->getIdentity();

        // Initialise variables.
        $pk = $pk ?? (int) $this->getState('study.id');

        if (!isset($this->_item[$pk])) {
            try {
                $db    = $this->getDatabase();
                $query = $db->createQuery();
                $query->select(
                    $this->getState(
                        'item.select',
                        $db->quoteName('s') . '.*,'
                        . 'CASE WHEN CHAR_LENGTH(' . $db->quoteName('s.alias') . ') THEN CONCAT_WS('
                        . $db->quote(':') . ', ' . $db->quoteName('s.id') . ', ' . $db->quoteName('s.alias')
                        . ') ELSE ' . $db->quoteName('s.id') . ' END AS ' . $db->quoteName('slug')
                    )
                );
                $query->from($db->quoteName('#__bsms_studies', 's'));

                // Join over teachers
                $query->select(
                    $db->quoteName('t.id', 'tid') . ', '
                    . $db->quoteName('t.teachername', 'teachername') . ', '
                    . $db->quoteName('t.title', 'teachertitle') . ', '
                    . $db->quoteName('t.image', 'teacher_image') . ', '
                    . $db->quoteName('t.teacher_thumbnail', 'thumb')
                );

                $query->join(
                    'LEFT',
                    $db->quoteName('#__bsms_study_teachers', 'st') . ' ON '
                    . $db->quoteName('st.study_id') . ' = ' . $db->quoteName('s.id')
                    . ' AND ' . $db->quoteName('st.ordering') . ' = 0'
                );
                $query->join(
                    'LEFT',
                    $db->quoteName('#__bsms_teachers', 't') . ' ON '
                    . $db->quoteName('t.id') . ' = ' . $db->quoteName('st.teacher_id')
                );

                // Join over series
                $query->select(
                    $db->quoteName('se.id', 'sid') . ', ' . $db->quoteName('se.series_text') . ', '
                    . $db->quoteName('se.series_thumbnail') . ', ' . $db->quoteName('se.description', 'sdescription')
                );
                $query->join(
                    'LEFT',
                    $db->quoteName('#__bsms_series', 'se') . ' ON '
                    . $db->quoteName('s.series_id') . ' = ' . $db->quoteName('se.id')
                );

                // Join over message type
                $query->select($db->quoteName('mt.id', 'mid') . ', ' . $db->quoteName('mt.message_type'));
                $query->join(
                    'LEFT',
                    $db->quoteName('#__bsms_message_type', 'mt') . ' ON '
                    . $db->quoteName('s.messagetype') . ' = ' . $db->quoteName('mt.id')
                );

                // Join over locations
                $query->select($db->quoteName('l.id', 'lid') . ', ' . $db->quoteName('l.location_text'));
                $query->join(
                    'LEFT',
                    $db->quoteName('#__bsms_locations', 'l') . ' ON '
                    . $db->quoteName('s.location_id') . ' = ' . $db->quoteName('l.id')
                );

                // Join over topics
                $query->select(
                    'GROUP_CONCAT(' . $db->quoteName('stp.id') . ' SEPARATOR ", ") AS ' . $db->quoteName('tp_id') . ', '
                    . 'GROUP_CONCAT(' . $db->quoteName('stp.topic_text') . ' SEPARATOR ", ") AS ' . $db->quoteName('topic_text') . ', '
                    . 'GROUP_CONCAT(' . $db->quoteName('stp.params') . ' SEPARATOR ", ") AS ' . $db->quoteName('topic_params')
                );
                $query->join(
                    'LEFT',
                    $db->quoteName('#__bsms_studytopics', 'tp') . ' ON '
                    . $db->quoteName('s.id') . ' = ' . $db->quoteName('tp.study_id')
                );
                $query->join(
                    'LEFT',
                    $db->quoteName('#__bsms_topics', 'stp') . ' ON '
                    . $db->quoteName('stp.id') . ' = ' . $db->quoteName('tp.topic_id')
                );

                // NOTE: Mediafile aggregation (mids, totalplays, totaldownloads) is
                // loaded in a separate query below to avoid a Cartesian product with
                // topics that inflates SUM(plays) and SUM(downloads).

                $canEditState = $user->authorise('core.edit.state', 'com_proclaim');
                $canEdit      = $user->authorise('core.edit', 'com_proclaim');

                if (!$canEditState && !$canEdit) {
                    // Filter by start and end dates for the message itself.
                    $nullDate = $db->quote($db->getNullDate());
                    $nowDate  = $db->quote((new Date())->toSql());

                    // First condition on this query: the up-window seeds the
                    // WHERE via where()->orWhere(), and the down-window then
                    // extends it as an AND-ed OR group.
                    $query->where($db->quoteName('s.publish_up') . ' = ' . $nullDate)
                        ->orWhere($db->quoteName('s.publish_up') . ' <= ' . $nowDate)
                        ->andWhere([$db->quoteName('s.publish_down') . ' = ' . $nullDate, $db->quoteName('s.publish_down') . ' >= ' . $nowDate]);

                    // Cascading series date window: hide message if its series is outside publish window.
                    $query->where(
                        '(('
                        . $db->quoteName('se.published') . ' = 1'
                        . ' AND (' . $db->quoteName('se.publish_up') . ' = ' . $nullDate . ' OR ' . $db->quoteName('se.publish_up') . ' <= ' . $nowDate . ')'
                        . ' AND (' . $db->quoteName('se.publish_down') . ' = ' . $nullDate . ' OR ' . $db->quoteName('se.publish_down') . ' >= ' . $nowDate . ')'
                        . ') OR ' . $db->quoteName('s.series_id') . ' <= 0'
                        . ' OR ' . $db->quoteName('s.series_id') . ' IS NULL)'
                    );
                }

                // Implement View Level Access
                if (!$user->authorise('core.admin')) {
                    $levels = array_map('intval', $user->getAuthorisedViewLevels());
                    $groups = implode(',', $levels);
                    $query->where($db->quoteName('s.access') . ' IN (' . $groups . ')');

                    // A message in a series also needs the series' view level; no series stays visible.
                    $query->where(
                        '(' . $db->quoteName('se.id') . ' IS NULL OR '
                        . $db->quoteName('se.access') . ' IN (' . $groups . '))'
                    );
                }

                // Filter by published state.
                $published = $this->getState('filter.published');
                $archived  = $this->getState('filter.archived');

                if (is_numeric($published)) {
                    $query->whereIn($db->quoteName('s.published'), [(int) $published, (int) $archived]);
                }

                $query->group($db->quoteName('s.id'));
                $query->where($db->quoteName('s.id') . ' = ' . (int) $pk);
                $db->setQuery($query);
                $data = $db->loadObject();

                if (empty($data)) {
                    return null;
                }

                CwmscriptureHelper::applyBookNames([$data]);

                // Load media stats in a separate query to avoid Cartesian product with topics
                $mediaQuery = $db->createQuery()
                    ->select([
                        'GROUP_CONCAT(DISTINCT ' . $db->quoteName('id') . ') AS ' . $db->quoteName('mids'),
                        'SUM(' . $db->quoteName('plays') . ') AS ' . $db->quoteName('totalplays'),
                        'SUM(' . $db->quoteName('downloads') . ') AS ' . $db->quoteName('totaldownloads'),
                    ])
                    ->from($db->quoteName('#__bsms_mediafiles'))
                    ->where($db->quoteName('study_id') . ' = ' . (int) $pk);

                // Include archived media when viewing archived messages
                if (is_numeric($archived) && (int) $archived === 2) {
                    $mediaQuery->where($db->quoteName('published') . ' IN (1, 2)');
                } else {
                    $mediaQuery->where($db->quoteName('published') . ' = 1');
                }
                $db->setQuery($mediaQuery);
                $mediaStats = $db->loadObject();

                $data->mids           = $mediaStats->mids ?? null;
                $data->totalplays     = (int) ($mediaStats->totalplays ?? 0);
                $data->totaldownloads = (int) ($mediaStats->totaldownloads ?? 0);

                // Check for published state if filter set.
                if (
                    ((is_numeric($published)) || (is_numeric(
                        $archived
                    ))) && (($data->published != $published) && ($data->published != $archived))
                ) {
                    Factory::getApplication()->enqueueMessage(Text::_('JBS_CMN_ITEM_NOT_PUBLISHED'), 'error');
                    return null;
                }

                // Concat topic_text and concat topic_params do not fit, so translate individually
                $topic_text       = Cwmtranslated::getTopicItemTranslated($data);
                $data->id         = $pk;
                $data->topic_text = $topic_text;

                $registry = new Registry();
                $registry->loadString($data->params);
                $data->params = $registry;
                $template     = Cwmparams::getTemplateparams();

                $data->params->merge($template->params);
                $data->params->merge($this->getState('params'));

                $data->admin_params = Cwmparams::getAdmin()->params;

                // Technically guest could edit an article, but lets not check that to improve performance a little.
                if (!$user->guest) {
                    $userId = $user->id;
                    $asset  = 'com_proclaim.message.' . $data->id;

                    // Check general edit permission first.
                    if ($user->authorise('core.edit', $asset)) {
                        $data->params->set('access-edit', true);
                    } elseif ($user->authorise('core.edit.own', $asset)) {
                        // Check for a valid user and that they are the owner.
                        if ($userId === (int) $data->created_by) {
                            $data->params->set('access-edit', true);
                        }
                    }
                }

                // Compute view access permissions.
                $access = $this->getState('filter.access');

                if ($access) {
                    // If the access filter has been set, we already know this user can view.
                    $data->params->set('access-view', true);
                } else {
                    // If no access filter is set, the layout takes some responsibility for display of limited information.
                    $groups = $user->getAuthorisedViewLevels();
                    $data->params->set('access-view', \in_array($data->access, $groups, true));
                }

                // Load all scripture references from junction table
                $data->scriptures = CwmscriptureHelper::getScripturesForStudy((int) $pk);

                $this->_item[$pk] = $data;
            } catch (\Exception $e) {
                Factory::getApplication()->enqueueMessage($e->getMessage(), 'error');
                $this->_item[$pk] = false;
            }
        }

        return $this->_item[$pk];
    }

    /**
     * Method to retrieve comments for a study
     *
     * @return  mixed  data object on success, false on failure.
     *
     * @throws \Exception
     * @since   7.0
     */
    public function getComments(): array
    {
        $app = Factory::getApplication();
        $id  = $app->getInput()->get('id', 0, 'int');

        if (empty($id)) {
            return [];
        }

        $db        = $this->getDatabase();
        $query     = $db->createQuery();
        $published = 1;
        $query->select($db->quoteName('c') . '.*')
            ->from($db->quoteName('#__bsms_comments', 'c'))
            ->where($db->quoteName('c.published') . ' = :published')
            ->where($db->quoteName('c.study_id') . ' = :studyId')
            ->bind(':published', $published, ParameterType::INTEGER)
            ->bind(':studyId', $id, ParameterType::INTEGER)
            ->order($db->quoteName('c.comment_date') . ' ASC');
        $db->setQuery($query);

        return $db->loadObjectList();
    }

    /**
     * The state a newly submitted comment is stored with.
     *
     * Read from the comment_publish setting of every template in play, never from
     * the request's own fields: the comment is published only when all of them
     * allow it. Defaults to 0 — hold for approval — matching the field's own default in
     * template.xml, so an unset or unreadable setting holds the comment rather
     * than publishing it.
     *
     * @return  int  1 to publish immediately, 0 to hold for approval
     *
     * @since   10.5.8
     */
    public function getCommentPublishState(): int
    {
        foreach ($this->getCommentParamSets() as $params) {
            if ((int) $params->get('comment_publish', 0) !== 1) {
                return 0;
            }
        }

        return 1;
    }

    /**
     * The id of the template that governs comment submission.
     *
     * Taken from the active menu item, then the default template. The request's
     * own template is handled separately by getCommentParamSets(), which can only
     * add rules to this one.
     *
     * @return  int  The template id
     *
     * @since   __DEPLOY_VERSION__
     */
    public function getCommentTemplateId(): int
    {
        try {
            $menu = Factory::getApplication()->getMenu()->getActive();
        } catch (\Throwable $e) {
            $menu = null;
        }

        if ($menu !== null) {
            $t = (int) ($menu->query['t'] ?? 0);

            if ($t <= 0) {
                $t = (int) $menu->getParams()->get('t', 0);
            }

            if ($t > 0) {
                return $t;
            }
        }

        return 1;
    }

    /**
     * The parameters governing comment submission: the template resolved by
     * getCommentTemplateId(), overlaid with the active menu item's own settings
     * as the message page overlays them.
     *
     * @return  Registry
     *
     * @since   10.5.8
     */
    public function getCommentParams(): Registry
    {
        return $this->getCommentParamSets()[0];
    }

    /**
     * Every set of parameters a comment must satisfy.
     *
     * The first is the template from getCommentTemplateId(). When the request
     * names a different, existing and published template, its parameters follow:
     * a link may carry a template, but it can only tighten the rules, never loosen
     * them. Each set has the active menu item's own settings overlaid.
     *
     * @return  Registry[]  One or two parameter sets, the resolved template first
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    public function getCommentParamSets(): array
    {
        $app      = Factory::getApplication();
        $menu     = $app->isClient('site') ? $app->getParams() : null;
        $resolved = $this->getCommentTemplateId();
        $ids      = [$resolved];
        $requestT = $app->getInput()->getInt('t', 0);

        if ($requestT > 0 && $requestT !== $resolved) {
            $ids[] = $requestT;
        }

        $sets = [];

        foreach ($ids as $position => $id) {
            $template = Cwmparams::getTemplateparams($id);

            // getTemplateparams() falls back to the default template when the
            // requested one is missing or unpublished; that is not the template
            // the link named, so it adds nothing.
            if ($position > 0 && (int) ($template->id ?? 0) !== $id) {
                continue;
            }

            $params = new Registry();

            if (!empty($template->params)) {
                $params->loadString(
                    $template->params instanceof Registry ? $template->params->toString() : (string) $template->params
                );
            }

            if ($menu !== null) {
                $params->merge($menu);
            }

            $sets[] = $params;
        }

        return $sets;
    }

    /**
     * The comment fields as submitted, reduced to plain text.
     *
     * Comments are stored and displayed as plain text, so markup is removed on the
     * way in and every output escapes the value again.
     *
     * @return  array{full_name: string, user_email: string, comment_text: string, language: string}
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    public function getSubmittedComment(): array
    {
        $input = Factory::getApplication()->getInput();

        $name  = trim(CwmproclaimHelper::stripMarkup((string) $input->get('full_name', '', 'raw')));
        $email = trim((string) $input->get('user_email', '', 'raw'));
        $text  = trim(CwmproclaimHelper::stripMarkup((string) $input->get('comment_text', '', 'raw')));
        $lang  = (string) $input->get('language', '*', 'raw');

        return [
            'full_name'    => mb_substr($name, 0, 50),
            'user_email'   => MailHelper::isEmailAddress($email) ? mb_substr($email, 0, 100) : '',
            'comment_text' => $text,
            'language'     => preg_match('/^(\*|[a-zA-Z]{2,3}(-[a-zA-Z0-9]{2,8})?)$/', $lang) ? $lang : '*',
        ];
    }

    /**
     * Why the current visitor may not comment on a message, if they may not.
     *
     * The comments must be switched on for the visitor's view levels, the visitor
     * must hold the posting level, and the message must be published, inside its
     * publish dates and in a view level the visitor holds.
     *
     * @param   int  $studyId  The message being commented on
     *
     * @return  string|null  A language key describing the refusal, or null when the comment may be posted
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    public function getCommentPostingError(int $studyId): ?string
    {
        $user   = Factory::getApplication()->getIdentity();
        $groups = array_map('intval', $user->getAuthorisedViewLevels());

        foreach ($this->getCommentParamSets() as $params) {
            $show   = (int) $params->get('show_comments', 0);
            $access = (int) $params->get('comment_access', 0);

            if ($show < 1 || !\in_array($show, $groups, true)) {
                return 'JERROR_ALERTNOAUTHOR';
            }

            if ($access < 1 || !\in_array($access, $groups, true)) {
                return 'JERROR_ALERTNOAUTHOR';
            }
        }

        if ($studyId < 1 || $groups === []) {
            return 'JBS_CMN_ITEM_NOT_PUBLISHED';
        }

        $db       = $this->getDatabase();
        $now      = Factory::getDate()->toSql();
        $nullDate = $db->getNullDate();
        $query    = $db->createQuery();
        $query->select($db->quoteName('s.id'))
            ->from($db->quoteName('#__bsms_studies', 's'))
            ->where($db->quoteName('s.id') . ' = :studyId')
            ->whereIn($db->quoteName('s.published'), [1, 2])
            ->whereIn($db->quoteName('s.access'), $groups)
            ->where(
                '(' . $db->quoteName('s.publish_up') . ' IS NULL OR '
                . $db->quoteName('s.publish_up') . ' = :nullUp OR '
                . $db->quoteName('s.publish_up') . ' <= :nowUp)'
            )
            ->where(
                '(' . $db->quoteName('s.publish_down') . ' IS NULL OR '
                . $db->quoteName('s.publish_down') . ' = :nullDown OR '
                . $db->quoteName('s.publish_down') . ' >= :nowDown)'
            )
            ->bind(':studyId', $studyId, ParameterType::INTEGER)
            ->bind(':nullUp', $nullDate)
            ->bind(':nowUp', $now)
            ->bind(':nullDown', $nullDate)
            ->bind(':nowDown', $now);
        $db->setQuery($query);

        return $db->loadResult() ? null : 'JBS_CMN_ITEM_NOT_PUBLISHED';
    }

    /**
     * The captcha plugin that guards the comment form, chosen as Joomla's captcha
     * field chooses it: Proclaim's Captcha option, then the site's default captcha.
     *
     * ⚠️ A plugin that isn't enabled counts as none, so a comment is never refused
     * for a captcha the form can't show.
     *
     * @return  string  The plugin name, or an empty string when comments need no captcha.
     *
     * @since   10.7.9
     * @throws  \Exception  When the application can't be loaded.
     */
    public function getCommentCaptcha(): string
    {
        $app    = Factory::getApplication();
        $plugin = $app->get('captcha', '0');

        if ($app->isClient('site')) {
            $plugin = $app->getParams()->get('captcha', $plugin);
        }

        $plugin = (string) $plugin;

        if ($plugin === '' || $plugin === '0' || !PluginHelper::isEnabled('captcha', $plugin)) {
            return '';
        }

        return $plugin;
    }

    /**
     * Check a comment's captcha answer with the plugin that displayed the captcha.
     *
     * @param   string  $plugin  The captcha plugin, from getCommentCaptcha().
     * @param   string  $answer  The value posted for the comment form's captcha field.
     *
     * @return  bool  True when the plugin accepts the answer.
     *
     * @since   10.7.9
     * @throws  \RuntimeException  When the plugin can't be loaded or reports an error.
     */
    public function checkCommentCaptcha(string $plugin, string $answer): bool
    {
        return (bool) Captcha::getInstance($plugin, ['namespace' => self::COMMENT_FORM])->checkAnswer($answer);
    }

    /**
     * Method to store a record
     *
     * @return    bool    True on success
     *
     * @throws \Exception
     * @since     7.0
     */
    public function storecomment(): bool
    {
        $row       = $this->getTable('Cwmcomment');
        $submitted = $this->getSubmittedComment();

        // Build data array from input (not raw $_POST).
        //
        // ⚠️ published and comment_date are NOT read from the request. The form
        // posts both, but a visitor decides what a visitor posts: `published`
        // set the moderation state directly, so anyone could approve their own
        // comment on a site configured to hold them.
        $data = [
            'study_id'     => Factory::getApplication()->getInput()->getInt('study_id', 0),
            'full_name'    => $submitted['full_name'],
            'user_email'   => $submitted['user_email'],
            'comment_text' => $submitted['comment_text'],
            'comment_date' => (new Date())->toSql(),
            'published'    => $this->getCommentPublishState(),
            'language'     => $submitted['language'],
        ];

        // Bind the form fields to the table
        if (!$row->bind($data)) {
            return false;
        }

        // Make sure the record is valid
        if (!$row->check()) {
            return false;
        }

        // Store the table to the database
        if (!$row->store()) {
            return false;
        }

        return true;
    }

    /**
     * Method for getting a form.
     *
     * @param   array  $data      Data for the form.
     * @param   bool   $loadData  True if the form is to load its own data (default case), false if not.
     *
     * @return  Form
     *
     * @throws \Exception
     * @since   4.0.0
     */
    public function getForm($data = [], $loadData = true): Form
    {
        return $this->loadForm(self::COMMENT_FORM, 'comment', ['control' => 'jform', 'load_data' => $loadData]);
    }

    /**
     * Method to auto-populate the model state.
     *
     * Note. Calling getState in this method will result in recursion.
     *
     * @return void
     *
     * @throws \Exception
     * @since    1.6
     */
    protected function populateState(): void
    {
        $app = Factory::getApplication();

        // Load state from the request.
        $pk = $app->getInput()->get('id', '', 'int');
        $this->setState('study.id', $pk);

        $offset = $app->getInput()->get('limitstart', '', 'int');
        $this->setState('list.offset', $offset);

        // Load the parameters.
        $params = $app->getParams();
        $this->setState('params', $params);
        $template = Cwmparams::getTemplateparams();
        $admin    = Cwmparams::getAdmin();

        $template->params->merge($params);
        $template->params->merge($admin->params);
        $params = $template->params;

        $t = (int)$params->get('sermonid');

        if (!$t) {
            $t = $app->getInput()->get('t', 1, 'int');
        }

        $template->id = $t;

        $this->setState('template', $template);
        $this->setState('administrator', $admin);

        $user = $app->getIdentity();

        if (
            (!$user->authorise('core.edit.state', 'com_proclaim')) && (!$user->authorise(
                'core.edit',
                'com_proclaim'
            ))
        ) {
            $this->setState('filter.published', 1);
            $this->setState('filter.archived', 2);
        }
    }
}
