<?php

/**
 * Unit tests for attribute escaping in two layouts
 *
 * @package    Proclaim.UnitTest
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

namespace CWM\Component\Proclaim\Tests\Admin\View;

use CWM\Component\Proclaim\Tests\ProclaimTestCase;

/**
 * The topic edit page and the quick-icon module print stored text into
 * attributes, so each value is escaped with quotes included.
 *
 * @since  __DEPLOY_VERSION__
 */
class AttributeEscapingTemplatesTest extends ProclaimTestCase
{
    /**
     * The translated topic text is escaped before it enters two attributes.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testTopicEditEscapesTheTranslatedText(): void
    {
        $source = (string) file_get_contents(\dirname(__DIR__, 4) . '/admin/tmpl/cwmtopic/edit.php');

        $this->assertStringContainsString("htmlspecialchars(Text::_(\$string), ENT_QUOTES, 'UTF-8')", $source);
        $this->assertSame(0, preg_match('/\.\s*Text::_\(\$string\)\s*\./', $source));
    }

    /**
     * The module title is escaped before it enters the aria-label.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testQuickIconModuleEscapesItsTitle(): void
    {
        $source = (string) file_get_contents(\dirname(__DIR__, 4) . '/modules/admin/mod_proclaimicon/tmpl/default.php');

        $this->assertMatchesRegularExpression('/aria-label="<\?php echo htmlspecialchars\(.*\$module->title.*ENT_QUOTES/', $source);
    }
}
