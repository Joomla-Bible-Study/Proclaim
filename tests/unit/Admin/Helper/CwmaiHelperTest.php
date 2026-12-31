<?php

/**
 * Part of Proclaim Package
 *
 * @package    Proclaim.Tests
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 * */

namespace CWM\Component\Proclaim\Tests\Admin\Helper;

use CWM\Component\Proclaim\Administrator\Field\AiTraditionField;
use CWM\Component\Proclaim\Administrator\Helper\CwmaiHelper;
use CWM\Component\Proclaim\Administrator\Helper\CwmdurationHelper;
use CWM\Component\Proclaim\Tests\ProclaimTestCase;
use Joomla\Registry\Registry;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Regression tests for the AI Assist "Invalid JSON" bug: the AI Assist
 * feature surfaced a raw "AI generation failed: Invalid JSON — ..." error
 * to the user instead of a friendly message. Root-caused via live testing
 * against the real Gemini API (j5-dev, gemini-pro-latest):
 *
 * 1. callClaude()/callGemini()/callOpenAI() only special-cased the single
 *    truncation-equivalent literal ('max_tokens'/'MAX_TOKENS'/'length').
 *    Any other abnormal completion reason (e.g. Gemini's RECITATION,
 *    reproduced live: empty content, 0 parts) fell through to
 *    parseJsonResponse(), which can only report a raw, unhelpful error.
 *    Fixed by extracting assertNormalFinish(), which allowlists each
 *    provider's known-normal reasons instead of denylisting one truncation
 *    literal.
 *
 * 2. Gemini's loose JSON mode (responseMimeType alone, no responseSchema)
 *    intermittently emitted syntactically invalid JSON — a stray trailing
 *    bracket/brace after a structurally complete object — even on a clean
 *    finishReason=STOP completion (reproduced live, ~25% of calls across
 *    two independent test batches). Adding responseSchema (constrained
 *    decoding) eliminated the malformation across 4/4 follow-up live calls.
 *
 * @since  10.5.6
 */
class CwmaiHelperTest extends ProclaimTestCase
{
    /**
     * Get the source body of a CwmaiHelper method for structural assertions.
     *
     * @param   string  $method  The method's name
     *
     * @return  string  The method's source, from the signature to the closing brace
     *
     * @since   10.5.6
     * @throws  \ReflectionException
     */
    private static function methodBody(string $method): string
    {
        $reflection = new \ReflectionMethod(CwmaiHelper::class, $method);
        $lines      = file($reflection->getFileName());

        return implode(
            '',
            \array_slice($lines, $reflection->getStartLine() - 1, $reflection->getEndLine() - $reflection->getStartLine() + 1)
        );
    }

    /**
     * callGemini() requests a response schema, so the model returns well-formed JSON.
     *
     * @return  void
     *
     * @since   10.5.6
     * @throws  \ReflectionException
     */
    public function testCallGeminiSendsResponseSchema(): void
    {
        $body = self::methodBody('callGemini');

        $this->assertStringContainsString(
            "'responseSchema'",
            $body,
            'callGemini() must request constrained decoding to prevent malformed trailing-bracket JSON — see AI Assist investigation'
        );
    }

    /**
     * The Gemini response schema is an object requiring topics, the intro, the text
     * and chapters.
     *
     * @return  void
     *
     * @since   10.5.6
     * @throws  \ReflectionException
     */
    public function testGeminiResponseSchemaShape(): void
    {
        $method = new \ReflectionMethod(CwmaiHelper::class, 'geminiResponseSchema');
        $schema = $method->invoke(null);

        $this->assertSame('object', $schema['type']);
        $this->assertSame(['topics', 'studyintro', 'studytext', 'chapters'], $schema['required']);
        $this->assertArrayHasKey('topics', $schema['properties']);
        $this->assertArrayHasKey('studyintro', $schema['properties']);
        $this->assertArrayHasKey('studytext', $schema['properties']);
        $this->assertArrayHasKey('chapters', $schema['properties']);
    }

    /**
     * Each provider call leaves the finish-reason check to assertNormalFinish(), with
     * no truncation check of its own.
     *
     * @return  void
     *
     * @since   10.5.6
     * @throws  \ReflectionException
     */
    public function testProviderCallsDelegateFinishReasonCheckToSharedHelper(): void
    {
        foreach (['callClaude', 'callGemini', 'callOpenAI'] as $method) {
            $body = self::methodBody($method);

            $this->assertStringContainsString(
                'self::assertNormalFinish(',
                $body,
                $method . '() must delegate finish-reason validation to assertNormalFinish() — see AI Assist investigation'
            );

            $this->assertDoesNotMatchRegularExpression(
                "/===\s*'(max_tokens|MAX_TOKENS|length)'/",
                $body,
                $method . '() must not re-implement a single-literal truncation check inline'
            );
        }
    }

    /**
     * Finish reasons each provider reports for a normal end, including none.
     *
     * @return  array<string, array{0: string, 1: string}>  The provider and the reason
     *
     * @since   10.5.6
     */
    public static function normalReasonProvider(): array
    {
        return [
            'claude end_turn'      => ['claude', 'end_turn'],
            'claude stop_sequence' => ['claude', 'stop_sequence'],
            'claude tool_use'      => ['claude', 'tool_use'],
            'gemini STOP'          => ['gemini', 'STOP'],
            'openai stop'          => ['openai', 'stop'],
            'claude empty/absent'  => ['claude', ''],
            'gemini empty/absent'  => ['gemini', ''],
            'openai empty/absent'  => ['openai', ''],
        ];
    }

    /**
     * assertNormalFinish() accepts a normal finish reason.
     *
     * @param   string  $provider  The provider
     * @param   string  $reason    Its finish reason
     *
     * @return  void
     *
     * @since   10.5.6
     * @throws  \ReflectionException
     */
    #[DataProvider('normalReasonProvider')]
    public function testAssertNormalFinishAllowsNormalReasons(string $provider, string $reason): void
    {
        $method = new \ReflectionMethod(CwmaiHelper::class, 'assertNormalFinish');
        $method->invoke(null, $provider, $reason);
        $this->addToAssertionCount(1);
    }

    /**
     * Finish reasons each provider reports when it ran out of tokens.
     *
     * @return  array<string, array{0: string, 1: string}>  The provider and the reason
     *
     * @since   10.5.6
     */
    public static function truncatedReasonProvider(): array
    {
        return [
            'claude max_tokens' => ['claude', 'max_tokens'],
            'gemini MAX_TOKENS' => ['gemini', 'MAX_TOKENS'],
            'openai length'     => ['openai', 'length'],
        ];
    }

    /**
     * assertNormalFinish() reports truncation with a friendly message, not as a parse
     * failure.
     *
     * @param   string  $provider  The provider
     * @param   string  $reason    Its finish reason
     *
     * @return  void
     *
     * @since   10.5.6
     * @throws  \ReflectionException
     */
    #[DataProvider('truncatedReasonProvider')]
    public function testAssertNormalFinishThrowsTruncatedMessageForTruncation(string $provider, string $reason): void
    {
        $method = new \ReflectionMethod(CwmaiHelper::class, 'assertNormalFinish');

        try {
            $method->invoke(null, $provider, $reason);
            $this->fail('Expected a RuntimeException for a truncated finish reason');
        } catch (\RuntimeException $e) {
            $this->assertStringNotContainsString(
                'Invalid JSON',
                $e->getMessage(),
                'Truncation must be reported with a friendly message, not surfaced as a raw parse failure'
            );
        }
    }

    /**
     * Regression case: Gemini's RECITATION reason (reproduced live against
     * the real API — empty content, 0 candidate parts) must not fall through
     * to parseJsonResponse(), which would otherwise throw a raw, unhelpful
     * "Invalid JSON — " error with an empty snippet.
     *
     * @return  array<string, array{0: string, 1: string}>  The provider and an abnormal finish reason it reports
     *
     * @since   10.5.6
     */
    public static function abnormalReasonProvider(): array
    {
        return [
            'gemini RECITATION'                    => ['gemini', 'RECITATION'],
            'gemini SAFETY'                        => ['gemini', 'SAFETY'],
            'gemini OTHER'                         => ['gemini', 'OTHER'],
            'claude refusal'                       => ['claude', 'refusal'],
            'claude pause_turn'                    => ['claude', 'pause_turn'],
            'claude model_context_window_exceeded' => ['claude', 'model_context_window_exceeded'],
        ];
    }

    /**
     * assertNormalFinish() throws for any other abnormal finish reason, without
     * reporting a parse failure.
     *
     * @param   string  $provider  The provider
     * @param   string  $reason    Its finish reason
     *
     * @return  void
     *
     * @since   10.5.6
     * @throws  \ReflectionException
     */
    #[DataProvider('abnormalReasonProvider')]
    public function testAssertNormalFinishThrowsForOtherAbnormalReasons(string $provider, string $reason): void
    {
        $method = new \ReflectionMethod(CwmaiHelper::class, 'assertNormalFinish');

        try {
            $method->invoke(null, $provider, $reason);
            $this->fail('Expected a RuntimeException for an abnormal finish reason');
        } catch (\RuntimeException $e) {
            $this->assertStringNotContainsString('Invalid JSON', $e->getMessage());
        }
    }

    /**
     * The unit test environment does not load component language files, so
     * Text::sprintf() falls back to returning the raw key unsubstituted —
     * this asserts the reason is wired into the translated string at the
     * source level instead, which is what actually matters in production.
     *
     * @return  void
     *
     * @since   10.5.6
     * @throws  \ReflectionException
     */
    public function testAssertNormalFinishInterpolatesReasonIntoAbnormalMessage(): void
    {
        $body = self::methodBody('assertNormalFinish');

        $this->assertStringContainsString(
            "Text::sprintf('JBS_CMN_AI_RESPONSE_ABNORMAL', \$reason)",
            $body,
            'The raw finish/stop reason must be interpolated into the abnormal-completion message for diagnosability'
        );
    }

    // =========================================================================
    // Regression tests for #1550, found during a Helper-folder-wide
    // bug-hunting review, tier 2 (external I/O + security surface, sequel
    // to #1537-#1542).
    // =========================================================================

    /**
     * Call the private extractFirstJsonObject().
     *
     * @param   string  $content  The response text
     *
     * @return  ?string  The first JSON object in it, or null
     *
     * @since   10.5.6
     * @throws  \ReflectionException
     */
    private static function invokeExtractFirstJsonObject(string $content): ?string
    {
        $method = new \ReflectionMethod(CwmaiHelper::class, 'extractFirstJsonObject');

        return $method->invoke(null, $content);
    }

    /**
     * Call the private parseJsonResponse().
     *
     * @param   string  $content  The response text
     *
     * @return  array  The decoded response
     *
     * @since   10.5.6
     * @throws  \ReflectionException
     */
    private static function invokeParseJsonResponse(string $content): array
    {
        $method = new \ReflectionMethod(CwmaiHelper::class, 'parseJsonResponse');

        return $method->invoke(null, $content);
    }

    /**
     * The old greedy regex (first '{' to the LAST '}' in the whole
     * response) swallowed trailing prose that itself contained a '}' --
     * a real risk here specifically because the system prompt repeatedly
     * discusses the literal '{scripture}...{/scripture}' tag syntax, so a
     * model (Claude has no JSON-mode constraint) adding a follow-up
     * remark referencing that syntax reintroduces a '}' after the actual
     * JSON object ends.
     *
     * @return  void
     *
     * @since   10.5.6
     * @throws  \ReflectionException
     */
    public function testExtractFirstJsonObjectStopsAtTheMatchingCloseBraceNotTheLastOne(): void
    {
        $content = '{"topics":["Faith"],"studyintro":"","studytext":"","chapters":[]}'
            . ' Note: use the {scripture} tag format described above.';

        $this->assertSame(
            '{"topics":["Faith"],"studyintro":"","studytext":"","chapters":[]}',
            self::invokeExtractFirstJsonObject($content)
        );
    }

    /**
     * A literal '}' inside a JSON string value is completely ordinary --
     * only '"' and '\' need escaping in JSON strings -- so the scan must
     * not treat it as closing the object early.
     *
     * @return  void
     *
     * @since   10.5.6
     * @throws  \ReflectionException
     */
    public function testExtractFirstJsonObjectIgnoresBracesInsideStringValues(): void
    {
        $content = '{"topics":[],"studyintro":"","studytext":"the set {1,2,3} was mentioned","chapters":[]}';

        $this->assertSame($content, self::invokeExtractFirstJsonObject($content));
    }

    /**
     * An escaped quote inside a string value must not be mistaken for the
     * end of the string (which would then miscount subsequent braces as
     * outside a string).
     *
     * @return  void
     *
     * @since   10.5.6
     * @throws  \ReflectionException
     */
    public function testExtractFirstJsonObjectHandlesEscapedQuotesInsideStrings(): void
    {
        $content = '{"topics":[],"studyintro":"He said \"hello\" to the {crowd}","studytext":"","chapters":[]}';

        $this->assertSame($content, self::invokeExtractFirstJsonObject($content));
    }

    /**
     * extractFirstJsonObject() returns null when the text holds no brace.
     *
     * @return  void
     *
     * @since   10.5.6
     * @throws  \ReflectionException
     */
    public function testExtractFirstJsonObjectReturnsNullWhenNoBraceIsPresent(): void
    {
        $this->assertNull(self::invokeExtractFirstJsonObject('not json at all'));
    }

    /**
     * End-to-end: parseJsonResponse() must still successfully decode a
     * response with trailing prose containing a closing brace, instead of
     * corrupting the JSON and throwing "Invalid JSON".
     *
     * @return  void
     *
     * @since   10.5.6
     * @throws  \ReflectionException
     */
    public function testParseJsonResponseSurvivesTrailingProseContainingAClosingBrace(): void
    {
        $content = '{"topics":["Faith"],"studyintro":"Intro","studytext":"Text","chapters":[]}'
            . ' Remember to use the {scripture} tag format.';

        $result = self::invokeParseJsonResponse($content);

        $this->assertSame(['Faith'], $result['topics']);
        $this->assertSame('Intro', $result['studyintro']);
    }

    /**
     * Gemini's API key must travel via the x-goog-api-key header, not the
     * URL query string -- a URL-embedded key leaks into transport-failure
     * exception messages, gets echoed back to the browser by both AJAX
     * callers on error, and lands in the debug log whenever JBSMDEBUG is
     * on. Checked structurally since exercising the real HTTP call
     * requires live network access this suite doesn't perform.
     *
     * @return  void
     *
     * @since   10.5.6
     * @throws  \ReflectionException
     */
    public function testGeminiCallsSendTheApiKeyViaHeaderNotUrl(): void
    {
        foreach (['callGemini', 'fetchGeminiModels'] as $method) {
            $body = self::methodBody($method);

            $this->assertStringNotContainsString(
                '?key=',
                $body,
                $method . '() must not embed the API key in the URL query string -- see #1550'
            );
            $this->assertStringContainsString(
                "'x-goog-api-key'",
                $body,
                $method . '() must send the API key via the x-goog-api-key header -- see #1550'
            );
        }
    }

    /**
     * The Gemini model list asks for the largest page the API serves. Its
     * default page holds 50 models, which left newer models off the dropdown.
     *
     * @return  void
     *
     * @since   10.7.16
     * @throws  \ReflectionException
     */
    public function testTheGeminiModelListAsksForEveryModel(): void
    {
        $this->assertStringContainsString('/v1beta/models?pageSize=1000', self::methodBody('fetchGeminiModels'));
    }

    /**
     * With no model chosen, Gemini gets an alias that follows Google's newest
     * model, not a fixed version that drops out of the list as the old
     * gemini-2.0-flash default did, and generation uses it.
     *
     * @return  void
     *
     * @since   10.7.16
     * @throws  \ReflectionException
     */
    public function testTheGeminiDefaultModelCannotGoStale(): void
    {
        $default = (new \ReflectionClassConstant(CwmaiHelper::class, 'GEMINI_DEFAULT_MODEL'))->getValue();

        $this->assertStringEndsWith('-latest', $default);
        $this->assertStringContainsString('self::GEMINI_DEFAULT_MODEL', self::methodBody('generateSermonContentUncached'));
    }

    /**
     * A prompt-level safety block returns HTTP 200 with a
     * promptFeedback.blockReason field and no 'candidates' key at all --
     * an architecturally different rejection path from a per-candidate
     * abnormal finishReason. Without a dedicated check, $content and
     * $finishReason both silently default to '' and parseJsonResponse('')
     * throws the raw "Invalid JSON —" error this class was already fixed
     * once to eliminate (#1495/#1443/#1444), for a different trigger.
     * Checked structurally: reproducing this requires a live Gemini
     * response this suite doesn't fetch.
     *
     * @return  void
     *
     * @since   10.5.6
     * @throws  \ReflectionException
     */
    public function testCallGeminiChecksForAMissingCandidatesKeyBeforeParsing(): void
    {
        $body = self::methodBody('callGemini');

        $this->assertStringContainsString(
            "isset(\$data['candidates'])",
            $body,
            'callGemini() must check for a missing candidates key (prompt-level block) -- see #1550'
        );
        $this->assertStringContainsString(
            "\$data['promptFeedback']['blockReason']",
            $body,
            'callGemini() must surface promptFeedback.blockReason for a prompt-level block -- see #1550'
        );
    }

    /**
     * getVideoContext() previously swallowed every exception from the
     * YouTube/Vimeo metadata fetchers with no logging at all, making a
     * transient network/API failure indistinguishable from "this video
     * genuinely has no metadata" -- syncFromYouTube() reports the same
     * generic message either way, with no diagnostic trail to tell them
     * apart. Checked structurally: reproducing a live fetch failure
     * requires network access this suite doesn't perform.
     *
     * @return  void
     *
     * @since   10.5.6
     * @throws  \ReflectionException
     */
    public function testGetVideoContextLogsTheExceptionInsteadOfSilentlySwallowingIt(): void
    {
        $body = self::methodBody('getVideoContext');

        $this->assertStringContainsString(
            'CwmDebug::error(',
            $body,
            'getVideoContext() must log the caught exception, not silently swallow it -- see #1550'
        );
    }

    /**
     * Every outbound HTTP call in this class previously had no timeout, so
     * a slow/hung provider could tie up a PHP worker indefinitely. The quick
     * lookups pass the shared HTTP_TIMEOUT. Generation passes its own, longer
     * GENERATION_TIMEOUT: under the 20-second lookup limit a long study text
     * was cut off before the provider sent anything. Checked structurally
     * across every method that calls the HTTP client.
     *
     * @return  void
     *
     * @since   10.5.6
     * @throws  \ReflectionException
     */
    public function testEveryHttpCallPassesATimeoutConstant(): void
    {
        foreach (['fetchClaudeModels', 'fetchOpenAIModels', 'fetchGeminiModels', 'fetchYouTubeMetadata', 'fetchVimeoMetadata'] as $method) {
            $body = self::methodBody($method);

            $this->assertStringContainsString(
                'self::HTTP_TIMEOUT',
                $body,
                $method . '() must pass a timeout to its HTTP call -- see #1550'
            );
        }

        $generation = self::methodBody('postJson');

        $this->assertStringContainsString('self::GENERATION_TIMEOUT', $generation, 'postJson() must pass the generation timeout');
        $this->assertStringNotContainsString('self::HTTP_TIMEOUT', $generation, 'Generation must not run under the lookup limit');
        $this->assertStringContainsString("'JBS_CMN_AI_TIMEOUT'", $generation, 'A timeout must reach the user as a plain message');
    }

    /**
     * A failed request counts as a timeout when it used up its time, give or
     * take a second. Joomla's curl transport reports a timeout with curl's
     * English text and no error code, so elapsed time is the signal.
     *
     * @param   float  $elapsed   Seconds the failed request ran
     * @param   bool   $expected  Whether that counts as a timeout
     *
     * @return  void
     *
     * @since   10.7.15
     */
    #[DataProvider('timeoutCaseProvider')]
    public function testIsTimeoutJudgesByElapsedTime(float $elapsed, bool $expected): void
    {
        $this->assertSame($expected, CwmaiHelper::isTimeout($elapsed, 120));
    }

    /**
     * Elapsed times either side of a 120-second limit.
     *
     * @return  array<string, array{0: float, 1: bool}>  Each case: seconds the request ran, then whether it timed out
     *
     * @since   10.7.15
     */
    public static function timeoutCaseProvider(): array
    {
        return [
            'refused at once'           => [0.2, false],
            'failed partway'            => [61.0, false],
            'just short of the slack'   => [118.9, false],
            'within the slack'          => [119.0, true],
            'curl stopped at the limit' => [120.002, true],
        ];
    }

    /**
     * A changed voice, provider or model gives a new request key, and a
     * changed API key does not, so a cached answer never outlives a setting
     * that shaped it.
     *
     * @return  void
     *
     * @since   10.7.16
     */
    public function testTheRequestKeyFollowsEverySettingThatShapesTheAnswer(): void
    {
        $context  = ['title' => 'Grace', 'generate_text' => true];
        $settings = ['ai_provider' => 'claude', 'ai_model' => 'm1', 'ai_voice' => 'third_person', 'ai_api_key' => 'k1'];
        $key      = static fn (array $changes, array $for = []): string => CwmaiHelper::requestKeyFor(
            $for + $context,
            new Registry(array_merge($settings, $changes))
        );

        $this->assertSame($key([]), $key([]), 'The same request under the same settings');
        $this->assertNotSame($key([]), $key(['ai_voice' => 'first_person']), 'The voice changes the instructions');
        $this->assertNotSame($key([]), $key(['ai_provider' => 'openai']), 'The provider changes who answers');
        $this->assertNotSame($key([]), $key(['ai_model' => 'm2']), 'The model changes who answers');
        $this->assertNotSame($key([]), $key([], ['title' => 'Hope']), 'The request itself');
        $this->assertNotSame($key([]), $key(['ai_length' => 'short']), 'The length changes the instructions');
        $this->assertNotSame($key([]), $key(['ai_instructions' => 'Quote the ESV.']), 'So do the additional instructions');
        $this->assertSame($key([]), $key(['ai_api_key' => 'k2']), 'The API key changes who pays, not the answer');
    }

    /**
     * An unset length keys like Standard, and blank instructions like none,
     * since both send the same prompt.
     *
     * @return  void
     *
     * @since   10.7.16
     */
    public function testUnsetLengthAndBlankInstructionsKeyLikeTheDefaults(): void
    {
        $context = ['title' => 'Grace'];

        $this->assertSame(
            CwmaiHelper::requestKeyFor($context, new Registry([])),
            CwmaiHelper::requestKeyFor($context, new Registry(['ai_length' => 'standard', 'ai_instructions' => "  \n "]))
        );
    }

    /**
     * The site's instructions come after the built-in guidance and before the
     * reply format, and they're capped at the form's length.
     *
     * @return  void
     *
     * @since   10.7.16
     * @throws  \ReflectionException
     */
    public function testAdditionalInstructionsSitBetweenTheGuidanceAndTheReplyFormat(): void
    {
        $prompt = self::systemPrompt(['instructions' => 'Quote the ESV.']);

        $this->assertGreaterThan(strpos($prompt, 'Work only from the details'), strpos($prompt, 'Quote the ESV.'));
        $this->assertLessThan(strpos($prompt, 'Respond ONLY with valid JSON'), strpos($prompt, 'Quote the ESV.'));
        $this->assertStringNotContainsString('Additional instructions from this site', self::systemPrompt());
        $this->assertSame(
            CwmaiHelper::INSTRUCTIONS_MAX,
            mb_strlen(CwmaiHelper::additionalInstructions(new Registry(['ai_instructions' => str_repeat('é', 3000)])))
        );
    }

    /**
     * The prompt asks for no invented content and points to scripture rather
     * than quoting it at length.
     *
     * @return  void
     *
     * @since   10.7.16
     * @throws  \ReflectionException
     */
    public function testThePromptAsksForNothingInvented(): void
    {
        $prompt = self::systemPrompt();

        $this->assertStringContainsString('Work only from the details you are given', $prompt);
        $this->assertStringContainsString('quote no more than a short phrase', $prompt);
        $this->assertStringNotContainsString('Each major point the teacher made', $prompt);
        $this->assertStringNotContainsString('Key illustrations, stories', $prompt);
        $this->assertStringNotContainsString('<blockquote> (for scripture quotes)', $prompt);
    }

    /**
     * The study text's target follows the length setting.
     *
     * @return  void
     *
     * @since   10.7.16
     * @throws  \ReflectionException
     */
    public function testTheStudyTextLengthFollowsTheSetting(): void
    {
        $this->assertStringContainsString('800-1500 words', self::systemPrompt());
        $this->assertStringContainsString('300-600 words', self::systemPrompt(['length' => 'short']));
        $this->assertStringNotContainsString('800-1500 words', self::systemPrompt(['length' => 'short']));
    }

    /**
     * Chapter times are asked for within the video's length, as YouTube
     * requires them, and not at all when chapters aren't to be suggested.
     *
     * @return  void
     *
     * @since   10.7.16
     * @throws  \ReflectionException
     */
    public function testChapterTimesAreAskedForWithinTheVideosLength(): void
    {
        $prompt = self::systemPrompt(['suggest_chapters' => true, 'duration' => 8575]);

        $this->assertStringContainsString('The video is 2:22:55 (8575 seconds) long', $prompt);
        $this->assertStringContainsString(
            'the first starts at 0 seconds, each later one starts at least 10 seconds after the one before, '
            . 'and the last starts at least 10 seconds before the end',
            $prompt
        );
        $this->assertStringNotContainsString('Suggested Chapters', self::systemPrompt());
        $this->assertStringContainsString('"chapters":[]', self::systemPrompt());
    }

    /**
     * A chapter's start is asked for in whole seconds, which leaves no time
     * format to get wrong, and Gemini's schema holds every chapter to a start
     * and a label.
     *
     * @return  void
     *
     * @since   10.7.16
     * @throws  \ReflectionException
     */
    public function testChapterStartsAreAskedForInWholeSeconds(): void
    {
        $prompt = self::systemPrompt(['suggest_chapters' => true, 'duration' => 600]);
        $schema = (new \ReflectionMethod(CwmaiHelper::class, 'geminiResponseSchema'))->invoke(null);
        $item   = $schema['properties']['chapters']['items'];

        $this->assertStringContainsString('"chapters":[{"seconds":0,"label":"Introduction"}', $prompt);
        $this->assertSame(['seconds', 'label'], $item['required']);
        $this->assertSame('integer', $item['properties']['seconds']['type']);
        $this->assertArrayNotHasKey('time', $item['properties']);
    }

    /**
     * Suggested chapters are kept only when they follow YouTube's rules within
     * the video's length, and come back with times AI Assist formats itself.
     *
     * @param   array  $chapters  The chapters in the model's reply.
     * @param   int    $duration  The video's length in seconds.
     * @param   array  $expected  The [time, label] pairs kept, in order.
     *
     * @return  void
     *
     * @since   10.7.16
     */
    #[DataProvider('suggestedChapterProvider')]
    public function testSuggestedChaptersFollowYouTubesRules(array $chapters, int $duration, array $expected): void
    {
        $kept = CwmaiHelper::suggestedChapters($chapters, $duration);

        $this->assertSame($expected, array_map(static fn (array $c): array => [$c['time'], $c['label']], $kept));

        foreach ($kept as $chapter) {
            $this->assertSame($chapter['time'], CwmdurationHelper::format($chapter['seconds']));
        }
    }

    /**
     * Model replies and the chapters kept from them.
     *
     * @return  array<string, array{0: array, 1: int, 2: array}>  The cases, keyed by name
     *
     * @since   10.7.16
     */
    public static function suggestedChapterProvider(): array
    {
        $three = [['seconds' => 0, 'label' => 'Opening'], ['seconds' => 150, 'label' => 'Teaching'], ['seconds' => 600, 'label' => 'Prayer']];
        $kept  = [['0:00', 'Opening'], ['2:30', 'Teaching'], ['10:00', 'Prayer']];

        return [
            'whole seconds'        => [$three, 900, $kept],
            'out of order'         => [array_reverse($three), 900, $kept],
            'seconds as digits'    => [[['seconds' => '0', 'label' => 'Opening'], ['seconds' => '150', 'label' => 'Teaching'], ['seconds' => 600, 'label' => 'Prayer']], 900, $kept],
            'first moved to 0:00'  => [[['seconds' => 45, 'label' => 'Opening'], ['seconds' => 150, 'label' => 'Teaching'], ['seconds' => 600, 'label' => 'Prayer']], 900, $kept],
            'too close dropped'    => [[...$three, ['seconds' => 155, 'label' => 'Too soon']], 900, $kept],
            'past the end dropped' => [[...$three, ['seconds' => 895, 'label' => 'Too late']], 900, $kept],
            'fewer than three'     => [[['seconds' => 0, 'label' => 'Opening'], ['seconds' => 150, 'label' => 'Teaching']], 900, []],
            'too short for three'  => [$three, 600, []],
            'no label or no start' => [[...$three, ['seconds' => 300], ['label' => 'No start'], ['seconds' => 400, 'label' => '  '], ['seconds' => 450, 'label' => ['x']], ['seconds' => -5, 'label' => 'Negative'], 'junk'], 900, $kept],
            'times instead'        => [[['time' => '0:00:00 - 0:18:20 Worship', 'label' => 'Worship'], ['time' => '18:20', 'label' => 'Reading'], ['time' => '1:02:15', 'label' => 'Message']], 8575, [['0:00', 'Worship'], ['18:20', 'Reading'], ['1:02:15', 'Message']]],
            'runaway time dropped' => [[['time' => '0:' . str_repeat('0', 200), 'label' => 'Runaway'], ['seconds' => 150, 'label' => 'Teaching'], ['seconds' => 600, 'label' => 'Prayer']], 900, []],
            'label cleaned'        => [[['seconds' => 0, 'label' => "<b>Opening</b>\n  words"], ['seconds' => 150, 'label' => 'Teaching'], ['seconds' => 600, 'label' => 'Prayer']], 900, [['0:00', 'Opening words'], ['2:30', 'Teaching'], ['10:00', 'Prayer']]],
        ];
    }

    /**
     * Chapters come back only when they were to be suggested: a reply that
     * fills them anyway is emptied, and the skipped flag follows the mode.
     *
     * @return  void
     *
     * @since   10.7.16
     * @throws  \ReflectionException
     */
    public function testChaptersComeBackOnlyWhenTheyWereToBeSuggested(): void
    {
        $shape = static fn (string $mode): array => (new \ReflectionMethod(CwmaiHelper::class, 'shapeResult'))->invoke(
            null,
            ['topics' => [], 'chapters' => [['seconds' => 0, 'label' => 'A'], ['seconds' => 60, 'label' => 'B'], ['seconds' => 120, 'label' => 'C']]],
            $mode,
            600
        );

        foreach (['none', 'existing', 'skipped'] as $mode) {
            $this->assertSame([], $shape($mode)['chapters'], $mode);
        }

        $this->assertSame(['0:00', '1:00', '2:00'], array_column($shape('suggest')['chapters'], 'time'));
        $this->assertTrue($shape('skipped')['chapters_skipped']);
        $this->assertFalse($shape('suggest')['chapters_skipped']);
        $this->assertFalse($shape('none')['chapters_skipped']);
    }

    /**
     * The details sent with the request include the video's length and the
     * site's topics, and the old fallback for an empty request is gone.
     *
     * @return  void
     *
     * @since   10.7.16
     * @throws  \ReflectionException
     */
    public function testTheDetailsListTheVideosLengthAndTheSitesTopics(): void
    {
        $message = (string) (new \ReflectionMethod(CwmaiHelper::class, 'buildUserMessage'))->invoke(
            null,
            ['title' => 'Grace', 'video_duration' => 3723, 'site_topics' => ['Faith', 'Prayer']]
        );

        $this->assertStringContainsString('Video Length: 1:02:03', $message);
        $this->assertStringContainsString("The site's existing topics: Faith, Prayer", $message);
        $this->assertStringNotContainsString('Generate generic church sermon content', $message);
    }

    /**
     * A request has details only when something about the message is filled
     * in. Markup alone, blank text and the generation switches don't count.
     *
     * @return  void
     *
     * @since   10.7.16
     * @throws  \ReflectionException
     */
    public function testARequestNeedsSomethingToWorkFrom(): void
    {
        $this->assertFalse(CwmaiHelper::hasDetails([]));
        $this->assertFalse(CwmaiHelper::hasDetails(['title' => '  ', 'existing_text' => '<p> </p>', 'video_tags' => [], 'generate_text' => true]));
        $this->assertTrue(CwmaiHelper::hasDetails(['scripture' => 'John 3:16']));
        $this->assertTrue(CwmaiHelper::hasDetails(['video_tags' => ['grace']]));
        $this->assertStringContainsString('JBS_CMN_AI_NEEDS_DETAILS', self::methodBody('generateSermonContentUncached'));
    }

    /**
     * Chapters are linked when the video has them and suggested only within a
     * known length. A media file without one is skipped with a notice, and a
     * message without a media file asks for none. A caller that looked the
     * video up itself, without naming the media file, still gets chapters.
     *
     * @return  void
     *
     * @since   10.7.16
     */
    public function testChaptersAreSuggestedOnlyForAKnownLength(): void
    {
        $chapters = [['time' => '0:00', 'label' => 'Opening']];
        $media    = ['media_file_id' => 7];

        $this->assertSame('none', CwmaiHelper::chapterMode($media + ['generate_chapters' => false, 'video_duration' => 600]));
        $this->assertSame('none', CwmaiHelper::chapterMode([]), 'No media file, so no notice about its length');
        $this->assertSame('existing', CwmaiHelper::chapterMode($media + ['video_chapters' => $chapters]));
        $this->assertSame('suggest', CwmaiHelper::chapterMode($media + ['video_duration' => 600]));
        $this->assertSame('skipped', CwmaiHelper::chapterMode($media + ['video_duration' => 0]));
        $this->assertSame('skipped', CwmaiHelper::chapterMode($media));
        $this->assertSame('suggest', CwmaiHelper::chapterMode(['video_duration' => 600]), 'Looked up without the id');
        $this->assertSame('existing', CwmaiHelper::chapterMode(['video_chapters' => $chapters]), 'Looked up without the id');
    }

    /**
     * A message set to one language is written in it.
     *
     * @return  void
     *
     * @since   10.7.16
     */
    public function testAMessagesOwnLanguageIsTheOneToWriteIn(): void
    {
        $this->assertMatchesRegularExpression(
            '/^Write everything in \S.*, the language of this message\.$/',
            CwmaiHelper::languageInstruction('es-ES')
        );
    }

    /**
     * The ministry's tradition, beliefs, other sources and Bible translation
     * each get a section of their own, in that order, after the built-in
     * guidance and before the site's additional instructions and the reply
     * format.
     *
     * @return  void
     *
     * @since   10.7.16
     * @throws  \ReflectionException
     */
    public function testTheMinistrySectionsComeBeforeTheAdditionalInstructions(): void
    {
        $prompt = self::systemPrompt([
            'tradition'    => 'Seventh-day Adventist',
            'beliefs'      => 'The seventh-day Sabbath.',
            'sources'      => 'the 28 Fundamental Beliefs',
            'translation'  => 'King James Version',
            'instructions' => 'Keep paragraphs short.',
        ]);

        $order = [
            'Work only from the details you are given',
            "This ministry's faith tradition is Seventh-day Adventist. Write within it, and never present another tradition's teaching as this ministry's.",
            'Beliefs this ministry holds.',
            'The seventh-day Sabbath.',
            'Writings beyond the Bible this ministry draws on: the 28 Fundamental Beliefs.',
            'Bible translation: King James Version. When you quote a short phrase of scripture, quote it from this translation.',
            'Additional instructions from this site.',
            'Respond ONLY with valid JSON',
        ];
        $last = -1;

        foreach ($order as $text) {
            $at = strpos($prompt, $text);
            $this->assertNotFalse($at, $text);
            $this->assertGreaterThan($last, $at, 'Out of order: ' . $text);
            $last = $at;
        }
    }

    /**
     * Settings left empty add nothing to the prompt.
     *
     * @return  void
     *
     * @since   10.7.16
     * @throws  \ReflectionException
     */
    public function testEmptyMinistrySettingsAddNothing(): void
    {
        $prompt = self::systemPrompt(['tradition' => '  ', 'beliefs' => '', 'sources' => '', 'translation' => '']);

        foreach (['faith tradition', 'Beliefs this ministry holds', 'Writings beyond the Bible', 'Bible translation:'] as $text) {
            $this->assertStringNotContainsString($text, $prompt);
        }
    }

    /**
     * Beliefs shape the AI's own explanations but never license claims about
     * what the teacher said, and other sources may be named, but what they
     * teach is stated only from the details, never from memory.
     *
     * @return  void
     *
     * @since   10.7.16
     * @throws  \ReflectionException
     */
    public function testBeliefsAndSourcesKeepTheNoInventionRule(): void
    {
        $prompt = self::systemPrompt(['beliefs' => 'Grace.', 'sources' => 'A catechism']);

        $this->assertStringContainsString(
            "Keep your own explanations and applications consistent with them, and never contradict them. They don't let "
            . "you attribute anything to the teacher that the details don't contain:\nGrace.",
            $prompt
        );
        $this->assertStringContainsString(
            'You may point readers to them by name. Say what one of them teaches, or quote it, only when the details '
            . 'contain it; never summarize or quote them from memory.',
            $prompt
        );
    }

    /**
     * Each ministry setting is part of the request key, blank keys like unset,
     * and each is capped at its field's length.
     *
     * @return  void
     *
     * @since   10.7.16
     */
    public function testTheMinistrySettingsKeyTheRequestAndAreCapped(): void
    {
        $context = ['title' => 'Grace'];
        $base    = CwmaiHelper::requestKeyFor($context, new Registry([]));

        foreach (['ai_tradition' => 'Baptist', 'ai_beliefs' => 'Grace.', 'ai_sources' => 'A confession'] as $name => $value) {
            $this->assertNotSame($base, CwmaiHelper::requestKeyFor($context, new Registry([$name => $value])), $name);
            $this->assertSame($base, CwmaiHelper::requestKeyFor($context, new Registry([$name => " \n "])), $name . ' blank');
        }

        $profile = CwmaiHelper::ministryProfile(new Registry([
            'ai_tradition' => str_repeat('é', 300),
            'ai_beliefs'   => str_repeat('é', 3000),
            'ai_sources'   => str_repeat('é', 900),
        ]));

        foreach (CwmaiHelper::MINISTRY_MAX as $name => $max) {
            $this->assertSame($max, mb_strlen($profile[$name]), $name);
        }
    }

    /**
     * The suggested traditions come sorted by name, and every one but
     * Non-denominational brings its usual writings.
     *
     * @return  void
     *
     * @since   10.7.16
     */
    public function testTheSuggestedTraditionsAreSortedAndBringTheirWritings(): void
    {
        $traditions = CwmaiHelper::traditions();
        $names      = array_column($traditions, 'name');
        $sorted     = $names;

        usort($sorted, 'strcasecmp');

        $this->assertCount(12, $traditions);
        $this->assertSame($sorted, $names);

        foreach ($traditions as $tradition) {
            $without = \in_array($tradition['name'], ['Non-denominational', 'JBS_ADM_AI_TRADITION_NONDENOM'], true);

            $this->assertSame($without, $tradition['sources'] === '', $tradition['name']);
        }
    }

    /**
     * Every suggested tradition and its writings have an en-GB string, so a
     * mistyped key can't reach the Admin Center as a raw key.
     *
     * @return  void
     *
     * @since   10.7.16
     */
    public function testEveryTraditionKeyHasAnEnglishString(): void
    {
        $strings = parse_ini_file(\dirname(__DIR__, 4) . '/admin/language/en-GB/en-GB.com_proclaim.ini', false, INI_SCANNER_RAW);
        $keys    = (new \ReflectionClassConstant(CwmaiHelper::class, 'TRADITIONS'))->getValue();

        foreach ($keys as $nameKey => $sourcesKey) {
            $this->assertNotEmpty($strings[$nameKey] ?? '', $nameKey);

            if ($sourcesKey !== '') {
                $this->assertNotEmpty($strings[$sourcesKey] ?? '', $sourcesKey);
            }
        }
    }

    /**
     * The tradition field suggests every tradition, escaped, because Joomla's
     * text layout prints its datalist values as given.
     *
     * @return  void
     *
     * @since   10.7.16
     * @throws  \ReflectionException
     */
    public function testTheTraditionFieldSuggestsEveryTraditionEscaped(): void
    {
        $options = (new \ReflectionMethod(AiTraditionField::class, 'getOptions'))->invoke(new AiTraditionField());
        $names   = array_map(
            static fn (array $t): string => htmlspecialchars($t['name'], ENT_QUOTES, 'UTF-8'),
            CwmaiHelper::traditions()
        );

        $this->assertSame($names, array_column($options, 'value'));
        $this->assertSame($names, array_column($options, 'text'));
    }

    /**
     * The system prompt for the given options, with every field requested
     * unless others are given.
     *
     * @param   array  $options  The options buildSystemPrompt() takes.
     * @param   array  $fields   Which fields to generate.
     *
     * @return  string  The prompt
     *
     * @since   10.7.16
     * @throws  \ReflectionException
     */
    private static function systemPrompt(array $options = [], array $fields = ['topics' => true, 'intro' => true, 'text' => true]): string
    {
        return (string) (new \ReflectionMethod(CwmaiHelper::class, 'buildSystemPrompt'))->invoke(null, $fields, $options);
    }

    /**
     * A site that never chose a voice gets the same key as one that chose the
     * default, since both get the same instructions.
     *
     * @return  void
     *
     * @since   10.7.16
     */
    public function testAnUnsetVoiceKeysLikeTheDefault(): void
    {
        $context = ['title' => 'Grace'];

        $this->assertSame(
            CwmaiHelper::requestKeyFor($context, new Registry(['ai_provider' => 'claude'])),
            CwmaiHelper::requestKeyFor($context, new Registry(['ai_provider' => 'claude', 'ai_voice' => 'third_person']))
        );
    }

    /**
     * Text that isn't valid UTF-8 still gives a key of its own, rather than
     * the one key every failed encoding would share.
     *
     * @return  void
     *
     * @since   10.7.16
     */
    public function testInvalidUtf8StillGetsItsOwnKey(): void
    {
        $settings = new Registry(['ai_provider' => 'claude']);

        $this->assertNotSame(
            CwmaiHelper::requestKeyFor(['title' => "Grace \xB1"], $settings),
            CwmaiHelper::requestKeyFor(['title' => "Hope \xB1"], $settings)
        );
    }

    /**
     * A typed key is used for the model list, whatever is stored.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testModelListUsesATypedKey(): void
    {
        $params = new Registry(['ai_provider' => 'claude', 'ai_api_key' => 'STORED']);

        $this->assertSame('TYPED', CwmaiHelper::apiKeyForModelList('openai', ' TYPED ', $params));
    }

    /**
     * Without a typed key, the stored key is used for its own provider.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testModelListFallsBackToTheStoredKey(): void
    {
        $params = new Registry(['ai_provider' => 'gemini', 'ai_api_key' => 'STORED']);

        $this->assertSame('STORED', CwmaiHelper::apiKeyForModelList('gemini', '', $params));

        // ai_provider unset means the form's default, claude.
        $this->assertSame('STORED', CwmaiHelper::apiKeyForModelList('claude', '', new Registry(['ai_api_key' => 'STORED'])));
    }

    /**
     * A key stored for one provider is never sent to another.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testModelListRefusesAProviderMismatch(): void
    {
        $params = new Registry(['ai_provider' => 'claude', 'ai_api_key' => 'STORED']);

        $this->assertSame('', CwmaiHelper::apiKeyForModelList('openai', '', $params));
        $this->assertSame('', CwmaiHelper::apiKeyForModelList('claude', '', new Registry(['ai_provider' => 'claude'])));
    }

    /**
     * fetchAiModelsXHR() chooses its key through the fallback rule.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testModelListControllerUsesTheFallback(): void
    {
        // ⚠️ A source assertion: the task sends headers and closes the app.
        $method = new \ReflectionMethod(\CWM\Component\Proclaim\Administrator\Controller\CwmadminController::class, 'fetchAiModelsXHR');
        $lines  = file($method->getFileName());
        $body   = implode('', \array_slice($lines, $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1));

        $this->assertStringContainsString('CwmaiHelper::apiKeyForModelList(', $body);
    }
}
