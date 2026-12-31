<?php

/**
 * Part of Proclaim Package
 *
 * @package    Proclaim.Admin
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 * */

declare(strict_types=1);

namespace CWM\Component\Proclaim\Administrator\Controller;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

use CWM\Component\Proclaim\Administrator\Controller\Trait\CwmJsonResponseTrait;
use CWM\Component\Proclaim\Administrator\Helper\Cwmhelper;
use CWM\Component\Proclaim\Administrator\Lib\Cwmassets;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Log\Log;
use Joomla\CMS\MVC\Controller\BaseController;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Session\Session;
use Joomla\Database\DatabaseInterface;

/**
 * Controller for Assets
 *
 * @package  Proclaim.Admin
 * @since    7.0.0
 */
class CwmassetsController extends BaseController
{
    use CwmJsonResponseTrait;

    /**
     * Prevents Joomla's pluralization mechanism from altering the view name.
     *
     * @var  string
     *
     * @since 7.0
     */
    protected string $view_list = 'cwmassets';

    /**
     * The default view for the display method.
     *
     * @var    string
     * @since  7.0.0
     */
    protected $default_view = 'cwmassets';

    /**
     * Route tasks to allowed methods or fall back to checkassets, for a user
     * with core.admin only: asset repair rewrites #__assets, so it is gated
     * like every Admin Center task.
     *
     * @param   string  $task  The task to execute.
     *
     * @return  mixed  The task's result, or null when the user is turned away
     *
     * @since   7.0.0
     * @throws  \Exception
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

        // Allow XHR tasks through without redirect
        if (str_ends_with($task, 'XHR')) {
            return parent::execute($task);
        }

        if ($task !== 'checkassets' && $task !== 'clear') {
            $task = 'checkassets';
        }

        return parent::execute($task);
    }

    /**
     * Check assets and display the asset fix view.
     *
     * @return void
     *
     * @throws \Exception
     * @since 8.0.0
     */
    public function checkassets(): void
    {
        // Check for request forgeries.
        if (!Session::checkToken('get') && !Session::checkToken()) {
            $this->setRedirect('index.php?option=com_proclaim&view=cwmcpanel', Text::_('JINVALID_TOKEN'), 'error');

            return;
        }

        /** @var \CWM\Component\Proclaim\Administrator\Model\CwmassetsModel $model */
        $model      = $this->getModel('Cwmassets');
        $checklists = $model->checkAssets();
        $session    = Factory::getApplication()->getSession();
        $session->set('asset_stack', '', 'CWM');
        $session->set('checklists', $checklists, 'CWM');
        $this->input->set('view', 'Cwmassets');

        $this->display(false);
    }

    /**
     * Clear session state
     *
     * @return void
     *
     * @throws \Exception
     * @since 9.0.2
     */
    public function clear(): void
    {
        // Check for request forgeries.
        if (!Session::checkToken('get') && !Session::checkToken()) {
            $this->setRedirect('index.php?option=com_proclaim&view=cwmcpanel', Text::_('JINVALID_TOKEN'), 'error');

            return;
        }

        Cwmhelper::clearCache();
        $session = Factory::getApplication()->getSession();
        $session->set('asset_stack', '', 'CWM');
        $this->input->set('view', 'Cwmassets');
        $this->display(false);
    }

    // =========================================================================
    // AJAX Methods
    // =========================================================================

    /**
     * Check assets status via AJAX
     *
     * @return void
     *
     * @throws \Exception
     * @since 10.1.0
     */
    public function checkAssetsXHR(): void
    {
        if (!Session::checkToken('get') && !Session::checkToken()) {
            $this->sendJsonResponse(false, Text::_('JINVALID_TOKEN'));
        }

        /** @var \CWM\Component\Proclaim\Administrator\Model\CwmassetsModel $model */
        $model  = $this->getModel('Cwmassets');
        $assets = $model->checkAssets();

        // Translate realname values before sending (JS doesn't have these language strings)
        foreach ($assets as &$asset) {
            $asset['realname'] = Text::_($asset['realname']);
        }

        unset($asset);

        $this->sendJsonResponse(true, '', ['assets' => $assets]);
    }

    /**
     * Get list of tables and counts for asset fixing
     *
     * @return void
     *
     * @throws \Exception
     * @since 10.1.0
     */
    public function getAssetTablesXHR(): void
    {
        if (!Session::checkToken('get') && !Session::checkToken()) {
            $this->sendJsonResponse(false, Text::_('JINVALID_TOKEN'));
        }

        $db          = Factory::getContainer()->get(DatabaseInterface::class);
        $assetTables = Cwmassets::getAssetObjects();

        // Ensure parent asset exists
        $parentId = Cwmassets::ensureParentAsset();

        if (!$parentId) {
            $this->sendJsonResponse(false, 'Could not find or create parent asset');
        }

        $tables       = [];
        $totalRecords = 0;

        foreach ($assetTables as $tableInfo) {
            $query = $db->createQuery();
            $query->select('COUNT(*)')
                ->from($db->quoteName($tableInfo['name']));
            $db->setQuery($query);
            $count = (int) $db->loadResult();

            $tables[] = [
                'name'      => $tableInfo['name'],
                'assetname' => $tableInfo['assetname'],
                'realname'  => Text::_($tableInfo['realname']),
                'count'     => $count,
            ];

            $totalRecords += $count;
        }

        $this->sendJsonResponse(true, '', [
            'tables'       => $tables,
            'totalRecords' => $totalRecords,
            'parentId'     => $parentId,
        ]);
    }

    /**
     * Fix assets for a specific table via AJAX
     *
     * @return void
     *
     * @throws \Exception
     * @since 10.1.0
     */
    public function fixAssetBatchXHR(): void
    {
        if (!Session::checkToken('get') && !Session::checkToken()) {
            $this->sendJsonResponse(false, Text::_('JINVALID_TOKEN'));
        }

        $app       = Factory::getApplication();
        $input     = $app->getInput();
        $tableName = $input->get('table', '', 'string');
        $assetName = $input->get('assetname', '', 'string');
        $offset    = $input->get('offset', 0, 'int');
        $batchSize = $input->get('batchSize', 100, 'int');

        if (empty($tableName) || empty($assetName)) {
            $this->sendJsonResponse(false, 'Missing table or assetname parameter');
        }

        // Only the asset-bearing tables are repaired, and the asset name comes
        // from the table's own entry, not from the request.
        $assetName = '';

        foreach (Cwmassets::getAssetObjects() as $tableInfo) {
            if ($tableInfo['name'] === $tableName) {
                $assetName = $tableInfo['assetname'];
                break;
            }
        }

        if ($assetName === '') {
            $this->sendJsonResponse(false, 'Unknown table parameter');
        }

        $offset    = max(0, $offset);
        $batchSize = max(1, min($batchSize, 500));

        $db       = Factory::getContainer()->get(DatabaseInterface::class);
        $parentId = Cwmassets::ensureParentAsset();

        if (!$parentId) {
            $this->sendJsonResponse(false, 'Could not find or create parent asset');
        }

        // Load a batch of records
        $query = $db->createQuery();
        $query->select(
            $db->quoteName('j.id') . ', ' . $db->quoteName('j.asset_id') . ', '
            . $db->quoteName('a.id', 'aid') . ', ' . $db->quoteName('a.parent_id') . ', ' . $db->quoteName('a.rules')
        )
            ->from($db->quoteName($tableName, 'j'))
            ->leftJoin($db->quoteName('#__assets', 'a') . ' ON (' . $db->quoteName('a.id') . ' = ' . $db->quoteName('j.asset_id') . ')')
            ->setLimit($batchSize, $offset);
        $db->setQuery($query);
        $results = $db->loadObjectList();

        $processed = 0;
        $fixed     = 0;

        foreach ($results as $item) {
            $processed++;
            $wasFixed = Cwmassets::fixSingleRecord($db, $tableName, $assetName, $item, $parentId);

            if ($wasFixed) {
                $fixed++;
            }
        }

        $this->sendJsonResponse(true, '', [
            'table'     => $tableName,
            'offset'    => $offset,
            'processed' => $processed,
            'fixed'     => $fixed,
        ]);
    }

    /**
     * Run the full Proclaim asset cleanup in one shot — the new-model
     * Fix button. Delegates to `Cwmassets::fixAllAssets()` which cleans
     * orphans, prunes empty-rules rows, reparents survivors, and rebuilds
     * the tree. Fast because most tables now have nothing to do.
     *
     * @return  void
     *
     * @throws  \Exception
     * @since   10.3.0
     */
    public function cleanupAssetsXHR(): void
    {
        if (!Session::checkToken('get') && !Session::checkToken()) {
            $this->sendJsonResponse(false, Text::_('JINVALID_TOKEN'));
        }

        try {
            Cwmassets::fixAllAssets();
            $this->sendJsonResponse(true, Text::_('JBS_CMN_OPERATION_SUCCESSFUL'));
        } catch (\Exception $e) {
            $this->sendJsonResponse(false, 'Cleanup failed: ' . $e->getMessage());
        }
    }

    /**
     * Rebuild asset tree after fixing
     *
     * @return void
     *
     * @throws \Exception
     * @since 10.1.0
     */
    public function rebuildAssetTreeXHR(): void
    {
        if (!Session::checkToken('get') && !Session::checkToken()) {
            $this->sendJsonResponse(false, Text::_('JINVALID_TOKEN'));
        }

        try {
            $db         = Factory::getContainer()->get(DatabaseInterface::class);
            $assetTable = new \Joomla\CMS\Table\Asset($db);
            $assetTable->rebuild();

            Log::add('Asset tree rebuilt successfully', Log::INFO, 'com_proclaim');

            $this->sendJsonResponse(true, Text::_('JBS_CMN_OPERATION_SUCCESSFUL'));
        } catch (\Exception $e) {
            $this->sendJsonResponse(false, 'Failed to rebuild asset tree: ' . $e->getMessage());
        }
    }
}
