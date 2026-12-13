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

use CWM\Component\Proclaim\Administrator\Helper\CwmepisodenumberHelper;
use CWM\Component\Proclaim\Administrator\Model\CwmepisodeauditModel;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\Controller\BaseController;
use Joomla\CMS\Router\Route;
use Joomla\Utilities\ArrayHelper;

/**
 * Episode number audit and renumbering controller.
 *
 * @package  Proclaim.Admin
 * @since    10.5.6
 */
class CwmepisodeauditController extends BaseController
{
    /**
     * Open the renumber preview for the series selected on the Series list.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    public function preview(): void
    {
        $this->checkToken();

        $ids = array_values(array_filter(ArrayHelper::toInteger((array) $this->input->get('cid', [], 'array'))));

        if ($ids === []) {
            $this->setRedirect(
                Route::_('index.php?option=com_proclaim&view=cwmseries', false),
                Text::_('JBS_EPA_RENUMBER_NONE_SELECTED'),
                'warning'
            );

            return;
        }

        $this->setRedirect(self::previewUrl($ids));
    }

    /**
     * Renumber the series the preview showed, then show the preview again.
     *
     * The model plans each series again and refuses any whose plan no longer
     * matches the fingerprint the preview posted, so what is written is what
     * was shown.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    public function renumber(): void
    {
        $this->checkToken();

        $post      = $this->input->post;
        $seriesIds = array_values(array_filter(ArrayHelper::toInteger((array) $post->get('series', [], 'array'))));
        $options   = CwmepisodenumberHelper::renumberOptions(
            $post->getCmd('order', 'date'),
            $post->getInt('start', 1),
            ArrayHelper::toInteger((array) $post->get('states', [], 'array'))
        );

        $fingerprints = [];

        foreach ((array) $post->get('fingerprint', [], 'array') as $seriesId => $fingerprint) {
            $fingerprints[(int) $seriesId] = preg_replace('/[^a-f0-9]/', '', (string) $fingerprint);
        }

        /** @var CwmepisodeauditModel $model */
        $model  = $this->getModel('Cwmepisodeaudit', 'Administrator', ['ignore_request' => true]);
        $result = $model->renumber($seriesIds, $options, $fingerprints);

        // The model's reasons are plain text holding series and message titles,
        // and system messages are printed as HTML, so they are escaped here.
        foreach ($result['refused'] as $reason) {
            $this->app->enqueueMessage(htmlspecialchars($reason, ENT_QUOTES, 'UTF-8'), 'warning');
        }

        if ($result['unchanged'] !== []) {
            $titles = htmlspecialchars(implode(', ', $result['unchanged']), ENT_QUOTES, 'UTF-8');
            $this->app->enqueueMessage(Text::sprintf('JBS_EPA_RENUMBER_UNCHANGED', $titles), 'info');
        }

        $message = $result['renumbered'] === []
            ? null
            : Text::plural('JBS_EPA_RENUMBER_DONE', array_sum($result['renumbered']), \count($result['renumbered']));

        $this->setRedirect(self::previewUrl($seriesIds, $options), $message);
    }

    /**
     * The renumber preview's address for some series and options.
     *
     * @param   int[]  $seriesIds  The series to preview.
     * @param   array  $options    Options from CwmepisodenumberHelper::renumberOptions(), or none for the defaults.
     *
     * @return  string  A routed administrator URL
     *
     * @since   __DEPLOY_VERSION__
     */
    private static function previewUrl(array $seriesIds, array $options = []): string
    {
        $query = http_build_query(['series' => array_values($seriesIds)] + $options);

        return Route::_('index.php?option=com_proclaim&view=cwmepisodeaudit&layout=renumber&' . $query, false);
    }
}
