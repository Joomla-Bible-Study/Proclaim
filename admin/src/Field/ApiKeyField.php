<?php

/**
 * Part of Proclaim Package
 *
 * @package    Proclaim.Admin
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

namespace CWM\Component\Proclaim\Administrator\Field;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

use CWM\Library\Scripture\Field\ApiKeyField as LibraryApiKeyField;
use Joomla\CMS\Language\Text;

/**
 * Backward-compatible wrapper — delegates to the library field.
 *
 * A field declared with `masked="true"` never prints its stored value: the
 * input renders empty with a placeholder saying a value is saved, and the
 * model keeps the stored value when the field is submitted blank.
 *
 * @since    10.1.0
 * @deprecated  10.3.0  Use CWM\Library\Scripture\Field\ApiKeyField directly.
 */
class ApiKeyField extends LibraryApiKeyField
{
    /**
     * Whether this field withholds its stored value from the page.
     *
     * @return  bool
     *
     * @since   __DEPLOY_VERSION__
     */
    public function isMasked(): bool
    {
        return filter_var((string) $this->element['masked'], FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * Layout data, with the stored value withheld when the field is masked.
     *
     * @return  array
     *
     * @since   __DEPLOY_VERSION__
     */
    protected function getLayoutData()
    {
        $data = parent::getLayoutData();

        if ($this->isMasked()) {
            if ((string) ($data['value'] ?? '') !== '') {
                $data['hint'] = Text::_('JBS_SVR_SECRET_SAVED');
            }

            $data['value'] = '';
        }

        return $data;
    }
}
