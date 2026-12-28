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

use CWM\Component\Proclaim\Administrator\Addons\CWMAddon;
use CWM\Component\Proclaim\Administrator\Controller\Trait\CwmJsonResponseTrait;
use CWM\Component\Proclaim\Administrator\Helper\CwmaiHelper;
use CWM\Component\Proclaim\Administrator\Helper\Cwmalias;
use CWM\Component\Proclaim\Administrator\Helper\CwmcsvimportHelper;
use CWM\Component\Proclaim\Administrator\Helper\CwmdbHelper;
use CWM\Component\Proclaim\Administrator\Helper\CwmdescriptionHelper;
use CWM\Component\Proclaim\Administrator\Helper\CwmImageCleanup;
use CWM\Component\Proclaim\Administrator\Helper\CwmImageMigration;
use CWM\Component\Proclaim\Administrator\Helper\CwmImageTypeRepair;
use CWM\Component\Proclaim\Administrator\Helper\CwmschemaorgHelper;
use CWM\Component\Proclaim\Administrator\Helper\CwmserverMigrationHelper;
use CWM\Component\Proclaim\Administrator\Helper\Cwmthumbnail;
use CWM\Component\Proclaim\Administrator\Helper\CwmupgradeHelper;
use CWM\Component\Proclaim\Administrator\Helper\CwmyoutubeLogHelper;
use CWM\Component\Proclaim\Administrator\Helper\CwmyoutubeQuota;
use CWM\Component\Proclaim\Administrator\Lib\Cwmbackup;
use CWM\Component\Proclaim\Administrator\Lib\CwmpIconvert;
use CWM\Component\Proclaim\Administrator\Lib\Cwmrestore;
use CWM\Component\Proclaim\Administrator\Lib\Cwmssconvert;
use CWM\Component\Proclaim\Administrator\Lib\Cwmstats;
use CWM\Component\Proclaim\Site\Helper\Cwmmedia;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\Controller\FormController;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Session\Session;
use Joomla\CMS\Uri\Uri;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;
use Joomla\Filesystem\Folder;
use Joomla\Registry\Registry;

/**
 * Controller for Admin
 *
 * @since  7.0.0
 */
class CwmadminController extends FormController
{
    use CwmJsonResponseTrait;

    /**
     * Prevents Joomla's pluralization mechanism from altering the view name.
     *
     * @var  string
     *
     * @since 7.0
     */
    protected $view_list = 'cwmcpanel';

    /**
     * Gate ALL admin center actions behind core.admin.
     *
     * Campus editors/viewers only have core.manage — they must not reach
     * any admin center task (tools, backup, restore, conversions, etc.).
     *
     * @param   string  $task  The task to execute.
     *
     * @return  mixed
     *
     * @throws  \Exception
     * @since   10.1.0
     */
    #[\Override]
    public function execute($task): mixed
    {
        if (!Factory::getApplication()->getIdentity()->authorise('core.admin')) {
            $this->setRedirect(
                Route::_('index.php?option=com_proclaim&view=cwmcpanel', false),
                Text::_('JERROR_ALERTNOAUTHOR'),
                'warning'
            );

            return null;
        }

        return parent::execute($task);
    }

    /**
     * Tools to change the player or pop-up
     *
     * @return void
     *
     * @throws  \Exception
     * @since   7.0.0
     */
    public function tools(): void
    {
        // Check for request forgeries.
        if (!Session::checkToken()) {
            $this->setRedirect('index.php?option=com_proclaim&view=cwmcpanel', Text::_('JINVALID_TOKEN'), 'error');

            return;
        }

        $tool = Factory::getApplication()->getInput()->get('tooltype', '', 'post');

        $model = $this->getModel();

        switch ($tool) {
            case 'players':
                $this->changePlayers();
                break;

            case 'popups':
                $this->changePopup();
                break;

            case 'playerbymediatype':
                $msg = $model->playerByMediaType();
                $this->setRedirect('index.php?option=com_proclaim&view=cwmadmin', $msg);
                break;
        }
    }

    /**
     * Change Player Modes
     *
     * @return void
     *
     * @throws \Exception
     * @since 7.0.0
     */
    public function changePlayers(): void
    {
        // Check for request forgeries.
        if (!Session::checkToken()) {
            $this->setRedirect('index.php?option=com_proclaim&view=cwmcpanel', Text::_('JINVALID_TOKEN'), 'error');

            return;
        }

        $post = $this->input->post->get('jform', [], 'array');
        $reg  = new Registry();
        $reg->loadArray($post['params']);
        $from = $reg->get('from', 'x');
        $to   = $reg->get('to', 'x');

        if ($from === 'x' || $to === 'x') {
            $this->setRedirect(
                'index.php?option=com_proclaim&view=cwmadmin',
                Text::_('JBS_ADM_ERROR_OCCURED') . ': Missed setting the From or To'
            );

            return;
        }

        try {
            $this->getModel()->changePlayer($from, $to);
            $msg = Text::_('JBS_CMN_OPERATION_SUCCESSFUL');
        } catch (\Exception) {
            $msg = Text::_('JBS_ADM_ERROR_OCCURED');
        }

        $this->setRedirect('index.php?option=com_proclaim&view=cwmadmin', $msg);
    }

    /**
     * Change Media Popup
     *
     * @return void
     *
     * @throws \Exception
     * @since 7.0.0
     */
    public function changePopup(): void
    {
        // Check for request forgeries.
        if (!Session::checkToken()) {
            $this->setRedirect('index.php?option=com_proclaim&view=cwmcpanel', Text::_('JINVALID_TOKEN'), 'error');

            return;
        }

        $post = $this->input->post->get('jform', [], 'array');
        $reg  = new Registry();
        $reg->loadArray($post['params']);
        $from = $reg->get('pFrom', 'x');
        $to   = $reg->get('pTo', 'x');

        try {
            $this->getModel()->changePopup($from, $to);
            $msg = Text::_('JBS_CMN_OPERATION_SUCCESSFUL');
        } catch (\Exception) {
            $msg = Text::_('JBS_ADM_ERROR_OCCURED');
        }

        $this->setRedirect('index.php?option=com_proclaim&view=cwmadmin', $msg);
    }

    /**
     * Change media images from a digital file to CSS
     *
     * @return void
     *
     * @throws \Exception
     * @since 7.0.0
     */
    public function mediaimages(): void
    {
        // Check for request forgeries.
        if (!Session::checkToken()) {
            $this->setRedirect('index.php?option=com_proclaim&view=cwmcpanel', Text::_('JINVALID_TOKEN'), 'error');

            return;
        }

        $post = $this->input->post->get('jform', [], 'raw');
        // Decoded as an object (not an associative array) -- the matcher below
        // uses `->` property access throughout, matching how this payload has
        // always been consumed here.
        $decoded = json_decode($post['mediaimage'], false, 512, JSON_THROW_ON_ERROR);

        $result = $this->getModel()->changeMediaImages($decoded, $post);

        if (!$result['matched']) {
            $msg = Text::_('JBS_NOTHING_MATCHED');
        } else {
            $msg = Text::_('JBS_RESULTS') . ': ' . Text::_('JBS_ERROR') . ': ' . $result['error'] . '<br />'
                . $result['errortext'] . '<br />' . Text::_('JBS_RESULTS') . ': ' . $result['added'] . ' '
                . Text::_('JBS_SUCCESS');
        }

        $this->setRedirect('index.php?option=com_proclaim&view=cwmadmin', $msg);
    }

    /**
     * Reset Hits
     *
     * @return void
     *
     * @throws \Exception
     * @since 7.0.0
     */
    public function resetHits(): void
    {
        // Check for request forgeries.
        if (!Session::checkToken()) {
            $this->setRedirect('index.php?option=com_proclaim&view=cwmcpanel', Text::_('JINVALID_TOKEN'), 'error');

            return;
        }

        $db    = Factory::getContainer()->get(DatabaseInterface::class);
        $msg   = null;
        $query = $db->createQuery();
        $query->update($db->quoteName('#__bsms_mediafiles'))
            ->set($db->quoteName('hits') . ' = 0')
            ->where($db->quoteName('hits') . ' != 0');
        $db->setQuery($query);

        if (!$db->execute()) {
            $msg = Text::_('JBS_ADM_ERROR_OCCURED');
        } else {
            $msg = Text::_('JBS_CMN_OPERATION_SUCCESSFUL');
        }

        $this->setRedirect('index.php?option=com_proclaim&view=cwmadmin', $msg);
    }

    /**
     * Reset Downloads
     *
     * @return void
     *
     * @throws \Exception
     * @since 7.0.0
     */
    public function resetDownloads(): void
    {
        // Check for request forgeries.
        if (!Session::checkToken()) {
            $this->setRedirect('index.php?option=com_proclaim&view=cwmcpanel', Text::_('JINVALID_TOKEN'), 'error');

            return;
        }

        $msg   = null;
        $db    = Factory::getContainer()->get(DatabaseInterface::class);
        $query = $db->createQuery();
        $query->update($db->quoteName('#__bsms_mediafiles'))
            ->set($db->quoteName('downloads') . ' = 0')
            ->where($db->quoteName('downloads') . ' != 0');
        $db->setQuery($query);

        if (!$db->execute()) {
            $msg = Text::_('JBS_CMN_ERROR_RESETTING_DOWNLOADS');
        } else {
            $updated = $db->getAffectedRows();
            $msg     = Text::_('JBS_CMN_RESET_SUCCESSFUL') . ' ' . $updated . ' ' . Text::_('JBS_CMN_ROWS_RESET');
        }

        $this->setRedirect('index.php?option=com_proclaim&view=cwmadmin', $msg);
    }

    /**
     * Reset Players
     *
     * @return void
     *
     * @throws \Exception
     * @since 7.0.0
     */
    public function resetPlays(): void
    {
        // Check for request forgeries.
        if (!Session::checkToken()) {
            $this->setRedirect('index.php?option=com_proclaim&view=cwmcpanel', Text::_('JINVALID_TOKEN'), 'error');

            return;
        }

        $msg   = null;
        $db    = Factory::getContainer()->get(DatabaseInterface::class);
        $query = $db->createQuery();
        $query->update($db->quoteName('#__bsms_mediafiles'))
            ->set($db->quoteName('plays') . ' = 0')
            ->where($db->quoteName('plays') . ' != 0');
        $db->setQuery($query);

        if (!$db->execute()) {
            $msg = Text::_('JBS_CMN_ERROR_RESETTING_PLAYS');
        } else {
            $updated = $db->getAffectedRows();
            $msg     = Text::_('JBS_CMN_RESET_SUCCESSFUL') . ' ' . $updated . ' ' . Text::_('JBS_CMN_ROWS_RESET');
        }

        $this->setRedirect('index.php?option=com_proclaim&view=cwmadmin', $msg);
    }

    /**
     * Reset All Hits — AJAX endpoint
     *
     * @return void
     *
     * @since 10.1.0
     */
    public function resetHitsXHR(): void
    {
        if (!Session::checkToken('get')) {
            $this->sendJsonPayload(['success' => false, 'error' => Text::_('JINVALID_TOKEN')]);
            $this->app->close();

            return;
        }

        $db    = Factory::getContainer()->get(DatabaseInterface::class);
        $query = $db->createQuery();
        $query->update($db->quoteName('#__bsms_mediafiles'))
            ->set($db->quoteName('hits') . ' = 0')
            ->where($db->quoteName('hits') . ' != 0');
        $db->setQuery($query);

        if ($db->execute()) {
            $this->sendJsonPayload(['success' => true, 'updated' => $db->getAffectedRows()]);
        } else {
            $this->sendJsonPayload(['success' => false, 'error' => Text::_('JBS_CMN_ERROR_RESETTING_HITS')]);
        }

        $this->app->close();
    }

    /**
     * Reset All Downloads — AJAX endpoint
     *
     * @return void
     *
     * @since 10.1.0
     */
    public function resetDownloadsXHR(): void
    {
        if (!Session::checkToken('get')) {
            $this->sendJsonPayload(['success' => false, 'error' => Text::_('JINVALID_TOKEN')]);
            $this->app->close();

            return;
        }

        $db    = Factory::getContainer()->get(DatabaseInterface::class);
        $query = $db->createQuery();
        $query->update($db->quoteName('#__bsms_mediafiles'))
            ->set($db->quoteName('downloads') . ' = 0')
            ->where($db->quoteName('downloads') . ' != 0');
        $db->setQuery($query);

        if ($db->execute()) {
            $this->sendJsonPayload(['success' => true, 'updated' => $db->getAffectedRows()]);
        } else {
            $this->sendJsonPayload(['success' => false, 'error' => Text::_('JBS_CMN_ERROR_RESETTING_DOWNLOADS')]);
        }

        $this->app->close();
    }

    /**
     * Reset All Plays — AJAX endpoint
     *
     * @return void
     *
     * @since 10.1.0
     */
    public function resetPlaysXHR(): void
    {
        if (!Session::checkToken('get')) {
            $this->sendJsonPayload(['success' => false, 'error' => Text::_('JINVALID_TOKEN')]);
            $this->app->close();

            return;
        }

        $db    = Factory::getContainer()->get(DatabaseInterface::class);
        $query = $db->createQuery();
        $query->update($db->quoteName('#__bsms_mediafiles'))
            ->set($db->quoteName('plays') . ' = 0')
            ->where($db->quoteName('plays') . ' != 0');
        $db->setQuery($query);

        if ($db->execute()) {
            $this->sendJsonPayload(['success' => true, 'updated' => $db->getAffectedRows()]);
        } else {
            $this->sendJsonPayload(['success' => false, 'error' => Text::_('JBS_CMN_ERROR_RESETTING_PLAYS')]);
        }

        $this->app->close();
    }

    /**
     * Get formatted video description for a study — AJAX endpoint.
     *
     * Returns the description text for preview/copy operations.
     *
     * @return  void
     *
     * @since   10.1.0
     */
    public function getVideoDescriptionXHR(): void
    {
        if (!Session::checkToken('get')) {
            $this->sendJsonPayload(['success' => false, 'error' => Text::_('JINVALID_TOKEN')]);
            $this->app->close();

            return;
        }

        // Release session lock for concurrent requests
        $this->app->getSession()->close();

        $studyId = $this->input->getInt('study_id', 0);

        if (!$studyId) {
            $this->sendJsonPayload(['success' => false, 'error' => 'No study ID provided']);
            $this->app->close();

            return;
        }

        $mediaId = $this->input->getInt('media_id', 0);

        try {
            $description = CwmdescriptionHelper::buildVideoDescription($studyId, $mediaId);

            $this->sendJsonPayload(['success' => true, 'description' => $description]);
        } catch (\Exception $e) {
            $this->sendJsonPayload(['success' => false, 'error' => $e->getMessage()]);
        }

        $this->app->close();
    }

    /**
     * Push description to a video platform — AJAX endpoint.
     *
     * Accepts study_id and media_id, builds the description, and pushes via addon API.
     *
     * @return  void
     *
     * @since   10.1.0
     */
    public function syncVideoDescriptionXHR(): void
    {
        if (!Session::checkToken('get')) {
            $this->sendJsonPayload(['success' => false, 'error' => Text::_('JINVALID_TOKEN')]);
            $this->app->close();

            return;
        }

        // Release session lock for concurrent requests
        $this->app->getSession()->close();

        $studyId = $this->input->getInt('study_id', 0);
        $mediaId = $this->input->getInt('media_id', 0);

        if (!$studyId || !$mediaId) {
            $this->sendJsonPayload(['success' => false, 'error' => 'Missing study_id or media_id']);
            $this->app->close();

            return;
        }

        try {
            $description = $this->input->getString('description', '');

            if (empty($description)) {
                $description = CwmdescriptionHelper::buildVideoDescription($studyId);
            }

            // Look up the server behind this media file
            $db    = Factory::getContainer()->get(DatabaseInterface::class);
            $query = $db->createQuery()
                ->select([
                    $db->quoteName('sv.type'),
                    $db->quoteName('sv.id', 'server_id'),
                    $db->quoteName('sv.published', 'server_published'),
                ])
                ->from($db->quoteName('#__bsms_mediafiles', 'm'))
                ->leftJoin(
                    $db->quoteName('#__bsms_servers', 'sv') .
                    ' ON ' . $db->quoteName('sv.id') . ' = ' . $db->quoteName('m.server_id')
                )
                ->where($db->quoteName('m.id') . ' = ' . (int) $mediaId);
            $db->setQuery($query);
            $server = $db->loadObject();

            if (!$server || empty($server->type)) {
                $this->sendJsonPayload(['success' => false, 'error' => 'Could not determine server type']);
                $this->app->close();

                return;
            }

            $serverType = (string) $server->type;
            $serverId   = (int) $server->server_id;

            $addon = CWMAddon::getInstance($serverType);

            if (!$addon->supportsDescriptionSync()) {
                $this->sendJsonPayload(['success' => false, 'error' => 'This platform does not support description sync']);
                $this->app->close();

                return;
            }

            if ((int) $server->server_published !== 1) {
                $this->sendJsonPayload(['success' => false, 'error' => 'That server is disabled']);
                $this->app->close();

                return;
            }

            // Re-check the server's own prerequisites rather than trusting the
            // caller to have filtered: the view builds its list from the same
            // gate, but this endpoint is reachable on its own.
            if (!$addon->isDescriptionSyncReady($serverId)) {
                $this->sendJsonPayload([
                    'success' => false,
                    'error'   => 'That server is not configured for description sync yet',
                ]);
                $this->app->close();

                return;
            }

            $result = $addon->syncDescription($mediaId, $description);

            $this->sendJsonPayload($result);
        } catch (\Exception $e) {
            $this->sendJsonPayload(['success' => false, 'error' => $e->getMessage()]);
        }

        $this->app->close();
    }

    /**
     * Return to c-panel
     *
     * @return void
     *
     * @since 7.0.0
     */
    public function back(): void
    {
        $this->setRedirect('index.php?option=com_proclaim&view=cwmadmin');
    }

    /**
     * Convert SermonSpeaker to Proclaim
     *
     * @return void
     *
     * @throws \Exception
     * @since 7.0.0
     */
    public function convertSermonSpeaker(): void
    {
        // Check for request forgeries.
        if (!Session::checkToken('get') && !Session::checkToken()) {
            $this->setRedirect('index.php?option=com_proclaim&view=cwmcpanel', Text::_('JINVALID_TOKEN'), 'error');

            return;
        }

        $convert      = new Cwmssconvert();
        $ssconversion = $convert->convertSS();
        $this->setRedirect('index.php?option=com_proclaim&view=cwmadmin', $ssconversion);
    }

    /**
     * Convert PreachIt to Proclaim
     *
     * @return void
     *
     * @throws \Exception
     * @since 7.0.0
     */
    public function convertPreachIt(): void
    {
        // Check for request forgeries.
        if (!Session::checkToken('get') && !Session::checkToken()) {
            $this->setRedirect('index.php?option=com_proclaim&view=cwmcpanel', Text::_('JINVALID_TOKEN'), 'error');

            return;
        }

        $convert      = new CwmpIconvert();
        $piconversion = $convert->convertPI();
        $this->setRedirect('index.php?option=com_proclaim&view=cwmadmin', $piconversion);
    }

    /**
     * Alias Updates
     *
     * @return void
     *
     * @throws \Exception
     * @since 7.1.0
     */
    public function aliasUpdate(): void
    {
        // Check for request forgeries.
        if (!Session::checkToken('get')) {
            $this->setRedirect('index.php?option=com_proclaim&view=cwmcpanel', Text::_('JINVALID_TOKEN'), 'error');

            return;
        }

        $update = Cwmalias::updateAlias();
        $this->setMessage(Text::_('JBS_ADM_ALIAS_ROWS') . $update);
        $this->setRedirect(Route::_('index.php?option=com_proclaim&view=cwmadmin', false));
    }

    /**
     * Do the import
     *
     * @param   bool  $parent  Source of info
     *
     * @return void
     *
     * @throws  \Exception
     * @since   7.0.0
     */
    public function doimport(bool $parent = true): void
    {
        // Check for request forgeries.
        if (!Session::checkToken()) {
            $this->setRedirect('index.php?option=com_proclaim&view=cwmcpanel', Text::_('JINVALID_TOKEN'), 'error');

            return;
        }

        // This should be where the form administrator/form_migrate comes to with either the file select box or the tmp folder input field
        $app   = Factory::getApplication();
        $input = $app->getInput();
        $input->set('view', $input->get('view', 'administrator', 'cmd'));

        // Add commands to move tables from old prefix to new
        $oldprefix = $input->get('oldprefix', '', 'string');

        if ($oldprefix) {
            if (!($this->copyTables($oldprefix))) {
                $app->enqueueMessage(Text::_('JBS_CMN_DATABASE_NOT_COPIED'), 'warning');
                $this->setRedirect('index.php?option=com_proclaim&view=cwmbackup');

                return;
            }

            $app->enqueueMessage(Text::_('JBS_CMN_OPERATION_SUCCESSFUL'), 'success');
        } else {
            $import = new Cwmrestore();
            $result = $import->importdb($parent);

            if ($result === true) {
                $app->enqueueMessage(Text::_('JBS_CMN_OPERATION_SUCCESSFUL'), 'success');
            } elseif ($result === false) {
                // Error messages already enqueued by importdb()
            } else {
                $app->enqueueMessage((string) $result, 'warning');
            }
        }

        $this->setRedirect('index.php?option=com_proclaim&view=cwmbackup');
    }

    /**
     * Copy Old Tables to new Joomla! Tables
     *
     * @param   string  $oldprefix  Old table Prefix
     *
     * @return bool
     *
     * @throws  \Exception
     * @since   7.0.0
     */
    public function copyTables(string $oldprefix): bool
    {
        // Check for request forgeries.
        if (!Session::checkToken()) {
            $this->setRedirect('index.php?option=com_proclaim&view=cwmcpanel', Text::_('JINVALID_TOKEN'), 'error');

            return false;
        }

        // Create table tablename_new like tablename; -> this will copy the structure...
        // Insert into tablename_new select * from tablename; -> this would copy all the data
        $db     = Factory::getContainer()->get(DatabaseInterface::class);
        $tables = $db->getTableList();
        $prefix = $db->getPrefix();

        foreach ($tables as $table) {
            $isjbs = substr_count($table, $oldprefix . 'bsms');

            if ($isjbs) {
                $oldlength       = \strlen($oldprefix);
                $newsubtablename = substr($table, $oldlength);
                $newtablename    = $prefix . $newsubtablename;
                $query           = 'DROP TABLE IF EXISTS ' . $db->quoteName($newtablename);

                if (!CwmdbHelper::performDB($query)) {
                    return false;
                }

                $query = 'CREATE TABLE ' . $db->quoteName($newtablename) . ' LIKE ' . $db->quoteName($table);

                if (!CwmdbHelper::performDB($query)) {
                    return false;
                }

                $query = 'INSERT INTO ' . $db->quoteName($newtablename) . ' SELECT * FROM ' . $db->quoteName($table);

                if (!CwmdbHelper::performDB($query)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Import function from the backup page
     *
     * @return void
     *
     * @throws  \Exception
     * @since   7.1.0
     */
    public function import(): void
    {
        // Check for request forgeries.
        if (!Session::checkToken()) {
            $this->setRedirect('index.php?option=com_proclaim&view=cwmcpanel', Text::_('JINVALID_TOKEN'), 'error');

            return;
        }

        $application = Factory::getApplication();
        $import      = new Cwmrestore();
        $result      = $import->importdb(false);

        if ($result === true) {
            $application->enqueueMessage(Text::_('JBS_CMN_OPERATION_SUCCESSFUL'));
        } elseif ($result === false) {
            // Do nothing
        } else {
            $application->enqueueMessage($result);
        }

        $this->setRedirect('index.php?option=com_proclaim&view=cwmbackup');
    }

    /**
     * Export Db
     *
     * @return void
     *
     * @throws \Exception
     * @since 7.0.0
     */
    public function export(): void
    {
        // Check for request forgeries.
        if (!Session::checkToken('get') && !Session::checkToken()) {
            $this->setRedirect('index.php?option=com_proclaim&view=cwmcpanel', Text::_('JINVALID_TOKEN'), 'error');

            return;
        }

        $input  = Factory::getApplication()->getInput();
        $run    = (int)$input->get('run', '', 'int');
        $export = new Cwmbackup();

        if (!$result = $export->exportdb($run)) {
            $msg = Text::_('JBS_CMN_OPERATION_FAILED');
            $this->setRedirect('index.php?option=com_proclaim&view=cwmbackup', $msg);
        } elseif ($run === 2) {
            if (!$result) {
                $msg = $result;
            } else {
                $msg = Text::_('JBS_CMN_OPERATION_SUCCESSFUL');
            }

            $this->setRedirect('index.php?option=com_proclaim&view=cwmbackup', $msg);
        }
    }

    /**
     * Get Thumbnail List XHR
     *
     * @return void
     *
     * @throws \Exception
     *
     * @since 9.0.0
     */
    public function getThumbnailListXHR(): void
    {
        $app          = Factory::getApplication();
        $input        = $app->getInput();
        $images_paths = [];

        header('Content-Type: application/json; charset=utf-8');

        if (!Session::checkToken('get')) {
            $this->sendJsonPayload(['success' => false, 'message' => Text::_('JINVALID_TOKEN')]);
            $app->close();

            return;
        }

        $image_types = $input->get('images', null, 'array');
        $count       = 0;

        foreach ($image_types as $image_type) {
            $images = Folder::files(JPATH_ROOT . '/images/biblestudy/' . $image_type, 'original_', true, true);

            if ($images) {
                $count += \count($images);
            }

            $images_paths[] = [['type' => $image_type, 'images' => $images]];
        }

        $this->sendJsonPayload(['total' => $count, 'paths' => $images_paths]);

        $app->close();
    }

    /**
     * Create Thumbnail XHR
     *
     * @return void
     *
     * @throws \Exception
     *
     * @since 9.0.0
     */
    public function createThumbnailXHR(): void
    {
        $app      = Factory::getApplication();
        $input    = $app->getInput();

        header('Content-Type: application/json; charset=utf-8');

        if (!Session::checkToken('get')) {
            $this->sendJsonPayload(['success' => false, 'message' => Text::_('JINVALID_TOKEN')]);
            $app->close();

            return;
        }

        $image_path = $input->get('image_path', null, 'string');
        $new_size   = $input->get('new_size', null, 'integer');

        Cwmthumbnail::resize($image_path, $new_size);

        $app->close();
    }

    /**
     * Archive Old Message and Media
     *
     * @return void
     *
     * @throws \Exception
     * @since 9.0.1
     */
    public function doArchive(): void
    {
        // Check for request forgeries.
        if (!Session::checkToken()) {
            $this->setRedirect('index.php?option=com_proclaim&view=cwmcpanel', Text::_('JINVALID_TOKEN'), 'error');

            return;
        }

        /** @var \CWM\Component\Proclaim\Administrator\Model\CwmarchiveModel $model */
        $model = $this->getModel('Cwmarchive');
        $msg   = $model->doArchive();
        $this->setRedirect('index.php?option=com_proclaim&view=cwmcpanel', $msg);
    }

    /**
     * Submit function
     *
     * @param   ?int     $key     ID
     * @param   ?string  $urlVar  URL variable
     *
     * @return bool
     *
     * @throws \Exception
     * @since 9.0.0
     */
    public function submit(?int $key = null, ?string $urlVar = null): bool
    {
        $this->checkToken();

        $app   = Factory::getApplication();
        $model = $this->getModel('form');
        $form  = $model->getForm('', false);

        if (!$form) {
            $app->enqueueMessage(Text::_('JLIB_APPLICATION_ERROR_FORM_LOAD'), 'error');

            return false;
        }

        // Name of an array 'jform' must match 'control' => 'jform' line in the model code
        $data = $this->input->post->get('jform', [], 'array');

        // This is validate() from the FormModel class, not the Form class
        // FormModel::validate() calls both Form::filter() and Form::validate() methods
        $validData = $model->validate($form, $data);

        if ($validData === false) {
            // Get validation errors from the form directly (Joomla 6 compatible)
            $form   = $model->getForm();
            $errors = $form ? $form->getErrors() : [];

            foreach ($errors as $error) {
                if ($error instanceof \Exception) {
                    $app->enqueueMessage($error->getMessage(), 'warning');
                } else {
                    $app->enqueueMessage((string) $error, 'warning');
                }
            }

            // Save the form data in the session, using a unique identifier
            $app->setUserState('com_proclaim.cwmadmin', $data);
        } else {
            $app->enqueueMessage("Data successfully validated", 'notice');

            // Clear the form data in the session
            $app->setUserState('com_proclaim.cwmadmin', null);
        }

        // Redirect back to the form in all cases
        $this->setRedirect(Route::_('index.php?option=com_proclaim&view=cwmadmin', false));

        return true;
    }

    /**
     * Get migration counts XHR - returns count of records needing migration
     *
     * @return void
     *
     * @throws \Exception
     *
     * @since 10.1.0
     */
    public function getMigrationCountsXHR(): void
    {
        $app      = Factory::getApplication();

        header('Content-Type: application/json; charset=utf-8');

        if (!Session::checkToken('get')) {
            $this->sendJsonPayload(['success' => false, 'message' => Text::_('JINVALID_TOKEN')]);
            $app->close();

            return;
        }

        // Release session lock so concurrent AJAX calls don't serialise.
        session_write_close();

        try {
            $counts = CwmImageMigration::getMigrationCounts();
            $this->sendJsonPayload($counts);
        } catch (\Throwable $e) {
            $this->sendJsonPayload([
                'studies' => 0, 'teachers' => 0, 'series' => 0, 'total' => 0,
                'error'   => $e->getMessage(),
            ]);
        }

        $app->close();
    }

    /**
     * Get migration batch XHR - returns batch of records to migrate
     *
     * @return void
     *
     * @throws \Exception
     *
     * @since 10.1.0
     */
    public function getMigrationBatchXHR(): void
    {
        $app      = Factory::getApplication();
        $input    = $app->getInput();

        header('Content-Type: application/json; charset=utf-8');

        if (!Session::checkToken('get')) {
            $this->sendJsonPayload(['success' => false, 'message' => Text::_('JINVALID_TOKEN')]);
            $app->close();

            return;
        }

        $type    = $input->get('type', 'studies', 'string');
        $limit   = $input->get('limit', 10, 'int');
        $exclude = $input->get('exclude', '', 'string');

        // Parse comma-separated exclude IDs (records that already failed)
        $excludeIds = !empty($exclude) ? array_map('intval', explode(',', $exclude)) : [];

        try {
            $batch = CwmImageMigration::getBatch($type, $limit, $excludeIds);
            $this->sendJsonPayload($batch);
        } catch (\Throwable $e) {
            $this->sendJsonPayload([
                'records' => [], 'remaining' => 0,
                'error'   => $e->getMessage(),
            ]);
        }

        $app->close();
    }

    /**
     * Migrate single record XHR
     *
     * @return void
     *
     * @throws \Exception
     *
     * @since 10.1.0
     */
    public function migrateRecordXHR(): void
    {
        $app      = Factory::getApplication();
        $input    = $app->getInput();

        header('Content-Type: application/json; charset=utf-8');

        if (!Session::checkToken('get')) {
            $this->sendJsonPayload(['success' => false, 'message' => Text::_('JINVALID_TOKEN')]);
            $app->close();

            return;
        }

        $type = $input->get('type', '', 'string');
        $id   = $input->get('id', 0, 'int');

        if (empty($type) || empty($id)) {
            $this->sendJsonPayload([
                'success' => false,
                'error'   => 'Missing required parameters (type and id)',
            ]);
            $app->close();

            return;
        }

        // Look up the record from the DB — avoids URL encoding issues with image paths
        try {
            $result = CwmImageMigration::migrateRecordById($type, $id);
        } catch (\Throwable $e) {
            $result = ['success' => false, 'newPath' => null, 'error' => $e->getMessage()];
        }

        $this->sendJsonPayload($result);

        $app->close();
    }

    /**
     * Get orphaned folders XHR - scans for orphaned image folders
     *
     * @return void
     *
     * @throws \Exception
     *
     * @since 10.1.0
     */
    public function getOrphanedFoldersXHR(): void
    {
        $app      = Factory::getApplication();

        header('Content-Type: application/json; charset=utf-8');

        if (!Session::checkToken('get')) {
            $this->sendJsonPayload(['success' => false, 'message' => Text::_('JINVALID_TOKEN')]);
            $app->close();

            return;
        }

        try {
            $orphans = CwmImageCleanup::findOrphanedFolders();
            $totals  = CwmImageCleanup::getTotals($orphans);
            $this->sendJsonPayload(['orphans' => $orphans, 'totals' => $totals]);
        } catch (\Throwable $e) {
            $this->sendJsonPayload([
                'orphans' => [], 'totals' => ['folders' => 0, 'size' => 0, 'size_formatted' => '0 B'],
                'error'   => $e->getMessage(),
            ]);
        }

        $app->close();
    }

    /**
     * Delete orphaned folders XHR
     *
     * @return void
     *
     * @throws \Exception
     *
     * @since 10.1.0
     */
    public function deleteOrphanedFoldersXHR(): void
    {
        $app      = Factory::getApplication();
        $input    = $app->getInput();

        header('Content-Type: application/json; charset=utf-8');

        if (!Session::checkToken('get')) {
            $this->sendJsonPayload(['success' => false, 'message' => Text::_('JINVALID_TOKEN')]);
            $app->close();

            return;
        }

        $paths = $input->get('paths', [], 'array');

        if (empty($paths)) {
            $this->sendJsonPayload([
                'deleted' => 0,
                'errors'  => ['No paths provided'],
            ]);
            $app->close();

            return;
        }

        $result = CwmImageCleanup::deleteOrphans($paths);

        $this->sendJsonPayload($result);

        $app->close();
    }

    /**
     * Get legacy folder report XHR - scans old image folders for leftover files
     *
     * @return void
     *
     * @since 10.1.0
     */
    public function getLegacyFolderReportXHR(): void
    {
        $app = Factory::getApplication();

        // Buffer output to prevent stray PHP notices from corrupting JSON
        ob_start();

        header('Content-Type: application/json; charset=utf-8');

        if (!Session::checkToken('get')) {
            ob_end_clean();
            $this->sendJsonPayload(['success' => false, 'message' => Text::_('JINVALID_TOKEN')]);
            $app->close();

            return;
        }

        try {
            $report = CwmImageMigration::getLegacyFolderReport();
            ob_end_clean();
            $this->sendJsonPayload($report);
        } catch (\Throwable $e) {
            ob_end_clean();
            $this->sendJsonPayload([
                'folders' => [], 'total_files' => 0, 'total_size' => 0,
                'error'   => $e->getMessage(),
            ]);
        }

        $app->close();
    }

    /**
     * Download the cleared images log CSV
     *
     * Sends the proclaim_cleared_images.csv file as a download so admins
     * can review which image values were cleared during migration.
     *
     * @return void
     *
     * @since 10.1.0
     */
    public function downloadClearedLogXHR(): void
    {
        $app = Factory::getApplication();

        if (!Session::checkToken('get')) {
            header('Content-Type: application/json; charset=utf-8');
            $this->sendJsonPayload(['success' => false, 'message' => Text::_('JINVALID_TOKEN')]);
            $app->close();

            return;
        }

        // Release session lock so concurrent AJAX calls don't serialise.
        session_write_close();

        $logFile = CwmImageMigration::getClearedLogPath();

        if (!is_file($logFile)) {
            header('Content-Type: application/json; charset=utf-8');
            $this->sendJsonPayload(['success' => false, 'message' => 'No cleared images log found.']);
            $app->close();

            return;
        }

        $app->setHeader('Content-Type', 'text/csv');
        $app->setHeader('Content-Disposition', 'attachment; filename="proclaim_cleared_images.csv"');
        $app->setHeader('Content-Length', (string) filesize($logFile));
        $app->sendHeaders();

        readfile($logFile);

        $app->close();
    }

    /**
     * Get count of unresolvable image records XHR
     *
     * Returns a preview of how many records have image paths pointing to
     * files that cannot be found on disk.
     *
     * @return void
     *
     * @since 10.1.0
     */
    public function getUnresolvableCountXHR(): void
    {
        $app      = Factory::getApplication();

        header('Content-Type: application/json; charset=utf-8');

        if (!Session::checkToken('get')) {
            $this->sendJsonPayload(['success' => false, 'message' => Text::_('JINVALID_TOKEN')]);
            $app->close();

            return;
        }

        try {
            $result = CwmImageMigration::getUnresolvableRecords();
            $this->sendJsonPayload($result);
        } catch (\Throwable $e) {
            $this->sendJsonPayload(['records' => [], 'count' => 0, 'error' => $e->getMessage()]);
        }

        $app->close();
    }

    /**
     * Clear all unresolvable image fields XHR
     *
     * Clears DB image fields for records whose source files cannot be found
     * and logs the cleared values to a CSV file for manual recovery.
     *
     * @return void
     *
     * @since 10.1.0
     */
    public function clearUnresolvableXHR(): void
    {
        $app      = Factory::getApplication();

        header('Content-Type: application/json; charset=utf-8');

        if (!Session::checkToken('get')) {
            $this->sendJsonPayload(['success' => false, 'message' => Text::_('JINVALID_TOKEN')]);
            $app->close();

            return;
        }

        try {
            $result = CwmImageMigration::clearUnresolvableImages();
            $this->sendJsonPayload(['success' => true, 'cleared' => $result['cleared']]);
        } catch (\Throwable $e) {
            $this->sendJsonPayload(['success' => false, 'cleared' => 0, 'error' => $e->getMessage()]);
        }

        $app->close();
    }

    /**
     * Get WebP migration counts XHR
     *
     * @return void
     *
     * @throws \Exception
     *
     * @since 10.1.0
     */
    public function getWebPCountsXHR(): void
    {
        $app      = Factory::getApplication();

        header('Content-Type: application/json; charset=utf-8');

        if (!Session::checkToken('get')) {
            $this->sendJsonPayload(['error' => Text::_('JINVALID_TOKEN')]);
            $app->close();

            return;
        }

        // Release session lock so concurrent AJAX calls don't serialise.
        session_write_close();

        try {
            $counts = CwmImageMigration::getWebPMigrationCounts();
            $this->sendJsonPayload($counts);
        } catch (\Throwable $e) {
            $this->sendJsonPayload([
                'studies' => 0, 'teachers' => 0, 'series' => 0, 'total' => 0,
                'error'   => $e->getMessage(),
            ]);
        }

        $app->close();
    }

    /**
     * Run a batch of WebP conversions XHR
     *
     * @return void
     *
     * @throws \Exception
     *
     * @since 10.1.0
     */
    public function migrateToWebPXHR(): void
    {
        $app      = Factory::getApplication();
        $input    = $app->getInput();

        header('Content-Type: application/json; charset=utf-8');

        if (!Session::checkToken('get')) {
            $this->sendJsonPayload(['error' => Text::_('JINVALID_TOKEN')]);
            $app->close();

            return;
        }

        $type  = $input->get('type', 'studies', 'string');
        $limit = $input->getInt('limit', 10);

        try {
            $result = CwmImageMigration::migrateToWebP($type, $limit);
        } catch (\Throwable $e) {
            $result = ['converted' => 0, 'errors' => 0, 'remaining' => 0, 'error' => $e->getMessage()];
        }

        $this->sendJsonPayload($result);

        $app->close();
    }

    /**
     * Get thumbnail regeneration count XHR
     *
     * @return void
     *
     * @throws \Exception
     *
     * @since 10.1.0
     */
    public function getThumbRegenCountXHR(): void
    {
        $app      = Factory::getApplication();

        header('Content-Type: application/json; charset=utf-8');

        if (!Session::checkToken('get')) {
            $this->sendJsonPayload(['error' => Text::_('JINVALID_TOKEN')]);
            $app->close();

            return;
        }

        // Release session lock so concurrent AJAX calls don't serialise.
        session_write_close();

        try {
            $counts = CwmImageMigration::getThumbRegenerationCounts();
            $this->sendJsonPayload($counts);
        } catch (\Throwable $e) {
            $this->sendJsonPayload(['total' => 0, 'error' => $e->getMessage()]);
        }

        $app->close();
    }

    /**
     * Regenerate thumbnails batch XHR
     *
     * @return void
     *
     * @throws \Exception
     *
     * @since 10.1.0
     */
    public function regenerateThumbsXHR(): void
    {
        $app      = Factory::getApplication();
        $input    = $app->getInput();

        header('Content-Type: application/json; charset=utf-8');

        if (!Session::checkToken('get')) {
            $this->sendJsonPayload(['error' => Text::_('JINVALID_TOKEN')]);
            $app->close();

            return;
        }

        $type         = $input->getCmd('type', 'studies');
        $limit        = $input->getInt('limit', 10);
        $offset       = $input->getInt('offset', 0);
        $sizeOverride = $input->getInt('size', 0);

        try {
            $result = CwmImageMigration::regenerateThumbnails($type, $limit, $offset, $sizeOverride);
        } catch (\Throwable $e) {
            $result = ['processed' => 0, 'errors' => 0, 'remaining' => 0, 'error' => $e->getMessage()];
        }

        $this->sendJsonPayload($result);

        $app->close();
    }

    /**
     * Get count of recoverable bare-ID image folders XHR
     *
     * Returns per-type count of numeric-only folders in images/biblestudy/{type}/
     * that contain image files but whose DB records have empty image fields.
     *
     * @return void
     *
     * @throws \Exception
     *
     * @since 10.1.0
     */
    public function getRecoveryCountsXHR(): void
    {
        $app      = Factory::getApplication();

        header('Content-Type: application/json; charset=utf-8');

        if (!Session::checkToken('get')) {
            $this->sendJsonPayload(['success' => false, 'message' => Text::_('JINVALID_TOKEN')]);
            $app->close();

            return;
        }

        // Release session lock so concurrent AJAX calls don't serialise.
        session_write_close();

        try {
            $counts = CwmImageMigration::getRecoveryCounts();
            $this->sendJsonPayload($counts);
        } catch (\Throwable $e) {
            $this->sendJsonPayload([
                'studies' => 0, 'teachers' => 0, 'series' => 0, 'total' => 0,
                'error'   => $e->getMessage(),
            ]);
        }

        $app->close();
    }

    /**
     * Recover bare-ID image folders XHR - processes a batch per type
     *
     * Migrates images from numeric-only folders to proper alias-ID folders,
     * updates DB columns, and cleans up the old folders.
     *
     * @return void
     *
     * @throws \Exception
     *
     * @since 10.1.0
     */
    public function recoverBareIdFoldersXHR(): void
    {
        $app      = Factory::getApplication();
        $input    = $app->getInput();

        header('Content-Type: application/json; charset=utf-8');

        if (!Session::checkToken('get')) {
            $this->sendJsonPayload(['success' => false, 'message' => Text::_('JINVALID_TOKEN')]);
            $app->close();

            return;
        }

        $type  = $input->getCmd('type', 'studies');
        $limit = $input->getInt('limit', 10);

        try {
            $result = CwmImageMigration::recoverBareIdFolders($type, $limit);
            $this->sendJsonPayload($result);
        } catch (\Throwable $e) {
            $this->sendJsonPayload([
                'recovered'    => 0,
                'skipped'      => 0,
                'errors'       => 0,
                'remaining'    => 0,
                'errorDetails' => [$e->getMessage()],
            ]);
        }

        $app->close();
    }

    /**
     * Get count of records with broken or empty image references that can be relinked XHR
     *
     * Returns per-type count of records where the DB image columns are empty or
     * point to missing files, but whose alias-ID folder has files on disk.
     *
     * @return void
     *
     * @throws \Exception
     *
     * @since 10.1.0
     */
    public function getRelinkCountsXHR(): void
    {
        $app      = Factory::getApplication();

        header('Content-Type: application/json; charset=utf-8');

        if (!Session::checkToken('get')) {
            $this->sendJsonPayload(['success' => false, 'message' => Text::_('JINVALID_TOKEN')]);
            $app->close();

            return;
        }

        // Release session lock so concurrent AJAX calls don't serialise.
        session_write_close();

        try {
            $counts = CwmImageMigration::getRelinkCounts();
            $this->sendJsonPayload($counts);
        } catch (\Throwable $e) {
            $this->sendJsonPayload([
                'studies' => 0, 'teachers' => 0, 'series' => 0, 'total' => 0,
                'error'   => $e->getMessage(),
            ]);
        }

        $app->close();
    }

    /**
     * Relink a batch of records to their existing image files XHR
     *
     * Updates DB columns for records with broken or empty image references
     * where the expected alias-ID folder already contains image files.
     * No files are moved or copied — only DB references are updated.
     *
     * @return void
     *
     * @throws \Exception
     *
     * @since 10.1.0
     */
    public function relinkBatchXHR(): void
    {
        $app      = Factory::getApplication();
        $input    = $app->getInput();

        header('Content-Type: application/json; charset=utf-8');

        if (!Session::checkToken('get')) {
            $this->sendJsonPayload(['success' => false, 'message' => Text::_('JINVALID_TOKEN')]);
            $app->close();

            return;
        }

        $type  = $input->getCmd('type', 'studies');
        $limit = $input->getInt('limit', 10);

        try {
            $result = CwmImageMigration::relinkBatch($type, $limit);
            $this->sendJsonPayload($result);
        } catch (\Throwable $e) {
            $this->sendJsonPayload([
                'relinked'     => 0,
                'skipped'      => 0,
                'errors'       => 0,
                'remaining'    => 0,
                'errorDetails' => [$e->getMessage()],
            ]);
        }

        $app->close();
    }

    /**
     * Count the images whose file name doesn't match their type, such as a JPEG named
     * ".png", and how many of them the repair can't rename: those outside Proclaim's
     * image folders, and those whose new name another file already has.
     *
     * @return  void
     *
     * @throws  \Exception
     * @since   10.7.16
     */
    public function getImageTypeCountXHR(): void
    {
        $app = Factory::getApplication();

        header('Content-Type: application/json; charset=utf-8');

        if (!Session::checkToken('get')) {
            $this->sendJsonPayload(['error' => Text::_('JINVALID_TOKEN')]);
            $app->close();

            return;
        }

        // Release session lock so concurrent AJAX calls don't serialise.
        session_write_close();

        try {
            $found    = CwmImageTypeRepair::find(Factory::getContainer()->get(DatabaseInterface::class));
            $blockers = array_map(
                static fn ($path, array $item): ?string => CwmImageTypeRepair::blocker((string) $path, $item['extension']),
                array_keys($found),
                $found
            );

            $this->sendJsonPayload([
                'total'   => \count($found),
                'outside' => \count(array_keys($blockers, 'outside', true)),
                'taken'   => \count(array_keys($blockers, 'taken', true)),
            ]);
        } catch (\Throwable $e) {
            $this->sendJsonPayload(['total' => 0, 'outside' => 0, 'taken' => 0, 'error' => $e->getMessage()]);
        }

        $app->close();
    }

    /**
     * Rename the next batch of images whose file name doesn't match their type, after
     * the path given as "after", and update the records that use them.
     *
     * @return  void
     *
     * @throws  \Exception
     * @since   10.7.16
     */
    public function repairImageTypesXHR(): void
    {
        $app   = Factory::getApplication();
        $input = $app->getInput();

        header('Content-Type: application/json; charset=utf-8');

        if (!Session::checkToken('get')) {
            $this->sendJsonPayload(['error' => Text::_('JINVALID_TOKEN')]);
            $app->close();

            return;
        }

        $after = $input->getString('after', '');
        $limit = max(1, min(100, $input->getInt('limit', 25)));

        try {
            $result = CwmImageTypeRepair::repairBatch(Factory::getContainer()->get(DatabaseInterface::class), $after, $limit);
        } catch (\Throwable $e) {
            $result = ['renamed' => 0, 'failed' => [], 'last' => $after, 'remaining' => 0, 'error' => $e->getMessage()];
        }

        $this->sendJsonPayload($result);

        $app->close();
    }

    /**
     * Delete legacy image folders/files XHR
     *
     * Accepts an array of relative folder paths and deletes the image
     * files within them (not entire directory trees).
     *
     * @return void
     *
     * @since 10.1.0
     */
    public function deleteLegacyFoldersXHR(): void
    {
        $app      = Factory::getApplication();
        $input    = $app->getInput();

        header('Content-Type: application/json; charset=utf-8');

        if (!Session::checkToken() && !Session::checkToken('get')) {
            $this->sendJsonPayload(['success' => false, 'message' => Text::_('JINVALID_TOKEN')]);
            $app->close();

            return;
        }

        $paths = $input->get('paths', [], 'array');

        if (empty($paths)) {
            $this->sendJsonPayload([
                'deleted' => 0,
                'errors'  => ['No paths provided'],
            ]);
            $app->close();

            return;
        }

        try {
            $result = CwmImageMigration::deleteLegacyFiles($paths);
            $this->sendJsonPayload($result);
        } catch (\Throwable $e) {
            $this->sendJsonPayload([
                'deleted' => 0,
                'errors'  => [$e->getMessage()],
            ]);
        }

        $app->close();
    }

    /**
     * Get player statistics XHR - returns player stats HTML as JSON for lazy loading
     *
     * @return void
     *
     * @throws \Exception
     *
     * @since 10.1.0
     */
    public function getPlayerStatsXHR(): void
    {
        $app      = Factory::getApplication();

        header('Content-Type: application/json; charset=utf-8');

        if (!Session::checkToken('get')) {
            $this->sendJsonPayload(['success' => false, 'message' => Text::_('JINVALID_TOKEN')]);
            $app->close();

            return;
        }

        // Release session lock so concurrent AJAX calls don't serialise.
        session_write_close();

        try {
            $html = Cwmstats::getPlayers();

            $this->sendJsonPayload([
                'success' => true,
                'data'    => ['html' => $html],
            ]);
        } catch (\Exception $e) {
            $this->sendJsonPayload([
                'success' => false,
                'message' => $e->getMessage(),
            ]);
        }

        $app->close();
    }

    /**
     * Get popup statistics XHR - returns popup stats HTML as JSON for lazy loading
     *
     * @return void
     *
     * @throws \Exception
     *
     * @since 10.1.0
     */
    public function getPopupStatsXHR(): void
    {
        $app      = Factory::getApplication();

        header('Content-Type: application/json; charset=utf-8');

        if (!Session::checkToken('get')) {
            $this->sendJsonPayload(['success' => false, 'message' => Text::_('JINVALID_TOKEN')]);
            $app->close();

            return;
        }

        // Release session lock so concurrent AJAX calls don't serialise.
        session_write_close();

        try {
            $html = Cwmstats::getPopups();

            $this->sendJsonPayload([
                'success' => true,
                'data'    => ['html' => $html],
            ]);
        } catch (\Exception $e) {
            $this->sendJsonPayload([
                'success' => false,
                'message' => $e->getMessage(),
            ]);
        }

        $app->close();
    }

    /**
     * Archive Old Messages and Media XHR - AJAX version with JSON response
     *
     * @return void
     *
     * @throws \Exception
     * @since 10.1.0
     */
    public function doArchiveXHR(): void
    {
        $app      = Factory::getApplication();

        header('Content-Type: application/json; charset=utf-8');

        // Check for request forgeries
        if (!Session::checkToken('get')) {
            $this->sendJsonPayload([
                'success' => false,
                'message' => Text::_('JINVALID_TOKEN'),
            ]);
            $app->close();

            return;
        }

        try {
            /** @var \CWM\Component\Proclaim\Administrator\Model\CwmarchiveModel $model */
            $model = $this->getModel('Cwmarchive');
            $msg   = $model->doArchive();

            $this->sendJsonPayload([
                'success' => true,
                'message' => $msg,
            ]);
        } catch (\Exception $e) {
            $this->sendJsonPayload([
                'success' => false,
                'message' => $e->getMessage(),
            ]);
        }

        $app->close();
    }

    /**
     * Alias Update XHR - AJAX version with JSON response
     *
     * @return void
     *
     * @throws \Exception
     * @since 10.1.0
     */
    public function aliasUpdateXHR(): void
    {
        $app      = Factory::getApplication();

        header('Content-Type: application/json; charset=utf-8');

        // Check for request forgeries
        if (!Session::checkToken('get')) {
            $this->sendJsonPayload([
                'success' => false,
                'message' => Text::_('JINVALID_TOKEN'),
            ]);
            $app->close();

            return;
        }

        try {
            $count = Cwmalias::updateAlias();

            $this->sendJsonPayload([
                'success' => true,
                'count'   => $count,
                'message' => Text::_('JBS_ADM_ALIAS_ROWS') . $count,
            ]);
        } catch (\Exception $e) {
            $this->sendJsonPayload([
                'success' => false,
                'message' => $e->getMessage(),
            ]);
        }

        $app->close();
    }

    /**
     * Sync one batch of Schema.org data via AJAX and report where to resume.
     *
     * Processes at most `CwmschemaorgHelper::SYNC_CHUNK_SIZE` items per request
     * and returns a cursor, so a library of any size is synced across several
     * short requests instead of one that can hit `max_execution_time` partway
     * through. The caller repeats the request with the returned `cursor` until
     * the response reports `done`.
     *
     * @return void
     *
     * @since  10.3.0
     */
    public function schemaSyncXHR(): void
    {
        $app = Factory::getApplication();

        header('Content-Type: application/json; charset=utf-8');

        if (!Session::checkToken('get')) {
            $this->sendJsonPayload([
                'success' => false,
                'message' => Text::_('JINVALID_TOKEN'),
            ]);
            $app->close();

            return;
        }

        try {
            $input = $app->getInput();
            $mode  = $input->getCmd('mode', CwmschemaorgHelper::SYNC_SMART);
            $valid = [CwmschemaorgHelper::SYNC_NEW, CwmschemaorgHelper::SYNC_SMART, CwmschemaorgHelper::SYNC_FORCE];
            $mode  = \in_array($mode, $valid, true) ? $mode : CwmschemaorgHelper::SYNC_SMART;

            $result = CwmschemaorgHelper::syncChunk(
                $mode,
                $input->getCmd('cursorType', 'messages'),
                $input->getInt('cursorLastId', 0)
            );

            // Running totals live on the client across the chunk loop; this
            // response only reports what this batch did.
            $counts = $result['counts'];
            $total  = $counts['messages'] + $counts['teachers'] + $counts['series'];

            $message = Text::sprintf(
                'JBS_ADM_SCHEMA_SYNC_RESULT',
                $counts['messages'],
                $counts['teachers'],
                $counts['series']
            );

            if ($counts['skipped'] > 0) {
                $message .= ' ' . Text::sprintf('JBS_ADM_SCHEMA_SYNC_SKIPPED', $counts['skipped']);
            }

            $this->sendJsonPayload([
                'success' => true,
                'count'   => $total,
                'counts'  => $counts,
                'done'    => $result['done'],
                'cursor'  => ['type' => $result['type'], 'lastId' => $result['lastId']],
                'message' => $message,
            ]);
        } catch (\Exception $e) {
            $this->sendJsonPayload([
                'success' => false,
                'message' => $e->getMessage(),
            ]);
        }

        $app->close();
    }

    /**
     * Force-refresh schema.org data for a single item.
     *
     * Called via link in the "custom preserved" notice after save.
     *
     * @return void
     *
     * @since  10.3.0
     */
    public function schemaForceRefresh(): void
    {
        Session::checkToken('get') || jexit(Text::_('JINVALID_TOKEN'));

        $app     = Factory::getApplication();
        $itemId  = $app->getInput()->getInt('item_id', 0);
        $context = $app->getInput()->getCmd('schema_context', '');
        $return  = $app->getInput()->getBase64('return', '');

        if ($itemId > 0 && $context !== '') {
            $synced = CwmschemaorgHelper::syncOne($itemId, $context);

            if ($synced) {
                $app->enqueueMessage(Text::_('JBS_ADM_SCHEMA_FORCE_REFRESHED'), 'success');
            }
        }

        $decoded  = $return ? base64_decode($return) : '';
        $redirect = ($decoded && Uri::isInternal($decoded)) ? $decoded : 'index.php?option=com_proclaim';
        $app->redirect($redirect);
    }

    /**
     * Change Players XHR - AJAX version with optimized batch update
     *
     * @return void
     *
     * @throws \Exception
     * @since 10.1.0
     */
    public function changePlayersXHR(): void
    {
        $app      = Factory::getApplication();
        $input    = $app->getInput();

        header('Content-Type: application/json; charset=utf-8');

        // Check for request forgeries
        if (!Session::checkToken('get')) {
            $this->sendJsonPayload([
                'success' => false,
                'message' => Text::_('JINVALID_TOKEN'),
            ]);
            $app->close();

            return;
        }

        $from = $input->getCmd('from', 'x');
        $to   = $input->getCmd('to', 'x');

        if ($from === 'x' || $to === 'x') {
            $this->sendJsonPayload([
                'success' => false,
                'message' => Text::_('JBS_ADM_ERROR_OCCURED') . ': ' . Text::_('JBS_ADM_SELECT_FROM_TO'),
            ]);
            $app->close();

            return;
        }

        try {
            $count = $this->getModel()->changePlayer($from, $to);

            $this->sendJsonPayload([
                'success' => true,
                'count'   => $count,
                'message' => Text::sprintf('JBS_ADM_PLAYER_CHANGED', $count),
            ]);
        } catch (\Exception $e) {
            $this->sendJsonPayload([
                'success' => false,
                'message' => $e->getMessage(),
            ]);
        }

        $app->close();
    }

    /**
     * Change Popup XHR - AJAX version with optimized batch update
     *
     * @return void
     *
     * @throws \Exception
     * @since 10.1.0
     */
    public function changePopupXHR(): void
    {
        $app      = Factory::getApplication();
        $input    = $app->getInput();

        header('Content-Type: application/json; charset=utf-8');

        // Check for request forgeries
        if (!Session::checkToken('get')) {
            $this->sendJsonPayload([
                'success' => false,
                'message' => Text::_('JINVALID_TOKEN'),
            ]);
            $app->close();

            return;
        }

        $from = $input->getCmd('from', 'x');
        $to   = $input->getCmd('to', 'x');

        if ($from === 'x' || $to === 'x') {
            $this->sendJsonPayload([
                'success' => false,
                'message' => Text::_('JBS_ADM_ERROR_OCCURED') . ': ' . Text::_('JBS_ADM_SELECT_FROM_TO'),
            ]);
            $app->close();

            return;
        }

        try {
            $count = $this->getModel()->changePopup($from, $to);

            $this->sendJsonPayload([
                'success' => true,
                'count'   => $count,
                'message' => Text::sprintf('JBS_ADM_POPUP_CHANGED', $count),
            ]);
        } catch (\Exception $e) {
            $this->sendJsonPayload([
                'success' => false,
                'message' => $e->getMessage(),
            ]);
        }

        $app->close();
    }

    /**
     * Change Player by Media Type XHR - AJAX version with optimized batch update
     *
     * 'mediatype' is a MIME type string (e.g. "video/mp4") -- the value of the
     * `mtFrom` MimeType field (see admin/forms/admin.xml), exactly what the
     * non-AJAX CwmadminModel::playerByMediaType() also matches against. It must
     * be read as a string: getInt() applies Joomla's INT filter, which strips
     * non-digit characters and turns "video/mp4" into 4 and "video/x-ms-wmv"
     * into 0. Nor is it a column on #__bsms_mediafiles -- 'media_image' lives
     * inside the JSON params blob, so matching against it as a column errors.
     *
     * Matching mirrors playerByMediaType()'s mime_type match falling back to
     * filename extension, but not its dead code: that method resets $from = ''
     * at the top of every loop iteration, so its 'http'/'mediacode' branches
     * can never fire. This version does not support those sentinel values
     * either.
     *
     * Unlike playerByMediaType(), this does not filter to published = 1 --
     * the point of a bulk "fix the player on files still using the wrong
     * one" tool is to catch everything, not just currently-published rows.
     *
     * @return void
     *
     * @throws \Exception
     * @since 10.1.0
     */
    public function changePlayerByMediaTypeXHR(): void
    {
        $app   = Factory::getApplication();
        $input = $app->getInput();

        header('Content-Type: application/json; charset=utf-8');

        // Check for request forgeries
        if (!Session::checkToken('get')) {
            $this->sendJsonPayload([
                'success' => false,
                'message' => Text::_('JINVALID_TOKEN'),
            ]);
            $app->close();

            return;
        }

        $mediaType = $input->getString('mediatype', 'x');
        $player    = $input->getCmd('player', 'x');

        // Not validated against Cwmmedia::getMimetypes()'s current value list --
        // that list dropped the legacy 'audio/mp3' string in favor of the
        // IANA-registered 'audio/mpeg', but existing rows can still
        // have 'audio/mp3' stored, and MimeTypeField deliberately keeps a
        // stored-but-no-longer-offered value selectable in the mtFrom dropdown
        // (see MimeTypeField::getOptions()). Rejecting it here would silently
        // break matching for exactly the records that dropdown keeps
        // selectable. An unrecognized value just matches zero rows below.
        if ($mediaType === 'x' || $mediaType === '' || $player === 'x') {
            $this->sendJsonPayload([
                'success' => false,
                'message' => Text::_('JBS_ADM_ERROR_OCCURED') . ': ' . Text::_('JBS_ADM_SELECT_MEDIATYPE_PLAYER'),
            ]);
            $app->close();

            return;
        }

        try {
            $db         = Factory::getContainer()->get(DatabaseInterface::class);
            $mimetypes  = (new Cwmmedia())->getMimetypes();
            $extensions = explode('|', (string) array_search($mediaType, $mimetypes, true));

            // Match happens in PHP against the decoded params blob, not in SQL --
            // mime_type / filename are JSON keys, not columns.
            $query = $db->createQuery()
                ->select([$db->quoteName('id'), $db->quoteName('params')])
                ->from($db->quoteName('#__bsms_mediafiles'));

            $db->setQuery($query);
            $mediaFiles = $db->loadObjectList();

            $count = 0;

            foreach ($mediaFiles as $media) {
                $reg = new Registry();
                $reg->loadString($media->params);

                $filename  = $reg->get('filename', '');
                $extension = strtolower((string) substr($filename, strrpos($filename, '.') ?: 0));

                $matches = $reg->get('mime_type', '') === $mediaType
                    || ($extension !== '' && \in_array(ltrim($extension, '.'), $extensions, true));

                if (!$matches) {
                    continue;
                }

                $reg->set('player', $player);

                $paramsJson  = $reg->toString();
                $updateQuery = $db->createQuery()
                    ->update($db->quoteName('#__bsms_mediafiles'))
                    ->set($db->quoteName('params') . ' = :params')
                    ->where($db->quoteName('id') . ' = ' . (int) $media->id)
                    ->bind(':params', $paramsJson, ParameterType::STRING);

                $db->setQuery($updateQuery);
                $db->execute();
                $count++;
            }

            $this->sendJsonPayload([
                'success' => true,
                'count'   => $count,
                'message' => Text::sprintf('JBS_ADM_PLAYER_BY_MEDIATYPE_CHANGED', $count),
            ]);
        } catch (\Exception $e) {
            $this->sendJsonPayload([
                'success' => false,
                'message' => $e->getMessage(),
            ]);
        }

        $app->close();
    }

    // Scripture AJAX methods (getScriptureStatusXHR, getTranslationsXHR,
    // downloadTranslationXHR, removeTranslationXHR, removeAllTranslationsXHR,
    // updateAllTranslationsXHR, syncApiBibleTranslationsXHR, cleanupProviderXHR)
    // moved to the scripture content plugin's com_ajax handler in 10.3.0, and to the CWM Scripture system plugin since.


    /**
     * AJAX: Process a batch of CSV rows for import.
     *
     * Expects POST JSON with 'rows' (array of arrays), 'mappings' (column index => field),
     * and 'settings' (auto_create, default_published, duplicate_handling).
     *
     * @return  void
     *
     * @throws  \Exception
     *
     * @since  10.1.0
     */
    public function csvImportBatchXHR(): void
    {
        $app      = Factory::getApplication();
        header('Content-Type: application/json; charset=utf-8');

        if (!Session::checkToken('get') && !Session::checkToken()) {
            $this->sendJsonPayload(['imported' => 0, 'skipped' => 0, 'errors' => [['row' => 0, 'field' => '', 'message' => Text::_('JINVALID_TOKEN')]]]);
            $app->close();

            return;
        }

        // Read raw POST body (JSON)
        $rawInput = file_get_contents('php://input');

        try {
            $data = json_decode($rawInput, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            $data = null;
        }

        if (!\is_array($data) || empty($data['rows'])) {
            $this->sendJsonPayload(['imported' => 0, 'skipped' => 0, 'errors' => [['row' => 0, 'field' => '', 'message' => 'No rows provided']]]);
            $app->close();

            return;
        }

        $rows     = $data['rows'];
        $mappings = $data['mappings'] ?? [];
        $settings = $data['settings'] ?? [];

        try {
            $result = CwmcsvimportHelper::processBatch($rows, $mappings, $settings);
            $this->sendJsonPayload($result);
        } catch (\Exception $e) {
            $this->sendJsonPayload([
                'imported'     => 0,
                'skipped'      => 0,
                'errors'       => [['row' => 0, 'field' => '', 'message' => $e->getMessage()]],
                'auto_created' => [],
            ]);
        }

        $app->close();
    }

    /**
     * AJAX: Stream a CSV import template for download.
     *
     * @return  void
     *
     * @throws  \Exception
     *
     * @since  10.1.0
     */
    public function csvTemplateXHR(): void
    {
        $app = Factory::getApplication();

        if (!Session::checkToken('get')) {
            header('Content-Type: application/json; charset=utf-8');
            $this->sendJsonPayload(['success' => false, 'message' => Text::_('JINVALID_TOKEN')]);
            $app->close();

            return;
        }

        $csv = CwmcsvimportHelper::generateTemplate();

        $app->setHeader('Content-Type', 'text/csv; charset=utf-8');
        $app->setHeader('Content-Disposition', 'attachment; filename="proclaim-import-template.csv"');
        $app->setHeader('Content-Length', (string) \strlen($csv));
        $app->sendHeaders();

        echo $csv;

        $app->close();
    }

    /**
     * AJAX: Scan legacy servers and classify media files by detected platform.
     *
     * Returns scan results + existing core servers for the configuration step.
     *
     * @return  void
     *
     * @throws  \Exception
     *
     * @since   10.1.0
     */
    public function serverMigrationScanXHR(): void
    {
        session_write_close();
        $app      = Factory::getApplication();
        header('Content-Type: application/json; charset=utf-8');

        if (!Session::checkToken('get')) {
            $this->sendJsonPayload(['success' => false, 'message' => Text::_('JINVALID_TOKEN')]);
            $app->close();

            return;
        }

        try {
            $servers  = CwmserverMigrationHelper::scanLegacyServers();
            $existing = CwmserverMigrationHelper::getExistingServersByType();

            $this->sendJsonPayload([
                'success'  => true,
                'servers'  => $servers,
                'existing' => $existing,
                'labels'   => CwmserverMigrationHelper::getTypeLabels(),
            ]);
        } catch (\Exception $e) {
            $this->sendJsonPayload([
                'success' => false,
                'message' => $e->getMessage(),
            ]);
        }

        $app->close();
    }

    /**
     * AJAX: Migrate a batch of media files from a legacy server to a target server.
     *
     * Expects POST JSON with: legacyServerId, detectedType, targetServerId,
     * targetType, offset, limit, legacyServerParams.
     *
     * @return  void
     *
     * @throws  \Exception
     *
     * @since   10.1.0
     */
    public function serverMigrationBatchXHR(): void
    {
        session_write_close();
        $app      = Factory::getApplication();
        header('Content-Type: application/json; charset=utf-8');

        if (!Session::checkToken('get') && !Session::checkToken()) {
            $this->sendJsonPayload(['success' => false, 'message' => Text::_('JINVALID_TOKEN')]);
            $app->close();

            return;
        }

        $rawInput = file_get_contents('php://input');

        try {
            $data = json_decode($rawInput, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            $data = null;
        }

        if (!\is_array($data)) {
            $this->sendJsonPayload(['success' => false, 'message' => 'Invalid request body']);
            $app->close();

            return;
        }

        $legacyServerId     = (int) ($data['legacyServerId'] ?? 0);
        $detectedType       = $data['detectedType'] ?? '';
        $targetServerId     = (int) ($data['targetServerId'] ?? 0);
        $targetType         = $data['targetType'] ?? '';
        $offset             = (int) ($data['offset'] ?? 0);
        $limit              = (int) ($data['limit'] ?? 25);
        $legacyServerParams = $data['legacyServerParams'] ?? [];

        try {
            $ids    = CwmserverMigrationHelper::getLegacyMediaFileIds($legacyServerId, $detectedType, $offset, $limit);
            $result = CwmserverMigrationHelper::migrateMediaBatch($ids, $targetServerId, $targetType, $legacyServerParams);

            $this->sendJsonPayload([
                'success'  => true,
                'migrated' => $result['migrated'],
                'errors'   => $result['errors'],
                'fetched'  => \count($ids),
            ]);
        } catch (\Exception $e) {
            $this->sendJsonPayload([
                'success' => false,
                'message' => $e->getMessage(),
            ]);
        }

        $app->close();
    }

    /**
     * AJAX: Create a new core server of a given type.
     *
     * Expects POST JSON with: type, name, locationId (optional).
     *
     * @return  void
     *
     * @throws  \Exception
     *
     * @since   10.1.0
     */
    public function serverMigrationCreateServerXHR(): void
    {
        session_write_close();
        $app      = Factory::getApplication();
        header('Content-Type: application/json; charset=utf-8');

        if (!Session::checkToken('get') && !Session::checkToken()) {
            $this->sendJsonPayload(['success' => false, 'message' => Text::_('JINVALID_TOKEN')]);
            $app->close();

            return;
        }

        $rawInput = file_get_contents('php://input');

        try {
            $data = json_decode($rawInput, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            $data = null;
        }

        if (!\is_array($data) || empty($data['type']) || empty($data['name'])) {
            $this->sendJsonPayload(['success' => false, 'message' => 'Missing type or name']);
            $app->close();

            return;
        }

        try {
            $serverId = CwmserverMigrationHelper::createServerForType(
                $data['type'],
                $data['name'],
                isset($data['locationId']) ? (int) $data['locationId'] : null
            );

            $this->sendJsonPayload([
                'success'  => true,
                'serverId' => $serverId,
            ]);
        } catch (\Exception $e) {
            $this->sendJsonPayload([
                'success' => false,
                'message' => $e->getMessage(),
            ]);
        }

        $app->close();
    }

    /**
     * AJAX: Get media file details for a legacy server + detected type (drill-down).
     *
     * Expects GET params: serverId, type.
     *
     * @return  void
     *
     * @throws  \Exception
     *
     * @since   10.1.0
     */
    public function serverMigrationDetailXHR(): void
    {
        session_write_close();
        $app = Factory::getApplication();
        header('Content-Type: application/json; charset=utf-8');

        if (!Session::checkToken('get')) {
            $this->sendJsonPayload(['success' => false, 'message' => Text::_('JINVALID_TOKEN')]);
            $app->close();

            return;
        }

        $serverId = $app->getInput()->getInt('serverId', 0);
        $type     = $app->getInput()->getCmd('type', '');

        if ($serverId < 1 || $type === '') {
            $this->sendJsonPayload(['success' => false, 'message' => 'Missing serverId or type']);
            $app->close();

            return;
        }

        try {
            $details = CwmserverMigrationHelper::getMediaFileDetails($serverId, $type);

            $this->sendJsonPayload([
                'success' => true,
                'details' => $details,
            ]);
        } catch (\Exception $e) {
            $this->sendJsonPayload([
                'success' => false,
                'message' => $e->getMessage(),
            ]);
        }

        $app->close();
    }

    /**
     * AJAX: Unpublish empty legacy servers after migration.
     *
     * @return  void
     *
     * @throws  \Exception
     *
     * @since   10.1.0
     */
    public function serverMigrationCleanupXHR(): void
    {
        session_write_close();
        $app      = Factory::getApplication();
        header('Content-Type: application/json; charset=utf-8');

        if (!Session::checkToken('get')) {
            $this->sendJsonPayload(['success' => false, 'message' => Text::_('JINVALID_TOKEN')]);
            $app->close();

            return;
        }

        try {
            $result = CwmserverMigrationHelper::unpublishEmptyLegacyServers();

            $this->sendJsonPayload([
                'success'     => true,
                'unpublished' => $result['unpublished'],
                'skipped'     => $result['skipped'],
            ]);
        } catch (\Exception $e) {
            $this->sendJsonPayload([
                'success' => false,
                'message' => $e->getMessage(),
            ]);
        }

        $app->close();
    }

    /**
     * AJAX: Detect whether a 9.x schema exists and return version + record counts.
     *
     * @return  void
     *
     * @throws  \Exception
     *
     * @since   10.1.0
     */
    public function detectUpgradeXHR(): void
    {
        $app      = Factory::getApplication();
        header('Content-Type: application/json; charset=utf-8');

        if (!Session::checkToken('get')) {
            $this->sendJsonPayload(['success' => false, 'message' => Text::_('JINVALID_TOKEN')]);
            $app->close();

            return;
        }

        try {
            $detection = CwmupgradeHelper::detect9xSchema();

            if ($detection['detected']) {
                $detection['meets_minimum'] = CwmupgradeHelper::meetsMinimumVersion($detection['version']);
                $detection['record_counts'] = CwmupgradeHelper::get9xInfo();
            }

            $this->sendJsonPayload($detection);
        } catch (\Throwable $e) {
            $this->sendJsonPayload([
                'detected' => false,
                'error'    => $e->getMessage(),
            ]);
        }

        $app->close();
    }

    /**
     * AJAX: Create a safety backup before the upgrade.
     *
     * @return  void
     *
     * @throws  \Exception
     *
     * @since   10.1.0
     */
    public function upgradeBackupXHR(): void
    {
        $app      = Factory::getApplication();
        header('Content-Type: application/json; charset=utf-8');

        if (!Session::checkToken('get')) {
            $this->sendJsonPayload(['success' => false, 'message' => Text::_('JINVALID_TOKEN')]);
            $app->close();

            return;
        }

        try {
            $backup = new Cwmbackup();
            $result = $backup->exportdb(2);

            $this->sendJsonPayload([
                'success'  => (bool) $result,
                'filename' => $result ? 'backup created' : '',
                'message'  => $result ? 'Backup completed' : 'Backup failed',
            ]);
        } catch (\Throwable $e) {
            $this->sendJsonPayload([
                'success' => false,
                'message' => $e->getMessage(),
            ]);
        }

        $app->close();
    }

    /**
     * AJAX: Convert INI parameters to JSON format.
     *
     * @return  void
     *
     * @throws  \Exception
     *
     * @since   10.1.0
     */
    public function upgradeParamsXHR(): void
    {
        $app      = Factory::getApplication();
        header('Content-Type: application/json; charset=utf-8');

        if (!Session::checkToken('get')) {
            $this->sendJsonPayload(['success' => false, 'message' => Text::_('JINVALID_TOKEN')]);
            $app->close();

            return;
        }

        try {
            $result            = CwmupgradeHelper::convertIniToJson();
            $result['success'] = true;
            $this->sendJsonPayload($result);
        } catch (\Throwable $e) {
            $this->sendJsonPayload([
                'success'   => false,
                'converted' => 0,
                'message'   => $e->getMessage(),
            ]);
        }

        $app->close();
    }

    /**
     * AJAX: Reset schema version and run SQL migrations.
     *
     * @return  void
     *
     * @throws  \Exception
     *
     * @since   10.1.0
     */
    public function upgradeSchemaXHR(): void
    {
        $app      = Factory::getApplication();
        header('Content-Type: application/json; charset=utf-8');

        if (!Session::checkToken('get')) {
            $this->sendJsonPayload(['success' => false, 'message' => Text::_('JINVALID_TOKEN')]);
            $app->close();

            return;
        }

        try {
            $resetResult = CwmupgradeHelper::resetSchemaVersion();

            if (!$resetResult) {
                $this->sendJsonPayload([
                    'success' => false,
                    'message' => 'Could not reset schema version',
                ]);
                $app->close();

                return;
            }

            $migrationResult = CwmupgradeHelper::runSchemaMigration();
            $this->sendJsonPayload($migrationResult);
        } catch (\Throwable $e) {
            $this->sendJsonPayload([
                'success' => false,
                'message' => $e->getMessage(),
            ]);
        }

        $app->close();
    }

    /**
     * AJAX: Run all data migration fixes.
     *
     * @return  void
     *
     * @throws  \Exception
     *
     * @since   10.1.0
     */
    public function upgradeDataXHR(): void
    {
        $app      = Factory::getApplication();
        header('Content-Type: application/json; charset=utf-8');

        if (!Session::checkToken('get')) {
            $this->sendJsonPayload(['success' => false, 'message' => Text::_('JINVALID_TOKEN')]);
            $app->close();

            return;
        }

        try {
            $result            = CwmupgradeHelper::runDataFixes();
            $result['success'] = empty($result['errors']);
            $this->sendJsonPayload($result);
        } catch (\Throwable $e) {
            $this->sendJsonPayload([
                'success' => false,
                'steps'   => [],
                'errors'  => [$e->getMessage()],
            ]);
        }

        $app->close();
    }

    /**
     * AJAX: Rebuild ACL assets.
     *
     * @return  void
     *
     * @throws  \Exception
     *
     * @since   10.1.0
     */
    public function upgradeAssetsXHR(): void
    {
        $app      = Factory::getApplication();
        header('Content-Type: application/json; charset=utf-8');

        if (!Session::checkToken('get')) {
            $this->sendJsonPayload(['success' => false, 'message' => Text::_('JINVALID_TOKEN')]);
            $app->close();

            return;
        }

        try {
            $result = CwmupgradeHelper::rebuildAssets();
            $this->sendJsonPayload($result);
        } catch (\Throwable $e) {
            $this->sendJsonPayload([
                'success' => false,
                'message' => $e->getMessage(),
            ]);
        }

        $app->close();
    }

    /**
     * AJAX: Verify upgrade and clean up 9.x artifacts.
     *
     * @return  void
     *
     * @throws  \Exception
     *
     * @since   10.1.0
     */
    public function upgradeVerifyXHR(): void
    {
        $app      = Factory::getApplication();
        header('Content-Type: application/json; charset=utf-8');

        if (!Session::checkToken('get')) {
            $this->sendJsonPayload(['success' => false, 'message' => Text::_('JINVALID_TOKEN')]);
            $app->close();

            return;
        }

        try {
            $verifyResult = CwmupgradeHelper::verify();
            // Only clean up once verify() confirms the 10.x schema is fully
            // present -- on a partial/failed upgrade this must not run, or
            // it destroys the only tables detect9xSchema() uses to detect
            // that the wizard still needs to be re-run.
            $dropped      = $verifyResult['success'] ? CwmupgradeHelper::cleanup9xArtifacts() : 0;

            $verifyResult['artifacts_dropped'] = $dropped;
            $this->sendJsonPayload($verifyResult);
        } catch (\Throwable $e) {
            $this->sendJsonPayload([
                'success' => false,
                'message' => $e->getMessage(),
            ]);
        }

        $app->close();
    }

    /**
     * Fetch available AI models for the selected provider — AJAX endpoint
     *
     * Reads the provider and API key from POST data, queries the provider's
     * models API, and returns a filtered list of text-generation models.
     *
     * @return  void
     *
     * @throws  \Exception
     * @since   10.1.0
     */
    public function fetchAiModelsXHR(): void
    {
        header('Content-Type: application/json; charset=utf-8');

        // ⚠️ POST only, and read from the POST body rather than the merged
        // request. A key sent as a query parameter is written verbatim into
        // the web server's access log on every call, where it outlives and
        // out-reaches the component parameter it is stored in. Accepting a GET
        // here at all would let a cached copy of the old script, or a crafted
        // URL, put it back in the log after the browser side was fixed.
        if (!Session::checkToken('post')) {
            $this->sendJsonPayload(['success' => false, 'error' => Text::_('JINVALID_TOKEN')]);
            $this->app->close();

            return;
        }

        $post     = $this->input->post;
        $provider = $post->getString('provider', 'claude');
        $apiKey   = $post->getString('api_key', '');

        if (empty($apiKey)) {
            $this->sendJsonPayload(['success' => false, 'error' => Text::_('JBS_CMN_AI_NO_API_KEY')]);
            $this->app->close();

            return;
        }

        try {
            $models = CwmaiHelper::fetchAvailableModels($provider, $apiKey);
            $this->sendJsonPayload(['success' => true, 'models' => $models]);
        } catch (\Exception $e) {
            $this->sendJsonPayload(['success' => false, 'error' => $e->getMessage()]);
        }

        $this->app->close();
    }

    /**
     * Clear the YouTube event log file.
     *
     * @return  void
     *
     * @since   10.1.0
     */
    public function clearYoutubeLog(): void
    {
        $this->checkToken();

        CwmyoutubeLogHelper::clear();

        $this->setRedirect(
            Route::_('index.php?option=com_proclaim&view=cwmadmin', false),
            Text::_('JBS_ADM_YOUTUBE_LOG_CLEARED')
        );
    }

    /**
     * Reset YouTube Quota Counter — AJAX endpoint
     *
     * @return void
     *
     * @since 10.1.0
     */
    public function resetYoutubeQuotaXHR(): void
    {
        if (!Session::checkToken('get')) {
            $this->sendJsonPayload(['success' => false, 'error' => Text::_('JINVALID_TOKEN')]);
            $this->app->close();

            return;
        }

        $serverId = $this->input->getInt('server_id', 0);

        if ($serverId <= 0) {
            $this->sendJsonPayload(['success' => false, 'error' => 'Invalid server ID']);
            $this->app->close();

            return;
        }

        CwmyoutubeQuota::resetQuota($serverId);

        CwmyoutubeLogHelper::log(
            'info',
            'Quota counter reset by administrator',
            ['server_id' => $serverId]
        );

        $this->sendJsonPayload(['success' => true]);
        $this->app->close();
    }
}
