<?php

/**
 * Unit tests for the masked ApiKey field
 *
 * @package    Proclaim.UnitTest
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

namespace CWM\Component\Proclaim\Tests\Admin\Field;

use CWM\Component\Proclaim\Administrator\Field\ApiKeyField;
use CWM\Component\Proclaim\Tests\ProclaimTestCase;
use Joomla\CMS\Form\Form;

/**
 * A masked ApiKey field never hands its stored value to the page.
 *
 * @since  __DEPLOY_VERSION__
 */
class ApiKeyFieldMaskTest extends ProclaimTestCase
{
    /**
     * Build the field from XML, bound to a stored value.
     *
     * @param   string  $attributes  Extra attributes for the field element.
     * @param   string  $stored      The stored value bound to the field.
     *
     * @return  ApiKeyField  The field
     *
     * @since   __DEPLOY_VERSION__
     */
    private function makeField(string $attributes, string $stored): ApiKeyField
    {
        $form = new Form('test');
        $form->load(
            '<form><field name="api_key" type="ApiKey" ' . $attributes
            . ' addfieldprefix="CWM\\Component\\Proclaim\\Administrator\\Field" /></form>'
        );
        $form->bind(['api_key' => $stored]);

        $field = $form->getField('api_key');
        $this->assertInstanceOf(ApiKeyField::class, $field);

        return $field;
    }

    /**
     * Read the field's layout data.
     *
     * @param   ApiKeyField  $field  The field
     *
     * @return  array  The layout data
     *
     * @since   __DEPLOY_VERSION__
     */
    private function layoutData(ApiKeyField $field): array
    {
        return (new \ReflectionMethod($field, 'getLayoutData'))->invoke($field);
    }

    /**
     * A masked field renders an empty value with a placeholder.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testMaskedFieldDoesNotExposeStoredValue(): void
    {
        $field = $this->makeField('masked="true"', 'SECRET-123');
        $data  = $this->layoutData($field);

        $this->assertSame('', $data['value']);

        foreach ($data as $entry) {
            if (\is_string($entry)) {
                $this->assertStringNotContainsString('SECRET-123', $entry);
            }
        }

        $this->assertTrue($field->isMasked());
    }

    /**
     * A field without the attribute keeps its existing behaviour.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testUnmaskedFieldStillCarriesItsValue(): void
    {
        $field = $this->makeField('', 'SECRET-123');

        $this->assertSame('SECRET-123', $this->layoutData($field)['value']);
        $this->assertFalse($field->isMasked());
    }

    /**
     * The Clear tick renders only when a masked field holds a stored value.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testClearTickRendersOnlyWithStoredValue(): void
    {
        $with    = $this->makeField('masked="true"', 'SECRET-123');
        $without = $this->makeField('masked="true"', '');
        $plain   = $this->makeField('', 'SECRET-123');

        $html = (new \ReflectionMethod($with, 'getInput'))->invoke($with);
        $this->assertStringContainsString('name="api_key_clear"', $html);
        $this->assertStringNotContainsString('SECRET-123', $html);

        $this->assertStringNotContainsString('_clear', (new \ReflectionMethod($without, 'getInput'))->invoke($without));
        $this->assertStringNotContainsString('_clear', (new \ReflectionMethod($plain, 'getInput'))->invoke($plain));
    }

    /**
     * Every server add-on secret field is declared masked.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testAddonSecretFieldsAreMasked(): void
    {
        $files = glob(\dirname(__DIR__, 4) . '/admin/src/Addons/Servers/*/*.xml') ?: [];
        $this->assertNotEmpty($files);

        foreach ($files as $file) {
            $xml = simplexml_load_file($file);

            foreach ($xml->xpath('//field[@type="ApiKey"]') ?: [] as $field) {
                $this->assertSame('true', (string) $field['masked'], basename($file) . ': ' . $field['name']);
            }
        }
    }
}
