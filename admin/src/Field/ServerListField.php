<?php

/**
 * Part of Proclaim Package
 *
 * @package    Proclaim.Admin
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 * */

namespace CWM\Component\Proclaim\Administrator\Field;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;

// phpcs:enable PSR1.Files.SideEffects

use CWM\Component\Proclaim\Administrator\Addons\CWMAddon;
use Joomla\CMS\Factory;
use Joomla\CMS\Form\Field\ListField;
use Joomla\CMS\HTML\HTMLHelper;
use Joomla\Database\ParameterType;

/**
 * Server List Form Field class for the Proclaim component
 *
 * @package  Proclaim.Admin
 * @since    10.0.0
 */
class ServerListField extends ListField
{
    /**
     * The field type.
     *
     * @var  string
     *
     * @since 10.0.0
     */
    protected $type = 'ServerList';

    /**
     * Server ID-to-type mapping built during getOptions().
     *
     * @var  array<int, string>
     *
     * @since 10.1.0
     */
    protected array $serverTypeMap = [];

    /**
     * Server ID-to-info mapping with type and name for each server.
     *
     * @var  array<int, array{type: string, name: string}>
     *
     * @since 10.1.0
     */
    protected array $serverInfoMap = [];

    /**
     * Method to get a list of options for a list input.
     *
     * @return  array  An array of JHtml options.
     *
     * @since 10.0.0
     */
    #[\Override]
    protected function getOptions(): array
    {
        $db    = $this->getDatabase();
        $query = $db->createQuery();
        $query->select($db->quoteName(['id', 'server_name', 'type']))
            ->from($db->quoteName('#__bsms_servers'))
            ->where($db->quoteName('published') . ' = 1')
            ->order($db->quoteName('server_name') . ' ASC');

        // Legacy servers are excluded from the picker -- kept reachable for
        // already-migrated 9.x data, but a new media file should not be
        // pointed at one. The field's own currently-bound value is always
        // kept in, though: otherwise an already-legacy-attached record's
        // <select> would fall back to its first option on render, silently
        // reassigning (or blanking) server_id the moment the record is next
        // saved -- CwmmediafileModel::save() enforces the same rule server-
        // side, this just keeps the dropdown truthful.
        $currentId = (int) $this->value;

        if ($currentId > 0) {
            $query->andWhere(
                [$db->quoteName('type') . ' != ' . $db->quote('legacy'), $db->quoteName('id') . ' = ' . $currentId],
                'OR'
            );
        } else {
            $query->where($db->quoteName('type') . ' != ' . $db->quote('legacy'));
        }

        // Another campus's servers are not offered. The server the record is
        // already bound to stays in the list so rendering keeps its value.
        $user = Factory::getApplication()->getIdentity();

        if (!$user->authorise('core.admin')) {
            $levels  = array_map('intval', $user->getAuthorisedViewLevels()) ?: [0];
            $visible = [$db->quoteName('access') . ' IN (' . implode(',', $levels) . ')'];

            if ($currentId > 0) {
                $visible[] = $db->quoteName('id') . ' = ' . $currentId;
            }

            $query->andWhere($visible, 'OR');
        }

        // Optional `capability` attribute restricts the list to servers whose
        // addon reports that capability — so forms don't hardcode platform
        // types. Currently only "playlists" is wired (see CWMAddon).
        $capability = (string) $this->getAttribute('capability', '');

        if ($capability === 'playlists') {
            $capableIds = array_map(static fn ($s) => (int) $s['id'], CWMAddon::getPlaylistCapableServers());

            // No capable servers -> render an empty list rather than all servers.
            $query->whereIn($db->quoteName('id'), $capableIds ?: [0], ParameterType::INTEGER);
        }

        $db->setQuery($query);
        $servers = $db->loadObjectList();
        $options = [];

        $this->serverTypeMap = [];
        $this->serverInfoMap = [];

        if ($servers) {
            foreach ($servers as $server) {
                $options[]                              = HTMLHelper::_('select.option', $server->id, $server->server_name);
                $this->serverTypeMap[(int) $server->id] = $server->type;
                $this->serverInfoMap[(int) $server->id] = [
                    'type' => $server->type,
                    'name' => $server->server_name,
                ];
            }
        }

        return array_merge(parent::getOptions(), $options);
    }

    /**
     * Get the field input markup with data-server-types/data-server-info attributes.
     *
     * Uses FormField's own dataAttributes support (rendered by the list
     * layout directly onto the <select>) instead of regex-editing the
     * already-rendered HTML. getOptions() must run first: ListField::
     * getInput() normally calls collectLayoutData() -- which snapshots
     * dataAttributes into the render data -- before getOptions(), so setting
     * them only inside getOptions() would arrive too late for the first
     * render.
     *
     * @return  string  The field input markup.
     *
     * @since   10.1.0
     */
    #[\Override]
    protected function getInput(): string
    {
        $options = $this->getOptions();

        // Both the type-only map (for backward compat) and extended info.
        $this->dataAttributes['data-server-types'] = json_encode($this->serverTypeMap);
        $this->dataAttributes['data-server-info']  = json_encode($this->serverInfoMap);

        $data             = $this->collectLayoutData();
        $data['options']  = $options;

        return $this->getRenderer($this->layout)->render($data);
    }
}
