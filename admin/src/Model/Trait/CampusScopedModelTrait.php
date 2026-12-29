<?php

/**
 * Part of Proclaim Package
 *
 * @package    Proclaim.Admin
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 * @since      __DEPLOY_VERSION__
 */

namespace CWM\Component\Proclaim\Administrator\Model\Trait;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

use CWM\Component\Proclaim\Administrator\Helper\CwmcampusAccess;
use CWM\Component\Proclaim\Administrator\Lib\Cwmassets;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\Database\DatabaseInterface;
use Joomla\Utilities\ArrayHelper;

/**
 * View-level scoping for the bulk actions of an AdminModel.
 *
 * Publish, trash, archive, delete and batch run over records chosen by ID, so
 * each record's own access level has to be one the current user holds. A
 * refused record is skipped with a warning, as core does for a missing
 * permission. Models with their own canDelete(), canEditState() or batch()
 * call isRecordInUserViewLevel() or scopePksToUserViewLevel() from them.
 *
 * @since  __DEPLOY_VERSION__
 */
trait CampusScopedModelTrait
{
    /**
     * Whether the loaded record's access level is one the current user holds.
     *
     * A record without an ID, such as one being created, is not restricted.
     *
     * @param   object|array|null  $record  The record, as a table row or form data
     *
     * @return  bool
     *
     * @since   __DEPLOY_VERSION__
     */
    protected function isRecordInUserViewLevel(object|array|null $record): bool
    {
        $record = (object) ($record ?? []);

        if (empty($record->id)) {
            return true;
        }

        return CwmcampusAccess::userMaySeeLevel((int) ($record->access ?? 0));
    }

    /**
     * Drop the IDs whose access level the current user does not hold.
     *
     * @param   array  $pks  The selected record primary keys
     *
     * @return  int[]  The permitted primary keys
     *
     * @since   __DEPLOY_VERSION__
     */
    protected function scopePksToUserViewLevel(array $pks): array
    {
        $pks     = array_values(array_unique(ArrayHelper::toInteger($pks)));
        $allowed = $this->filterPksByViewLevel($pks);

        foreach (array_diff($pks, $allowed) as $refused) {
            Factory::getApplication()->enqueueMessage(
                Text::_('JLIB_APPLICATION_ERROR_EDIT_NOT_PERMITTED') . ' (#' . (int) $refused . ')',
                'warning'
            );
        }

        return $allowed;
    }

    /**
     * Keep the IDs whose access level the current user holds.
     *
     * Models whose records inherit their level from a parent record override
     * this.
     *
     * @param   int[]  $pks  The selected record primary keys
     *
     * @return  int[]  The permitted primary keys
     *
     * @since   __DEPLOY_VERSION__
     */
    protected function filterPksByViewLevel(array $pks): array
    {
        return CwmcampusAccess::filterIdsByViewLevel($this->getTable()->getTableName(), $pks);
    }

    /**
     * Run the batch commands over the records the user may act on.
     *
     * @param   array  $commands  The batch commands and their values
     * @param   array  $pks       The selected record primary keys
     * @param   array  $contexts  The asset context of each selected record
     *
     * @return  bool  True on success
     *
     * @since   __DEPLOY_VERSION__
     */
    public function batch($commands, $pks, $contexts): bool
    {
        return parent::batch($commands, $this->scopePksToUserViewLevel((array) $pks), $contexts);
    }

    /**
     * The access.xml section this model's records are governed by.
     *
     * Models override this with a section name such as `message`. An empty
     * name leaves the permission check on the component asset.
     *
     * @return  string
     *
     * @since   __DEPLOY_VERSION__
     */
    protected function assetSection(): string
    {
        return '';
    }

    /**
     * Whether the current user holds an action on a record.
     *
     * The check runs against the record's own asset when it has one, and
     * against its section asset otherwise, so a rule set on either level
     * applies. Without a section it is the component check.
     *
     * @param   string       $action  The action, such as core.delete
     * @param   object|null  $record  A record object
     *
     * @return  bool
     *
     * @since   __DEPLOY_VERSION__
     */
    protected function authoriseOnRecordAsset(string $action, ?object $record): bool
    {
        $section = $this->assetSection();

        if ($section === '') {
            return $this->getCurrentUser()->authorise($action, $this->option);
        }

        return $this->getCurrentUser()->authorise($action, $this->recordAssetId($section, $record));
    }

    /**
     * The asset ID a record's permissions are read from.
     *
     * @param   string       $section  The access.xml section
     * @param   object|null  $record   A record object
     *
     * @return  int  The record asset, or the section asset when the record has none
     *
     * @since   __DEPLOY_VERSION__
     */
    protected function recordAssetId(string $section, ?object $record): int
    {
        $assetId = (int) ($record->asset_id ?? 0);

        if ($assetId > 0) {
            return $assetId;
        }

        $id = (int) ($record->id ?? 0);

        if ($id > 0) {
            $db    = Factory::getContainer()->get(DatabaseInterface::class);
            $name  = 'com_proclaim.' . $section . '.' . $id;
            $query = $db->createQuery()
                ->select($db->quoteName('id'))
                ->from($db->quoteName('#__assets'))
                ->where($db->quoteName('name') . ' = :name')
                ->bind(':name', $name);

            $assetId = (int) $db->setQuery($query)->loadResult();

            if ($assetId > 0) {
                return $assetId;
            }
        }

        return Cwmassets::sectionParentId($section);
    }

    /**
     * Whether the records a record owns may be deleted along with it.
     *
     * Models whose delete removes child records override this.
     *
     * @param   object  $record  A record object
     *
     * @return  bool
     *
     * @since   __DEPLOY_VERSION__
     */
    protected function canDeleteChildren(object $record): bool
    {
        return true;
    }

    /**
     * Whether the record may be deleted by the current user.
     *
     * @param   object  $record  A record object
     *
     * @return  bool
     *
     * @since   __DEPLOY_VERSION__
     */
    protected function canDelete($record): bool
    {
        return $this->isRecordInUserViewLevel($record)
            && $this->authoriseOnRecordAsset('core.delete', $record)
            && $this->canDeleteChildren($record);
    }

    /**
     * Whether the record's state may be changed by the current user.
     *
     * @param   object  $record  A record object
     *
     * @return  bool
     *
     * @since   __DEPLOY_VERSION__
     */
    protected function canEditState($record): bool
    {
        return $this->isRecordInUserViewLevel($record)
            && $this->authoriseOnRecordAsset('core.edit.state', $record);
    }
}
