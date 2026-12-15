<?php

/**
 * Part of Proclaim Package
 *
 * @package    Proclaim.Admin
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

\defined('_JEXEC') or die;

use CWM\Component\Proclaim\Administrator\Helper\CwmaiHelper;
use Joomla\CMS\Language\Text;

/**
 * AI Assist's settings, shared by the setup wizard's AI step and the AI-only page
 * the control panel's prompt opens after an update. The saved API key is never
 * written into the page; the field only says whether one is saved.
 *
 * @var \CWM\Component\Proclaim\Administrator\View\Cwmsetupwizard\HtmlView $this
 */

$state     = $this->currentState;
$provider  = $state['ai_provider'] ?? 'claude';
$voice     = $state['ai_voice'] ?? 'third_person';
$keySet    = !empty($state['ai_key_set']);
$providers = ['claude' => 'Claude (Anthropic)', 'openai' => 'ChatGPT (OpenAI)', 'gemini' => 'Gemini (Google)'];
$voices    = [
    'third_person'   => 'JBS_WIZARD_AI_VOICE_THIRD',
    'first_person'   => 'JBS_WIZARD_AI_VOICE_FIRST',
    'conversational' => 'JBS_WIZARD_AI_VOICE_CONVERSATIONAL',
    'summary'        => 'JBS_WIZARD_AI_VOICE_SUMMARY',
];
?>
<div class="mb-3">
    <label for="wizard-ai-provider" class="form-label fw-bold"><?php echo Text::_('JBS_ADM_AI_PROVIDER'); ?></label>
    <select class="form-select" id="wizard-ai-provider" name="ai[ai_provider]" style="max-width: 400px;">
        <?php foreach ($providers as $value => $label) : ?>
            <option value="<?php echo $value; ?>"<?php echo $provider === $value ? ' selected' : ''; ?>><?php echo $this->escape($label); ?></option>
        <?php endforeach; ?>
    </select>
</div>

<div class="mb-3">
    <label for="wizard-ai-api-key" class="form-label fw-bold"><?php echo Text::_('JBS_ADM_AI_API_KEY'); ?></label>
    <input type="password" class="form-control" id="wizard-ai-api-key" name="ai[ai_api_key]"
           style="max-width: 400px;" autocomplete="new-password" spellcheck="false" maxlength="256"
           data-key-set="<?php echo $keySet ? '1' : '0'; ?>"
           placeholder="<?php echo $keySet ? $this->escape(Text::_('JBS_WIZARD_AI_KEY_SAVED')) : ''; ?>">
    <div class="form-text"><?php echo Text::_('JBS_WIZARD_AI_KEY_DESC'); ?></div>
</div>

<div class="mb-3">
    <label for="wizard-ai-voice" class="form-label fw-bold"><?php echo Text::_('JBS_WIZARD_AI_VOICE'); ?></label>
    <select class="form-select" id="wizard-ai-voice" name="ai[ai_voice]" style="max-width: 400px;">
        <?php foreach ($voices as $value => $label) : ?>
            <option value="<?php echo $value; ?>"<?php echo $voice === $value ? ' selected' : ''; ?>><?php echo Text::_($label); ?></option>
        <?php endforeach; ?>
    </select>
    <div class="form-text"><?php echo Text::_('JBS_WIZARD_AI_VOICE_DESC'); ?></div>
</div>

<div class="mb-3">
    <label for="wizard-ai-tradition" class="form-label fw-bold"><?php echo Text::_('JBS_ADM_AI_TRADITION'); ?></label>
    <input type="text" class="form-control" id="wizard-ai-tradition" name="ai[ai_tradition]"
           list="wizard-ai-traditions" maxlength="100" style="max-width: 400px;"
           value="<?php echo $this->escape($state['ai_tradition'] ?? ''); ?>"
           placeholder="<?php echo $this->escape(Text::_('JBS_ADM_AI_TRADITION_HINT')); ?>">
    <datalist id="wizard-ai-traditions">
        <?php foreach (CwmaiHelper::traditions() as $tradition) : ?>
            <option value="<?php echo $this->escape($tradition['name']); ?>"></option>
        <?php endforeach; ?>
    </datalist>
    <div class="form-text"><?php echo Text::_('JBS_ADM_AI_TRADITION_DESC'); ?></div>
</div>

<div class="mb-3">
    <label for="wizard-ai-sources" class="form-label fw-bold"><?php echo Text::_('JBS_ADM_AI_SOURCES'); ?></label>
    <textarea class="form-control" id="wizard-ai-sources" name="ai[ai_sources]" rows="2" maxlength="500"
              style="max-width: 600px;"
              placeholder="<?php echo $this->escape(Text::_('JBS_ADM_AI_SOURCES_HINT')); ?>"><?php echo $this->escape($state['ai_sources'] ?? ''); ?></textarea>
    <div class="form-text"><?php echo Text::_('JBS_ADM_AI_SOURCES_DESC'); ?></div>
</div>
