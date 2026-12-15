<?php

/**
 * Part of Proclaim Package
 *
 * @package    Proclaim.Tests
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

namespace CWM\Component\Proclaim\Tests\Admin\Model;

use CWM\Component\Proclaim\Administrator\Controller\CwmsetupwizardController;
use CWM\Component\Proclaim\Administrator\Helper\CwmsetupwizardHelper;
use CWM\Component\Proclaim\Administrator\Model\CwmsetupwizardModel;
use CWM\Component\Proclaim\Tests\ProclaimTestCase;
use Joomla\Registry\Registry;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * The setup wizard's AI step: what it saves, how its fields are checked, and when the
 * control panel prompts a site updated from an earlier release to set up AI Assist.
 * No test here writes the settings row; each works on a Registry or on the fields.
 *
 * @since  __DEPLOY_VERSION__
 */
#[CoversClass(CwmsetupwizardModel::class)]
#[CoversClass(CwmsetupwizardController::class)]
#[CoversClass(CwmsetupwizardHelper::class)]
class CwmsetupwizardAiTest extends ProclaimTestCase
{
    /**
     * A made-up key in the form provider keys take. It isn't a real key.
     *
     * @var    string
     * @since  __DEPLOY_VERSION__
     */
    private const string KEY = 'sk-test-0000-not-a-real-key-wizard';

    /**
     * applyAiSettings() saves every field, and reports what it saved without the key.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('applyAiSettings() saves the AI step and never reports the key')]
    public function testApplyAiSettingsSavesTheStep(): void
    {
        $params = new Registry();

        $summary = CwmsetupwizardModel::applyAiSettings($params, [
            'ai_provider'  => 'gemini',
            'ai_voice'     => 'conversational',
            'ai_api_key'   => ' ' . self::KEY . ' ',
            'ai_tradition' => ' Lutheran ',
            'ai_sources'   => 'the Book of Concord',
        ]);

        $this->assertSame('gemini', $params->get('ai_provider'));
        $this->assertSame('conversational', $params->get('ai_voice'));
        $this->assertSame(self::KEY, $params->get('ai_api_key'));
        $this->assertSame('Lutheran', $params->get('ai_tradition'));
        $this->assertSame('the Book of Concord', $params->get('ai_sources'));
        $this->assertSame(
            ['provider' => 'gemini', 'voice' => 'conversational', 'key_set' => true, 'tradition' => 'Lutheran', 'sources' => 'the Book of Concord'],
            $summary
        );
        $this->assertStringNotContainsString(self::KEY, json_encode($summary, JSON_THROW_ON_ERROR));
    }

    /**
     * A blank key keeps the key already saved, while the tradition and sources are
     * saved as given, since the step shows their current values.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('applyAiSettings() keeps a saved key when the key is left blank')]
    public function testABlankKeyKeepsTheSavedKey(): void
    {
        $params = new Registry(['ai_api_key' => self::KEY, 'ai_tradition' => 'Lutheran']);

        $summary = CwmsetupwizardModel::applyAiSettings($params, ['ai_provider' => 'claude', 'ai_api_key' => '  ', 'ai_tradition' => '']);

        $this->assertSame(self::KEY, $params->get('ai_api_key'));
        $this->assertTrue($summary['key_set']);
        // Registry::get() reads '' as unset, so check what is stored.
        $this->assertSame('', $params->toArray()['ai_tradition'] ?? 'missing', 'A cleared tradition is cleared.');
    }

    /**
     * An unknown provider or voice falls back to the first of its list, and with no key
     * at all the summary says none is set.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('applyAiSettings() falls back to the default provider and voice')]
    public function testUnknownProviderAndVoiceFallBack(): void
    {
        $params  = new Registry();
        $summary = CwmsetupwizardModel::applyAiSettings($params, ['ai_provider' => 'other', 'ai_voice' => 'shouting']);

        $this->assertSame('claude', $params->get('ai_provider'));
        $this->assertSame('third_person', $params->get('ai_voice'));
        $this->assertFalse($summary['key_set']);
        $this->assertNull($params->get('ai_api_key'));
    }

    /**
     * The tradition and sources are cut to AI Assist's limits, counted in characters.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('applyAiSettings() caps the tradition and sources in characters')]
    public function testTraditionAndSourcesAreCapped(): void
    {
        $params = new Registry();

        CwmsetupwizardModel::applyAiSettings($params, ['ai_tradition' => str_repeat('é', 150), 'ai_sources' => str_repeat('ü', 600)]);

        $this->assertSame(100, mb_strlen($params->get('ai_tradition')));
        $this->assertSame(500, mb_strlen($params->get('ai_sources')));
    }

    /**
     * Submitted API keys, and whether sanitizeAi() accepts each.
     *
     * @return  array<string, array{string, bool}>  The key and whether it is accepted, by case
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function keyProvider(): array
    {
        return [
            'a key in the usual form' => [self::KEY, true],
            'no key'                  => ['', true],
            'a key with a space'      => ['sk-test-0000 not-a-real-key-wizard', false],
            'a key with a quote'      => ['sk-test-0000"not-a-real-key-wizard', false],
            'something too short'     => ['MyChurch2026', false],
        ];
    }

    /**
     * sanitizeAi() keeps a key only when it holds just the characters keys use, at a
     * key's length, and flags one it refuses.
     *
     * @param   string  $key       The submitted key
     * @param   bool    $accepted  Whether it is accepted
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[DataProvider('keyProvider')]
    #[TestDox('sanitizeAi(): $_dataName')]
    public function testSanitizeAiChecksTheKey(string $key, bool $accepted): void
    {
        $fields = CwmsetupwizardController::sanitizeAi(['ai_api_key' => $key]);

        $this->assertSame(!$accepted, $fields['ai_key_invalid']);
        $this->assertSame($accepted ? $key : '', $fields['ai_api_key']);
    }

    /**
     * sanitizeAi() takes the provider and voice from their lists, and the tradition and
     * sources as plain text.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('sanitizeAi() checks the provider, voice, tradition and sources')]
    public function testSanitizeAiChecksTheOtherFields(): void
    {
        $fields = CwmsetupwizardController::sanitizeAi([
            'ai_provider'  => 'openai',
            'ai_voice'     => 'summary',
            'ai_tradition' => ' <b>Lutheran</b> ',
            'ai_sources'   => '<script>x</script>the Book of Concord',
        ]);

        $this->assertSame('openai', $fields['ai_provider']);
        $this->assertSame('summary', $fields['ai_voice']);
        $this->assertSame('Lutheran', $fields['ai_tradition']);
        $this->assertStringNotContainsString('<', $fields['ai_sources']);

        $fallback = CwmsetupwizardController::sanitizeAi(['ai_provider' => 'other', 'ai_voice' => 'other']);

        $this->assertSame(['claude', 'third_person'], [$fallback['ai_provider'], $fallback['ai_voice']]);
    }

    /**
     * Settings, and whether the control panel prompts to set up AI Assist.
     *
     * @return  array<string, array{array<string, mixed>, bool}>  The settings and the expected answer, by case
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function promptProvider(): array
    {
        return [
            'no key and no tradition'         => [[], true],
            'a key but no tradition'          => [['ai_api_key' => self::KEY], true],
            'a tradition but no key'          => [['ai_tradition' => 'Lutheran'], true],
            'a key and a tradition'           => [['ai_api_key' => self::KEY, 'ai_tradition' => 'Lutheran'], false],
            'saved or dismissed, nothing set' => [['ai_setup_prompted' => 1], false],
            'Simple Mode, nothing set'        => [['simple_mode' => 1], false],
            'a blank key, with a tradition'   => [['ai_api_key' => ' ', 'ai_tradition' => 'Lutheran'], true],
            'a key, with a blank tradition'   => [['ai_api_key' => self::KEY, 'ai_tradition' => ' '], true],
        ];
    }

    /**
     * aiPromptNeeded() is true while AI Assist lacks a key or a tradition, until the
     * prompt is saved or dismissed, and never in Simple Mode, which hides AI Assist.
     *
     * @param   array<string, mixed>  $settings  The component settings
     * @param   bool                  $expected  Whether the prompt shows
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[DataProvider('promptProvider')]
    #[TestDox('aiPromptNeeded(): $_dataName')]
    public function testAiPromptNeeded(array $settings, bool $expected): void
    {
        $this->assertSame($expected, CwmsetupwizardHelper::aiPromptNeeded(new Registry($settings)));
    }

    /**
     * The state the wizard writes into its page says whether a key is saved, and never
     * holds the key itself.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('getCurrentState() says whether a key is saved, never the key')]
    public function testCurrentStateNeverHoldsTheKey(): void
    {
        $source = $this->methodSource('getCurrentState');

        $this->assertStringContainsString("'ai_key_set'", $source);
        $this->assertStringNotContainsString("'ai_api_key' =>", $source);
    }

    /**
     * The full wizard marks the AI prompt done, whether or not AI Assist was switched on.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('applyWizard() marks the AI prompt done')]
    public function testTheFullWizardMarksThePromptDone(): void
    {
        $source = $this->methodSource('applyWizard');

        $this->assertStringContainsString("\$params->set('ai_setup_prompted', 1);", $source);
        $this->assertStringContainsString('self::applyAiSettings($params, $data)', $source);
    }

    /**
     * The source of one of the model's methods.
     *
     * @param   string  $method  The method's name
     *
     * @return  string  Its source
     *
     * @since   __DEPLOY_VERSION__
     */
    private function methodSource(string $method): string
    {
        $ref   = new \ReflectionMethod(CwmsetupwizardModel::class, $method);
        $lines = \array_slice(file($ref->getFileName()), $ref->getStartLine() - 1, $ref->getEndLine() - $ref->getStartLine() + 1);

        return implode('', $lines);
    }
}
