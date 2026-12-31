<?php

/**
 * Unit tests for the colour picker preview swatch
 *
 * @package    Proclaim.UnitTest
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

namespace CWM\Component\Proclaim\Tests\Admin\Field;

use CWM\Component\Proclaim\Administrator\Field\ColorPickerField;
use CWM\Component\Proclaim\Tests\ProclaimTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The stored colour reaches the swatch's style and title attributes.
 *
 * @since  __DEPLOY_VERSION__
 */
class ColorPickerSwatchEscapingTest extends ProclaimTestCase
{
    /**
     * Stored values and the CSS colour they reduce to.
     *
     * @return  array<string, array{string, string}>  Stored value, CSS colour
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function colours(): array
    {
        return [
            'hex'            => ['#287585', '#287585'],
            'short hex'      => ['#fff', '#fff'],
            'name'           => ['rebeccapurple', 'rebeccapurple'],
            'rgb'            => ['rgb(10, 20, 30)', 'rgb(10, 20, 30)'],
            'hsla'           => ['hsla(120, 50%, 50%, 0.5)', 'hsla(120, 50%, 50%, 0.5)'],
            'attribute exit' => ['red" onmouseover="alert(1)', 'black'],
            'style exit'     => ['red;background:url(//evil.example/x)', 'black'],
            'markup'         => ['<script>alert(1)</script>', 'black'],
            'url'            => ['url(//evil.example/x)', 'black'],
            'empty'          => ['', 'black'],
        ];
    }

    /**
     * A stored value reduces to a plain CSS colour or to black.
     *
     * @param   string  $stored    The stored value
     * @param   string  $expected  The CSS colour it reduces to
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[DataProvider('colours')]
    public function testSafeCssColourReducesStoredValues(string $stored, string $expected): void
    {
        $this->assertSame($expected, ColorPickerField::safeCssColor($stored));
    }

    /**
     * The swatch prints a hostile value as text inside its attributes.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \ReflectionException
     */
    public function testPreviewSwatchEscapesTheStoredValue(): void
    {
        $reflection = new \ReflectionClass(ColorPickerField::class);
        $field      = $reflection->newInstanceWithoutConstructor();

        $id = $reflection->getProperty('id');
        $id->setValue($field, 'jform_color');

        $html = $reflection->getMethod('buildPreviewSwatch')->invoke($field, 'red" onmouseover="alert(1)', false);

        $this->assertStringNotContainsString('onmouseover="alert', $html);
        $this->assertStringContainsString('title="red&quot; onmouseover=&quot;alert(1)"', $html);
        $this->assertStringContainsString('background-color:black;', $html);
    }
}
