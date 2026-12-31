<?php

/**
 * Part of Proclaim Package
 *
 * @package    Proclaim.Admin
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 * */

namespace CWM\Component\Proclaim\Administrator\Helper;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;

// phpcs:enable PSR1.Files.SideEffects

use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\LanguageHelper;
use Joomla\CMS\Language\Text;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;
use Joomla\Http\HttpFactory;
use Joomla\Http\Response;
use Joomla\Registry\Registry;

/**
 * AI Content Assistant helper for sermon content generation
 *
 * Supports Claude (Anthropic), Gemini (Google), and ChatGPT (OpenAI) providers.
 *
 * @package  Proclaim.Admin
 * @since    10.1.0
 */
class CwmaiHelper
{
    /**
     * Provider constants
     *
     * @since 10.1.0
     */
    private const string PROVIDER_CLAUDE  = 'claude';
    private const string PROVIDER_GEMINI  = 'gemini';
    private const string PROVIDER_OPENAI  = 'openai';

    /**
     * The Gemini model used when the site picks none: Google's alias for its
     * newest Flash model. A fixed version goes stale; gemini-2.0-flash, the
     * earlier default, dropped out of the model list.
     *
     * @since 10.7.16
     */
    private const string GEMINI_DEFAULT_MODEL = 'gemini-flash-latest';

    /**
     * Cache TTL in seconds (5 minutes)
     *
     * @since 10.1.0
     */
    private const int CACHE_TTL = 300;

    /**
     * Timeout in seconds for the quick outbound calls in this class: the
     * providers' model lists and the video metadata lookups.
     *
     * Bounded because those run inside a request the user is waiting on:
     * without a timeout a slow or hung provider ties up the PHP worker for up
     * to max_execution_time, or longer depending on SAPI and transport.
     * Generation has a longer limit of its own, GENERATION_TIMEOUT.
     *
     * @since 10.5.6
     */
    private const int HTTP_TIMEOUT = 20;

    /**
     * Timeout in seconds for one generation call.
     *
     * A single call writes the topics, the description, the chapters and an
     * 800-1500 word study text, and the provider sends nothing until it has
     * finished, so the request is silent for most of its run. The AI Assist
     * screen tells users the study text may take one to two minutes. AI Assist
     * makes the call after its reply to the browser where the server allows
     * that (see CwmaiJobHelper), so the browser's own requests stay short.
     *
     * @since 10.7.15
     */
    public const int GENERATION_TIMEOUT = 120;

    /**
     * The most characters of a site's additional instructions sent to the
     * model, matching the form field's limit.
     *
     * @since 10.7.16
     */
    public const int INSTRUCTIONS_MAX = 2000;

    /**
     * The most characters of each ministry setting sent to the model, matching
     * the form fields' limits.
     *
     * @var    array<string, int>
     * @since  10.7.16
     */
    public const array MINISTRY_MAX = ['tradition' => 100, 'beliefs' => 2000, 'sources' => 500];

    /**
     * The faith traditions the Admin Center suggests, each with the language
     * key of its usual writings beyond the Bible, '' for none.
     *
     * @var    array<string, string>
     * @since  10.7.16
     */
    private const array TRADITIONS = [
        'JBS_ADM_AI_TRADITION_ANGLICAN'     => 'JBS_ADM_AI_SOURCES_ANGLICAN',
        'JBS_ADM_AI_TRADITION_AOG'          => 'JBS_ADM_AI_SOURCES_AOG',
        'JBS_ADM_AI_TRADITION_BAPTIST'      => 'JBS_ADM_AI_SOURCES_BAPTIST',
        'JBS_ADM_AI_TRADITION_CATHOLIC'     => 'JBS_ADM_AI_SOURCES_CATHOLIC',
        'JBS_ADM_AI_TRADITION_LUTHERAN'     => 'JBS_ADM_AI_SOURCES_LUTHERAN',
        'JBS_ADM_AI_TRADITION_METHODIST'    => 'JBS_ADM_AI_SOURCES_METHODIST',
        'JBS_ADM_AI_TRADITION_NAZARENE'     => 'JBS_ADM_AI_SOURCES_NAZARENE',
        'JBS_ADM_AI_TRADITION_NONDENOM'     => '',
        'JBS_ADM_AI_TRADITION_ORTHODOX'     => 'JBS_ADM_AI_SOURCES_ORTHODOX',
        'JBS_ADM_AI_TRADITION_PRESBYTERIAN' => 'JBS_ADM_AI_SOURCES_PRESBYTERIAN',
        'JBS_ADM_AI_TRADITION_REFORMED'     => 'JBS_ADM_AI_SOURCES_REFORMED',
        'JBS_ADM_AI_TRADITION_SDA'          => 'JBS_ADM_AI_SOURCES_SDA',
    ];

    /**
     * Generate sermon content (topics, description, study text) using AI
     *
     * Results are cached for 5 minutes per unique context to avoid redundant
     * API calls when the user clicks AI Assist multiple times.
     *
     * Context keys for field toggles (all default to true):
     *   generate_topics — include topic generation
     *   generate_intro  — include description generation
     *   generate_text   — include study text generation
     *
     * @param   array  $context  Sermon context: title, scripture, video_title, video_description,
     *                           video_tags, existing_intro, existing_text, existing_topics,
     *                           generate_topics, generate_intro, generate_text, generate_chapters,
     *                           video_chapters, video_duration, media_file_id (0 for none, which
     *                           also keys the request by the file's stored duration) and
     *                           language (the message's language tag, '' or '*' for all)
     *
     * @return  array  Generated content: ['topics' => string[], 'studyintro' => string, 'studytext' => string,
     *                 'chapters' => array, 'chapters_skipped' => bool]
     *
     * @throws  \RuntimeException|\Exception  If API call fails or is not configured
     * @since   10.1.0
     */
    public static function generateSermonContent(array $context): array
    {
        if (empty(Cwmparams::getAdmin()->params->get('ai_api_key', ''))) {
            throw new \RuntimeException(Text::_('JBS_CMN_AI_NO_API_KEY'));
        }

        // Check session cache for recent result with the same context
        $cacheKey = 'cwm_ai_' . self::requestKey($context);
        $session  = Factory::getApplication()->getSession();
        $cached   = $session->get($cacheKey);

        if ($cached !== null) {
            try {
                $cached = json_decode($cached, true, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                $cached = null;
            }

            if (\is_array($cached) && !empty($cached['_ts']) && (time() - $cached['_ts']) < self::CACHE_TTL) {
                unset($cached['_ts']);

                return $cached;
            }
        }

        $result = self::generateSermonContentUncached($context);

        // Cache the result in the session
        $result['_ts'] = time();
        $session->set($cacheKey, json_encode($result));
        unset($result['_ts']);

        return $result;
    }

    /**
     * A key naming one AI Assist request under the site's current settings.
     *
     * The session cache and the background job store both use it, so the same
     * request made twice within a few minutes is answered once, and a request
     * made after one of the settings that shape the answer changed is answered
     * afresh.
     *
     * @param   array  $context  Sermon context, as passed to generateSermonContent()
     *
     * @return  string  A 32-character hex key
     *
     * @since   10.7.15
     */
    public static function requestKey(array $context): string
    {
        // The background job's key is made before the video is looked up, so the
        // stored duration, which decides whether chapters can be suggested, goes in.
        $mediaFileId = (int) ($context['media_file_id'] ?? 0);

        if ($mediaFileId > 0) {
            $context['stored_duration'] = self::storedDuration($mediaFileId);
        }

        // Without a version of its own, the message is written to the site's default translation.
        if (trim((string) ($context['bible_version'] ?? '')) === '') {
            $context['default_version'] = CwmbibleVersionHelper::getDefaultVersion();
        }

        return self::requestKeyFor($context, Cwmparams::getAdmin()->params);
    }

    /**
     * The request key for a context under the given admin settings.
     *
     * It covers the provider and the model, which decide who answers, and the
     * voice, length and additional instructions, which change the
     * instructions. The API key is left out: it decides who pays, not what
     * comes back.
     *
     * @param   array     $context  Sermon context, as passed to generateSermonContent()
     * @param   Registry  $params   The admin settings.
     *
     * @return  string  A 32-character hex key
     *
     * @since   10.7.16
     */
    public static function requestKeyFor(array $context, Registry $params): string
    {
        $parts = [
            $context,
            $params->get('ai_provider', self::PROVIDER_CLAUDE),
            $params->get('ai_model', ''),
            $params->get('ai_voice', 'third_person'),
            $params->get('ai_length', 'standard'),
            self::additionalInstructions($params),
            self::ministryProfile($params),
        ];

        // A key must always come out: invalid UTF-8 is replaced rather than
        // failing, which would give every failing request the same key.
        return md5((string) json_encode($parts, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR));
    }

    /**
     * Generate sermon content without touching the session.
     *
     * AI Assist's background job calls this after its reply to the browser has
     * gone. By then the session is closed, and Joomla's session restarts itself
     * on any read or write, which fails once the reply's headers are out. The
     * job store keeps the result instead.
     *
     * @param   array  $context  Sermon context, as for generateSermonContent()
     *
     * @return  array  Generated content: ['topics' => string[], 'studyintro' => string, 'studytext' => string,
     *                 'chapters' => array, 'chapters_skipped' => bool]; chapters_skipped is true when chapters
     *                 were wanted but the video's length wasn't known
     *
     * @since   10.7.15
     * @throws  \RuntimeException|\Exception  If the API call fails, AI Assist is not configured, or there are no details to work from
     */
    public static function generateSermonContentUncached(array $context): array
    {
        $params   = Cwmparams::getAdmin()->params;
        $provider = $params->get('ai_provider', self::PROVIDER_CLAUDE);
        $apiKey   = $params->get('ai_api_key', '');
        $model    = $params->get('ai_model', '');

        if (empty($apiKey)) {
            throw new \RuntimeException(Text::_('JBS_CMN_AI_NO_API_KEY'));
        }

        // With nothing to work from, a model could only invent a sermon.
        if (!self::hasDetails($context)) {
            throw new \RuntimeException(Text::_('JBS_CMN_AI_NEEDS_DETAILS'));
        }

        // Determine which fields to generate
        $fields = [
            'topics' => !empty($context['generate_topics'] ?? true),
            'intro'  => !empty($context['generate_intro'] ?? true),
            'text'   => !empty($context['generate_text'] ?? true),
        ];

        $chapterMode     = self::chapterMode($context);
        $hasChapters     = $chapterMode === 'existing';
        $suggestChapters = $chapterMode === 'suggest';
        $duration        = max(0, (int) ($context['video_duration'] ?? 0));

        if ($fields['topics']) {
            $context['site_topics'] = CwmtopicSuggestionHelper::siteTopicNames();
        }

        $systemPrompt = self::buildSystemPrompt($fields, [
            'has_chapters'     => $hasChapters,
            'suggest_chapters' => $suggestChapters,
            'duration'         => $duration,
            'voice'            => $params->get('ai_voice', 'third_person'),
            'teacher'          => $context['teacher_name'] ?? '',
            'length'           => $params->get('ai_length', 'standard'),
            'language'         => self::languageInstruction((string) ($context['language'] ?? '')),
            'instructions'     => self::additionalInstructions($params),
            'translation'      => self::translationName((string) ($context['bible_version'] ?? '')),
        ] + self::ministryProfile($params));
        $userMessage = self::buildUserMessage($context);

        $result = match ($provider) {
            self::PROVIDER_GEMINI => self::callGemini($apiKey, $model ?: self::GEMINI_DEFAULT_MODEL, $systemPrompt, $userMessage),
            self::PROVIDER_OPENAI => self::callOpenAI($apiKey, $model ?: 'gpt-4o-mini', $systemPrompt, $userMessage),
            default               => self::callClaude($apiKey, $model ?: 'claude-haiku-4-5-20251001', $systemPrompt, $userMessage),
        };

        return self::shapeResult($result, $chapterMode, $duration);
    }

    /**
     * The reply as AI Assist hands it back: chapters only when they were to be
     * suggested and follow YouTube's rules, and whether they were skipped
     * because the video's length isn't known.
     *
     * @param   array   $result       The parsed reply.
     * @param   string  $chapterMode  The request's mode, from chapterMode().
     * @param   int     $duration     The video's length in seconds, 0 when unknown.
     *
     * @return  array  The reply, with chapters and chapters_skipped set
     *
     * @since   10.7.16
     */
    private static function shapeResult(array $result, string $chapterMode, int $duration): array
    {
        $result['chapters'] = $chapterMode === 'suggest'
            ? self::suggestedChapters((array) ($result['chapters'] ?? []), $duration)
            : [];
        $result['chapters_skipped'] = $chapterMode === 'skipped';

        return $result;
    }

    /**
     * The model's suggested chapters, kept only when they follow YouTube's rules
     * within the video's length: at least three, the first at 0:00, each at
     * least 10 seconds after the one before, and the last at least 10 seconds
     * before the end. A chapter without a label or a start is dropped, and the
     * earliest is moved to 0:00.
     *
     * @param   array  $chapters  The chapters in the model's reply.
     * @param   int    $duration  The video's length in seconds.
     *
     * @return  array  Array of ['time' => '2:30', 'seconds' => 150, 'label' => 'Main Point'], or [] when
     *                 fewer than three follow the rules
     *
     * @since   10.7.16
     */
    public static function suggestedChapters(array $chapters, int $duration): array
    {
        $starts = [];

        foreach ($chapters as $chapter) {
            if (!\is_array($chapter) || !\is_string($chapter['label'] ?? null)) {
                continue;
            }

            $label   = trim(preg_replace('/\s+/u', ' ', CwmproclaimHelper::stripMarkup($chapter['label'])) ?? '');
            $seconds = self::chapterStart($chapter);

            if ($label !== '' && $seconds !== null && $seconds <= $duration - 10) {
                $starts[] = ['seconds' => $seconds, 'label' => $label];
            }
        }

        usort($starts, static fn (array $a, array $b): int => $a['seconds'] <=> $b['seconds']);

        $kept = [];

        foreach ($starts as $chapter) {
            if ($kept === []) {
                $chapter['seconds'] = 0;
            } elseif ($chapter['seconds'] - $kept[\count($kept) - 1]['seconds'] < 10) {
                continue;
            }

            $kept[] = $chapter;
        }

        if (\count($kept) < 3) {
            return [];
        }

        return array_map(
            static fn (array $chapter): array => ['time' => CwmdurationHelper::format($chapter['seconds'])] + $chapter,
            $kept
        );
    }

    /**
     * A suggested chapter's start in seconds, from its whole seconds or from a
     * time such as 2:30 or 1:02:03 at the start of its time.
     *
     * @param   array  $chapter  One chapter from the model's reply.
     *
     * @return  ?int  The start, or null when the chapter has none
     *
     * @since   10.7.16
     */
    private static function chapterStart(array $chapter): ?int
    {
        $seconds = $chapter['seconds'] ?? null;

        if (\is_int($seconds)) {
            return $seconds >= 0 ? $seconds : null;
        }

        if (\is_string($seconds) && ctype_digit($seconds)) {
            return (int) $seconds;
        }

        $time = $chapter['time'] ?? null;

        if (\is_string($time) && preg_match('/^\s*(?:(\d{1,2}):)?(\d{1,2}):(\d{2})\b/', $time, $match)) {
            return (int) $match[1] * 3600 + (int) $match[2] * 60 + (int) $match[3];
        }

        return null;
    }

    /**
     * What AI Assist does about chapters for a request: 'none' when they
     * aren't wanted, 'existing' when the video has some to link to, 'suggest'
     * when it can place new ones within the video's known length, 'skipped'
     * when the message's media file has no known length, and 'none' when there
     * is no media file either.
     *
     * @param   array  $context  Sermon context, as for generateSermonContent()
     *
     * @return  string  One of none, existing, suggest or skipped
     *
     * @since   10.7.16
     */
    public static function chapterMode(array $context): string
    {
        if (empty($context['generate_chapters'] ?? true)) {
            return 'none';
        }

        if (!empty($context['video_chapters'])) {
            return 'existing';
        }

        if ((int) ($context['video_duration'] ?? 0) > 0) {
            return 'suggest';
        }

        return empty($context['media_file_id']) ? 'none' : 'skipped';
    }

    /**
     * Whether a request carries anything to write from: a title, scripture,
     * the video's details, or the message's current text or topics.
     *
     * @param   array  $context  Sermon context, as for generateSermonContent()
     *
     * @return  bool  True when there is something to work from
     *
     * @since   10.7.16
     */
    public static function hasDetails(array $context): bool
    {
        $keys = ['title', 'scripture', 'video_title', 'video_description', 'video_tags', 'existing_intro', 'existing_text', 'existing_topics', 'video_chapters'];

        foreach ($keys as $key) {
            $value = $context[$key] ?? '';

            if (\is_array($value) ? $value !== [] : trim(CwmproclaimHelper::stripMarkup((string) $value)) !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * The site's additional instructions for AI Assist, trimmed and capped at
     * the length the form allows.
     *
     * @param   Registry  $params  The admin settings.
     *
     * @return  string  The instructions, or '' for none
     *
     * @since   10.7.16
     */
    public static function additionalInstructions(Registry $params): string
    {
        return mb_substr(trim((string) $params->get('ai_instructions', '')), 0, self::INSTRUCTIONS_MAX);
    }

    /**
     * The site's faith tradition, the beliefs it keeps to and the other
     * sources it draws on, each trimmed and capped at its field's length.
     *
     * @param   Registry  $params  The admin settings.
     *
     * @return  array{tradition: string, beliefs: string, sources: string}  '' for any left empty
     *
     * @since   10.7.16
     */
    public static function ministryProfile(Registry $params): array
    {
        $profile = [];

        foreach (self::MINISTRY_MAX as $name => $max) {
            $profile[$name] = mb_substr(trim((string) $params->get('ai_' . $name, '')), 0, $max);
        }

        return $profile;
    }

    /**
     * The faith traditions to suggest for the Faith tradition setting, in the
     * current language and sorted by name, each with its usual writings
     * beyond the Bible.
     *
     * @return  array<int, array{name: string, sources: string}>  sources is '' for a tradition without any
     *
     * @since   10.7.16
     */
    public static function traditions(): array
    {
        $traditions = [];

        foreach (self::TRADITIONS as $nameKey => $sourcesKey) {
            $traditions[] = ['name' => Text::_($nameKey), 'sources' => $sourcesKey !== '' ? Text::_($sourcesKey) : ''];
        }

        usort($traditions, static fn (array $a, array $b): int => strcasecmp($a['name'], $b['name']));

        return $traditions;
    }

    /**
     * The full name of the translation AI Assist writes to: the message's own
     * Bible version, or the site's default translation when it has none.
     *
     * @param   string  $version  The message's Bible version code, '' for none.
     *
     * @return  string  The name, such as King James Version
     *
     * @since   10.7.16
     */
    public static function translationName(string $version): string
    {
        $version = trim($version);

        return CwmbibleVersionHelper::versionName($version !== '' ? $version : CwmbibleVersionHelper::getDefaultVersion());
    }

    /**
     * The sentence telling the model which language to write in.
     *
     * A message set to one language is written in it. One set to all
     * languages is written in the language of its details, falling back to
     * the site's default. Only the language is named, not the region, so an
     * English site isn't steered to one country's spelling.
     *
     * @param   string  $tag  The message's language, such as es-ES, or '' or '*' for all.
     *
     * @return  string  The instruction
     *
     * @since   10.7.16
     */
    public static function languageInstruction(string $tag): string
    {
        $named = static function (string $languageTag): string {
            $name = (string) (LanguageHelper::getMetadata($languageTag)['name'] ?? '');
            $name = trim((string) preg_replace('/\s*\(.*\)\s*$/', '', $name));

            return $name !== '' ? $name : $languageTag;
        };

        $tag = trim($tag);

        if ($tag !== '' && $tag !== '*') {
            return 'Write everything in ' . $named($tag) . ', the language of this message.';
        }

        $site = (string) ComponentHelper::getParams('com_languages')->get('site', 'en-GB');

        return 'Write in the language the details are written in; if that is unclear, use ' . $named($site) . '.';
    }

    /**
     * The duration stored on a media file, in seconds.
     *
     * @param   int  $mediaFileId  The media file record ID
     *
     * @return  int  The duration, 0 when none is stored or the file doesn't exist
     *
     * @since   10.7.16
     */
    public static function storedDuration(int $mediaFileId): int
    {
        if ($mediaFileId <= 0) {
            return 0;
        }

        $db    = Factory::getContainer()->get(DatabaseInterface::class);
        $query = $db->createQuery()
            ->select($db->quoteName('params'))
            ->from($db->quoteName('#__bsms_mediafiles'))
            ->where($db->quoteName('id') . ' = :id')
            ->bind(':id', $mediaFileId, ParameterType::INTEGER);

        return CwmdurationHelper::seconds(new Registry((string) $db->setQuery($query)->loadResult()));
    }

    /**
     * Retrieve video context/metadata from a media file's platform
     *
     * Loads the media file record, determines the platform, and fetches
     * video title, description, and tags where available. The video's length
     * comes from the platform when it gives one, else from the duration
     * stored on the media file.
     *
     * @param   int  $mediaFileId  The media file record ID
     *
     * @return  array  Normalized: ['video_title' => string, 'video_description' => string, 'video_tags' => string[],
     *                 'video_chapters' => array, 'video_duration' => int seconds, 0 when unknown]
     *
     * @since   10.1.0
     */
    public static function getVideoContext(int $mediaFileId): array
    {
        $empty = ['video_title' => '', 'video_description' => '', 'video_tags' => [], 'video_chapters' => []];

        if ($mediaFileId <= 0) {
            return $empty;
        }

        $db    = Factory::getContainer()->get(DatabaseInterface::class);
        $query = $db->createQuery();

        $query->select($db->quoteName(['m.params', 'm.server_id', 's.type']))
            ->from($db->quoteName('#__bsms_mediafiles', 'm'))
            ->join('LEFT', $db->quoteName('#__bsms_servers', 's') . ' ON ' . $db->quoteName('s.id') . ' = ' . $db->quoteName('m.server_id'))
            ->where($db->quoteName('m.id') . ' = ' . (int) $mediaFileId);

        $db->setQuery($query);
        $row = $db->loadObject();

        if (!$row) {
            return $empty;
        }

        $params     = new Registry($row->params);
        $serverType = strtolower(trim($row->type ?? ''));
        $filename   = $params->get('filename', '');

        if (empty($filename)) {
            return $empty;
        }

        try {
            $video = match ($serverType) {
                'youtube' => self::fetchYouTubeMetadata($filename, (int) $row->server_id),
                'vimeo'   => self::fetchVimeoMetadata($filename),
                default   => $empty,
            };
        } catch (\Exception $e) {
            // Logged because the caller (syncFromYouTube()) reports a generic
            // "no metadata found" message either way, so a transient network
            // or API failure is otherwise indistinguishable from a video that
            // genuinely has no metadata, with no diagnostic trail.
            CwmDebug::error('getVideoContext failed for media file ' . $mediaFileId, $e, 'ai');

            $video = $empty;
        }

        $video['video_duration'] = (int) ($video['video_duration'] ?? 0) ?: CwmdurationHelper::seconds($params);

        return $video;
    }

    /**
     * Check if AI assistant is configured and available
     *
     * @return  bool
     *
     * @since   10.1.0
     */
    public static function isConfigured(): bool
    {
        $params = Cwmparams::getAdmin()->params;

        if ($params->get('ai_api_key', '')) {
            return true;
        }

        return false;
    }

    /**
     * The API key to list a provider's models with.
     *
     * A typed key is used as is. Without one, the stored key is used, but only
     * for the provider it was stored with: a key saved for one provider is
     * never sent to another.
     *
     * @param   string    $provider   The provider the request names.
     * @param   string    $typedKey   The key typed into the form, or ''.
     * @param   Registry  $params     The stored component params.
     *
     * @return  string  The key to use, or '' when there is none.
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function apiKeyForModelList(string $provider, string $typedKey, Registry $params): string
    {
        $typedKey = trim($typedKey);

        if ($typedKey !== '') {
            return $typedKey;
        }

        if ($provider !== (string) $params->get('ai_provider', 'claude')) {
            return '';
        }

        return trim((string) $params->get('ai_api_key', ''));
    }

    /**
     * Fetch available models from the selected AI provider
     *
     * Queries the provider's models API and returns a filtered list suitable
     * for sermon content generation (text models only, no embedding/image models).
     *
     * @param   string  $provider  Provider identifier: 'claude', 'openai', or 'gemini'
     * @param   string  $apiKey    API key for the provider
     *
     * @return  array  Array of ['id' => string, 'name' => string] sorted by name
     *
     * @throws  \RuntimeException  If API call fails
     * @since   10.1.0
     */
    public static function fetchAvailableModels(string $provider, string $apiKey): array
    {
        if (empty($apiKey)) {
            throw new \RuntimeException(Text::_('JBS_CMN_AI_NO_API_KEY'));
        }

        return match ($provider) {
            self::PROVIDER_GEMINI => self::fetchGeminiModels($apiKey),
            self::PROVIDER_OPENAI => self::fetchOpenAIModels($apiKey),
            default               => self::fetchClaudeModels($apiKey),
        };
    }

    /**
     * Fetch available models from the Anthropic API
     *
     * @param   string  $apiKey  API key
     *
     * @return  array  Models list
     *
     * @throws  \RuntimeException|\JsonException
     * @since   10.1.0
     */
    private static function fetchClaudeModels(string $apiKey): array
    {
        $factory  = new HttpFactory();
        $http     = $factory->getHttp();
        $headers  = [
            'x-api-key'         => $apiKey,
            'anthropic-version' => '2023-06-01',
        ];

        $response = $http->get('https://api.anthropic.com/v1/models?limit=100', $headers, self::HTTP_TIMEOUT);

        if ($response->getStatusCode() !== 200) {
            throw new \RuntimeException(
                Text::sprintf('JBS_ADM_AI_FETCH_ERROR', 'Claude', $response->getStatusCode())
            );
        }

        $data   = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        $models = [];

        foreach ($data['data'] ?? [] as $model) {
            $id = $model['id'] ?? '';

            // Skip embedding and legacy models
            if (empty($id) || str_contains($id, 'embed')) {
                continue;
            }

            $models[] = [
                'id'   => $id,
                'name' => $model['display_name'] ?? $id,
            ];
        }

        usort($models, fn ($a, $b) => strcmp($a['name'], $b['name']));

        return $models;
    }

    /**
     * Fetch available models from the OpenAI API
     *
     * @param   string  $apiKey  API key
     *
     * @return  array  Models list
     *
     * @throws  \RuntimeException|\JsonException
     * @since   10.1.0
     */
    private static function fetchOpenAIModels(string $apiKey): array
    {
        $factory  = new HttpFactory();
        $http     = $factory->getHttp();
        $headers  = [
            'Authorization' => 'Bearer ' . $apiKey,
        ];

        $response = $http->get('https://api.openai.com/v1/models', $headers, self::HTTP_TIMEOUT);

        if ($response->getStatusCode() !== 200) {
            throw new \RuntimeException(
                Text::sprintf('JBS_ADM_AI_FETCH_ERROR', 'OpenAI', $response->getStatusCode())
            );
        }

        $data   = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        $models = [];

        foreach ($data['data'] ?? [] as $model) {
            $id = $model['id'] ?? '';

            // Only include GPT chat models (skip embeddings, whisper, dall-e, tts, etc.)
            if (empty($id)
                || str_contains($id, 'embed')
                || str_contains($id, 'whisper')
                || str_contains($id, 'dall-e')
                || str_contains($id, 'tts')
                || str_contains($id, 'davinci')
                || str_contains($id, 'babbage')
                || str_contains($id, 'moderation')
                || str_contains($id, 'realtime')
            ) {
                continue;
            }

            // Only include gpt and o-series models
            if (!str_starts_with($id, 'gpt-') && !str_starts_with($id, 'o1') && !str_starts_with($id, 'o3') && !str_starts_with($id, 'o4')) {
                continue;
            }

            $models[] = [
                'id'   => $id,
                'name' => $id,
            ];
        }

        usort($models, fn ($a, $b) => strcmp($a['name'], $b['name']));

        return $models;
    }

    /**
     * Fetch available models from the Google Gemini API
     *
     * @param   string  $apiKey  API key
     *
     * @return  array  Models list
     *
     * @throws  \RuntimeException|\JsonException
     * @since   10.1.0
     */
    private static function fetchGeminiModels(string $apiKey): array
    {
        $factory  = new HttpFactory();
        $http     = $factory->getHttp();

        // The API key travels in a header, not the URL query string -- a
        // URL-embedded key leaks into transport-failure exception messages
        // (Joomla's Stream transport builds those from the failing URL) and
        // gets echoed straight back to the browser by both AJAX callers on
        // error, plus into the debug log whenever JBSMDEBUG is on.
        //
        // The list is paged, 50 models by default, which left newer models
        // off the dropdown. 1000 is the most one page can hold.
        $response = $http->get(
            'https://generativelanguage.googleapis.com/v1beta/models?pageSize=1000',
            ['x-goog-api-key' => $apiKey],
            self::HTTP_TIMEOUT
        );

        if ($response->getStatusCode() !== 200) {
            throw new \RuntimeException(
                Text::sprintf('JBS_ADM_AI_FETCH_ERROR', 'Gemini', $response->getStatusCode())
            );
        }

        $data   = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        $models = [];

        foreach ($data['models'] ?? [] as $model) {
            $name = $model['name'] ?? '';

            // Only include generateContent-capable models
            $methods = $model['supportedGenerationMethods'] ?? [];

            if (empty($name) || !\in_array('generateContent', $methods, true)) {
                continue;
            }

            // Strip "models/" prefix for the ID
            $id          = str_replace('models/', '', $name);
            $displayName = $model['displayName'] ?? $id;

            $models[] = [
                'id'   => $id,
                'name' => $displayName,
            ];
        }

        usort($models, fn ($a, $b) => strcmp($a['name'], $b['name']));

        return $models;
    }

    /**
     * Build the system prompt for sermon content generation.
     *
     * The built-in guidance comes first, then any additional instructions the
     * site added, and last the JSON reply format, which nothing before it can
     * change.
     *
     * @param   array  $fields   Which fields to generate: ['topics' => bool, 'intro' => bool, 'text' => bool]
     * @param   array  $options  has_chapters and suggest_chapters (bool), duration (seconds, 0 when unknown),
     *                           voice, teacher, length ('standard' or 'short'), language (an instruction
     *                           sentence), tradition, beliefs and sources (the ministry's), translation
     *                           (the Bible translation's name) and instructions (the site's additional
     *                           instructions)
     *
     * @return  string
     *
     * @since   10.1.0
     */
    private static function buildSystemPrompt(
        array $fields = ['topics' => true, 'intro' => true, 'text' => true],
        array $options = []
    ): string {
        $hasChapters      = !empty($options['has_chapters']);
        $suggestChapters  = !empty($options['suggest_chapters']);
        $duration         = (int) ($options['duration'] ?? 0);
        $voice            = (string) ($options['voice'] ?? 'third_person');
        $teacherName      = (string) ($options['teacher'] ?? '');
        $short            = ($options['length'] ?? 'standard') === 'short';
        $language         = trim((string) ($options['language'] ?? ''));
        $siteInstructions = trim((string) ($options['instructions'] ?? ''));
        $tradition        = trim((string) ($options['tradition'] ?? ''));
        $beliefs          = trim((string) ($options['beliefs'] ?? ''));
        $sources          = trim((string) ($options['sources'] ?? ''));
        $translation      = trim((string) ($options['translation'] ?? ''));

        $instructions = [];
        $jsonKeys     = [];

        $voiceGuide = match ($voice) {
            'first_person' => 'Write from the teacher\'s perspective in first person'
                . ($teacherName ? ' (as ' . $teacherName . ')' : '')
                . '. Use "I", "we", and "us". Sound warm, personal, and pastoral — '
                . 'as if the teacher is describing their own message to a friend.',
            'conversational' => 'Write in a warm, conversational tone that speaks directly to the listener. '
                . 'Use "you" and "we". Ask engaging questions. Sound like a trusted friend '
                . 'inviting someone to listen, not a catalog description.',
            'summary' => 'Write in a concise, factual style with no narrative voice. '
                . 'Focus on the scripture references, key themes, and practical takeaways. '
                . 'Keep sentences short and informative.',
            default => 'Write in third person.'
                . ($teacherName ? ' Refer to the teacher as ' . $teacherName . '.' : ''),
        };

        $instructions[] = 'You are a ministry content assistant helping organize sermon and Bible study records. '
            . 'Your task is to analyze sermon information and generate the requested content. '
            . $voiceGuide;

        $instructions[] = 'Work only from the details you are given. Do not attribute points, stories, illustrations '
            . 'or quotations to the teacher unless the details contain them, and do not invent facts about the church, '
            . 'the teacher or the occasion. When the details are thin, write a shorter study of the scripture and the '
            . 'title rather than a recap of a sermon you have not heard.'
            . ($language !== '' ? ' ' . $language : '');

        $index = 1;

        if (!empty($fields['topics'])) {
            $instructions[] = $index . '. **Topics** (5-10 relevant topic tags) — short single words or two-word phrases '
                . 'that categorize the sermon. Examples: "Faith", "Prayer", "Holy Spirit", "Spiritual Growth", '
                . '"Forgiveness". Use title case. When the details list the site\'s existing topics, use those whenever '
                . 'one fits, spelled exactly as listed, and add a new topic only when none fits.';
            $jsonKeys[] = '"topics":["Topic1","Topic2"]';
            $index++;
        }

        if (!empty($fields['intro'])) {
            $instructions[] = $index . '. **Study Introduction** (studyintro) — a compelling 2-3 sentence summary suitable '
                . 'for display in sermon listings and search results. Do not use markdown formatting.';
            $jsonKeys[] = '"studyintro":"Brief summary..."';
            $index++;
        }

        if (!empty($fields['text'])) {
            $textInstruction = $index . '. **Study Text** (studytext) — a writeup of the message for someone who '
                . 'missed it. This is the primary content piece — aim for '
                . ($short ? '3-5 paragraphs (300-600 words)' : '6-10 paragraphs (800-1500 words)')
                . '. Structure it around what the details support:'
                . "\n   - Opening context and why this scripture matters today"
                . "\n   - The points the details show the message made, with supporting scripture"
                . "\n   - Practical application — what should the listener do differently?"
                . "\n   - A closing challenge or call to action"
                . "\n   Describe only the illustrations, stories or examples the details mention. "
                . 'Format with clean HTML for comfortable reading. Allowed tags: '
                . '<p>, <strong>, <em>, <blockquote>, '
                . '<h3> (for section headings within the text), <ul>/<ol>/<li> (for lists of points), '
                . 'and <br>. Do not use markdown, <h1>, <h2>, or inline styles. '
                . 'IMPORTANT: When referencing Bible verses, wrap them with the scripture plugin tag '
                . 'so they become interactive tooltip links. Use the format: '
                . '{scripture display="tooltip"}Book Chapter:Verse{/scripture}. '
                . 'Examples: {scripture display="tooltip"}John 3:16{/scripture}, '
                . '{scripture display="tooltip"}Ephesians 4:14-16{/scripture}. '
                . 'Do NOT use plain text or HTML links for scripture references. '
                . 'Point to passages with the tag rather than quoting them, and quote no more than a short phrase: '
                . 'Bible translations limit how much of their text may be reproduced.';

            if ($hasChapters) {
                $textInstruction .= ' When referencing video chapters, embed clickable timestamp links using this format: '
                    . '<a href="#" class="cwm-timestamp" data-seconds="SECONDS">TIME</a> where SECONDS is the total '
                    . 'seconds and TIME is the display format (e.g. 2:30). Weave these naturally into the study text.';
            }

            $instructions[] = $textInstruction;
            $jsonKeys[]     = '"studytext":"<p>Detailed description...</p>"';
            $index++;
        }

        if ($suggestChapters) {
            $instructions[] = $index . '. **Suggested Chapters** (chapters) — The video is '
                . CwmdurationHelper::format($duration) . ' (' . $duration . ' seconds) long. Suggest 3-8 chapters that '
                . 'divide it into meaningful sections, as YouTube requires: the first starts at 0 seconds, each later one '
                . 'starts at least 10 seconds after the one before, and the last starts at least 10 seconds before the end. '
                . 'Without a transcript the start times are estimates, so spread them sensibly over the length. Return '
                . 'each chapter as an object with "seconds" (its start, in whole seconds from the beginning of the video) '
                . 'and "label" (a short chapter title).';
            $jsonKeys[] = '"chapters":[{"seconds":0,"label":"Introduction"},{"seconds":150,"label":"Main Point"}]';
        }

        // Instruct AI to return empty values for fields not requested
        if (empty($fields['topics'])) {
            $jsonKeys[] = '"topics":[]';
        }

        if (empty($fields['intro'])) {
            $jsonKeys[] = '"studyintro":""';
        }

        if (empty($fields['text'])) {
            $jsonKeys[] = '"studytext":""';
        }

        if (!$suggestChapters) {
            $jsonKeys[] = '"chapters":[]';
        }

        if ($tradition !== '') {
            $instructions[] = 'This ministry\'s faith tradition is ' . $tradition . '. Write within it, and never present '
                . 'another tradition\'s teaching as this ministry\'s.';
        }

        if ($beliefs !== '') {
            $instructions[] = 'Beliefs this ministry holds. Keep your own explanations and applications consistent with '
                . 'them, and never contradict them. They don\'t let you attribute anything to the teacher that the '
                . "details don't contain:\n" . $beliefs;
        }

        if ($sources !== '') {
            $instructions[] = 'Writings beyond the Bible this ministry draws on: ' . $sources . '. You may point readers '
                . 'to them by name. Say what one of them teaches, or quote it, only when the details contain it; never '
                . 'summarize or quote them from memory.';
        }

        if ($translation !== '') {
            $instructions[] = 'Bible translation: ' . $translation . '. When you quote a short phrase of scripture, quote '
                . 'it from this translation.';
        }

        if ($siteInstructions !== '') {
            $instructions[] = 'Additional instructions from this site. Follow them, except where they conflict with the '
                . "reply format below:\n" . $siteInstructions;
        }

        $instructions[] = '';
        $instructions[] = 'Respond ONLY with valid JSON in this exact format:';
        $instructions[] = '{' . implode(',', $jsonKeys) . '}';

        return implode("\n\n", $instructions);
    }

    /**
     * Build the user message from sermon context
     *
     * @param   array  $context  Sermon context data
     *
     * @return  string
     *
     * @since   10.1.0
     */
    private static function buildUserMessage(array $context): string
    {
        $parts = [];

        if (!empty($context['title'])) {
            $parts[] = 'Sermon Title: ' . $context['title'];
        }

        if (!empty($context['scripture'])) {
            $parts[] = 'Scripture: ' . $context['scripture'];
        }

        if (!empty($context['video_title'])) {
            $parts[] = 'Video Title: ' . $context['video_title'];
        }

        if (!empty($context['video_description'])) {
            $parts[] = 'Video Description: ' . $context['video_description'];
        }

        if (!empty($context['video_tags'])) {
            $tags    = \is_array($context['video_tags']) ? implode(', ', $context['video_tags']) : $context['video_tags'];
            $parts[] = 'Video Tags: ' . $tags;
        }

        if (!empty($context['existing_intro'])) {
            $parts[] = 'Current Description: ' . strip_tags($context['existing_intro']);
        }

        if (!empty($context['existing_text'])) {
            $parts[] = 'Current Study Text: ' . strip_tags($context['existing_text']);
        }

        if (!empty($context['existing_topics'])) {
            $topics  = \is_array($context['existing_topics']) ? implode(', ', $context['existing_topics']) : $context['existing_topics'];
            $parts[] = 'Current Topics: ' . $topics;
        }

        if (!empty($context['video_chapters'])) {
            $chapterLines = [];

            foreach ($context['video_chapters'] as $ch) {
                $chapterLines[] = $ch['time'] . ' ' . $ch['label'];
            }

            $parts[] = "Video Chapters:\n" . implode("\n", $chapterLines);
        }

        if ((int) ($context['video_duration'] ?? 0) > 0) {
            $parts[] = 'Video Length: ' . CwmdurationHelper::format((int) $context['video_duration']);
        }

        if (!empty($context['site_topics'])) {
            $parts[] = "The site's existing topics: " . implode(', ', (array) $context['site_topics']);
        }

        return implode("\n", $parts);
    }

    /**
     * POST a JSON payload to an AI provider endpoint with debug instrumentation.
     *
     * Centralises the HTTP client creation for the provider calls and records
     * the request (method, URL, status, elapsed) via CwmDebug when JBSMDEBUG is
     * on. Transport-level failures are logged via CwmDebug::error (which always
     * writes) before being re-thrown, and a request that ran out of time is
     * re-thrown with a message the user can act on.
     *
     * @param   string  $provider  Provider label for debug output (claude/gemini/openai)
     * @param   string  $url       Endpoint URL
     * @param   string  $payload   JSON request body
     * @param   array   $headers   Request headers
     *
     * @return  Response  The HTTP response (status is left for the caller to check)
     *
     * @throws  \Exception  If the request itself fails (connection, TLS, …)
     * @since   10.3.3
     */
    private static function postJson(string $provider, string $url, string $payload, array $headers): Response
    {
        $http    = (new HttpFactory())->getHttp();
        $label   = 'ai.' . $provider;
        $startNs = hrtime(true);

        try {
            $response = $http->post($url, $payload, $headers, self::GENERATION_TIMEOUT);
        } catch (\Exception $e) {
            CwmDebug::error($provider . ' API request failed', $e, 'ai');

            if (self::isTimeout((hrtime(true) - $startNs) / 1_000_000_000, self::GENERATION_TIMEOUT)) {
                throw new \RuntimeException(Text::sprintf('JBS_CMN_AI_TIMEOUT', self::GENERATION_TIMEOUT), 0, $e);
            }

            throw $e;
        }

        CwmDebug::logApi($label, 'POST', $url, $response->getStatusCode(), (hrtime(true) - $startNs) / 1_000_000);

        return $response;
    }

    /**
     * Whether a failed request ran out of time rather than failing outright.
     *
     * Joomla's curl transport reports a timeout as a plain RuntimeException
     * carrying curl's English message and no error code, so how long the
     * request ran is the dependable signal. A second of slack covers timer
     * granularity.
     *
     * @param   float  $elapsedSeconds  How long the failed request ran, in seconds
     * @param   int    $limitSeconds    The timeout the request was given, in seconds
     *
     * @return  bool  True when the request used up its time
     *
     * @since   10.7.15
     */
    public static function isTimeout(float $elapsedSeconds, int $limitSeconds): bool
    {
        return $elapsedSeconds >= $limitSeconds - 1;
    }

    /**
     * Call the Anthropic Claude API
     *
     * @param   string  $apiKey        API key
     * @param   string  $model         Model identifier
     * @param   string  $systemPrompt  System prompt
     * @param   string  $userMessage   User message
     *
     * @return  array  Parsed content
     *
     * @throws  \RuntimeException|\JsonException
     * @since   10.1.0
     */
    private static function callClaude(string $apiKey, string $model, string $systemPrompt, string $userMessage): array
    {
        $payload = json_encode([
            'model'      => $model,
            'max_tokens' => 8192,
            'system'     => $systemPrompt,
            'messages'   => [
                ['role' => 'user', 'content' => $userMessage],
            ],
        ], JSON_THROW_ON_ERROR);

        $headers = [
            'Content-Type'      => 'application/json',
            'x-api-key'         => $apiKey,
            'anthropic-version' => '2023-06-01',
        ];

        $response = self::postJson('claude', 'https://api.anthropic.com/v1/messages', $payload, $headers);

        if ($response->getStatusCode() !== 200) {
            try {
                $body = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                $body = [];
            }

            $detail = $body['error']['message'] ?? (string) $response->getBody();

            throw new \RuntimeException(
                'Claude API ' . $response->getStatusCode() . ': ' . $detail
            );
        }

        $data       = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        $content    = $data['content'][0]['text'] ?? '';
        $stopReason = $data['stop_reason'] ?? '';

        self::assertNormalFinish(self::PROVIDER_CLAUDE, $stopReason);

        return self::parseJsonResponse($content);
    }

    /**
     * Call the Google Gemini API
     *
     * @param   string  $apiKey        API key
     * @param   string  $model         Model identifier
     * @param   string  $systemPrompt  System prompt
     * @param   string  $userMessage   User message
     *
     * @return  array  Parsed content
     *
     * @throws  \RuntimeException|\JsonException
     * @since   10.1.0
     */
    private static function callGemini(string $apiKey, string $model, string $systemPrompt, string $userMessage): array
    {
        // Ensure no double models/ prefix
        $model   = str_replace('models/', '', $model);
        $url     = 'https://generativelanguage.googleapis.com/v1beta/models/' . $model . ':generateContent';

        $payload = json_encode([
            'system_instruction' => [
                'parts' => [['text' => $systemPrompt]],
            ],
            'contents' => [
                [
                    'parts' => [['text' => $userMessage]],
                ],
            ],
            'generationConfig' => [
                'temperature'      => 0.7,
                'maxOutputTokens'  => 8192,
                'responseMimeType' => 'application/json',
                // Constrained decoding — without this, loose JSON mode intermittently
                // emits an extra stray bracket/brace after a structurally complete
                // object (observed live, ~25% of calls), which fails json_decode()
                // even on a clean finishReason=STOP completion.
                'responseSchema' => self::geminiResponseSchema(),
            ],
        ], JSON_THROW_ON_ERROR);

        $headers = [
            'Content-Type' => 'application/json',
            // Header, not a URL query param -- see fetchGeminiModels() for why.
            'x-goog-api-key' => $apiKey,
        ];

        $response = self::postJson('gemini', $url, $payload, $headers);

        if ($response->getStatusCode() !== 200) {
            try {
                $body = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                $body = [];
            }

            $detail = $body['error']['message'] ?? (string) $response->getBody();

            throw new \RuntimeException(
                'Gemini API ' . $response->getStatusCode() . ': ' . $detail
            );
        }

        $data = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);

        // A prompt-level safety block returns HTTP 200 with a
        // promptFeedback.blockReason field and NO 'candidates' key at all --
        // an architecturally different rejection path from a per-candidate
        // abnormal finishReason (which assertNormalFinish() below already
        // handles). Without this check, $content and $finishReason both
        // silently default to '' and parseJsonResponse('') throws the raw,
        // unhelpful "Invalid JSON —" error, for a different trigger than the
        // one this class already guards against.
        if (!isset($data['candidates']) || !\is_array($data['candidates']) || empty($data['candidates'])) {
            $blockReason = $data['promptFeedback']['blockReason'] ?? 'unknown';

            throw new \RuntimeException(
                Text::_('JBS_CMN_AI_ERROR') . ': ' . Text::sprintf('JBS_CMN_AI_RESPONSE_ABNORMAL', $blockReason)
            );
        }

        $content      = $data['candidates'][0]['content']['parts'][0]['text'] ?? '';
        $finishReason = $data['candidates'][0]['finishReason'] ?? '';

        self::assertNormalFinish(self::PROVIDER_GEMINI, $finishReason);

        return self::parseJsonResponse($content);
    }

    /**
     * The JSON schema Gemini must conform to via constrained decoding.
     *
     * The system prompt always requests all four top-level keys (unrequested
     * fields are asked for as empty string/array — see buildSystemPrompt()),
     * so a single fixed schema covers every field-toggle combination.
     *
     * @return  array
     *
     * @since   10.5.6
     */
    private static function geminiResponseSchema(): array
    {
        return [
            'type'       => 'object',
            'properties' => [
                'topics'     => ['type' => 'array', 'items' => ['type' => 'string']],
                'studyintro' => ['type' => 'string'],
                'studytext'  => ['type' => 'string'],
                'chapters'   => [
                    'type'  => 'array',
                    'items' => [
                        'type'       => 'object',
                        'properties' => [
                            'seconds' => ['type' => 'integer'],
                            'label'   => ['type' => 'string'],
                        ],
                        'required' => ['seconds', 'label'],
                    ],
                ],
            ],
            'required' => ['topics', 'studyintro', 'studytext', 'chapters'],
        ];
    }

    /**
     * Call the OpenAI ChatGPT API
     *
     * @param   string  $apiKey        API key
     * @param   string  $model         Model identifier
     * @param   string  $systemPrompt  System prompt
     * @param   string  $userMessage   User message
     *
     * @return  array  Parsed content
     *
     * @throws  \RuntimeException|\JsonException
     * @since   10.1.0
     */
    private static function callOpenAI(string $apiKey, string $model, string $systemPrompt, string $userMessage): array
    {
        $payload = json_encode([
            'model'       => $model,
            'max_tokens'  => 8192,
            'temperature' => 0.7,
            'messages'    => [
                ['role' => 'system', 'content' => $systemPrompt],
                ['role' => 'user', 'content' => $userMessage],
            ],
            'response_format' => ['type' => 'json_object'],
        ], JSON_THROW_ON_ERROR);

        $headers = [
            'Content-Type'  => 'application/json',
            'Authorization' => 'Bearer ' . $apiKey,
        ];

        $response = self::postJson('openai', 'https://api.openai.com/v1/chat/completions', $payload, $headers);

        if ($response->getStatusCode() !== 200) {
            try {
                $body = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                $body = [];
            }

            $detail = $body['error']['message'] ?? (string) $response->getBody();

            throw new \RuntimeException(
                'OpenAI API ' . $response->getStatusCode() . ': ' . $detail
            );
        }

        $data         = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        $content      = $data['choices'][0]['message']['content'] ?? '';
        $finishReason = $data['choices'][0]['finish_reason'] ?? '';

        self::assertNormalFinish(self::PROVIDER_OPENAI, $finishReason);

        return self::parseJsonResponse($content);
    }

    /**
     * Throw if a provider's finish/stop reason indicates the response is
     * incomplete or was withheld — before handing possibly-empty content to
     * parseJsonResponse(), which can only report a raw "Invalid JSON" error.
     *
     * An empty reason (field absent from the response) is treated as normal —
     * there is no evidence that absence means failure.
     *
     * @param   string  $provider  One of the PROVIDER_* constants
     * @param   string  $reason    The raw stop_reason/finishReason/finish_reason value
     *
     * @return  void
     *
     * @throws  \RuntimeException
     * @since   10.5.6
     */
    private static function assertNormalFinish(string $provider, string $reason): void
    {
        if ($reason === '') {
            return;
        }

        $truncated = match ($provider) {
            self::PROVIDER_CLAUDE => $reason === 'max_tokens',
            self::PROVIDER_GEMINI => $reason === 'MAX_TOKENS',
            self::PROVIDER_OPENAI => $reason === 'length',
            default               => false,
        };

        if ($truncated) {
            throw new \RuntimeException(
                Text::_('JBS_CMN_AI_ERROR') . ': ' . Text::_('JBS_CMN_AI_RESPONSE_TRUNCATED')
            );
        }

        $normal = match ($provider) {
            // stop_sequence/tool_use included for completeness; this feature sets
            // no stop_sequences and offers no tools, so only end_turn is expected.
            self::PROVIDER_CLAUDE => \in_array($reason, ['end_turn', 'stop_sequence', 'tool_use'], true),
            self::PROVIDER_GEMINI => $reason === 'STOP',
            self::PROVIDER_OPENAI => $reason === 'stop',
            default               => true,
        };

        if (!$normal) {
            throw new \RuntimeException(
                Text::_('JBS_CMN_AI_ERROR') . ': ' . Text::sprintf('JBS_CMN_AI_RESPONSE_ABNORMAL', $reason)
            );
        }
    }

    /**
     * Parse JSON response from any AI provider into standardized format
     *
     * @param   string  $content  Raw text response containing JSON
     *
     * @return  array  Parsed: ['topics' => string[], 'studyintro' => string, 'studytext' => string]
     *
     * @throws  \RuntimeException
     * @since   10.1.0
     */
    private static function parseJsonResponse(string $content): array
    {
        // The response may be wrapped in markdown code blocks or followed by
        // trailing prose, so the object has to be located rather than assumed.
        // extractFirstJsonObject() finds the '}' matching the first '{'; a
        // greedy match to the last '}' in the response is only safe when the
        // model never emits '}' outside the object. Gemini and OpenAI are
        // constrained by schema/JSON mode, but Claude -- the default provider
        // -- is not, and the system prompt discusses the literal
        // '{scripture}...{/scripture}' syntax, so trailing prose referencing
        // it can contain one.
        $extracted = self::extractFirstJsonObject($content);

        if ($extracted !== null) {
            $content = $extracted;
        }

        try {
            $parsed = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            $snippet = mb_substr(trim($content), 0, 120);

            throw new \RuntimeException(
                Text::_('JBS_CMN_AI_ERROR') . ': Invalid JSON — ' . $snippet
            );
        }

        return [
            'topics'     => (array) ($parsed['topics'] ?? []),
            'studyintro' => (string) ($parsed['studyintro'] ?? ''),
            'studytext'  => (string) ($parsed['studytext'] ?? ''),
            'chapters'   => (array) ($parsed['chapters'] ?? []),
        ];
    }

    /**
     * Find the JSON object starting at the first '{' in $content and ending
     * at the '}' that actually closes it, tracking string literals (with
     * escape handling) so a literal '{' or '}' inside a quoted string value
     * doesn't throw off the brace count -- both are ordinary, unescaped
     * characters in JSON strings.
     *
     * @param   string  $content  Raw text that may contain a JSON object
     *                            plus surrounding prose/markdown fencing
     *
     * @return  ?string  The matched object substring, or null if no
     *                    balanced object was found
     *
     * @since   10.5.6
     */
    private static function extractFirstJsonObject(string $content): ?string
    {
        $start = strpos($content, '{');

        if ($start === false) {
            return null;
        }

        $depth    = 0;
        $inString = false;
        $escaped  = false;
        $length   = \strlen($content);

        for ($i = $start; $i < $length; $i++) {
            $char = $content[$i];

            if ($inString) {
                if ($escaped) {
                    $escaped = false;
                } elseif ($char === '\\') {
                    $escaped = true;
                } elseif ($char === '"') {
                    $inString = false;
                }

                continue;
            }

            if ($char === '"') {
                $inString = true;
            } elseif ($char === '{') {
                $depth++;
            } elseif ($char === '}') {
                $depth--;

                if ($depth === 0) {
                    return substr($content, $start, $i - $start + 1);
                }
            }
        }

        return null;
    }

    /**
     * Fetch video metadata from YouTube Data API
     *
     * @param   string  $filename  YouTube video URL or ID
     * @param   int     $serverId  Server record ID (for API key lookup)
     *
     * @return  array  Normalized metadata
     *
     * @throws \JsonException
     * @since   10.1.0
     */
    private static function fetchYouTubeMetadata(string $filename, int $serverId): array
    {
        $empty = ['video_title' => '', 'video_description' => '', 'video_tags' => []];

        // Extract video ID from URL
        $videoId = self::extractYouTubeId($filename);

        if (empty($videoId)) {
            return $empty;
        }

        // Get YouTube API key from server config
        $db    = Factory::getContainer()->get(DatabaseInterface::class);
        $query = $db->createQuery();
        $query->select($db->quoteName('params'))
            ->from($db->quoteName('#__bsms_servers'))
            ->where($db->quoteName('id') . ' = ' . (int) $serverId);
        $db->setQuery($query);
        $serverParams = new Registry($db->loadResult());
        $apiKey       = $serverParams->get('api_key', '');

        if (empty($apiKey)) {
            return $empty;
        }

        // Check YouTube API daily quota before making the call
        if (!CwmyoutubeQuota::hasQuota($serverId, CwmyoutubeQuota::COST_VIDEOS)) {
            CwmyoutubeLogHelper::log(
                CwmyoutubeLogHelper::LEVEL_WARNING,
                'Admin: Quota exhausted — skipped YouTube metadata fetch',
                ['server_id' => $serverId, 'video_id' => $videoId, 'remaining' => CwmyoutubeQuota::getRemaining($serverId)]
            );

            return $empty;
        }

        $factory  = new HttpFactory();
        $http     = $factory->getHttp();
        // contentDetails carries the duration, in the same one-unit call.
        $url      = 'https://www.googleapis.com/youtube/v3/videos?part=snippet,contentDetails&id='
            . urlencode($videoId) . '&key=' . urlencode($apiKey);

        try {
            $response = $http->get($url, [], self::HTTP_TIMEOUT);
        } catch (\RuntimeException $e) {
            // Without cURL, Joomla's transports report a failed connection with its URL, key included
            CwmsecretRedactor::scrub($e);

            throw $e;
        }

        // Record quota usage regardless of response (YouTube counts the call)
        CwmyoutubeQuota::recordUsage($serverId, CwmyoutubeQuota::COST_VIDEOS);

        if ($response->getStatusCode() === 403) {
            $body = (string) $response->getBody();

            if (CwmyoutubeQuota::isQuotaExceededError($body)) {
                CwmyoutubeQuota::markExhausted($serverId);
                CwmyoutubeLogHelper::log(
                    CwmyoutubeLogHelper::LEVEL_ERROR,
                    'YouTube API returned 403 quotaExceeded — local counter synced to exhausted',
                    ['server_id' => $serverId, 'method' => 'fetchYouTubeMetadata']
                );
            }

            return $empty;
        }

        if ($response->getStatusCode() !== 200) {
            return $empty;
        }

        $data = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        $item = $data['items'][0]['snippet'] ?? null;

        if (!$item) {
            return $empty;
        }

        $description = $item['description'] ?? '';

        return [
            'video_title'       => $item['title'] ?? '',
            'video_description' => $description,
            'video_tags'        => $item['tags'] ?? [],
            'video_chapters'    => self::parseYouTubeChapters($description),
            'video_duration'    => CwmdurationHelper::toSeconds((string) ($data['items'][0]['contentDetails']['duration'] ?? '')),
        ];
    }

    /**
     * Fetch video metadata from Vimeo oEmbed API
     *
     * @param   string  $filename  Vimeo video URL or ID
     *
     * @return  array  Normalized metadata
     *
     * @throws \JsonException
     * @since   10.1.0
     */
    private static function fetchVimeoMetadata(string $filename): array
    {
        $empty = ['video_title' => '', 'video_description' => '', 'video_tags' => []];

        // Build a URL for oEmbed
        $videoUrl = $filename;

        if (is_numeric($filename)) {
            $videoUrl = 'https://vimeo.com/' . $filename;
        } elseif (!str_starts_with($filename, 'http')) {
            $videoUrl = 'https://vimeo.com/' . ltrim($filename, '/');
        }

        $factory  = new HttpFactory();
        $http     = $factory->getHttp();
        $url      = 'https://vimeo.com/api/oembed.json?url=' . urlencode($videoUrl);
        $response = $http->get($url, [], self::HTTP_TIMEOUT);

        if ($response->getStatusCode() !== 200) {
            return $empty;
        }

        $data = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);

        return [
            'video_title'       => $data['title'] ?? '',
            'video_description' => $data['description'] ?? '',
            'video_tags'        => [],
        ];
    }

    /**
     * Parse YouTube chapter timestamps from a video description
     *
     * YouTube requires: 3+ chapters, first at 0:00, each at least 10 seconds apart.
     *
     * @param   string  $description  Video description text
     *
     * @return  array  Array of ['time' => '2:30', 'seconds' => 150, 'label' => 'Main Point']
     *
     * @since   10.1.0
     */
    public static function parseYouTubeChapters(string $description): array
    {
        if (empty($description)) {
            return [];
        }

        $chapters = [];

        // Match lines starting with a timestamp like "0:00", "1:23", "1:23:45"
        if (!preg_match_all('/^(\d{1,2}:\d{2}(?::\d{2})?)\s+(.+)$/m', $description, $matches, PREG_SET_ORDER)) {
            return [];
        }

        foreach ($matches as $match) {
            $time    = trim($match[1]);
            $label   = trim($match[2]);
            $parts   = array_map('intval', explode(':', $time));
            $seconds = 0;

            if (\count($parts) === 3) {
                $seconds = $parts[0] * 3600 + $parts[1] * 60 + $parts[2];
            } elseif (\count($parts) === 2) {
                $seconds = $parts[0] * 60 + $parts[1];
            }

            $chapters[] = [
                'time'    => $time,
                'seconds' => $seconds,
                'label'   => $label,
            ];
        }

        // YouTube rules: minimum 3 chapters, first must be at 0:00
        if (\count($chapters) < 3) {
            return [];
        }

        if ($chapters[0]['seconds'] !== 0) {
            return [];
        }

        // Each chapter must be at least 10 seconds apart
        for ($i = 1, $count = \count($chapters); $i < $count; $i++) {
            if ($chapters[$i]['seconds'] - $chapters[$i - 1]['seconds'] < 10) {
                return [];
            }
        }

        return $chapters;
    }

    /**
     * Sync metadata from YouTube for a media file without AI involvement
     *
     * Fetches raw YouTube metadata and matches tags against existing topics.
     *
     * @param   int  $mediaFileId  The media file record ID
     *
     * @return  array  Sync result with video_title, video_description, video_tags, video_chapters,
     *                 video_duration (seconds, 0 when unknown), matched_topics, and optionally error
     *
     * @since   10.1.0
     */
    public static function syncFromYouTube(int $mediaFileId): array
    {
        if ($mediaFileId <= 0) {
            return ['error' => Text::_('JBS_CMN_YT_SYNC_NO_MEDIA')];
        }

        // Look up the server ID to check quota before making the API call
        $db    = Factory::getContainer()->get(DatabaseInterface::class);
        $query = $db->createQuery();
        $query->select($db->quoteName('m.server_id'))
            ->from($db->quoteName('#__bsms_mediafiles', 'm'))
            ->join(
                'LEFT',
                $db->quoteName('#__bsms_servers', 's')
                . ' ON ' . $db->quoteName('s.id') . ' = ' . $db->quoteName('m.server_id')
            )
            ->where([
                $db->quoteName('m.id') . ' = ' . (int) $mediaFileId,
                'LOWER(' . $db->quoteName('s.type') . ') = ' . $db->quote('youtube'),
            ]);
        $db->setQuery($query);
        $serverId = (int) $db->loadResult();

        if ($serverId > 0 && !CwmyoutubeQuota::hasQuota($serverId, CwmyoutubeQuota::COST_VIDEOS)) {
            $remaining = CwmyoutubeQuota::getRemaining($serverId);
            $budget    = CwmyoutubeQuota::getDailyBudget($serverId);

            return [
                'error'       => Text::sprintf('JBS_CMN_YT_QUOTA_EXHAUSTED', $remaining, $budget),
                'quota_error' => true,
            ];
        }

        $videoContext = self::getVideoContext($mediaFileId);

        if (
            empty($videoContext['video_title'])
            && empty($videoContext['video_description'])
            && empty($videoContext['video_tags'])
        ) {
            return ['error' => Text::_('JBS_CMN_YT_SYNC_NO_METADATA')];
        }

        $matchedTopics = [];

        if (!empty($videoContext['video_tags'])) {
            $tagText       = implode(', ', $videoContext['video_tags']);
            $matchedTopics = CwmtopicSuggestionHelper::matchExistingTopics($tagText);
        }

        return [
            'video_title'       => $videoContext['video_title'] ?? '',
            'video_description' => $videoContext['video_description'] ?? '',
            'video_tags'        => $videoContext['video_tags'] ?? [],
            'video_chapters'    => $videoContext['video_chapters'] ?? [],
            'video_duration'    => (int) ($videoContext['video_duration'] ?? 0),
            'matched_topics'    => $matchedTopics,
        ];
    }

    /**
     * Extract YouTube video ID from various URL formats
     *
     * @param   string  $input  URL or video ID
     *
     * @return  string  Video ID or empty string
     *
     * @since   10.1.0
     */
    private static function extractYouTubeId(string $input): string
    {
        // Already a bare ID
        if (preg_match('/^[a-zA-Z0-9_-]{11}$/', $input)) {
            return $input;
        }

        // Standard and short URL patterns
        $patterns = [
            '/[?&]v=([a-zA-Z0-9_-]{11})/',
            '/youtu\.be\/([a-zA-Z0-9_-]{11})/',
            '/embed\/([a-zA-Z0-9_-]{11})/',
            '/\/v\/([a-zA-Z0-9_-]{11})/',
        ];

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $input, $matches)) {
                return $matches[1];
            }
        }

        return '';
    }
}
