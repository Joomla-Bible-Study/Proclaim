<?php

/**
 * Contract test: the message wizard is held to the edit form's checks
 *
 * @package    Proclaim.UnitTest
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

namespace CWM\Component\Proclaim\Tests\Admin\Controller;

use CWM\Component\Proclaim\Administrator\Controller\DisplayController;
use CWM\Component\Proclaim\Tests\ProclaimTestCase;

/**
 * The wizard layout renders the message form just as the edit layout does, so
 * the permission and held-record checks that guard `edit` guard it too.
 *
 * @since  __DEPLOY_VERSION__
 */
class DisplayControllerWizardGateTest extends ProclaimTestCase
{
    /**
     * The edit-form gate names the wizard layout.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testWizardLayoutIsGated(): void
    {
        $method = new \ReflectionMethod(DisplayController::class, 'display');
        $lines  = file($method->getFileName());
        $body   = implode('', \array_slice($lines, $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1));

        // The gate lists its layouts inline or in the FORM_LAYOUTS constant; either way it must include the wizard.
        $inline   = (bool) preg_match("/in_array\\(\\\$lName, \\[[^\\]]*'wizard'[^\\]]*\\], true\\)\\s*&& isset\\(self::EDIT_VIEW_LISTS/", $body);
        $constant = (bool) preg_match('/in_array\\(\\$lName, self::FORM_LAYOUTS, true\\)\\s*&& isset\\(self::EDIT_VIEW_LISTS/', $body)
            && \in_array('wizard', (new \ReflectionClassConstant(DisplayController::class, 'FORM_LAYOUTS'))->getValue(), true);

        $this->assertTrue($inline || $constant, 'The edit-form gate in display() does not cover the wizard layout.');
    }
}
