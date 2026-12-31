<?php

/**
 * Unit tests for the masked AI and API.Bible keys in Settings
 *
 * @package    Proclaim.UnitTest
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

namespace CWM\Component\Proclaim\Tests\Admin\Model;

use CWM\Component\Proclaim\Administrator\Field\ApiKeyField;
use CWM\Component\Proclaim\Administrator\Model\CwmadminModel;
use CWM\Component\Proclaim\Tests\ProclaimTestCase;
use Joomla\CMS\Form\Form;
use Joomla\Registry\Registry;

/**
 * The Settings form never prints the AI or API.Bible key. A blank submission
 * keeps the stored key, the Clear tick empties it, and the tick is never
 * stored. The API.Bible key lives in the scripture plugin's params, so the
 * same rules apply there.
 *
 * @since  __DEPLOY_VERSION__
 */
class CwmadminKeyMaskingTest extends ProclaimTestCase
{
    /**
     * Load the shipped settings form.
     *
     * @return  Form  The form
     *
     * @since   __DEPLOY_VERSION__
     */
    private static function shippedForm(): Form
    {
        $form = new Form('com_proclaim.admin', ['control' => 'jform']);
        $form->loadFile(\dirname(__DIR__, 4) . '/admin/forms/admin.xml');

        return $form;
    }

    /**
     * A blank key keeps the stored one.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testBlankKeepsTheStoredKey(): void
    {
        $this->assertSame('STORED', CwmadminModel::resolveMaskedValue('', 'STORED', false));
        $this->assertSame('STORED', CwmadminModel::resolveMaskedValue('   ', 'STORED', false));
        $this->assertSame('STORED', CwmadminModel::resolveMaskedValue(null, 'STORED', false));
    }

    /**
     * A typed key replaces the stored one, with or without the Clear tick.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testTypedKeyReplacesTheStoredKey(): void
    {
        $this->assertSame('NEW', CwmadminModel::resolveMaskedValue('NEW', 'STORED', false));
        $this->assertSame('NEW', CwmadminModel::resolveMaskedValue('NEW', 'STORED', true));
    }

    /**
     * The Clear tick with a blank field empties the key.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testClearEmptiesTheKey(): void
    {
        $this->assertSame('', CwmadminModel::resolveMaskedValue('', 'STORED', true));
    }

    /**
     * A blank AI key keeps the stored one only for the provider it was saved with.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testStoredAiKeyIsNotCarriedToAnotherProvider(): void
    {
        $stored = new Registry(['ai_provider' => 'claude', 'ai_api_key' => 'STORED']);

        $this->assertSame('STORED', CwmadminModel::storedAiKeyFor(['ai_provider' => 'claude', 'ai_api_key' => ''], $stored));
        $this->assertSame('STORED', CwmadminModel::storedAiKeyFor(['simple_mode' => '1'], $stored), 'No provider posted keeps it.');
        $this->assertSame('', CwmadminModel::storedAiKeyFor(['ai_provider' => 'openai', 'ai_api_key' => ''], $stored));
        $this->assertSame('', CwmadminModel::storedAiKeyFor(['ai_provider' => 'claude'], null));

        // ai_provider unset in storage means the form's default, claude.
        $this->assertSame('KEY', CwmadminModel::storedAiKeyFor(['ai_provider' => 'claude'], new Registry(['ai_api_key' => 'KEY'])));
    }

    /**
     * The form filter drops the Clear ticks; validation carries them across.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testClearTicksSurviveTheFormFilter(): void
    {
        $raw = ['params' => [
            'ai_api_key'              => '',
            'ai_api_key_clear'        => '1',
            'api_bible_api_key'       => '',
            'api_bible_api_key_clear' => '1',
            'ai_api_key_saved'        => '1',
        ]];

        $filtered = self::shippedForm()->filter($raw);

        // Why validate() has to carry them: the filter keeps form fields only.
        $this->assertArrayNotHasKey('ai_api_key_clear', $filtered['params']);
        $this->assertArrayNotHasKey('ai_api_key_saved', $filtered['params'], 'The showon flag must never be stored.');

        $carried = CwmadminModel::carryClearMarkers($raw, $filtered);

        $this->assertSame('1', $carried['params']['ai_api_key_clear']);
        $this->assertSame('1', $carried['params']['api_bible_api_key_clear']);
        $this->assertArrayNotHasKey('ai_api_key_saved', $carried['params']);
    }

    /**
     * An unticked Clear is not carried.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testUntickedClearIsNotCarried(): void
    {
        $carried = CwmadminModel::carryClearMarkers(['params' => ['ai_api_key' => 'X']], ['params' => ['ai_api_key' => 'X']]);

        $this->assertArrayNotHasKey('ai_api_key_clear', $carried['params']);
        $this->assertArrayNotHasKey('api_bible_api_key_clear', $carried['params']);
    }

    /**
     * The Clear ticks are read and removed, so they are never stored.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testClearTicksAreNotStored(): void
    {
        $params = ['ai_api_key' => '', 'ai_api_key_clear' => '1', 'api_bible_api_key_clear' => '0', 'simple_mode' => '1'];

        $clear = CwmadminModel::takeClearMarkers($params);

        $this->assertSame(['ai_api_key'], $clear);
        $this->assertSame(['ai_api_key' => '', 'simple_mode' => '1'], $params);
    }

    /**
     * A blank API.Bible key leaves the plugin's stored key, and still leaves
     * the component params.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testBlankApiBibleKeyKeepsThePluginKey(): void
    {
        $params = new Registry(['api_bible_api_key' => '', 'scripture_cache_days' => 10, 'simple_mode' => 1]);
        $plugin = new Registry(['api_bible_api_key' => 'PLUGIN-KEY', 'cache_days' => 30]);

        $this->assertTrue(CwmadminModel::applyScriptureParams($params, $plugin));

        $this->assertSame('PLUGIN-KEY', $plugin->get('api_bible_api_key'));
        $this->assertSame(10, $plugin->get('cache_days'));
        $this->assertFalse($params->exists('api_bible_api_key'), 'Scripture keys must not stay in component params.');
        $this->assertFalse($params->exists('scripture_cache_days'));
        $this->assertSame(1, $params->get('simple_mode'));
    }

    /**
     * Clear empties the plugin's API.Bible key; a typed key replaces it.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testApiBibleKeyClearAndReplace(): void
    {
        $plugin = new Registry(['api_bible_api_key' => 'PLUGIN-KEY']);
        CwmadminModel::applyScriptureParams(new Registry(['api_bible_api_key' => '']), $plugin, ['api_bible_api_key']);
        $this->assertSame('', $plugin->toArray()['api_bible_api_key']);

        $plugin = new Registry(['api_bible_api_key' => 'PLUGIN-KEY']);
        CwmadminModel::applyScriptureParams(new Registry(['api_bible_api_key' => 'TYPED']), $plugin);
        $this->assertSame('TYPED', $plugin->get('api_bible_api_key'));
    }

    /**
     * Clear works even when the key was not submitted at all.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testApiBibleClearWithoutSubmittedKey(): void
    {
        $plugin = new Registry(['api_bible_api_key' => 'PLUGIN-KEY']);

        $this->assertTrue(CwmadminModel::applyScriptureParams(new Registry(), $plugin, ['api_bible_api_key']));
        $this->assertSame('', $plugin->toArray()['api_bible_api_key']);
    }

    /**
     * save() reads the Clear ticks and resolves the AI key before storing.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testSaveRoutesTheKeysThroughTheMaskRules(): void
    {
        // ⚠️ A source assertion: save() needs an application, a form and the
        // database. The rules themselves are covered by the tests above.
        $method = new \ReflectionMethod(CwmadminModel::class, 'save');
        $lines  = file($method->getFileName());
        $body   = implode('', \array_slice($lines, $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1));

        $this->assertStringContainsString('self::takeClearMarkers(', $body);
        $this->assertStringContainsString('self::resolveMaskedValue(', $body);
        $this->assertStringContainsString('self::storedAiKeyFor(', $body);
        $this->assertStringContainsString('$this->saveScriptureParams($params, $clear)', $body);
    }

    /**
     * Both key fields are declared masked in the settings form.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testBothKeyFieldsAreMasked(): void
    {
        $form = self::shippedForm();

        foreach (CwmadminModel::MASKED_KEYS as $key) {
            $this->assertSame('true', (string) $form->getFieldAttribute($key, 'masked', '', 'params'), $key);
        }
    }

    /**
     * The AI key field renders no stored value and offers a Clear tick named
     * for the carry-across.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testAiKeyFieldRendersMasked(): void
    {
        $form = self::shippedForm();
        $form->bind(['params' => ['ai_api_key' => 'SECRET-AI']]);

        $field = $form->getField('ai_api_key', 'params');
        $this->assertInstanceOf(ApiKeyField::class, $field);

        $html = (new \ReflectionMethod($field, 'getInput'))->invoke($field);

        $this->assertStringNotContainsString('SECRET-AI', $html);
        $this->assertStringContainsString('name="jform[params][ai_api_key_clear]"', $html);
    }

    /**
     * The model field shows when a key is typed or saved.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testModelFieldShowsForASavedKey(): void
    {
        $form   = self::shippedForm();
        $showon = (string) $form->getFieldAttribute('ai_model', 'showon', '', 'params');

        $this->assertSame('ai_api_key!:[OR]ai_api_key_saved:1', $showon);
        $this->assertFalse($form->getField('ai_api_key_saved', 'params'), 'The saved flag is not a form field.');

        $template = (string) file_get_contents(\dirname(__DIR__, 4) . '/admin/tmpl/cwmadmin/edit.php');

        $this->assertStringContainsString('name="jform[params][ai_api_key_saved]"', $template);
        $this->assertStringContainsString("'ai_api_key!:[OR]ai_api_key_saved:1'", $template);
    }

    /**
     * The Scripture tab, which the library prints by hand, is asked to mask
     * the API.Bible key.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testScriptureTabMasksTheApiBibleKey(): void
    {
        $template = (string) file_get_contents(\dirname(__DIR__, 4) . '/admin/tmpl/cwmadmin/edit.php');

        $this->assertStringContainsString("TranslationsmanagerField::renderScriptureTab('jform[params]', true)", $template);
    }
}
