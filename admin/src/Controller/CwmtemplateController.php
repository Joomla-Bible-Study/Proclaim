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

use CWM\Component\Proclaim\Administrator\Controller\Trait\MultiCampusAccessTrait;
use CWM\Component\Proclaim\Administrator\Controller\Trait\SectionAccessTrait;
use CWM\Component\Proclaim\Administrator\Helper\CwmactionlogHelper;
use CWM\Component\Proclaim\Administrator\Helper\CwmlocationHelper;
use CWM\Component\Proclaim\Administrator\Model\CwmtemplateModel;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Log\Log;
use Joomla\CMS\MVC\Controller\FormController;
use Joomla\CMS\MVC\Model\BaseDatabaseModel;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Session\Session;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;
use Joomla\Utilities\ArrayHelper;

/**
 * Template controller class
 *
 * @package  Proclaim.Admin
 * @since    7.0.0
 */
class CwmtemplateController extends FormController
{
    use MultiCampusAccessTrait;
    use SectionAccessTrait;

    /**
     * The database table for access level checks.
     *
     * @var    string
     * @since  10.3.0
     */
    protected string $accessTable = '#__bsms_templates';

    /**
     * The access.xml section these records belong to.
     *
     * @var    string
     * @since  10.5.8
     */
    protected string $aclSection = 'template';

    /**
     * Method override to check if you can edit an existing record.
     *
     * @param   array   $data  An array of input data.
     * @param   string  $key   The name of the key for the primary key.
     *
     * @return  bool
     *
     * @throws \Exception
     * @since   10.1.0
     */
    protected function allowEdit($data = [], $key = 'id'): bool
    {
        $recordId = (int) ($data[$key] ?? 0);

        $denied = $this->checkRecordAccessLevel($recordId);
        if ($denied === false) {
            return false;
        }

        $user    = Factory::getApplication()->getIdentity();
        $isAdmin = $user->authorise('core.admin');

        // Location-based access check: non-admins can only edit templates
        // assigned to their campus. Global templates (location_id = 0/NULL)
        // are read-only — campus users must clone them first.
        if (!$isAdmin && $recordId > 0 && CwmlocationHelper::isEnabled()) {
            $db    = Factory::getContainer()->get(DatabaseInterface::class);
            $query = $db->createQuery()
                ->select($db->quoteName('location_id'))
                ->from($db->quoteName('#__bsms_templates'))
                ->where($db->quoteName('id') . ' = :rid')
                ->bind(':rid', $recordId, ParameterType::INTEGER);
            $db->setQuery($query);
            $locationId = (int) $db->loadResult();

            if ($locationId === 0) {
                return false;
            }

            $accessible = CwmlocationHelper::getUserLocations((int) $user->id);

            if (!empty($accessible) && !\in_array($locationId, $accessible, true)) {
                return false;
            }
        }

        return $this->allowSectionEdit((int) ($data[$key] ?? 0));
    }

    /**
     * Copy Template
     *
     * @return void
     *
     * @throws \Exception
     * @since 7.0
     */
    public function copy(): void
    {
        $this->checkToken();

        if (!Factory::getApplication()->getIdentity()->authorise('core.create', 'com_proclaim.template')) {
            $this->setRedirect(
                'index.php?option=com_proclaim&view=cwmtemplates',
                Text::_('JERROR_ALERTNOAUTHOR'),
                'error'
            );

            return;
        }

        $input = Factory::getApplication()->getInput();
        $cid   = $input->get('cid', '', 'array');
        ArrayHelper::toInteger($cid);

        $model = $this->getModel('Cwmtemplate');

        try {
            $model->copy($cid);
            $msg  = Text::_('JBS_TPL_TEMPLATE_COPIED');
            $type = 'message';
        } catch (\RuntimeException $e) {
            $msg  = $e->getMessage();
            $type = 'error';
        }

        $this->setRedirect('index.php?option=com_proclaim&view=cwmtemplates', $msg, $type);
    }

    /**
     * AJAX handler to load a fieldset for lazy-loading tabs
     *
     * @return  void
     *
     * @throws \JsonException
     * @since   10.0.0
     */
    public function loadFieldset(): void
    {
        $app = Factory::getApplication();
        header('Content-Type: application/json; charset=utf-8');

        // Check for request forgeries
        if (!Session::checkToken('get')) {
            echo json_encode(['success' => false, 'error' => 'Invalid token'], JSON_THROW_ON_ERROR);
            $app->close();

            return;
        }
        $input     = $app->getInput();
        $fieldset  = $input->getString('fieldset', '');
        $id        = $input->getInt('id', 0);

        if (empty($fieldset)) {
            echo json_encode(['success' => false, 'error' => 'No fieldset specified'], JSON_THROW_ON_ERROR);
            $app->close();

            return;
        }

        try {
            /** @var CwmtemplateModel $model */
            $model = $this->getModel('Cwmtemplate');

            // Load the form
            $form = $model->getForm([], true);

            if (!$form) {
                echo json_encode(['success' => false, 'error' => 'Could not load form'], JSON_THROW_ON_ERROR);
                $app->close();

                return;
            }

            // If editing an existing template, bind the data
            if ($id > 0) {
                $item = $model->getItem($id);

                if ($item) {
                    $form->bind($item);
                }
            }

            // Get the fieldset
            $fields = $form->getFieldset($fieldset);

            if (empty($fields)) {
                echo json_encode(
                    ['success' => false, 'error' => 'Fieldset not found: ' . $fieldset],
                    JSON_THROW_ON_ERROR
                );
                $app->close();

                return;
            }

            // Render the fieldset HTML
            $html = '';

            foreach ($fields as $field) {
                $html .= $field->renderField();
            }

            echo json_encode(['success' => true, 'html' => $html], JSON_THROW_ON_ERROR);
        } catch (\Exception $e) {
            echo json_encode(['success' => false, 'error' => $e->getMessage()], JSON_THROW_ON_ERROR);
        }

        $app->close();
    }

    /**
     * AJAX handler to load the Layout Editor tab content
     * This enables lazy-loading of the Layout Editor for faster initial page load
     *
     * @return  void
     *
     * @since 10.1.0
     */
    public function loadLayoutEditor(): void
    {
        $app   = Factory::getApplication();
        $input = $app->getInput();
        $id    = $input->getInt('id', 0);

        try {
            /** @var CwmtemplateModel $model */
            $model = $this->getModel('Cwmtemplate');

            // Load the form
            $form = $model->getForm([], true);

            if (!$form) {
                echo '<div class="alert alert-danger">Could not load form</div>';
                $app->close();

                return;
            }

            // Load the item data
            $item = $model->getItem($id);

            if ($item && $id > 0) {
                $form->bind($item);
            }

            // Capture output from edit_layout.php
            ob_start();

            // edit_layout.php expects: $this->form, $this->item, $this->getDocument()
            $layoutFile = JPATH_ADMINISTRATOR . '/components/com_proclaim/tmpl/cwmtemplate/edit_layout.php';

            if (file_exists($layoutFile)) {
                // Bind to an anonymous class that provides the expected context
                $context = new class ($app, $form, $item) {
                    public $form;
                    public $item;
                    private $app;

                    public function __construct($app, $form, $item)
                    {
                        $this->app  = $app;
                        $this->form = $form;
                        $this->item = $item;
                    }

                    public function getDocument()
                    {
                        return $this->app->getDocument();
                    }
                };

                // Include the layout file with proper context
                (function ($filePath) {
                    include $filePath;
                })->call($context, $layoutFile);
            } else {
                echo '<div class="alert alert-danger">Layout file not found</div>';
            }

            $html = ob_get_clean();

            // Output the HTML
            echo $html;
        } catch (\Throwable $e) {
            // ⚠️ \Throwable, not \Exception. This response is injected straight
            // into the tab, and a TypeError is an \Error -- which \Exception does
            // not catch. One escaping from here does not produce the alert below:
            // it produces Joomla's whole error page, banner and main menu and
            // all, nested inside the Layout Editor tab. That is what a fresh
            // install has been showing.
            // ⚠️ Name the array-valued params. Joomla's field layouts pass the
            // value straight to htmlspecialchars(), so one array among a few
            // hundred params fails the whole fieldset with a message that says
            // only "array given" -- and the stack ends in Joomla's layout, not
            // in anything of ours. Without this the next person starts where
            // this one did: knowing a param is wrong and not which.
            $arrayParams = [];

            if (isset($form)) {
                foreach ((array) $form->getData()->get('params', []) as $key => $value) {
                    if (\is_array($value)) {
                        $arrayParams[] = $key;
                    }
                }
            }

            Log::add(
                \sprintf(
                    'loadLayoutEditor failed for template %d: %s: %s at %s:%d. Array-valued params: %s',
                    $id,
                    $e::class,
                    $e->getMessage(),
                    $e->getFile(),
                    $e->getLine(),
                    $arrayParams ? implode(', ', $arrayParams) : 'none'
                ),
                Log::ERROR,
                'com_proclaim'
            );

            echo '<div class="alert alert-danger">'
                . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8')
                . '</div>';
        }

        $app->close();
    }

    /**
     * Method to run batch operations.
     *
     * @param   object|null  $model  The model.
     *
     * @return  bool     True if successful, false otherwise and internal error is set.
     *
     * @throws \Exception
     * @since   1.6
     */
    public function batch($model = null): bool
    {
        $this->checkToken();

        // Preset the redirect
        $this->setRedirect(
            Route::_('index.php?option=com_proclaim&view=cwmtemplates' . $this->getRedirectToListAppend(), false)
        );

        return parent::batch($this->getModel());
    }

    /**
     * Method to run after a successful save.
     *
     * @param   BaseDatabaseModel  $model      The model.
     * @param   array              $validData  The validated data.
     *
     * @return  void
     *
     * @since   10.1.0
     */
    protected function postSaveHook(BaseDatabaseModel $model, $validData = []): void
    {
        $id    = (int) $model->getState('cwmtemplate.id');
        $isNew = empty($validData['id']);
        $key   = $isNew ? 'COM_PROCLAIM_ACTION_LOG_ITEM_ADDED' : 'COM_PROCLAIM_ACTION_LOG_ITEM_UPDATED';
        $title = $validData['title'] ?? '';

        CwmactionlogHelper::log($key, $title, 'template', $id);
    }
}
