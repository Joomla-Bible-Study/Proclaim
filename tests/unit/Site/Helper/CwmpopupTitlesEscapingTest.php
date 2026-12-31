<?php

/**
 * Unit tests for the popup window's header and footer text
 *
 * @package    Proclaim.UnitTest
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

namespace CWM\Component\Proclaim\Tests\Site\Helper;

use CWM\Component\Proclaim\Site\View\Cwmpopup\HtmlView;
use CWM\Component\Proclaim\Tests\ProclaimTestCase;
use Joomla\Registry\Registry;

/**
 * The popup header and footer are a template with message values placed in it.
 * The template is markup an administrator wrote; the values are text.
 *
 * @since  __DEPLOY_VERSION__
 */
class CwmpopupTitlesEscapingTest extends ProclaimTestCase
{
    /**
     * Message values placed in the template come out as text.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \ReflectionException
     */
    public function testMessageValuesInTheTemplateAreEscaped(): void
    {
        $reflection = new \ReflectionClass(HtmlView::class);
        $view       = $reflection->newInstanceWithoutConstructor();

        $params = $reflection->getProperty('params');
        $params->setValue($view, new Registry(['filename' => '<b>file</b>.mp3']));

        $media = (object) [
            'teachername' => 'Pastor <script>alert(1)</script>',
            'studytitle'  => 'Grace "<img src=x onerror=alert(1)>',
            'studyintro'  => 'Intro <script>alert(2)</script> & more',
            'series_text' => '<svg onload=alert(3)>',
        ];

        $titles = $reflection->getMethod('titles');
        $html   = $titles->invoke(
            $view,
            '<h2>{{title}} - {{teacher}} - {{series}} - {{description}} - {{filename}}</h2>',
            $media,
            'Romans 1',
            '2026-01-01'
        );

        $this->assertStringContainsString('<h2>', $html);
        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringNotContainsString('<img', $html);
        $this->assertStringNotContainsString('<svg', $html);
        $this->assertStringNotContainsString('<b>', $html);
        $this->assertStringContainsString('Grace &quot;&lt;img src=x onerror=alert(1)&gt;', $html);
        $this->assertStringContainsString('Intro alert(2) &amp; more', $html);
    }
}
