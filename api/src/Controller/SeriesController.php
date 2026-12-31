<?php

/**
 * @package    Proclaim.Admin
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 */

namespace CWM\Component\Proclaim\Api\Controller;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;

// phpcs:enable PSR1.Files.SideEffects

use CWM\Component\Proclaim\Administrator\Helper\CwmepisodenumberHelper;
use CWM\Component\Proclaim\Administrator\Lib\Cwmassets;
use CWM\Component\Proclaim\Administrator\Model\CwmepisodeauditModel;
use Joomla\CMS\Access\Exception\NotAllowed;
use Joomla\CMS\Filter\InputFilter;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\Controller\Exception\CheckinCheckout;
use Joomla\CMS\MVC\Controller\Exception\ResourceNotFound;
use Joomla\CMS\MVC\Controller\Exception\Save;
use Joomla\CMS\MVC\Model\BaseDatabaseModel;
use Joomla\CMS\MVC\View\JsonApiView;
use Tobscure\JsonApi\Exception\InvalidParameterException;

/**
 * API controller for series.
 *
 * GET    /api/index.php/v1/proclaim/series               — list (published + archived)
 * GET    /api/index.php/v1/proclaim/series/:id           — detail
 * POST   /api/index.php/v1/proclaim/series               — create
 * PATCH  /api/index.php/v1/proclaim/series/:id           — update
 * DELETE /api/index.php/v1/proclaim/series/:id           — delete
 * POST   /api/index.php/v1/proclaim/series/:id/renumber  — renumber its episodes, or preview it
 *
 * Filters: ?filter[search]=&filter[location]=&filter[language]=
 *
 * Note: Doctrine singularize('series') === 'series', so write operations
 * override add/edit/delete to set $itemModelRequested for the singular model.
 *
 * @since  10.3.0
 */
class SeriesController extends AbstractWritableController
{
    /**
     * Columns the list route selects, overriding the admin screen's narrower set.
     *
     * The admin Series screen shows no description, thumbnail or teacher, so its
     * query does not select them, and JsonapiView renders only what the row
     * actually carries. `list.select` is the seam for asking the same model for
     * more without widening the admin query.
     *
     * @var    string[]
     * @since  10.5.8
     */
    protected const LIST_SELECT = [
        'series.id',
        'series.series_text',
        'series.alias',
        'series.description',
        'series.series_thumbnail',
        'series.teacher',
        'series.published',
        'series.access',
        'series.language',
        'series.ordering',
        'series.created',
        'series.checked_out',
        'series.checked_out_time',
    ];

    protected $contentType = 'series';

    protected $default_view = 'series';

    protected $logType = 'serie';

    protected $logTitleField = 'series_text';

    /**
     * Map API model names to Cwm-prefixed Proclaim classes.
     *
     * Series is special: Doctrine singularize('series') === 'series', so
     * both list and item requests pass 'series'. We track which context
     * we're in via $itemModelRequested (set by displayItem override).
     *
     * @since  10.3.0
     */
    private bool $itemModelRequested = false;

    /**
     * List series — published and archived only.
     *
     * Supports query filters: ?filter[search]=keyword&filter[location]=1&filter[language]=en-GB
     *
     * @return  static
     *
     * @since   10.3.0
     */
    public function displayList()
    {
        $this->modelState->set('filter.published', [1, 2]);

        $this->modelState->set('list.select', implode(', ', self::LIST_SELECT));

        $apiFilter = $this->input->get('filter', [], 'array');
        $clean     = InputFilter::getInstance();

        if (\array_key_exists('search', $apiFilter)) {
            $this->modelState->set('filter.search', $clean->clean($apiFilter['search'], 'STRING'));
        }

        if (\array_key_exists('location', $apiFilter)) {
            $this->modelState->set('filter.location', $clean->clean($apiFilter['location'], 'INT'));
        }

        if (\array_key_exists('language', $apiFilter)) {
            $this->modelState->set('filter.language', $clean->clean($apiFilter['language'], 'CMD'));
        }

        return parent::displayList();
    }

    /**
     * Display a single series item.
     *
     * @param   int|null  $id  The item ID
     *
     * @return  static
     *
     * @since   10.3.0
     */
    public function displayItem($id = null)
    {
        $this->itemModelRequested = true;

        return parent::displayItem($id);
    }

    /**
     * The series list model. While an item is read, getModel('series') returns
     * the item model, so the list model is named here.
     *
     * @return  mixed  The list model
     *
     * @since   10.7.16
     */
    protected function visibilityListModel(): mixed
    {
        return $this->getModel('Cwmseries', 'Administrator', ['ignore_request' => true]);
    }

    /**
     * Create a new series — sets singular model context.
     *
     * @return  void
     *
     * @since   10.3.0
     */
    public function add()
    {
        $this->itemModelRequested = true;

        parent::add();
    }

    /**
     * Update an existing series — sets singular model context.
     *
     * @return  void
     *
     * @since   10.3.0
     */
    public function edit()
    {
        $this->itemModelRequested = true;

        parent::edit();
    }

    /**
     * Delete a series — sets singular model context.
     *
     * @param   int|null  $id  The item ID
     *
     * @return  void
     *
     * @since   10.3.0
     */
    public function delete($id = null)
    {
        $this->itemModelRequested = true;

        parent::delete($id);
    }

    /**
     * Renumber the series' episodes, or preview doing so.
     *
     * POST /api/index.php/v1/proclaim/series/:id/renumber, with a JSON object
     * body whose keys CwmepisodenumberHelper::parseRenumberRequest() lists. The
     * admin screen's Renumber episodes action does the same work, with the
     * same plan and the same checks.
     *
     * - With preview true, it answers with the plan and its fingerprint and
     *   writes nothing.
     * - Otherwise it renumbers the series. Given a fingerprint, it does so only
     *   while the plan still matches the preview that returned it; without
     *   one, it applies the plan a preview made now would show.
     *
     * Answers 200 with what was planned or done. Refusals:
     * - 400: the request isn't valid.
     * - 403: the caller can't edit messages, or can't see or edit one the
     *   renumber touches.
     * - 404: there is no such series.
     * - 409: a message that would change is checked out, or the plan no longer
     *   matches the fingerprint.
     *
     * @return  static
     *
     * @since   10.7.16
     * @throws  NotAllowed  When the caller may not renumber the series
     * @throws  InvalidParameterException  When the request isn't valid
     * @throws  ResourceNotFound  When there is no such series
     * @throws  CheckinCheckout  When a message that would change is checked out
     * @throws  Save  When the plan no longer matches the fingerprint
     * @throws  \RuntimeException  When the write failed and was rolled back
     * @throws  \JsonException  When a plan cannot be fingerprinted
     * @throws  \Exception  When the renumber view can't be created
     */
    public function renumber(): static
    {
        if (!$this->app->getIdentity()->authorise('core.api', $this->option)) {
            throw new NotAllowed(Text::_('JLIB_APPLICATION_ERROR_EDIT_NOT_PERMITTED'), 403);
        }

        $messageActions = Cwmassets::sectionActions('message');

        if (!$messageActions->get('core.edit') && !$messageActions->get('core.edit.own')) {
            throw new NotAllowed(Text::_('JLIB_APPLICATION_ERROR_EDIT_NOT_PERMITTED'), 403);
        }

        try {
            $request = CwmepisodenumberHelper::parseRenumberRequest($this->input->json->getRaw());
        } catch (\InvalidArgumentException $e) {
            throw new InvalidParameterException($e->getMessage(), 0, $e);
        }

        // Joomla's API application puts a POST route's variables in the POST
        // input; the request input reads only the JSON body.
        $seriesId = $this->input->post->getInt('id', 0) ?: $this->input->getInt('id', 0);

        /** @var CwmepisodeauditModel $model */
        $model   = $this->getModel('Cwmepisodeaudit', '', ['ignore_request' => true]);
        $preview = $model->getRenumberPreview([$seriesId], $request['options'])[$seriesId] ?? null;

        if ($preview === null) {
            throw new ResourceNotFound(\sprintf('There is no series with id %d.', $seriesId), 404);
        }

        // A series holding messages the caller can't see has nothing to
        // preview: the plan is withheld either way, so say why, as apply does.
        if (isset($preview['blockers']['access'])) {
            throw new NotAllowed($preview['blockers']['access'], 403);
        }

        if ($request['preview']) {
            return $this->renderRenumber($model, self::renumberItem(
                $seriesId,
                $preview['title'],
                $request['options'],
                $preview['plan'],
                $preview['messages'],
                $preview['fingerprint'],
                $preview['blockers'],
                true,
                0
            ));
        }

        // A blocker found now is reported before staleness: a fingerprint
        // can't make an uneditable or checked-out message renumberable.
        if ($preview['blockers'] !== []) {
            throw self::renumberRefusal($preview['blockers']);
        }

        $fingerprint = $request['fingerprint'] ?? $preview['fingerprint'];
        $outcome     = $model->renumberSeries($seriesId, $request['options'], $fingerprint);

        switch ($outcome['status']) {
            case CwmepisodeauditModel::RENUMBERED:
            case CwmepisodeauditModel::UNCHANGED:
                return $this->renderRenumber($model, self::renumberItem(
                    $seriesId,
                    $outcome['title'],
                    $request['options'],
                    $outcome['plan'],
                    $outcome['messages'],
                    $fingerprint,
                    [],
                    false,
                    $outcome['count']
                ));

            case CwmepisodeauditModel::CHANGED:
                throw new Save('The series has changed since that preview, so nothing was renumbered. Preview it again.', 409);

            case CwmepisodeauditModel::BLOCKED:
                throw self::renumberRefusal($outcome['blockers']);

            case CwmepisodeauditModel::MISSING:
                throw new ResourceNotFound(\sprintf('There is no series with id %d.', $seriesId), 404);

            default:
                throw new \RuntimeException('Renumbering failed, so the series was left as it was.', 500);
        }
    }

    /**
     * The refusal for what stops a renumber.
     *
     * Not being allowed to see or edit a message is a 403. A message that is
     * only checked out is a 409, since it can be renumbered once checked in.
     *
     * @param   array<string, string>  $blockers  Reasons by kind, as CwmepisodeauditModel::getRenumberBlockers() gives them.
     *
     * @return  \RuntimeException  The exception to throw
     *
     * @since   10.7.16
     */
    private static function renumberRefusal(array $blockers): \RuntimeException
    {
        $permission = array_intersect_key($blockers, ['access' => true, 'edit' => true]);

        if ($permission !== []) {
            return new NotAllowed(implode(' ', $permission), 403);
        }

        return new CheckinCheckout(implode(' ', $blockers), 409);
    }

    /**
     * The renumber response for one series.
     *
     * Each message row leaves out who created it and who has it checked out.
     *
     * @param   int                    $seriesId     The series.
     * @param   string                 $title        Its title.
     * @param   array                  $options      The options it was planned with.
     * @param   array                  $plan         The plan, from CwmepisodenumberHelper::planRenumber().
     * @param   array                  $messages     The series' messages, by id.
     * @param   string                 $fingerprint  The plan's fingerprint; empty when it is withheld.
     * @param   array<string, string>  $blockers     What stops the caller, by kind.
     * @param   bool                   $preview      Whether this was a preview.
     * @param   int                    $renumbered   How many numbers were written.
     *
     * @return  \stdClass  The item the renumber view renders
     *
     * @since   10.7.16
     */
    private static function renumberItem(
        int $seriesId,
        string $title,
        array $options,
        array $plan,
        array $messages,
        string $fingerprint,
        array $blockers,
        bool $preview,
        int $renumbered
    ): \stdClass {
        $rows = [];

        foreach ($plan as $step) {
            $message = $messages[$step['id']] ?? [];
            $rows[]  = [
                'id'       => (int) $step['id'],
                'title'    => (string) ($message['studytitle'] ?? ''),
                'date'     => $message['studydate'] ?? null,
                'state'    => (int) ($message['published'] ?? 0),
                'old'      => (string) $step['old'],
                'new'      => (string) $step['new'],
                'included' => (bool) $step['included'],
            ];
        }

        return (object) [
            'id'          => $seriesId,
            'title'       => $title,
            'preview'     => $preview,
            'options'     => $options,
            'fingerprint' => $fingerprint === '' ? null : $fingerprint,
            'changes'     => \count(array_filter($rows, static fn (array $row): bool => $row['old'] !== $row['new'])),
            'renumbered'  => $renumbered,
            'blockers'    => (object) $blockers,
            'messages'    => $rows,
        ];
    }

    /**
     * Render a renumber response through the renumber JSON:API view.
     *
     * @param   CwmepisodeauditModel  $model  The model that made it. Joomla's item rendering asks the view's model for errors.
     * @param   \stdClass             $item   The response, from renumberItem().
     *
     * @return  static
     *
     * @since   10.7.16
     * @throws  \Exception  When the view can't be created
     */
    private function renderRenumber(CwmepisodeauditModel $model, \stdClass $item): static
    {
        /** @var JsonApiView $view */
        $view = $this->getView('renumber', $this->app->getDocument()->getType(), '', [
            'base_path'   => $this->basePath,
            'layout'      => 'default',
            'contentType' => 'renumber',
        ]);

        $view->setModel($model, true);
        $view->setDocument($this->app->getDocument());
        $view->displayItem($item);

        return $this;
    }

    /**
     * Get the model, mapping API names to Cwm-prefixed Proclaim classes.
     *
     * @param   string  $name    Model name
     * @param   string  $prefix  Model prefix
     * @param   array   $config  Configuration
     *
     * @return  BaseDatabaseModel|false
     *
     * @since   10.3.0
     */
    public function getModel($name = '', $prefix = '', $config = [])
    {
        if (strtolower($name) === 'series') {
            $name = $this->itemModelRequested ? 'Cwmserie' : 'Cwmseries';

            return parent::getModel($name, $prefix, $config);
        }

        $map = [
            'serie' => 'Cwmserie',
        ];

        $name = $map[strtolower($name)] ?? $name;

        return parent::getModel($name, $prefix, $config);
    }

    /**
     * Strip protected fields from API input.
     *
     * @param   array  $data  The incoming data
     *
     * @return  array  The cleaned data
     *
     * @since   10.3.0
     */
    protected function preprocessSaveData(array $data): array
    {
        return $this->stripProtectedFields($data);
    }
}
