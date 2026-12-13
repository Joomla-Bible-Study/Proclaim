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

use CWM\Component\Proclaim\Administrator\Helper\CwmaiHelper;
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
     * @since   __DEPLOY_VERSION__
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
     * @since   __DEPLOY_VERSION__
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
     * @since   __DEPLOY_VERSION__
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
        $this->assertSame($key([]), $key(['ai_api_key' => 'k2']), 'The API key changes who pays, not the answer');
    }

    /**
     * A site that never chose a voice gets the same key as one that chose the
     * default, since both get the same instructions.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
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
     * @since   __DEPLOY_VERSION__
     */
    public function testInvalidUtf8StillGetsItsOwnKey(): void
    {
        $settings = new Registry(['ai_provider' => 'claude']);

        $this->assertNotSame(
            CwmaiHelper::requestKeyFor(['title' => "Grace \xB1"], $settings),
            CwmaiHelper::requestKeyFor(['title' => "Hope \xB1"], $settings)
        );
    }
}
