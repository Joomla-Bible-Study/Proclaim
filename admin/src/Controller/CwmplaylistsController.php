<?php

/**
 * Controller for Playlists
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
use CWM\Component\Proclaim\Administrator\Controller\Trait\CwmActionlogListTrait;
use CWM\Component\Proclaim\Administrator\Helper\CwmcampusAccess;
use CWM\Component\Proclaim\Administrator\Helper\CwmplaylistSyncHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\Controller\AdminController;
use Joomla\CMS\MVC\Model\BaseDatabaseModel;
use Joomla\CMS\Router\Route;

/**
 * Playlists list controller class
 *
 * @package  Proclaim.Admin
 * @since    10.3.3
 */
class CwmplaylistsController extends AdminController
{
    use CwmActionlogListTrait;

    /**
     * @var string
     * @since 10.3.3
     */
    protected string $actionlogType = 'playlist';

    /**
     * @var string
     * @since 10.3.3
     */
    protected string $actionlogTable = '#__bsms_playlists';

    /**
     * @var string
     * @since 10.3.3
     */
    protected string $actionlogTitleColumn = 'title';

    /**
     * Proxy for getModel.
     *
     * @param   string  $name    The model name. Optional.
     * @param   string  $prefix  The class prefix. Optional.
     * @param   array   $config  The array of possible config values. Optional.
     *
     * @return  BaseDatabaseModel
     *
     * @since   10.3.3
     */
    public function getModel($name = 'Cwmplaylist', $prefix = 'Administrator', $config = ['ignore_request' => true]): BaseDatabaseModel
    {
        return parent::getModel($name, $prefix, $config);
    }

    /**
     * Bulk-import playlists from YouTube and reconcile their videos against the
     * existing media library.
     *
     * @return  void
     *
     * @throws  \Exception
     * @since   10.3.3
     */
    public function import(): void
    {
        $this->checkToken();

        if (!$this->app->getIdentity()->authorise('core.create', 'com_proclaim.playlist')) {
            throw new \Exception(Text::_('JERROR_ALERTNOAUTHOR'), 403);
        }

        $serverId = $this->input->getInt('server_id', 0);
        $redirect = Route::_('index.php?option=com_proclaim&view=cwmplaylists', false);

        try {
            $stats = $this->importScoped($serverId, true, false, false);
        } catch (\Exception $e) {
            $this->setMessage(Text::sprintf('JBS_PLAYLIST_IMPORT_FAILED', $this->escapeMessage($e->getMessage())), 'error');
            $this->setRedirect($redirect);

            return;
        }

        $clean = $stats['errors'] === [] && $stats['conflicts'] === [];

        $this->setMessage(
            Text::sprintf(
                'JBS_PLAYLIST_IMPORT_RESULT',
                $stats['playlistsCreated'],
                $stats['playlistsUpdated'],
                $stats['itemsMatched'],
                $stats['itemsUnmatched']
            ),
            $clean ? 'message' : 'warning'
        );

        foreach ($stats['conflicts'] as $conflict) {
            $this->app->enqueueMessage($this->escapeMessage((string) $conflict), 'warning');
        }

        foreach ($stats['errors'] as $error) {
            $this->app->enqueueMessage($this->escapeMessage((string) $error), 'warning');
        }

        $this->setRedirect($redirect);
    }

    /**
     * Push locally-authoritative playlist titles back to the remote platform
     * (e.g. YouTube playlists.update). Only playlists opted in to write-back
     * (writeback_enabled = 1) whose local title diverged after a local edit are
     * pushed.
     *
     * @return  void
     *
     * @throws  \Exception
     * @since   10.3.3
     */
    public function push(): void
    {
        $this->runPush(false);
    }

    /**
     * Preview a write-back push: report what it would push, writing nothing
     * locally or to the remote platform.
     *
     * @return  void
     *
     * @throws  \Exception
     * @since   10.3.3
     */
    public function pushpreview(): void
    {
        $this->runPush(true);
    }

    /**
     * Shared write-back runner for push()/pushpreview().
     *
     * @param   bool  $dryRun  Report what would be pushed, writing nothing locally or to the remote.
     *
     * @return  void
     *
     * @throws  \Exception
     * @since   10.3.3
     */
    private function runPush(bool $dryRun): void
    {
        $this->checkToken();

        if (!$this->app->getIdentity()->authorise('core.edit', 'com_proclaim.playlist')) {
            throw new \Exception(Text::_('JERROR_ALERTNOAUTHOR'), 403);
        }

        $serverId = $this->input->getInt('server_id', 0);
        $redirect = Route::_('index.php?option=com_proclaim&view=cwmplaylists', false);

        try {
            // A preview writes nothing, not even the local sync a push starts with.
            $stats = $this->importScoped($serverId, false, true, $dryRun);
        } catch (\Exception $e) {
            $this->setMessage(Text::sprintf('JBS_PLAYLIST_PUSH_FAILED', $this->escapeMessage($e->getMessage())), 'error');
            $this->setRedirect($redirect);

            return;
        }

        if ($dryRun) {
            $would = array_merge(
                $stats['titlesWouldPush'],
                $stats['descriptionsWouldPush'],
                $stats['membershipsWouldPush'],
                $stats['membershipsWouldRemove']
            );

            $this->setMessage(
                Text::sprintf('JBS_PLAYLIST_PUSH_DRYRUN_RESULT', \count($would)),
                'info'
            );

            foreach ($would as $line) {
                $this->app->enqueueMessage($this->escapeMessage((string) $line), 'info');
            }
        } else {
            $clean = $stats['pushErrors'] === [];

            $this->setMessage(
                Text::sprintf('JBS_PLAYLIST_PUSH_RESULT', $stats['titlesPushed'], $stats['descriptionsPushed'], $stats['membershipsPushed'], $stats['membershipsRemoved']),
                $clean ? 'message' : 'warning'
            );
        }

        foreach ($stats['pushErrors'] as $error) {
            $this->app->enqueueMessage($this->escapeMessage((string) $error), 'warning');
        }

        foreach ($stats['errors'] as $error) {
            $this->app->enqueueMessage($this->escapeMessage((string) $error), 'warning');
        }

        $this->setRedirect($redirect);
    }

    /**
     * Run a playlist sync over the servers the current user may use.
     *
     * A named server must be at a view level the user holds. With no server
     * named, only the playlist-capable servers the user may use are synced.
     *
     * @param   int   $serverId      Server ID, or 0 for every permitted playlist-capable server
     * @param   bool  $discoverNew   Whether to create playlists not seen locally yet
     * @param   bool  $pushChanges   Whether to push local changes to the remote
     * @param   bool  $dryRun        Report would-push changes without writing to the remote
     *
     * @return  array  The sync statistics, summed across the servers
     *
     * @throws  \Exception  When no server is permitted
     * @since   __DEPLOY_VERSION__
     */
    private function importScoped(int $serverId, bool $discoverNew, bool $pushChanges, bool $dryRun): array
    {
        if ($serverId > 0) {
            if (!CwmcampusAccess::userMaySeeRecord('#__bsms_servers', $serverId)) {
                throw new \Exception(Text::_('JERROR_ALERTNOAUTHOR'), 403);
            }

            return CwmplaylistSyncHelper::import($serverId, $discoverNew, $pushChanges, $dryRun, readOnly: $dryRun);
        }

        if ($this->app->getIdentity()->authorise('core.admin')) {
            return CwmplaylistSyncHelper::import(0, $discoverNew, $pushChanges, $dryRun, readOnly: $dryRun);
        }

        $capable = array_map(static fn ($srv): int => (int) $srv['id'], CWMAddon::getPlaylistCapableServers());
        $allowed = CwmcampusAccess::filterIdsByViewLevel('#__bsms_servers', $capable);

        if ($allowed === []) {
            throw new \Exception(Text::_('JERROR_ALERTNOAUTHOR'), 403);
        }

        $total = [];

        foreach ($allowed as $id) {
            foreach (CwmplaylistSyncHelper::import($id, $discoverNew, $pushChanges, $dryRun, readOnly: $dryRun) as $key => $value) {
                $total[$key] = isset($total[$key])
                    ? (\is_array($value) ? array_merge($total[$key], $value) : $total[$key] + $value)
                    : $value;
            }
        }

        return $total;
    }

    /**
     * Escape text that originates from a remote platform before it is placed in a system message.
     *
     * Joomla prints message text without escaping it, and the playlist sync reports carry
     * remote playlist and video titles.
     *
     * @param   string  $text  Plain text, such as a remote title or an exception message.
     *
     * @return  string  The text, safe to place in message markup.
     *
     * @since   __DEPLOY_VERSION__
     */
    private function escapeMessage(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
    }
}
