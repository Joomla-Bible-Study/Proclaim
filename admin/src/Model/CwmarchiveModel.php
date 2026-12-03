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

use Joomla\CMS\Factory;
use Joomla\CMS\Form\Form;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\Model\AdminModel;
use Joomla\CMS\User\CurrentUserInterface;
use Joomla\CMS\Versioning\VersionableModelTrait;
use Joomla\Database\DatabaseInterface;

/**
 * Controller for Archive
 *
 * @since  9.0.1
 */
class CwmarchiveModel extends AdminModel
{
    use VersionableModelTrait;

    /**
     * @var        string    The prefix to use with controller messages.
     * @since    1.6
     */
    protected $text_prefix = 'com_proclaim';

    /**
     * Gets the form from the XML file.
     *
     * @param array $data Data for the form.
     * @param bool $loadData True if the form is to load its own data (default case), false if not.
     *
     * @return  false|Form|CurrentUserInterface  A JForm object on success, false on failure
     *
     * @throws \Exception
     * @since 7.0
     */
    public function getForm($data = [], $loadData = true): bool|CurrentUserInterface|Form
    {
        // Get the form.
        $form = $this->loadForm('com_proclaim.archive', 'archive', ['control' => 'jform', 'load_data' => $loadData]);

        if ($form === null) {
            return false;
        }

        return $form;
    }

    /**
     * Archive the published messages and media files older than the time
     * frame in the request. Trashed, unpublished and already archived ones
     * are left as they are.
     *
     * @return  string  The message reporting how many of each were archived
     *
     * @since   9.0.1
     * @throws  \InvalidArgumentException  When the unit is not one the archive form offers
     * @throws  \Exception
     */
    public function doArchive(): string
    {
        $db         = Factory::getContainer()->get(DatabaseInterface::class);
        $query      = $db->createQuery();
        $studies    = 0;
        $mediafiles = 0;

        $input = Factory::getApplication()->getInput();

        // Support both form POST (jform array) and AJAX GET (direct params)
        $data = $input->get('jform', [], 'array');

        if (!empty($data['timeframe'])) {
            // Form POST mode
            $timeframe = (int) $data['timeframe'];
            $switch    = $data['switch'] ?? 'year';
        } else {
            // AJAX GET mode
            $timeframe = $input->getInt('timeframe', 0);
            $switch    = $input->getCmd('switch', 'year');
        }

        // The unit is written into the SQL, so only the form's own choices pass.
        $unit = self::intervalUnit($switch)
            ?? throw new \InvalidArgumentException(
                Text::sprintf('JLIB_FORM_VALIDATE_FIELD_INVALID', Text::_('JBS_ARCHIVE_SWICH_LABEL'))
            );

        // Fields to update.
        $fields = [
            $db->quoteName('published') . ' = ' . $db->q('2'),
        ];

        // Only published rows are archived.
        $conditions = [
            $db->quoteName('published') . ' = 1',
            $db->quoteName('studydate') . ' <= NOW() - INTERVAL ' . $timeframe . ' ' . $unit,
        ];

        $query->update($db->quoteName('#__bsms_studies'))->set($fields)->where($conditions);

        $db->setQuery($query);

        if ($db->execute()) {
            $studies = $db->getAffectedRows();
        }

        $query = $db->createQuery();

        $conditions = [
            $db->quoteName('published') . ' = 1',
            $db->quoteName('createdate') . ' <= NOW() - INTERVAL ' . $timeframe . ' ' . $unit,
        ];

        $query->update($db->quoteName('#__bsms_mediafiles'))->set($fields)->where($conditions);

        $db->setQuery($query);

        if ($db->execute()) {
            $mediafiles = $db->getAffectedRows();
        }

        $frame = $timeframe . ' ' . strtolower($unit) . 's';

        return Text::sprintf('JBS_ARCHIVE_DB_CHANGE', $studies, $mediafiles, $frame);
    }

    /**
     * The SQL spelling of a time unit the archive form offers.
     *
     * @param   mixed  $unit  The unit from the request: year, month or day, in any case
     *
     * @return  string|null  YEAR, MONTH or DAY, or null for anything else
     *
     * @since   __DEPLOY_VERSION__
     */
    private static function intervalUnit(mixed $unit): ?string
    {
        if (!\is_string($unit)) {
            return null;
        }

        return ['year' => 'YEAR', 'month' => 'MONTH', 'day' => 'DAY'][strtolower($unit)] ?? null;
    }
}
