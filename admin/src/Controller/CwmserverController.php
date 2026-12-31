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

use CWM\Component\Proclaim\Administrator\Addons\CWMAddon;
use CWM\Component\Proclaim\Administrator\Addons\Servers\Youtube\CWMAddonYoutube;
use CWM\Component\Proclaim\Administrator\Controller\Trait\ModalFormTrait;
use CWM\Component\Proclaim\Administrator\Controller\Trait\MultiCampusAccessTrait;
use CWM\Component\Proclaim\Administrator\Controller\Trait\SectionAccessTrait;
use CWM\Component\Proclaim\Administrator\Helper\CwmactionlogHelper;
use CWM\Component\Proclaim\Administrator\Model\CwmserverModel;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\Controller\FormController;
use Joomla\CMS\MVC\Model\BaseDatabaseModel;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Session\Session;
use Joomla\CMS\Uri\Uri;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * Controller for Server
 *
 * @package  Proclaim.Admin
 * @since    7.0.0
 */
class CwmserverController extends FormController
{
    use MultiCampusAccessTrait;
    use SectionAccessTrait;
    use ModalFormTrait;

    /**
     * The database table for access level checks.
     *
     * @var    string
     * @since  10.3.0
     */
    protected string $accessTable = '#__bsms_servers';

    /**
     * The access.xml section these records belong to.
     *
     * @var    string
     * @since  10.5.8
     */
    protected string $aclSection = 'server';

    /**
     * Method to add a new record.
     *
     * @return  bool  True if the record can be added, an error object if not.
     *
     * @throws \Exception
     * @since   7.0.0
     */
    public function add(): bool
    {
        $app = Factory::getApplication();

        if (parent::add()) {
            $app->setUserState('com_proclaim.edit.cwmserver.server_name', null);
            $app->setUserState('com_proclaim.edit.cwmserver.type', null);

            return true;
        }

        return false;
    }

    /**
     * Resets the User state for the server type. Needed to allow the value from the DB to be used
     *
     * @param   string  $key     The name of the primary key of the URL variable.
     * @param   string  $urlVar  The name of the URL variable if different from the primary key
     *                           (sometimes required to avoid router collisions).
     *
     * @return  bool
     *
     * @throws \Exception
     * @since   9.0.0
     */
    public function edit($key = null, $urlVar = null): bool
    {
        $app    = Factory::getApplication();
        $result = parent::edit();

        if ($result) {
            $app->setUserState('com_proclaim.edit.cwmserver.server_name', null);
            $app->setUserState('com_proclaim.edit.cwmserver.type', null);
        }

        return $result;
    }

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
        $denied = $this->checkRecordAccessLevel((int) ($data[$key] ?? 0));
        if ($denied === false) {
            return false;
        }

        return $this->allowSectionEdit((int) ($data[$key] ?? 0));
    }

    /**
     * Sets the type of endpoint currently being configured.
     *
     * @return  void
     *
     * @throws \Exception
     * @since   9.0.0
     */
    /**
     * Render the tab-set region for a chosen server type, for the in-place swap.
     *
     * The other half of the picker: types.php calls submitbutton with the
     * chosen key, and instead of submitting the whole form — losing whatever
     * was typed, turning every failure into a navigation — the edit screen
     * fetches this fragment and swaps it in. The type lands in user state
     * exactly as setType() put it, so the model renders the same form either
     * way and a subsequent save reads the same state it always has.
     *
     * @return  void
     *
     * @throws  \Exception
     * @since   10.7.0
     */
    public function typeFields(): void
    {
        $app = Factory::getApplication();

        if (!Session::checkToken('get') && !Session::checkToken()) {
            $app->setHeader('status', '403 Forbidden');
            $app->sendHeaders();
            echo Text::_('JINVALID_TOKEN');
            $app->close();
        }

        // The fragment carries the record's stored settings, so it is held to
        // the same checks as the edit form it replaces part of.
        $recordId = $this->input->getInt('id');
        $allowed  = $recordId > 0
            ? $this->allowEdit(['id' => $recordId]) && $this->checkEditId('com_proclaim.edit.cwmserver', $recordId)
            : $this->allowAdd();

        if (!$allowed) {
            $app->setHeader('status', '403 Forbidden');
            $app->sendHeaders();
            echo Text::_('JERROR_ALERTNOAUTHOR');
            $app->close();
        }

        // Same rule as setType(): a plain key, or nothing happens.
        $typeKey = strtolower(trim($this->input->getString('type', '')));

        if ($typeKey === '' || !preg_match('/^[a-z0-9_-]+$/', $typeKey)) {
            $app->setHeader('status', '400 Bad Request');
            $app->sendHeaders();
            echo Text::_('JBS_SVR_TYPE_NOT_RECOGNISED');
            $app->close();
        }

        $app->setUserState('com_proclaim.edit.cwmserver.type', $typeKey);

        $model = $this->getModel('Cwmserver', 'Administrator', []);
        $view  = $this->getView('Cwmserver', 'html');
        $view->setModel($model, true);
        $view->setLayout('tabs');
        $view->document = $app->getDocument();

        $view->display();
        $app->close();
    }

    public function setType(): void
    {
        $this->checkToken();

        $app   = Factory::getApplication();
        $input = $app->getInput();

        $data  = $input->get('jform', [], 'post');

        $authorised = (int) ($data['id'] ?? 0) > 0
            ? $this->allowEdit($data)
            : $this->allowAdd($data);

        if (!$authorised) {
            $this->setRedirect(
                Route::_('index.php?option=' . $this->option . '&view=' . $this->view_list, false),
                Text::_('JERROR_ALERTNOAUTHOR'),
                'error'
            );

            return;
        }

        $sname = $data['server_name'] ?? '';

        // ⚠️ A plain server-type key, e.g. "youtube". It used to be decoded as
        // base64 JSON, which never worked: the type field is a
        // ModalSelectField, and its readonly title input and hidden value input
        // share the name jform[type]. The picker's assignment to
        // elements['jform[type]'] hit a RadioNodeList and did nothing, so what
        // arrived here was the hidden input's key, not the payload — which
        // base64_decode then turned into rubbish and json_decode threw on,
        // taking the whole screen down with it.
        //
        // Read as request data, so a stale form or a hand-made POST is a
        // message rather than an error page.
        $typeKey  = strtolower(trim((string) ($data['type'] ?? '')));
        $recordId = (int) ($data['id'] ?? 0);

        if ($typeKey === '' || !preg_match('/^[a-z0-9_-]+$/', $typeKey)) {
            $app->enqueueMessage(Text::_('JBS_SVR_TYPE_NOT_RECOGNISED'), 'warning');

            $this->setRedirect(
                Route::_('index.php?option=' . $this->option . '&view=' . $this->view_list, false)
            );

            return;
        }

        // Save the endpoint in the session
        $app->setUserState('com_proclaim.edit.cwmserver.type', $typeKey);
        $app->setUserState('com_proclaim.edit.cwmserver.server_name', $sname);

        $this->setRedirect(
            Route::_(
                'index.php?option=' . $this->option . '&view=' . $this->view_item .
                $this->getRedirectToItemAppend((int) $recordId),
                false
            )
        );
    }

    /**
     * Generic AJAX handler for addon actions
     *
     * This method provides a single entry point for all addon AJAX requests.
     * It routes requests to the appropriate addon based on the 'addon' parameter
     * and dispatches to the specified action.
     *
     * URL format: index.php?option=com_proclaim&task=cwmserver.addonAjax&addon=youtube&action=testApi
     *
     * @return  void
     *
     * @throws \Exception
     * @since   10.0.0
     */
    public function addonAjax(): void
    {
        if (!Session::checkToken('get') && !Session::checkToken()) {
            CWMAddon::outputJson(['success' => false, 'error' => Text::_('JINVALID_TOKEN')]);

            return;
        }

        $app       = Factory::getApplication();
        $addonType = $app->getInput()->getString('addon', '');
        $action    = $app->getInput()->getString('action', '');

        if (empty($addonType)) {
            CWMAddon::outputJson(['success' => false, 'error' => 'No addon type specified']);

            return;
        }

        if (empty($action)) {
            CWMAddon::outputJson(['success' => false, 'error' => 'No action specified']);

            return;
        }

        CWMAddon::handleAjaxRequest($addonType, $action);
    }

    /**
     * Method to run batch operations.
     *
     * @param   CwmserverModel  $model  The model.
     *
     * @return  bool     True if successful, false otherwise and internal error is set.
     *
     * @throws \Exception
     * @since   1.6
     */
    public function batch($model = null): bool
    {
        $this->checkToken();

        $this->setRedirect(
            Route::_('index.php?option=com_proclaim&view=cwmservers' . $this->getRedirectToListAppend(), false)
        );

        return parent::batch($this->getModel());
    }

    /**
     * Initiate YouTube OAuth 2.0 authorization flow.
     *
     * Generates a state token, stores it in session, creates the Google
     * authorization URL and redirects to Google's consent screen.
     *
     * URL: index.php?option=com_proclaim&task=cwmserver.youtubeOAuth&server_id=X
     *
     * @return  void
     *
     * @throws  \Exception
     * @since   10.2.0
     */
    public function youtubeOAuth(): void
    {
        if (!Session::checkToken('get') && !Session::checkToken()) {
            $this->setRedirect(
                Route::_('index.php?option=com_proclaim&view=cwmservers', false),
                Text::_('JINVALID_TOKEN'),
                'error'
            );

            return;
        }

        $app      = Factory::getApplication();
        $serverId = $app->getInput()->getInt('server_id', 0);

        if (!$serverId) {
            $app->enqueueMessage(Text::_('JBS_ADDON_YOUTUBE_OAUTH_NO_SERVER'), 'error');
            $this->setRedirect(Route::_('index.php?option=com_proclaim&view=cwmservers', false));

            return;
        }

        if (!$this->allowEdit(['id' => $serverId])) {
            $this->setRedirect(
                Route::_('index.php?option=com_proclaim&view=cwmservers', false),
                Text::_('JERROR_ALERTNOAUTHOR'),
                'error'
            );

            return;
        }

        // Build callback URL
        $callbackUrl = rtrim(Uri::base(), '/')
            . '/index.php?option=com_proclaim&task=cwmserver.youtubeOAuthCallback';

        // Create Google OAuth client via addon
        $addon  = new CWMAddonYoutube();
        $client = $addon->createOAuthClient($serverId, $callbackUrl);

        if (!$client) {
            $app->enqueueMessage(Text::_('JBS_ADDON_YOUTUBE_OAUTH_NO_CREDENTIALS'), 'error');
            $this->setRedirect(
                Route::_(
                    'index.php?option=com_proclaim&view=cwmserver&layout=edit&id=' . $serverId,
                    false
                )
            );

            return;
        }

        // Generate random state token and store in session
        $state = bin2hex(random_bytes(16));
        $app->getSession()->set('youtube_oauth_state', $state);
        $app->getSession()->set('youtube_oauth_server_id', $serverId);

        $client->setState($state);
        $authUrl = $client->createAuthUrl();

        $app->redirect($authUrl);
    }

    /**
     * Handle Google OAuth 2.0 callback after user grants consent.
     *
     * Validates the state parameter against the session, exchanges the
     * authorization code for tokens, saves them, and closes the popup.
     *
     * URL: index.php?option=com_proclaim&task=cwmserver.youtubeOAuthCallback
     *
     * @return  void
     *
     * @throws  \Exception
     * @since   10.2.0
     */
    public function youtubeOAuthCallback(): void
    {
        $app   = Factory::getApplication();
        $input = $app->getInput();

        // Validate state parameter against session (CSRF protection for OAuth)
        $state         = $input->getString('state', '');
        $sessionState  = $app->getSession()->get('youtube_oauth_state', '');
        $serverId      = (int) $app->getSession()->get('youtube_oauth_server_id', 0);

        // Clear session state immediately
        $app->getSession()->clear('youtube_oauth_state');
        $app->getSession()->clear('youtube_oauth_server_id');

        if (empty($state) || !hash_equals($sessionState, $state)) {
            $this->renderPopupClose(Text::_('JBS_ADDON_YOUTUBE_OAUTH_STATE_MISMATCH'), false);

            return;
        }

        if (!$serverId) {
            $this->renderPopupClose(Text::_('JBS_ADDON_YOUTUBE_OAUTH_NO_SERVER'), false);

            return;
        }

        if (!$this->allowEdit(['id' => $serverId])) {
            $this->renderPopupClose(Text::_('JERROR_ALERTNOAUTHOR'), false);

            return;
        }

        // Check for error from Google
        $error = $input->getString('error', '');

        if (!empty($error)) {
            $errorDesc = $input->getString('error_description', $error);
            $this->renderPopupClose(htmlspecialchars($errorDesc, ENT_QUOTES, 'UTF-8'), false);

            return;
        }

        // Exchange authorization code for tokens
        $code = $input->getString('code', '');

        if (empty($code)) {
            $this->renderPopupClose(Text::_('JBS_ADDON_YOUTUBE_OAUTH_NO_CODE'), false);

            return;
        }

        $callbackUrl = rtrim(Uri::base(), '/')
            . '/index.php?option=com_proclaim&task=cwmserver.youtubeOAuthCallback';

        $addon  = new CWMAddonYoutube();
        $client = $addon->createOAuthClient($serverId, $callbackUrl);

        if (!$client) {
            $this->renderPopupClose(Text::_('JBS_ADDON_YOUTUBE_OAUTH_NO_CREDENTIALS'), false);

            return;
        }

        try {
            $tokenData = $client->fetchAccessTokenWithAuthCode($code);

            if (isset($tokenData['error'])) {
                $this->renderPopupClose(
                    htmlspecialchars($tokenData['error_description'] ?? $tokenData['error'], ENT_QUOTES, 'UTF-8'),
                    false
                );

                return;
            }

            // saveOAuthTokens also sets the access_token flag the media edit form reads
            $addon->saveOAuthTokens($serverId, $tokenData);

            $this->renderPopupClose(Text::_('JBS_ADDON_YOUTUBE_OAUTH_SUCCESS'), true);
        } catch (\Exception $e) {
            $this->renderPopupClose(
                htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8'),
                false
            );
        }
    }

    /**
     * Render a minimal HTML page that shows a message and closes the popup.
     *
     * @param   string  $message  Message to display briefly
     * @param   bool    $success  Whether the operation succeeded
     *
     * @return  void
     *
     * @since   10.2.0
     */
    private function renderPopupClose(string $message, bool $success): void
    {
        $bgColor = $success ? '#d4edda' : '#f8d7da';
        $color   = $success ? '#155724' : '#721c24';
        $icon    = $success ? '&#10004;' : '&#10006;';

        $html = <<<HTML
<!DOCTYPE html>
<html lang="en">
<head><meta charset="utf-8"><title>YouTube OAuth</title></head>
<body style="font-family:system-ui,sans-serif;display:flex;align-items:center;justify-content:center;min-height:100vh;margin:0;background:{$bgColor}">
<div style="text-align:center;color:{$color};padding:2rem">
<p style="font-size:3rem;margin:0">{$icon}</p>
<p style="font-size:1.2rem">{$message}</p>
<p style="font-size:0.9rem;opacity:0.7">This window will close automatically...</p>
</div>
<script>setTimeout(function(){window.close()},2000);</script>
</body>
</html>
HTML;

        echo $html;

        Factory::getApplication()->close();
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
        $id    = (int) $model->getState('cwmserver.id');
        $isNew = empty($validData['id']);
        $key   = $isNew ? 'COM_PROCLAIM_ACTION_LOG_ITEM_ADDED' : 'COM_PROCLAIM_ACTION_LOG_ITEM_UPDATED';
        $title = $validData['server_name'] ?? '';

        CwmactionlogHelper::log($key, $title, 'server', $id);

        if ($this->handleModalPostSave($id)) {
            return;
        }
    }
}
