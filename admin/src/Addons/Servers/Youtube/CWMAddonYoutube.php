<?php

/**
 * Part of Proclaim Package
 *
 * @package    Proclaim.Admin
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 * */

namespace CWM\Component\Proclaim\Administrator\Addons\Servers\Youtube;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;

require_once __DIR__ . '/vendor/autoload.php';

// phpcs:enable PSR1.Files.SideEffects

use CWM\Component\Proclaim\Administrator\Addons\CWMAddon;
use CWM\Component\Proclaim\Administrator\Helper\CwmdurationHelper;
use CWM\Component\Proclaim\Administrator\Helper\Cwmparams;
use CWM\Component\Proclaim\Administrator\Helper\CwmsecretRedactor;
use CWM\Component\Proclaim\Administrator\Helper\CwmserverMigrationHelper;
use CWM\Component\Proclaim\Administrator\Helper\CwmtopicSuggestionHelper;
use CWM\Component\Proclaim\Administrator\Helper\CwmyoutubeLogHelper;
use CWM\Component\Proclaim\Administrator\Helper\CwmyoutubeQuota;
use CWM\Component\Proclaim\Site\Helper\Cwmmedia;
use CWM\Component\Proclaim\Site\Helper\Cwmpodcast;
use Google;
use Google\Service\Exception;
use Google\Service\YouTube;
use Google\Service\YouTube\Caption;
use Google\Service\YouTube\CaptionSnippet;
use Google\Service\YouTube\CdnSettings;
use Google\Service\YouTube\LiveBroadcast;
use Google\Service\YouTube\LiveBroadcastContentDetails;
use Google\Service\YouTube\LiveBroadcastSnippet;
use Google\Service\YouTube\LiveBroadcastStatus;
use Google\Service\YouTube\LiveStream;
use Google\Service\YouTube\LiveStreamSnippet;
use Google\Service\YouTube\PlaylistItem;
use Google\Service\YouTube\PlaylistItemSnippet;
use Google\Service\YouTube\ResourceId;
use GuzzleHttp\Promise\Create;
use Joomla\CMS\Factory;
use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Layout\LayoutHelper;
use Joomla\CMS\Router\Route;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;
use Joomla\Input\Input;
use Joomla\Registry\Registry;
use Psr\Http\Message\RequestInterface;

/**
 * Class CWMAddonYoutube
 *
 * @package  Proclaim.Admin
 * @since    9.0.0
 */
class CWMAddonYoutube extends CWMAddon
{
    /**
     * Name of Add-on
     *
     * @var     string
     * @since   9.0.0
     */
    protected $name = 'Youtube';

    /**
     * Description of add-on
     *
     * @var     string
     * @since   9.0.0
     */
    protected $description = 'Used for YouTube server access';

    /**
     * Upload
     *
     * @param   Input  $data  Data to upload
     *
     * @return array
     *
     * @since 9.0.0
     */
    protected function upload(Input $data): mixed
    {
        // Holds for nothing
        return $data;
    }

    /**
     * {@inheritdoc}
     *
     * Called through cwmmediafile.xhr by addon-youtube-browser.es6.js (fetchChannelPlaylists, and the \${handler}
     * variable resolving to fetchChannelVideos/searchChannelVideos/
     * fetchPlaylistVideos/fetchLiveVideos) plus playlist-picker.es6.js
     * (fetchRemotePlaylists).
     *
     * @since   10.5.6
     */
    public function getXhrHandlers(): array
    {
        return [
            'fetchChannelPlaylists',
            'fetchChannelVideos',
            'fetchLiveVideos',
            'fetchPlaylistVideos',
            'fetchRemotePlaylists',
            'searchChannelVideos',
        ];
    }

    /**
     * Render Fields for a general view.
     *
     * @param   object  $media_form  Medea files form
     * @param bool      $new         If media is new
     *
     * @return string
     *
     * @since 9.1.3
     */
    public function renderGeneral(object $media_form, bool $new): string
    {
        // Load YouTube browser JavaScript
        HTMLHelper::_('script', 'media/com_proclaim/js/addon-youtube-browser.js', ['version' => 'auto']);

        $fields = $media_form->getFieldset('general');

        if (!$fields) {
            return '';
        }

        // On new media, seed field values from the server defaults (s_params).
        if ($new) {
            foreach ($fields as $field) {
                $s_name = $field->fieldname;

                if (isset($media_form->s_params[$s_name])) {
                    $field->setValue($media_form->s_params[$s_name]);
                }
            }
        }

        // Pre-render the Browse button so it can be inlined with the URL field.
        $browse = '';

        foreach ($fields as $field) {
            if ($field->fieldname === 'youtube_browse_btn') {
                $browse = $field->input;
                break;
            }
        }

        $html = '';

        foreach ($fields as $field) {
            // The Browse button is inlined with the URL field; skip its standalone row.
            if ($field->fieldname === 'youtube_browse_btn') {
                continue;
            }

            // Render the URL input and the Browse button together as one input group.
            if ($field->fieldname === 'filename' && $browse !== '') {
                $html .= LayoutHelper::render('joomla.form.renderfield', [
                    'label'       => $field->label,
                    'input'       => '<div class="input-group">' . $field->input . $browse . '</div>',
                    'description' => $field->description !== '' ? Text::_($field->description) : '',
                    'id'          => $field->id,
                    'name'        => $field->name,
                    'options'     => [],
                ]);

                continue;
            }

            $html .= $field->renderField();
        }

        // Live broadcast panel: only on NEW media, and only when
        // this server streams Direct — an External/restreamer setup never
        // sees it, because the restreamer owns the broadcast there. The
        // scheduled start is the record's Media Date; say so where the
        // administrator is looking.
        if ($new && ($media_form->s_params['stream_mode'] ?? 'external') === 'direct') {
            $html .= '<fieldset class="options-form"><legend>'
                . Text::_('JBS_ADDON_YOUTUBE_LIVE_BROADCAST') . '</legend>';

            // The feature needs the server's YouTube account connection
            // (OAuth) before it can do anything. Without it, a toggle would
            // only be a save-time failure waiting to happen — show where to
            // connect instead. s_params carries the same oauth_token
            // isOAuthConnected() reads, so this is the same test.
            if (empty($media_form->s_params['oauth_token'])) {
                $serverId  = (int) $media_form->getValue('server_id');
                $serverUrl = $serverId > 0
                    ? Route::_('index.php?option=com_proclaim&task=cwmserver.edit&id=' . $serverId)
                    : Route::_('index.php?option=com_proclaim&view=cwmservers');

                $html .= '<div class="alert alert-info d-flex align-items-start">'
                    . '<span class="icon-info-circle me-2 mt-1" aria-hidden="true"></span>'
                    . '<div>' . Text::_('JBS_ADDON_YOUTUBE_LIVE_CONNECT_PROMPT') . ' '
                    . '<a href="' . $serverUrl . '" class="alert-link">'
                    . Text::_('JBS_ADDON_YOUTUBE_LIVE_CONNECT_LINK') . '</a></div>'
                    . '</div></fieldset>';

                return $html;
            }

            $liveFields = $media_form->getFieldset('live_broadcast');

            if ($liveFields) {
                $html .= '<p class="small text-body-secondary">'
                    . Text::_('JBS_ADDON_YOUTUBE_LIVE_BROADCAST_NOTE') . '</p>';

                foreach ($liveFields as $field) {
                    $html .= $field->renderField();
                }
            }

            $html .= '</fieldset>';
        }

        return $html;
    }

    /**
     * Render Layout and fields
     *
     * @param   object  $media_form  Media files form
     * @param bool      $new         If media is new
     *
     * @return string
     *
     * @since 9.1.3
     */
    public function render(object $media_form, bool $new): string
    {
        $html = HTMLHelper::_('uitab.addTab', 'myTab', 'options', Text::_('JBS_ADDON_MEDIA_OPTIONS_LABEL'));
        $html .= $this->renderOptionsFields($media_form, $new);
        $html .= HTMLHelper::_('uitab.endTab');

        return $html;
    }

    /**
     * URL patterns that identify YouTube content.
     *
     * @return  string[]
     *
     * @since   10.1.0
     */
    public function getUrlPatterns(): array
    {
        return ['/(youtube\.com|youtu\.be)/i'];
    }

    /**
     * {@inheritdoc}
     *
     * @since   10.1.0
     */
    public function getMigrationPatterns(): array
    {
        return [
            'type'     => 'youtube',
            'label'    => 'YouTube',
            'patterns' => [
                '/youtu(be\.com|\.be)\//i',
                '/youtube\.com\/embed\//i',
            ],
            'allVideosTags' => ['youtube', 'youtubewide', 'youtubehd'],
        ];
    }

    /**
     * {@inheritdoc}
     *
     * @since   10.1.0
     */
    public function transformMigrationParams(
        array $params,
        string $mediacode,
        string $filename,
        string $avContent,
        string $combined,
        array $legacyServerParams = []
    ): array {
        $result  = [];
        $videoId = self::extractYoutubeVideoId($combined);

        // Fall back to AllVideos bare ID: {youtube}dQw4w9WgXcQ{/youtube}
        if ($videoId === null && !empty($avContent) && preg_match('/^[a-zA-Z0-9_-]+$/', $avContent)) {
            $videoId = $avContent;
        }

        if ($videoId) {
            $result['filename'] = '//www.youtube.com/embed/' . $videoId . '?enablejsapi=1';
        } else {
            $result['filename'] = $filename;
        }

        // Map extracted URL params to embed option form fields
        $sourceQuery = CwmserverMigrationHelper::extractSourceUrlParams($combined, 'youtube');

        $ytParamMap = [
            'mute'           => 'yt_mute',
            'start'          => 'yt_start',
            'end'            => 'yt_end',
            'loop'           => 'yt_loop',
            'controls'       => 'yt_controls',
            'rel'            => 'yt_rel',
            'cc_load_policy' => 'yt_cc',
            'playsinline'    => 'yt_playsinline',
        ];

        foreach ($ytParamMap as $urlParam => $formField) {
            if (isset($sourceQuery[$urlParam]) && $sourceQuery[$urlParam] !== '') {
                $result[$formField] = $sourceQuery[$urlParam];
            }
        }

        if (isset($sourceQuery['autoplay']) && $sourceQuery['autoplay'] === '1') {
            $result['autostart'] = 'true';
        }

        $result['player']    = '1';
        $result['mediacode'] = '';

        return $result;
    }

    /**
     * Build a YouTube embed URL with all form field params applied.
     *
     * @param   string    $filename     The raw YouTube URL
     * @param   Registry  $mediaParams  Merged template + media params
     *
     * @return  string  The embed-ready URL with query params
     *
     * @since   10.1.0
     */
    public function buildEmbedUrl(string $filename, Registry $mediaParams): string
    {
        $baseUrl = $this->convertYoutube($filename);
        $parts   = parse_url($baseUrl);
        $query   = [];

        if (!empty($parts['query'])) {
            parse_str($parts['query'], $query);
        }

        // Map existing autostart → YouTube autoplay
        $autostart = $mediaParams->get('autostart', '');

        if ($autostart === 'true') {
            $query['autoplay'] = '1';
        } elseif ($autostart === 'false') {
            $query['autoplay'] = '0';
        }

        // Platform-specific form fields → URL params
        $fieldMap = [
            'yt_mute'        => 'mute',
            'yt_start'       => 'start',
            'yt_end'         => 'end',
            'yt_loop'        => 'loop',
            'yt_controls'    => 'controls',
            'yt_rel'         => 'rel',
            'yt_cc'          => 'cc_load_policy',
            'yt_playsinline' => 'playsinline',
        ];

        foreach ($fieldMap as $formField => $urlParam) {
            $val = $mediaParams->get($formField, '');

            if ($val !== '') {
                $query[$urlParam] = $val;
            }
        }

        $query['enablejsapi'] = '1';

        return strtok($baseUrl, '?') . '?' . http_build_query($query);
    }

    /**
     * Build a simple embed URL for a video ID without a media record.
     *
     * Used by the YouTube module for live/upcoming videos that have no
     * corresponding Proclaim media file (and therefore no Registry params).
     *
     * @param   string  $videoId   YouTube video ID
     * @param   bool    $autoplay  Whether to autoplay (only applied when isLive)
     * @param   bool    $isLive    Whether this is a currently-live video
     *
     * @return  string  Embed URL
     *
     * @since   10.2.0
     */
    public static function buildSimpleEmbedUrl(string $videoId, bool $autoplay = false, bool $isLive = false): string
    {
        $url    = 'https://www.youtube.com/embed/' . htmlspecialchars($videoId, ENT_QUOTES, 'UTF-8');
        $params = ['rel' => '0', 'enablejsapi' => '1'];

        if ($autoplay && $isLive) {
            $params['autoplay'] = '1';
            $params['mute']     = '1';
        }

        return $url . '?' . http_build_query($params);
    }

    /**
     * Render inline YouTube player (responsive 16:9 iframe).
     *
     * @param   string    $url          The raw YouTube URL
     * @param   Registry  $mediaParams  Merged template + media params
     * @param   int       $mediaId      The media file ID
     *
     * @return  string  Complete player HTML
     *
     * @since   10.1.0
     */
    public function renderInlinePlayer(string $url, Registry $mediaParams, int $mediaId): string
    {
        $embedUrl = $this->buildEmbedUrl($url, $mediaParams);

        return '<div class="proclaim-video-wrap" style="position:relative;padding-bottom:56.25%;overflow:hidden;max-width:100%;">'
            . '<iframe ' . $this->frameTitle() . ' class="playhit" data-id="' . $mediaId . '" src="' . htmlspecialchars($embedUrl, ENT_QUOTES, 'UTF-8') . '"'
            . ' allow="autoplay; encrypted-media" allowfullscreen loading="lazy"'
            . ' style="position:absolute;top:0;left:0;width:100%;height:100%;border:none;"></iframe>'
            . '</div>';
    }

    /**
     * YouTube URL to embed.
     *
     * @param  string  $url  YouTube URL to transform.
     *
     * @return string
     *
     * @since 10.1.0
     */
    /**
     * {@inheritdoc}
     *
     * @since   10.1.0
     */
    #[\Override]
    public function normalizeFilename(string $filename): string
    {
        return $this->convertYoutube($filename);
    }

    public function convertYoutube(string $url = ''): string
    {
        $videoId = self::extractMediaId($url);

        if ($videoId !== null) {
            $string = '//www.youtube.com/embed/' . $videoId . '?enablejsapi=1';
        } else {
            $string = $url;
        }

        $string = (new Cwmmedia())->ensureHttpJoomla($string);

        return (string) $string;
    }

    /**
     * A Google client whose failed requests never show a credential.
     *
     * The client sends the API key in each request's query string. A request
     * that fails before a response arrives (DNS, TLS, a timeout) is reported by
     * Guzzle with its URL, key included, and that message reaches whoever runs
     * the task. A handler on the client's own stack removes credentials from the
     * error before it leaves the client. Google's key and token handlers are
     * added to the same stack, so they run inside it.
     *
     * @return  Google\Client  A new client
     *
     * @since   10.7.10
     */
    private static function newGoogleClient(): Google\Client
    {
        $client = new Google\Client();

        $client->getHttpClient()->getConfig('handler')->push(
            static fn (callable $handler): callable => static fn (RequestInterface $request, array $options) => $handler($request, $options)->then(
                null,
                static function ($reason) {
                    if ($reason instanceof \Throwable) {
                        CwmsecretRedactor::scrub($reason);
                    }

                    return Create::rejectionFor($reason);
                }
            ),
            'proclaim_redact_credentials'
        );

        return $client;
    }

    /**
     * @param $key
     * @param   string  $playlistID
     * @param   string  $pageToken
     * @param   int  $maxResults
     *
     *
     * @throws Exception
     * @since 9.0.0
     */
    public function buildPlaylistList($key, string $playlistID, string $pageToken, int $maxResults = 50): void
    {
        $client = self::newGoogleClient();
        $client->setApplicationName("Client_Library_Examples");
        $client->setDeveloperKey("$key");

        $service = new YouTube($client);
        try {
            $response = $service->playlistItems->listPlaylistItems(
                'snippet',
                [
                    'playlistId' => $playlistID,
                    'pageToken'  => $pageToken,
                    'maxResults' => $maxResults,
                ]
            );
        } catch (Exception $e) {
            throw new Exception($e);
        }

        # Extract data we need from the response
        $prevPageToken = $response->prevPageToken ?? null;
        $nextPageToken = $response->nextPageToken ?? null;
        $totalResults  = $response->pageInfo->totalResults;
        $videos        = $response->items;
        if ($prevPageToken) {
            echo "<a href='/?pageToken=<?php echo $prevPageToken?>'>Previous page</a>";
        }

        if ($nextPageToken) {
            echo "<a href='/?pageToken=<?php echo $nextPageToken?>'>Next page</a>";
        }
        foreach ($videos as $video) {
            echo "<div style='margin:10px 0'>
        <img
            style='width:150px'
            src='" . $video->snippet->thumbnails->high->url . "'
            alt='Thumbnail for the video " . $video->snippet->title . "'><br>

        <strong>Title:</strong>
        " . $video->snippet->title . '
        <br>
        <strong>Video ID:</strong>
        ' . $video->snippet->resourceId->videoId . '
    </div>';
        }
    }

    /**
     * YouTube supports platform stats via the Data API v3 statistics endpoint.
     *
     * @return  bool
     *
     * @since   10.1.0
     */
    public function supportsStats(): bool
    {
        return true;
    }

    /**
     * YouTube supports the playlist system (channel playlist import + sync).
     *
     * @return  bool
     *
     * @since   10.3.3
     */
    public function supportsPlaylists(): bool
    {
        return true;
    }

    /**
     * Platform-neutral contract: list the channel's playlists.
     *
     * @param   Input  $input  Request input.
     *
     * @return  array
     *
     * @throws  \Exception
     * @since   10.3.3
     */
    public function fetchRemotePlaylists(Input $input): array
    {
        return $this->fetchChannelPlaylists($input);
    }

    /**
     * Platform-neutral contract: list a playlist's videos.
     *
     * @param   Input  $input  Request input.
     *
     * @return  array
     *
     * @throws  \Exception
     * @since   10.3.3
     */
    public function fetchRemotePlaylistItems(Input $input): array
    {
        return $this->fetchPlaylistVideos($input);
    }

    /**
     * Fetch video statistics from YouTube Data API for media linked to this server.
     * Batches up to 50 video IDs per API call. When $batchLimit > 0, only the
     * least-recently-synced videos are processed (never-synced first).
     *
     * The same call reads each video's duration, at no extra quota, and gives
     * it to the video's media files that have none.
     *
     * @param   int  $serverId    The server record ID
     * @param   int  $batchLimit  Max unique videos to sync (0 = unlimited)
     *
     * @return  array{success: bool, synced: int, remaining: int, errors: string[], durations: int}  Also how many media files were given a duration
     *
     * @since   10.1.0
     */
    public function fetchPlatformStats(int $serverId, int $batchLimit = 0): array
    {
        $config = $this->getServerConfig($serverId);
        $apiKey = $config['api_key'] ?? '';

        if (empty($apiKey)) {
            return ['success' => false, 'synced' => 0, 'remaining' => 0, 'errors' => ['YouTube: No API key configured']];
        }

        $totalMedia = static::getMediaVideoCount($serverId);
        $mediaRows  = static::getMediaVideoIds($serverId, 'filename', $batchLimit, 'youtube');

        if (empty($mediaRows)) {
            return ['success' => true, 'synced' => 0, 'remaining' => 0, 'errors' => []];
        }

        // Extract YouTube video IDs from embed URLs stored in params.filename
        $videoMap = []; // videoId => [media_id, ...]

        foreach ($mediaRows as $row) {
            $videoId = $this->extractYoutubeVideoId($row['video_id']);

            if ($videoId !== null) {
                $videoMap[$videoId][] = $row['media_id'];
            }
        }

        // Apply batch limit to unique videos (not media rows, since multiple media can share one video)
        if ($batchLimit > 0 && \count($videoMap) > $batchLimit) {
            $videoMap = \array_slice($videoMap, 0, $batchLimit, true);
        }

        if (empty($videoMap)) {
            return ['success' => true, 'synced' => 0, 'remaining' => 0, 'errors' => []];
        }

        // Estimate quota cost: 1 unit per videos.list call (50 IDs each)
        $chunks        = array_chunk(array_keys($videoMap), 50);
        $estimatedCost = \count($chunks) * CwmyoutubeQuota::COST_VIDEOS;

        if (!CwmyoutubeQuota::hasQuota($serverId, $estimatedCost)) {
            $remaining = CwmyoutubeQuota::getRemaining($serverId);

            return [
                'success'   => true,
                'synced'    => 0,
                'remaining' => $totalMedia,
                'errors'    => ['YouTube: daily quota budget exhausted (' . $remaining . ' units remaining, need ' . $estimatedCost . ')'],
            ];
        }

        $synced    = 0;
        $durations = 0;
        $errors    = [];
        $db        = Factory::getContainer()->get(DatabaseInterface::class);

        try {
            $client = self::newGoogleClient();
            $client->setApplicationName('Proclaim');
            $client->setDeveloperKey($apiKey);

            $youtube = new YouTube($client);

            foreach ($chunks as $idBatch) {
                // Re-check quota before each batch in case frontend used some
                if (!CwmyoutubeQuota::hasQuota($serverId, CwmyoutubeQuota::COST_VIDEOS)) {
                    $errors[] = 'YouTube: quota budget reached mid-sync, stopping';
                    break;
                }

                try {
                    $response = @$youtube->videos->listVideos('statistics,contentDetails', [
                        'id' => implode(',', $idBatch),
                    ]);
                    CwmyoutubeQuota::recordUsage($serverId, CwmyoutubeQuota::COST_VIDEOS);

                    foreach ($response->items as $item) {
                        $vid   = $item->id;
                        $stats = $item->statistics;

                        $seconds = CwmdurationHelper::toSeconds((string) ($item->contentDetails->duration ?? ''));

                        if ($seconds > 0) {
                            $durations += \count(CwmdurationHelper::fill($db, $videoMap[$vid] ?? [], $seconds));
                        }

                        foreach ($videoMap[$vid] ?? [] as $mediaId) {
                            static::upsertPlatformStats(
                                $mediaId,
                                $serverId,
                                'youtube',
                                $vid,
                                [
                                    'view_count'    => (int) ($stats->viewCount ?? 0),
                                    'play_count'    => (int) ($stats->viewCount ?? 0),
                                    'like_count'    => (int) ($stats->likeCount ?? 0),
                                    'comment_count' => (int) ($stats->commentCount ?? 0),
                                ]
                            );
                            $synced++;
                        }
                    }
                } catch (Exception $e) {
                    if ($e->getCode() === 403 && CwmyoutubeQuota::isQuotaExceededError($e->getMessage())) {
                        CwmyoutubeQuota::markExhausted($serverId);
                        CwmyoutubeLogHelper::log(
                            CwmyoutubeLogHelper::LEVEL_ERROR,
                            'YouTube API returned 403 quotaExceeded — local counter synced to exhausted',
                            ['server_id' => $serverId, 'method' => 'syncYoutubeStats']
                        );

                        break;
                    }

                    $errors[] = 'YouTube batch: ' . $e->getMessage();
                }
            }

            static::updateServerSyncTimestamp($serverId);
        } catch (\Exception $e) {
            $errors[] = 'YouTube: ' . $e->getMessage();
        }

        if ($durations > 0) {
            CwmdurationHelper::cleanCache();
        }

        $remaining = max(0, $totalMedia - $synced);

        return ['success' => empty($errors), 'synced' => $synced, 'remaining' => $remaining, 'errors' => $errors, 'durations' => $durations];
    }

    /**
     * Each video's duration, read from YouTube in batches of 50 videos, one
     * quota unit per batch.
     *
     * Results are keyed by the id YouTube returns, so a removed or private
     * video is simply absent. A zero duration, which a live or upcoming
     * broadcast reports, is left out. A batch that fails is logged and counted,
     * not reported with its error, and the run stops when the quota runs out.
     *
     * @param   int       $serverId  The YouTube server, whose API key and quota are used.
     * @param   string[]  $videoIds  Video ids; a repeated id is asked for once.
     *
     * @return  array{durations: array<string, int>, asked: string[], noKey: bool, quotaStopped: bool, failed: int}  Seconds by video id; the ids YouTube was asked about; whether the server has no API key; whether the quota ran out; how many batches failed
     *
     * @since   10.7.16
     */
    public function fetchDurations(int $serverId, array $videoIds): array
    {
        $result = ['durations' => [], 'asked' => [], 'noKey' => false, 'quotaStopped' => false, 'failed' => 0];
        $apiKey = (string) ($this->getServerConfig($serverId)['api_key'] ?? '');

        if ($apiKey === '') {
            $result['noKey'] = true;

            return $result;
        }

        $ids = array_values(array_unique(array_filter(array_map('strval', $videoIds), static fn (string $id): bool => $id !== '')));

        if ($ids === []) {
            return $result;
        }

        $client = self::newGoogleClient();
        $client->setApplicationName('Proclaim');
        $client->setDeveloperKey($apiKey);

        $youtube = new YouTube($client);

        foreach (array_chunk($ids, 50) as $batch) {
            if (!CwmyoutubeQuota::hasQuota($serverId, CwmyoutubeQuota::COST_VIDEOS)) {
                $result['quotaStopped'] = true;

                break;
            }

            try {
                $batchDurations = $this->listDurations($youtube, $batch);
                CwmyoutubeQuota::recordUsage($serverId, CwmyoutubeQuota::COST_VIDEOS);
            } catch (Exception $e) {
                if ($e->getCode() === 403 && CwmyoutubeQuota::isQuotaExceededError($e->getMessage())) {
                    CwmyoutubeQuota::markExhausted($serverId);
                    CwmyoutubeLogHelper::log(
                        CwmyoutubeLogHelper::LEVEL_ERROR,
                        'YouTube API returned 403 quotaExceeded — local counter synced to exhausted',
                        ['server_id' => $serverId, 'method' => 'fetchDurations']
                    );
                    $result['quotaStopped'] = true;

                    break;
                }

                CwmyoutubeLogHelper::log(
                    CwmyoutubeLogHelper::LEVEL_ERROR,
                    'Admin: YouTube duration lookup failed',
                    ['server_id' => $serverId, 'error' => $e->getMessage()]
                );
                $result['failed']++;

                continue;
            } catch (\Throwable $e) {
                // A transport failure, already stripped of the key by the client.
                CwmyoutubeLogHelper::log(
                    CwmyoutubeLogHelper::LEVEL_ERROR,
                    'Admin: YouTube duration lookup failed',
                    ['server_id' => $serverId, 'error' => $e->getMessage()]
                );
                $result['failed']++;

                continue;
            }

            array_push($result['asked'], ...$batch);

            foreach ($batchDurations as $videoId => $iso) {
                $seconds = CwmdurationHelper::toSeconds($iso);

                if ($seconds > 0) {
                    $result['durations'][$videoId] = $seconds;
                }
            }
        }

        return $result;
    }

    /**
     * One videos.list call for up to 50 videos: each returned video's ISO 8601
     * duration, by its id.
     *
     * Apart from fetchDurations() so a test can answer it without YouTube.
     *
     * @param   YouTube   $youtube   The YouTube service.
     * @param   string[]  $videoIds  Up to 50 video ids.
     *
     * @return  array<string, string>  ISO 8601 duration by video id
     *
     * @since   10.7.16
     * @throws  Exception  When YouTube refuses the call
     */
    protected function listDurations(YouTube $youtube, array $videoIds): array
    {
        $response  = $youtube->videos->listVideos('contentDetails', ['id' => implode(',', $videoIds)]);
        $durations = [];

        foreach ($response->items as $item) {
            $durations[(string) $item->id] = (string) ($item->contentDetails->duration ?? '');
        }

        return $durations;
    }

    /**
     * Extract YouTube video ID from any YouTube URL format.
     *
     * @param   string  $url  URL or embed URL
     *
     * @return  string|null  The video ID or null
     *
     * @since   10.1.0
     */
    /**
     * {@inheritdoc}
     *
     * @since   10.1.0
     */
    #[\Override]
    public static function extractMediaId(string $text): ?string
    {
        $patterns = [
            '/(?:youtube\.com\/embed\/)([a-zA-Z0-9_-]+)/',
            '/(?:youtube\.com\/watch\?v=)([a-zA-Z0-9_-]+)/',
            '/(?:youtu\.be\/)([a-zA-Z0-9_-]+)/',
            '/(?:youtube\.com\/live\/)([a-zA-Z0-9_-]+)/',
        ];

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $text, $matches)) {
                return $matches[1];
            }
        }

        // If it looks like a bare video ID (11 chars, alphanumeric + - _)
        if (preg_match('/^[a-zA-Z0-9_-]{11}$/', $text)) {
            return $text;
        }

        return null;
    }

    /**
     * @deprecated Use extractMediaId() instead
     */
    public static function extractYoutubeVideoId(string $url): ?string
    {
        return static::extractMediaId($url);
    }

    /**
     * Get available AJAX actions for this addon
     *
     * @return  array  List of available action names
     *
     * @since   10.1.0
     */
    public function getAjaxActions(): array
    {
        return [
            'testApi',
            'fetchUpcoming',
            'fetchChannelVideos',
            'searchChannelVideos',
            'fetchChannelPlaylists',
            'fetchPlaylistVideos',
            'fetchRemotePlaylists',
            'fetchRemotePlaylistItems',
            'fetchLiveVideos',
            'getVideoStatus',
            'disconnectOAuth',
            'importChapters',
            'listCaptions',
            'downloadCaption',
        ];
    }

    /**
     * The permission each AJAX action needs; see CWMAddon::getAjaxActionScopes().
     *
     * The server form tests the key and disconnects OAuth, the media file form
     * reads captions and chapters, and the browsers list the channel.
     *
     * @return  array<string, string>  Scope by action name
     *
     * @since   10.7.16
     */
    public function getAjaxActionScopes(): array
    {
        return [
            'testApi'                  => 'server',
            'disconnectOAuth'          => 'server',
            'importChapters'           => 'media',
            'listCaptions'             => 'media',
            'downloadCaption'          => 'media',
            'fetchUpcoming'            => 'content',
            'fetchChannelVideos'       => 'content',
            'searchChannelVideos'      => 'content',
            'fetchChannelPlaylists'    => 'content',
            'fetchPlaylistVideos'      => 'content',
            'fetchRemotePlaylists'     => 'content',
            'fetchRemotePlaylistItems' => 'content',
            'fetchLiveVideos'          => 'content',
            // No screen calls it.
            'getVideoStatus' => 'admin',
        ];
    }

    /**
     * Handle testApi AJAX action
     *
     * @return  array  Response data
     *
     * @throws \Exception
     * @since   10.1.0
     */
    protected function handleTestApiAction(): array
    {
        // ⚠️ Read from the POST body, not the merged request. Accepting these
        // from the query string is what put the key in the access log, and a
        // cached copy of the old field script would put it back.
        $post      = Factory::getApplication()->getInput()->post;
        $apiKey    = $post->getString('api_key', '');
        $channelId = $post->getString('channel_id', '');

        return $this->testApiConnection($apiKey, $channelId);
    }

    /**
     * @inheritDoc
     *
     * @since  10.6.0
     */
    #[\Override]
    public function supportsConnectionTest(): bool
    {
        return true;
    }

    /**
     * @inheritDoc
     *
     * ⚠️ Costs one unit of the server's daily quota, which is why the check
     * that calls this reports itself as not passive. `testApiConnection()`
     * records the spend against the server it resolves from the key.
     *
     * @since  10.6.0
     */
    #[\Override]
    public function testConnection(int $serverId): array
    {
        $config = $this->getServerConfig($serverId);

        return $this->testApiConnection($config['api_key'] ?? '', $config['channel_id'] ?? '');
    }

    /**
     * Handle fetchUpcoming AJAX action
     *
     * @return  array  Response data
     *
     * @throws \Exception
     * @since   10.1.0
     */
    protected function handleFetchUpcomingAction(): array
    {
        $app      = Factory::getApplication();
        $serverId = $app->getInput()->getInt('server_id', 0);

        // Verify this is a YouTube server
        $db    = Factory::getContainer()->get(DatabaseInterface::class);
        $query = $db->createQuery()
            ->select($db->quoteName('type'))
            ->from($db->quoteName('#__bsms_servers'))
            ->where($db->quoteName('id') . ' = ' . $serverId);
        $db->setQuery($query);
        $serverType = $db->loadResult();

        if (strtolower($serverType) !== 'youtube') {
            return ['success' => false, 'error' => 'Selected server is not a YouTube server'];
        }

        return $this->fetchUpcomingVideos($serverId);
    }

    /**
     * Handle fetchChannelVideos AJAX action
     *
     * @return  array  Response data
     *
     * @throws \Exception
     * @since   10.1.0
     */
    protected function handleFetchChannelVideosAction(): array
    {
        $app   = Factory::getApplication();
        $input = $app->getInput();

        return $this->fetchChannelVideos($input);
    }

    /**
     * Handle searchChannelVideos AJAX action
     *
     * @return  array  Response data
     *
     * @throws \Exception
     * @since   10.1.0
     */
    protected function handleSearchChannelVideosAction(): array
    {
        $app   = Factory::getApplication();
        $input = $app->getInput();

        return $this->searchChannelVideos($input);
    }

    /**
     * Handle fetchChannelPlaylists AJAX action
     *
     * @return  array  Response data
     *
     * @throws \Exception
     * @since   10.1.0
     */
    protected function handleFetchChannelPlaylistsAction(): array
    {
        $app   = Factory::getApplication();
        $input = $app->getInput();

        return $this->fetchChannelPlaylists($input);
    }

    /**
     * Handle fetchPlaylistVideos AJAX action
     *
     * @return  array  Response data
     *
     * @throws \Exception
     * @since   10.1.0
     */
    protected function handleFetchPlaylistVideosAction(): array
    {
        $app   = Factory::getApplication();
        $input = $app->getInput();

        return $this->fetchPlaylistVideos($input);
    }

    /**
     * Handle fetchLiveVideos AJAX action
     *
     * @return  array  Response data
     *
     * @throws \Exception
     * @since   10.1.0
     */
    protected function handleFetchLiveVideosAction(): array
    {
        $app   = Factory::getApplication();
        $input = $app->getInput();

        return $this->fetchLiveVideos($input);
    }

    /**
     * Get server configuration by ID
     *
     * @param   int  $serverId  Server ID
     *
     * @return  array  Server params
     *
     * @since   10.1.0
     */
    protected function getServerConfig(int $serverId): array
    {
        $db    = Factory::getContainer()->get(DatabaseInterface::class);
        $query = $db->createQuery()
            ->select($db->quoteName('params'))
            ->from($db->quoteName('#__bsms_servers'))
            ->where($db->quoteName('id') . ' = ' . (int) $serverId);

        $db->setQuery($query);
        $result = $db->loadResult();

        if ($result) {
            return (new Registry($result))->toArray();
        }

        return [];
    }

    /**
     * Look up a server ID by its API key.
     *
     * Used by testApiConnection() where the server may not yet be saved
     * (new server form) and only the API key is available.
     *
     * @param   string  $apiKey  YouTube API key
     *
     * @return  int  Server ID, or 0 if not found
     *
     * @since   10.1.0
     */
    protected function getServerIdByApiKey(string $apiKey): int
    {
        if (empty($apiKey)) {
            return 0;
        }

        try {
            $db    = Factory::getContainer()->get(DatabaseInterface::class);
            $query = $db->createQuery()
                ->select($db->quoteName('id'))
                ->from($db->quoteName('#__bsms_servers'))
                ->where($db->quoteName('type') . ' = ' . $db->quote('youtube'));

            $db->setQuery($query);
            $servers = $db->loadObjectList();

            foreach ($servers as $server) {
                $serverId = (int) $server->id;
                $config   = $this->getServerConfig($serverId);

                if (($config['api_key'] ?? '') === $apiKey) {
                    return $serverId;
                }
            }
        } catch (\Exception $e) {
            // Ignore — quota tracking is best-effort
        }

        return 0;
    }

    /**
     * Fetch videos from YouTube channel (XHR handler)
     *
     * @param   Input  $input  Request input
     *
     * @return  array  Response data
     *
     * @throws \Exception
     * @since   10.1.0
     */
    public function fetchChannelVideos(Input $input): array
    {
        $this->loadLanguage();

        $serverId   = $input->getInt('server_id', 0);
        $pageToken  = $input->getString('page_token', '');
        $maxResults = $input->getInt('max_results', 12);

        if (!$serverId) {
            return ['success' => false, 'error' => Text::_('JBS_ADDON_YOUTUBE_NO_SERVER_ID')];
        }

        $config    = $this->getServerConfig($serverId);
        $apiKey    = $config['api_key'] ?? '';
        $channelId = $config['channel_id'] ?? '';

        if (empty($apiKey)) {
            return ['success' => false, 'error' => Text::_('JBS_ADDON_YOUTUBE_NO_API_KEY')];
        }

        if (empty($channelId)) {
            return ['success' => false, 'error' => Text::_('JBS_ADDON_YOUTUBE_NO_CHANNEL_ID')];
        }

        // Quota gate: channels.list (1) + playlistItems.list (1) = 2 units
        $cost = CwmyoutubeQuota::COST_CHANNELS + CwmyoutubeQuota::COST_PLAYLIST_ITEMS;

        if (!CwmyoutubeQuota::hasQuota($serverId, $cost)) {
            CwmyoutubeLogHelper::log(
                CwmyoutubeLogHelper::LEVEL_WARNING,
                'Quota exhausted — skipped channel videos fetch',
                ['server_id' => $serverId, 'remaining' => CwmyoutubeQuota::getRemaining($serverId)]
            );

            return ['success' => false, 'error' => Text::sprintf('JBS_CMN_YT_QUOTA_EXHAUSTED', CwmyoutubeQuota::getRemaining($serverId), CwmyoutubeQuota::getDailyBudget($serverId))];
        }

        try {
            $client = self::newGoogleClient();
            $client->setApplicationName('Proclaim');
            $client->setDeveloperKey($apiKey);

            $youtube = new YouTube($client);

            // Get channel's uploads playlist ID
            $channelResponse = $youtube->channels->listChannels('contentDetails', [
                'id' => $channelId,
            ]);

            if (empty($channelResponse->items)) {
                CwmyoutubeQuota::recordUsage($serverId, CwmyoutubeQuota::COST_CHANNELS);

                return ['success' => false, 'error' => Text::_('JBS_ADDON_YOUTUBE_CHANNEL_NOT_FOUND')];
            }

            $uploadsPlaylistId = $channelResponse->items[0]->contentDetails->relatedPlaylists->uploads;

            // Get videos from uploads playlist
            $params = [
                'playlistId' => $uploadsPlaylistId,
                'maxResults' => $maxResults,
            ];

            if (!empty($pageToken)) {
                $params['pageToken'] = $pageToken;
            }

            $response = $youtube->playlistItems->listPlaylistItems('snippet', $params);
            CwmyoutubeQuota::recordUsage($serverId, $cost);

            $videos = [];

            foreach ($response->items as $item) {
                $videos[] = [
                    'videoId'     => $item->snippet->resourceId->videoId,
                    'title'       => $this->decodeApiText($item->snippet->title),
                    'description' => $this->decodeApiText($item->snippet->description),
                    'thumbnail'   => $item->snippet->thumbnails?->medium?->url ?? $item->snippet->thumbnails?->default?->url ?? '',
                    'publishedAt' => $item->snippet->publishedAt,
                ];
            }

            return [
                'success'       => true,
                'videos'        => $videos,
                'nextPageToken' => $response->nextPageToken ?? null,
                'prevPageToken' => $response->prevPageToken ?? null,
                'totalResults'  => $response->pageInfo->totalResults ?? 0,
            ];
        } catch (Exception $e) {
            if ($e->getCode() === 403 && CwmyoutubeQuota::isQuotaExceededError($e->getMessage())) {
                CwmyoutubeQuota::markExhausted($serverId);
                CwmyoutubeLogHelper::log(
                    CwmyoutubeLogHelper::LEVEL_ERROR,
                    'YouTube API returned 403 quotaExceeded — local counter synced to exhausted',
                    ['server_id' => $serverId, 'method' => 'fetchChannelVideos']
                );
            }

            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Search videos in YouTube channel (XHR handler)
     *
     * @param   Input  $input  Request input
     *
     * @return  array  Response data
     *
     * @throws \Exception
     * @since   10.1.0
     */
    public function searchChannelVideos(Input $input): array
    {
        $this->loadLanguage();

        $serverId     = $input->getInt('server_id', 0);
        $query        = $input->getString('query', '');
        $pageToken    = $input->getString('page_token', '');
        $maxResults   = $input->getInt('max_results', 12);
        $scopeChannel = $input->getBool('scope_channel', true);
        $phraseMatch  = $input->getBool('phrase_match', false);

        if (!$serverId) {
            return ['success' => false, 'error' => Text::_('JBS_ADDON_YOUTUBE_NO_SERVER_ID')];
        }

        if (empty($query)) {
            return $this->fetchChannelVideos($input);
        }

        $config    = $this->getServerConfig($serverId);
        $apiKey    = $config['api_key'] ?? '';
        $channelId = $config['channel_id'] ?? '';

        if (empty($apiKey)) {
            return ['success' => false, 'error' => Text::_('JBS_ADDON_YOUTUBE_NO_API_KEY')];
        }

        // Quota gate: search.list = 100 units
        if (!CwmyoutubeQuota::hasQuota($serverId, CwmyoutubeQuota::COST_SEARCH)) {
            CwmyoutubeLogHelper::log(
                CwmyoutubeLogHelper::LEVEL_WARNING,
                'Quota exhausted — skipped video search',
                ['server_id' => $serverId, 'remaining' => CwmyoutubeQuota::getRemaining($serverId)]
            );

            return ['success' => false, 'error' => Text::sprintf('JBS_CMN_YT_QUOTA_EXHAUSTED', CwmyoutubeQuota::getRemaining($serverId), CwmyoutubeQuota::getDailyBudget($serverId))];
        }

        try {
            $client = self::newGoogleClient();
            $client->setApplicationName('Proclaim');
            $client->setDeveloperKey($apiKey);

            $youtube = new YouTube($client);

            $searchQuery = $phraseMatch ? '"' . $query . '"' : $query;

            $params = [
                'q'          => $searchQuery,
                'type'       => 'video',
                'maxResults' => $maxResults,
            ];

            if ($scopeChannel && !empty($channelId)) {
                $params['channelId'] = $channelId;
            }

            if (!empty($pageToken)) {
                $params['pageToken'] = $pageToken;
            }

            $response = $youtube->search->listSearch('snippet', $params);
            CwmyoutubeQuota::recordUsage($serverId, CwmyoutubeQuota::COST_SEARCH);

            $videos = [];

            foreach ($response->items as $item) {
                $videos[] = [
                    'videoId'     => $item->id->videoId,
                    'title'       => $this->decodeApiText($item->snippet->title),
                    'description' => $this->decodeApiText($item->snippet->description),
                    'thumbnail'   => $item->snippet->thumbnails?->medium?->url ?? $item->snippet->thumbnails?->default?->url ?? '',
                    'publishedAt' => $item->snippet->publishedAt,
                ];
            }

            return [
                'success'       => true,
                'videos'        => $videos,
                'nextPageToken' => $response->nextPageToken ?? null,
                'prevPageToken' => $response->prevPageToken ?? null,
                'totalResults'  => $response->pageInfo->totalResults ?? 0,
            ];
        } catch (Exception $e) {
            if ($e->getCode() === 403 && CwmyoutubeQuota::isQuotaExceededError($e->getMessage())) {
                CwmyoutubeQuota::markExhausted($serverId);
                CwmyoutubeLogHelper::log(
                    CwmyoutubeLogHelper::LEVEL_ERROR,
                    'YouTube API returned 403 quotaExceeded — local counter synced to exhausted',
                    ['server_id' => $serverId, 'method' => 'searchChannelVideos']
                );
            }

            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Fetch channel playlists (XHR handler)
     *
     * @param   Input  $input  Request input
     *
     * @return  array  Response data
     *
     * @throws \Exception
     * @since   10.1.0
     */
    public function fetchChannelPlaylists(Input $input): array
    {
        $this->loadLanguage();

        $serverId = $input->getInt('server_id', 0);

        if (!$serverId) {
            return ['success' => false, 'error' => Text::_('JBS_ADDON_YOUTUBE_NO_SERVER_ID')];
        }

        $config    = $this->getServerConfig($serverId);
        $apiKey    = $config['api_key'] ?? '';
        $channelId = $config['channel_id'] ?? '';

        if (empty($apiKey)) {
            return ['success' => false, 'error' => Text::_('JBS_ADDON_YOUTUBE_NO_API_KEY')];
        }

        if (empty($channelId)) {
            return ['success' => false, 'error' => Text::_('JBS_ADDON_YOUTUBE_NO_CHANNEL_ID')];
        }

        // Quota gate: playlists.list = 1 unit
        if (!CwmyoutubeQuota::hasQuota($serverId, CwmyoutubeQuota::COST_PLAYLISTS)) {
            CwmyoutubeLogHelper::log(
                CwmyoutubeLogHelper::LEVEL_WARNING,
                'Quota exhausted — skipped channel playlists fetch',
                ['server_id' => $serverId, 'remaining' => CwmyoutubeQuota::getRemaining($serverId)]
            );

            return ['success' => false, 'error' => Text::sprintf('JBS_CMN_YT_QUOTA_EXHAUSTED', CwmyoutubeQuota::getRemaining($serverId), CwmyoutubeQuota::getDailyBudget($serverId))];
        }

        try {
            $client = self::newGoogleClient();
            $client->setApplicationName('Proclaim');
            $client->setDeveloperKey($apiKey);

            $youtube = new YouTube($client);

            $response = $youtube->playlists->listPlaylists('snippet', [
                'channelId'  => $channelId,
                'maxResults' => 50,
            ]);
            CwmyoutubeQuota::recordUsage($serverId, CwmyoutubeQuota::COST_PLAYLISTS);

            $playlists = [];

            foreach ($response->items as $item) {
                $playlists[] = [
                    'playlistId'  => $item->id,
                    'title'       => $this->decodeApiText($item->snippet->title),
                    'description' => $this->decodeApiText($item->snippet->description),
                    'thumbnail'   => $item->snippet->thumbnails?->medium?->url ?? $item->snippet->thumbnails?->default?->url ?? '',
                ];
            }

            return [
                'success'   => true,
                'playlists' => $playlists,
            ];
        } catch (Exception $e) {
            if ($e->getCode() === 403 && CwmyoutubeQuota::isQuotaExceededError($e->getMessage())) {
                CwmyoutubeQuota::markExhausted($serverId);
                CwmyoutubeLogHelper::log(
                    CwmyoutubeLogHelper::LEVEL_ERROR,
                    'YouTube API returned 403 quotaExceeded — local counter synced to exhausted',
                    ['server_id' => $serverId, 'method' => 'fetchChannelPlaylists']
                );
            }

            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Fetch videos from a specific playlist (XHR handler)
     *
     * @param   Input  $input  Request input
     *
     * @return  array  Response data
     *
     * @throws \Exception
     * @since   10.1.0
     */
    public function fetchPlaylistVideos(Input $input): array
    {
        $this->loadLanguage();

        $serverId   = $input->getInt('server_id', 0);
        $playlistId = $input->getString('playlist_id', '');
        $pageToken  = $input->getString('page_token', '');
        $maxResults = $input->getInt('max_results', 12);

        if (!$serverId) {
            return ['success' => false, 'error' => Text::_('JBS_ADDON_YOUTUBE_NO_SERVER_ID')];
        }

        if (empty($playlistId)) {
            return ['success' => false, 'error' => Text::_('JBS_ADDON_YOUTUBE_NO_PLAYLIST_ID')];
        }

        $config = $this->getServerConfig($serverId);
        $apiKey = $config['api_key'] ?? '';

        if (empty($apiKey)) {
            return ['success' => false, 'error' => Text::_('JBS_ADDON_YOUTUBE_NO_API_KEY')];
        }

        // Quota gate: playlistItems.list = 1 unit
        if (!CwmyoutubeQuota::hasQuota($serverId, CwmyoutubeQuota::COST_PLAYLIST_ITEMS)) {
            CwmyoutubeLogHelper::log(
                CwmyoutubeLogHelper::LEVEL_WARNING,
                'Quota exhausted — skipped playlist videos fetch',
                ['server_id' => $serverId, 'remaining' => CwmyoutubeQuota::getRemaining($serverId)]
            );

            return ['success' => false, 'error' => Text::sprintf('JBS_CMN_YT_QUOTA_EXHAUSTED', CwmyoutubeQuota::getRemaining($serverId), CwmyoutubeQuota::getDailyBudget($serverId))];
        }

        try {
            $client = self::newGoogleClient();
            $client->setApplicationName('Proclaim');
            $client->setDeveloperKey($apiKey);

            $youtube = new YouTube($client);

            $params = [
                'playlistId' => $playlistId,
                'maxResults' => $maxResults,
            ];

            if (!empty($pageToken)) {
                $params['pageToken'] = $pageToken;
            }

            $response = $youtube->playlistItems->listPlaylistItems('snippet', $params);
            CwmyoutubeQuota::recordUsage($serverId, CwmyoutubeQuota::COST_PLAYLIST_ITEMS);

            $videos = [];

            foreach ($response->items as $item) {
                $videos[] = [
                    'videoId'     => $item->snippet->resourceId->videoId,
                    'title'       => $this->decodeApiText($item->snippet->title),
                    'description' => $this->decodeApiText($item->snippet->description),
                    'thumbnail'   => $item->snippet->thumbnails?->medium?->url ?? $item->snippet->thumbnails?->default?->url ?? '',
                    'publishedAt' => $item->snippet->publishedAt,
                ];
            }

            return [
                'success'       => true,
                'videos'        => $videos,
                'nextPageToken' => $response->nextPageToken ?? null,
                'prevPageToken' => $response->prevPageToken ?? null,
                'totalResults'  => $response->pageInfo->totalResults ?? 0,
            ];
        } catch (Exception $e) {
            if ($e->getCode() === 403 && CwmyoutubeQuota::isQuotaExceededError($e->getMessage())) {
                CwmyoutubeQuota::markExhausted($serverId);
                CwmyoutubeLogHelper::log(
                    CwmyoutubeLogHelper::LEVEL_ERROR,
                    'YouTube API returned 403 quotaExceeded — local counter synced to exhausted',
                    ['server_id' => $serverId, 'method' => 'fetchPlaylistVideos']
                );
            }

            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Fetch live videos from channel (XHR handler)
     *
     * @param   Input  $input  Request input
     *
     * @return  array  Response data
     *
     * @throws \Exception
     * @since   10.1.0
     */
    public function fetchLiveVideos(Input $input): array
    {
        $this->loadLanguage();

        $serverId   = $input->getInt('server_id', 0);
        $pageToken  = $input->getString('page_token', '');
        $maxResults = $input->getInt('max_results', 12);
        $eventType  = $input->getString('event_type', 'completed'); // live, upcoming, completed

        if (!$serverId) {
            return ['success' => false, 'error' => Text::_('JBS_ADDON_YOUTUBE_NO_SERVER_ID')];
        }

        $config    = $this->getServerConfig($serverId);
        $apiKey    = $config['api_key'] ?? '';
        $channelId = $config['channel_id'] ?? '';

        if (empty($apiKey)) {
            return ['success' => false, 'error' => Text::_('JBS_ADDON_YOUTUBE_NO_API_KEY')];
        }

        // Quota gate: search.list = 100 units
        if (!CwmyoutubeQuota::hasQuota($serverId, CwmyoutubeQuota::COST_SEARCH)) {
            CwmyoutubeLogHelper::log(
                CwmyoutubeLogHelper::LEVEL_WARNING,
                'Quota exhausted — skipped live videos search',
                ['server_id' => $serverId, 'event_type' => $eventType, 'remaining' => CwmyoutubeQuota::getRemaining($serverId)]
            );

            return ['success' => false, 'error' => Text::sprintf('JBS_CMN_YT_QUOTA_EXHAUSTED', CwmyoutubeQuota::getRemaining($serverId), CwmyoutubeQuota::getDailyBudget($serverId))];
        }

        try {
            $client = self::newGoogleClient();
            $client->setApplicationName('Proclaim');
            $client->setDeveloperKey($apiKey);

            $youtube = new YouTube($client);

            $params = [
                'type'       => 'video',
                'eventType'  => $eventType,
                'maxResults' => $maxResults,
            ];

            if (!empty($channelId)) {
                $params['channelId'] = $channelId;
            }

            if (!empty($pageToken)) {
                $params['pageToken'] = $pageToken;
            }

            $response = $youtube->search->listSearch('snippet', $params);
            CwmyoutubeQuota::recordUsage($serverId, CwmyoutubeQuota::COST_SEARCH);

            $videos = [];

            foreach ($response->items as $item) {
                $videos[] = [
                    'videoId'     => $item->id->videoId,
                    'title'       => $this->decodeApiText($item->snippet->title),
                    'description' => $this->decodeApiText($item->snippet->description),
                    'thumbnail'   => $item->snippet->thumbnails?->medium?->url ?? $item->snippet->thumbnails?->default?->url ?? '',
                    'publishedAt' => $item->snippet->publishedAt,
                    'liveBadge'   => $eventType === 'live' ? 'LIVE' : ($eventType === 'upcoming' ? 'UPCOMING' : ''),
                ];
            }

            return [
                'success'       => true,
                'videos'        => $videos,
                'nextPageToken' => $response->nextPageToken ?? null,
                'prevPageToken' => $response->prevPageToken ?? null,
                'totalResults'  => $response->pageInfo->totalResults ?? 0,
            ];
        } catch (Exception $e) {
            if ($e->getCode() === 403 && CwmyoutubeQuota::isQuotaExceededError($e->getMessage())) {
                CwmyoutubeQuota::markExhausted($serverId);
                CwmyoutubeLogHelper::log(
                    CwmyoutubeLogHelper::LEVEL_ERROR,
                    'YouTube API returned 403 quotaExceeded — local counter synced to exhausted',
                    ['server_id' => $serverId, 'method' => 'fetchLiveVideos']
                );
            }

            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Test YouTube API credentials
     *
     * @param   string  $apiKey     The YouTube API key
     * @param   string  $channelId  The YouTube channel ID
     *
     * @return  array  Response data with success status
     *
     * @throws \Exception
     * @since   10.1.0
     */
    public function testApiConnection(string $apiKey, string $channelId): array
    {
        $this->loadLanguage();

        if (empty($apiKey)) {
            return ['success' => false, 'error' => Text::_('JBS_ADDON_YOUTUBE_NO_API_KEY')];
        }

        if (empty($channelId)) {
            return ['success' => false, 'error' => Text::_('JBS_ADDON_YOUTUBE_NO_CHANNEL_ID')];
        }

        // Look up server ID by API key for quota tracking
        $serverId = $this->getServerIdByApiKey($apiKey);

        try {
            $client = self::newGoogleClient();
            $client->setApplicationName('Proclaim');
            $client->setDeveloperKey($apiKey);

            $youtube = new YouTube($client);

            // Try to get channel details (suppress warnings from cURL deprecation in PHP 8.5)
            $response = @$youtube->channels->listChannels('snippet,statistics', [
                'id' => $channelId,
            ]);

            // Record usage: channels.list = 1 unit
            if ($serverId > 0) {
                CwmyoutubeQuota::recordUsage($serverId, CwmyoutubeQuota::COST_CHANNELS);
            }

            if (empty($response->items)) {
                return ['success' => false, 'error' => Text::_('JBS_ADDON_YOUTUBE_CHANNEL_NOT_FOUND')];
            }

            $channel = $response->items[0];

            return [
                'success' => true,
                'message' => Text::_('JBS_ADDON_YOUTUBE_API_SUCCESS'),
                'channel' => [
                    'title'           => $this->decodeApiText($channel->snippet->title),
                    'description'     => substr($this->decodeApiText($channel->snippet->description), 0, 100),
                    'subscriberCount' => $channel->statistics->subscriberCount ?? null,
                    'videoCount'      => $channel->statistics->videoCount ?? null,
                ],
            ];
        } catch (Exception $e) {
            if ($serverId > 0 && $e->getCode() === 403 && CwmyoutubeQuota::isQuotaExceededError($e->getMessage())) {
                CwmyoutubeQuota::markExhausted($serverId);
                CwmyoutubeLogHelper::log(
                    CwmyoutubeLogHelper::LEVEL_ERROR,
                    'YouTube API returned 403 quotaExceeded — local counter synced to exhausted',
                    ['server_id' => $serverId, 'method' => 'testApiConnection']
                );
            }

            $errorMessage = $e->getMessage();

            // Try to parse Google API error
            $decoded = json_decode($errorMessage, true, 512, JSON_THROW_ON_ERROR);

            if (isset($decoded['error']['message'])) {
                $errorMessage = Text::_('JBS_ADDON_YOUTUBE_API_ERROR') . ': ' . $decoded['error']['message'];
            }

            return ['success' => false, 'error' => $errorMessage];
        }
    }

    /**
     * Fetch upcoming videos for an exclusion list (AJAX handler)
     *
     * @param   int  $serverId  The server ID
     *
     * @return  array  Response data with videos
     *
     * @throws \Exception
     * @since   10.1.0
     */
    public function fetchUpcomingVideos(int $serverId): array
    {
        $this->loadLanguage();

        if (!$serverId) {
            return ['success' => false, 'error' => Text::_('JBS_ADDON_YOUTUBE_NO_SERVER_ID')];
        }

        $input = new Input([
            'server_id'   => $serverId,
            'max_results' => 25,
            'event_type'  => 'upcoming',
        ]);

        return $this->fetchLiveVideos($input);
    }

    /**
     * Handle getVideoStatus AJAX action
     *
     * @return  array  Response data
     *
     * @throws \Exception
     * @since   10.1.0
     */
    protected function handleGetVideoStatusAction(): array
    {
        $app   = Factory::getApplication();
        $input = $app->getInput();

        return $this->getVideoStatus($input);
    }

    /**
     * Get the live streaming status of a specific video
     *
     * Uses the Videos API with liveStreamingDetails to get the actual
     * broadcast status, which is more reliable than search API for
     * detecting status transitions.
     *
     * @param   Input  $input  Request input with server_id and video_id
     *
     * @return  array  Response with isLive, isUpcoming, liveBroadcastContent
     *
     * @throws \Exception
     * @since   10.1.0
     */
    public function getVideoStatus(Input $input): array
    {
        $this->loadLanguage();

        $serverId = $input->getInt('server_id', 0);
        $videoId  = $input->getString('video_id', '');

        if (!$serverId) {
            return ['success' => false, 'error' => Text::_('JBS_ADDON_YOUTUBE_NO_SERVER_ID')];
        }

        if (empty($videoId)) {
            return ['success' => false, 'error' => 'No video ID provided'];
        }

        $config = $this->getServerConfig($serverId);
        $apiKey = $config['api_key'] ?? '';

        if (empty($apiKey)) {
            return ['success' => false, 'error' => Text::_('JBS_ADDON_YOUTUBE_NO_API_KEY')];
        }

        // Quota gate: videos.list = 1 unit
        if (!CwmyoutubeQuota::hasQuota($serverId, CwmyoutubeQuota::COST_VIDEOS)) {
            CwmyoutubeLogHelper::log(
                CwmyoutubeLogHelper::LEVEL_WARNING,
                'Quota exhausted — skipped video status check',
                ['server_id' => $serverId, 'video_id' => $videoId, 'remaining' => CwmyoutubeQuota::getRemaining($serverId)]
            );

            return ['success' => false, 'error' => Text::sprintf('JBS_CMN_YT_QUOTA_EXHAUSTED', CwmyoutubeQuota::getRemaining($serverId), CwmyoutubeQuota::getDailyBudget($serverId))];
        }

        try {
            $client = self::newGoogleClient();
            $client->setApplicationName('Proclaim');
            $client->setDeveloperKey($apiKey);

            $youtube = new YouTube($client);

            // Get video details with liveStreamingDetails
            $response = $youtube->videos->listVideos('snippet,liveStreamingDetails', [
                'id' => $videoId,
            ]);
            CwmyoutubeQuota::recordUsage($serverId, CwmyoutubeQuota::COST_VIDEOS);

            if (empty($response->items)) {
                return [
                    'success'    => true,
                    'isLive'     => false,
                    'isUpcoming' => false,
                    'videoId'    => $videoId,
                    'status'     => 'not_found',
                ];
            }

            $video                 = $response->items[0];
            $liveBroadcastContent  = $video->snippet->liveBroadcastContent ?? 'none';
            $liveStreamingDetails  = $video->liveStreamingDetails;

            // Determine status based on liveBroadcastContent
            // Values: 'live', 'upcoming', 'none'
            $isLive     = ($liveBroadcastContent === 'live');
            $isUpcoming = ($liveBroadcastContent === 'upcoming');

            $result = [
                'success'              => true,
                'isLive'               => $isLive,
                'isUpcoming'           => $isUpcoming,
                'videoId'              => $videoId,
                'liveBroadcastContent' => $liveBroadcastContent,
            ];

            // Include scheduled start time if available
            if ($liveStreamingDetails && $liveStreamingDetails->scheduledStartTime) {
                $result['scheduledStartTime'] = $liveStreamingDetails->scheduledStartTime;
            }

            // Include actual start time if live or completed
            if ($liveStreamingDetails && $liveStreamingDetails->actualStartTime) {
                $result['actualStartTime'] = $liveStreamingDetails->actualStartTime;
            }

            return $result;
        } catch (Exception $e) {
            if ($e->getCode() === 403 && CwmyoutubeQuota::isQuotaExceededError($e->getMessage())) {
                CwmyoutubeQuota::markExhausted($serverId);
                CwmyoutubeLogHelper::log(
                    CwmyoutubeLogHelper::LEVEL_ERROR,
                    'YouTube API returned 403 quotaExceeded — local counter synced to exhausted',
                    ['server_id' => $serverId, 'method' => 'getVideoStatus']
                );
            }

            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Detect metadata for a YouTube video.
     *
     * @param   Registry    $params      Media params (modified in place)
     * @param   object      $server      Server object
     * @param   string      $set_path    Server path prefix
     * @param   Registry    $path        Server params
     * @param   Cwmpodcast  $jbspodcast  Podcast helper
     *
     * @return  void
     *
     * @since   10.1.0
     */
    #[\Override]
    public function detectMetadata(Registry $params, object $server, string $set_path, Registry $path, Cwmpodcast $jbspodcast): void
    {
        $filename = $params->get('filename');

        if (empty($filename)) {
            return;
        }

        ['needsMime' => $needsMime, 'needsDuration' => $needsDuration] = $this->needsDetection($params);

        // Set MIME type (video/mp4 is the standard enclosure type for podcast feeds)
        if ($needsMime) {
            $params->set('mime_type', 'video/mp4');
        }

        // Only detect duration and title for YouTube (size is irrelevant for streaming)
        if (!$needsDuration && !empty($params->get('title'))) {
            return;
        }

        $serverParams = new Registry($server->params);
        $apiKey       = $serverParams->get('api_key');

        if (empty($apiKey)) {
            return;
        }

        $videoId = $this->extractYoutubeVideoId($filename);

        if (empty($videoId)) {
            return;
        }

        // Check YouTube API daily quota before making the call (videos.list = 1 unit)
        if (!CwmyoutubeQuota::hasQuota((int) $server->id, CwmyoutubeQuota::COST_VIDEOS)) {
            $remaining = CwmyoutubeQuota::getRemaining((int) $server->id);
            $budget    = CwmyoutubeQuota::getDailyBudget((int) $server->id);

            CwmyoutubeLogHelper::log(
                CwmyoutubeLogHelper::LEVEL_WARNING,
                'Admin: Quota exhausted — skipped metadata detection',
                ['server_id' => (int) $server->id, 'video_id' => $videoId, 'remaining' => $remaining, 'budget' => $budget]
            );

            try {
                Factory::getApplication()->enqueueMessage(
                    Text::sprintf('JBS_CMN_YT_QUOTA_EXHAUSTED', $remaining, $budget),
                    'warning'
                );
            } catch (\Exception $e) {
                // Ignore if application not available
            }

            return;
        }

        try {
            $client = self::newGoogleClient();
            $client->setApplicationName('Proclaim');
            $client->setDeveloperKey($apiKey);

            $youtube  = new YouTube($client);
            $response = $youtube->videos->listVideos('snippet,contentDetails', [
                'id' => $videoId,
            ]);

            // Record quota usage (YouTube counts the call regardless of result)
            CwmyoutubeQuota::recordUsage((int) $server->id, CwmyoutubeQuota::COST_VIDEOS);

            if (!empty($response->items)) {
                $item = $response->items[0];

                // Set Title if empty
                if (empty($params->get('title'))) {
                    $params->set('title', $this->decodeApiText($item->snippet->title));
                }

                // Set Duration
                if ($needsDuration) {
                    $durationISO = $item->contentDetails->duration;
                    try {
                        $interval = new \DateInterval($durationISO);
                        $params->set('media_hours', str_pad((string) $interval->h, 2, '0', STR_PAD_LEFT));
                        $params->set('media_minutes', str_pad((string) $interval->i, 2, '0', STR_PAD_LEFT));
                        $params->set('media_seconds', str_pad((string) $interval->s, 2, '0', STR_PAD_LEFT));
                    } catch (\Exception $e) {
                        // Ignore invalid duration format
                    }
                }

                // Auto-extract chapters from video description if not already set
                $existingChapters = $params->get('chapters', []);

                if (empty($existingChapters)) {
                    $description = $this->decodeApiText($item->snippet->description);
                    $chapters    = \CWM\Component\Proclaim\Administrator\Helper\CwmaiHelper::parseYouTubeChapters($description);

                    if (!empty($chapters)) {
                        $params->set('chapters', $chapters);
                    }
                }

                // Auto-import YouTube tags as topics when setting is enabled
                $adminParams = Cwmparams::getAdmin()->params;

                if ($adminParams->get('yt_auto_import_topics', '0') === '1') {
                    $tags = $item->snippet->tags ?? [];

                    if (!empty($tags)) {
                        $this->importTagsAsTopics($tags);
                    }
                }
            }
        } catch (\Exception $e) {
            if ($e->getCode() === 403 && CwmyoutubeQuota::isQuotaExceededError($e->getMessage())) {
                CwmyoutubeQuota::markExhausted((int) $server->id);
                CwmyoutubeLogHelper::log(
                    CwmyoutubeLogHelper::LEVEL_ERROR,
                    'YouTube API returned 403 quotaExceeded — local counter synced to exhausted',
                    ['server_id' => (int) $server->id, 'method' => 'detectMetadata']
                );
            }
        }
    }

    /**
     * Decode HTML entities in text returned by the YouTube Data API.
     *
     * The API returns snippet titles/descriptions already HTML-encoded (e.g. an
     * apostrophe as `&#39;`, a double-quote as `&quot;`). Downstream consumers
     * escape again when rendering, so the raw value must be decoded to plain text
     * here at the API boundary to avoid double-escaping in the picker UI and to
     * store clean titles when a video is imported into a message.
     *
     * @param   string|null  $text  Raw API text.
     *
     * @return  string  Decoded plain text.
     *
     * @since   10.3.3
     */
    private function decodeApiText(?string $text): string
    {
        return html_entity_decode($text ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /**
     * Import YouTube video tags as Proclaim topics
     *
     * Matches tags against existing topics and creates new topics for unmatched tags.
     *
     * @param   array  $tags  YouTube video tags
     *
     * @return  void
     *
     * @since   10.1.0
     */
    private function importTagsAsTopics(array $tags): void
    {
        $tagText      = implode(', ', $tags);
        $matched      = CwmtopicSuggestionHelper::matchExistingTopics($tagText);
        $matchedTexts = array_map(
            fn ($m) => mb_strtolower(trim($m['text'])),
            $matched
        );

        $db = Factory::getContainer()->get(DatabaseInterface::class);

        foreach ($tags as $tag) {
            $tag = trim($tag);

            if (empty($tag)) {
                continue;
            }

            // Skip if already matched to an existing topic
            if (\in_array(mb_strtolower($tag), $matchedTexts, true)) {
                continue;
            }

            // Case-insensitive de-dup check
            $query = $db->createQuery();
            $query->select('COUNT(*)')
                ->from($db->quoteName('#__bsms_topics'))
                ->where('LOWER(' . $db->quoteName('topic_text') . ') = LOWER(:tag)')
                ->bind(':tag', $tag);
            $db->setQuery($query);

            if ((int) $db->loadResult() > 0) {
                continue;
            }

            // Insert new topic
            $insert = $db->createQuery();
            $insert->insert($db->quoteName('#__bsms_topics'))
                ->columns($db->quoteName(['topic_text', 'published', 'language']))
                ->values(
                    ':tag, 1, ' . $db->quote('*')
                )
                ->bind(':tag', $tag, ParameterType::STRING);
            $db->setQuery($insert);

            try {
                $db->execute();
            } catch (\Exception $e) {
                // Skip duplicate or failed insert
            }
        }
    }

    // ─── OAuth 2.0 Methods ──────────────────────────────────────────────

    /**
     * Create a Google Client configured with OAuth credentials for write operations.
     *
     * Returns null if OAuth is not configured. Falls back to API key for read-only
     * operations when OAuth tokens are absent.
     *
     * @param   int     $serverId    Server ID
     * @param   string  $redirectUri OAuth redirect URI (only needed during auth flow)
     *
     * @return  ?Google\Client  Configured client, or null if no OAuth credentials
     *
     * @since   10.2.0
     */
    public function createOAuthClient(int $serverId, string $redirectUri = ''): ?Google\Client
    {
        $config   = $this->getServerConfig($serverId);
        $clientId = $config['client_id'] ?? '';
        $secret   = $config['client_secret'] ?? '';

        if (empty($clientId) || empty($secret)) {
            return null;
        }

        $client = self::newGoogleClient();
        $client->setApplicationName('Proclaim');
        $client->setClientId($clientId);
        $client->setClientSecret($secret);
        $client->setScopes([YouTube::YOUTUBE_FORCE_SSL]);
        $client->setAccessType('offline');
        $client->setPrompt('consent');

        if (!empty($redirectUri)) {
            $client->setRedirectUri($redirectUri);
        }

        // Load stored token if available
        $token = $config['oauth_token'] ?? null;

        if (!empty($token)) {
            if (\is_string($token)) {
                try {
                    $token = json_decode($token, true, 512, JSON_THROW_ON_ERROR);
                } catch (\JsonException) {
                    return $client;
                }
            }

            $client->setAccessToken($token);

            // Auto-refresh expired tokens
            if ($client->isAccessTokenExpired() && $client->getRefreshToken()) {
                try {
                    $newToken = $client->fetchAccessTokenWithRefreshToken();

                    if (!isset($newToken['error'])) {
                        $this->saveOAuthTokens($serverId, $newToken);
                    }
                } catch (\Exception $e) {
                    CwmyoutubeLogHelper::log(
                        CwmyoutubeLogHelper::LEVEL_ERROR,
                        'YouTube OAuth token refresh failed: ' . $e->getMessage(),
                        ['server_id' => $serverId]
                    );
                }
            }
        }

        return $client;
    }

    /**
     * Cancel an upcoming YouTube broadcast (phase 3).
     *
     * Status is checked FIRST, and only 'created' or 'ready' broadcasts are
     * deleted. Anything else — testing, live, complete — is someone's
     * stream or someone's recording; liveBroadcasts.delete on a completed
     * broadcast deletes the video itself, so those are reported kept, never
     * touched. A broadcast YouTube no longer lists is success: the goal
     * (no orphaned upcoming broadcast) is already met.
     *
     * @param   Input  $input  serverId, broadcastId.
     *
     * @return  array{success: bool, deleted?: bool, kept_reason?: string, error?: string}
     *
     * @since   10.4.0
     */
    #[\Override]
    public function cancelLiveEvent(Input $input): array
    {
        $serverId    = $input->getInt('serverId');
        $broadcastId = $input->getString('broadcastId', '');

        if ($serverId === 0 || $broadcastId === '') {
            return ['success' => false, 'error' => Text::_('JBS_ADDON_YOUTUBE_LIVE_MISSING_INPUT')];
        }

        $client = $this->createOAuthClient($serverId);

        if (!$client || !$client->getAccessToken()) {
            return ['success' => false, 'error' => Text::_('JBS_ADDON_YOUTUBE_LIVE_OAUTH_REQUIRED')];
        }

        if (!CwmyoutubeQuota::hasQuota($serverId, CwmyoutubeQuota::COST_VIDEOS)) {
            return ['success' => false, 'error' => 'YouTube daily quota exhausted'];
        }

        try {
            $youtube = new YouTube($client);

            $list = $youtube->liveBroadcasts->listLiveBroadcasts('status', ['id' => $broadcastId]);
            CwmyoutubeQuota::recordUsage($serverId, CwmyoutubeQuota::COST_VIDEOS);

            $items = $list->getItems();

            if (empty($items)) {
                // Already gone — the outcome this call exists to produce.
                return ['success' => true, 'deleted' => false, 'kept_reason' => ''];
            }

            $status = (string) $items[0]->getStatus()->getLifeCycleStatus();

            if (!\in_array($status, ['created', 'ready'], true)) {
                return [
                    'success'     => true,
                    'deleted'     => false,
                    'kept_reason' => Text::sprintf('JBS_ADDON_YOUTUBE_LIVE_KEPT', $status),
                ];
            }

            if (!CwmyoutubeQuota::hasQuota($serverId, CwmyoutubeQuota::COST_BROADCAST_DELETE)) {
                return ['success' => false, 'error' => 'YouTube daily quota exhausted'];
            }

            $youtube->liveBroadcasts->delete($broadcastId);
            CwmyoutubeQuota::recordUsage($serverId, CwmyoutubeQuota::COST_BROADCAST_DELETE);

            return ['success' => true, 'deleted' => true];
        } catch (Exception $e) {
            if ($e->getCode() === 403 && CwmyoutubeQuota::isQuotaExceededError($e->getMessage())) {
                CwmyoutubeQuota::markExhausted($serverId);
            }

            return ['success' => false, 'error' => 'YouTube API error: ' . $e->getMessage()];
        } catch (\Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * The server's persistent ingestion stream — created once, reused for
     * every broadcast (phase 2).
     *
     * One stream per server means one RTMP URL + stream key the church
     * configures into their encoder once and never touches again — the way
     * YouTube Studio's own reusable key works. A fresh stream per broadcast
     * would hand the AV volunteers a new key every week.
     *
     * @param   int      $serverId  The server record ID.
     * @param   YouTube  $youtube   An authorised YouTube service.
     *
     * @return  array{stream_id: string, stream_key: string, rtmp_url: string}
     *
     * @throws  \Exception  When the stream cannot be created.
     *
     * @since   10.4.0
     */
    protected function ensurePersistentStream(int $serverId, YouTube $youtube): array
    {
        $config = $this->getServerConfig($serverId);

        if (!empty($config['live_stream_id']) && !empty($config['live_stream_key'])) {
            return [
                'stream_id'  => (string) $config['live_stream_id'],
                'stream_key' => (string) $config['live_stream_key'],
                'rtmp_url'   => (string) ($config['live_rtmp_url'] ?? ''),
            ];
        }

        if (!CwmyoutubeQuota::hasQuota($serverId, CwmyoutubeQuota::COST_STREAM_INSERT)) {
            throw new \RuntimeException('YouTube daily quota exhausted');
        }

        $snippet = new LiveStreamSnippet();
        $snippet->setTitle('Proclaim persistent stream');

        $cdn = new CdnSettings();
        $cdn->setIngestionType('rtmp');
        $cdn->setResolution('variable');
        $cdn->setFrameRate('variable');

        $stream = new LiveStream();
        $stream->setSnippet($snippet);
        $stream->setCdn($cdn);

        $created = $youtube->liveStreams->insert('snippet,cdn', $stream);
        CwmyoutubeQuota::recordUsage($serverId, CwmyoutubeQuota::COST_STREAM_INSERT);

        $ingestion = $created->getCdn()->getIngestionInfo();

        $details = [
            'stream_id'  => (string) $created->getId(),
            'stream_key' => (string) $ingestion->getStreamName(),
            'rtmp_url'   => (string) $ingestion->getIngestionAddress(),
        ];

        // Persist on the server so every later broadcast reuses it — the
        // same params-write pattern as saveOAuthTokens() below.
        $db    = Factory::getContainer()->get(DatabaseInterface::class);
        $query = $db->createQuery()
            ->select($db->quoteName('params'))
            ->from($db->quoteName('#__bsms_servers'))
            ->where($db->quoteName('id') . ' = ' . (int) $serverId);
        $db->setQuery($query);
        $params = new Registry($db->loadResult() ?: '{}');

        $params->set('live_stream_id', $details['stream_id']);
        $params->set('live_stream_key', $details['stream_key']);
        $params->set('live_rtmp_url', $details['rtmp_url']);

        $paramsJson = $params->toString();
        $update     = $db->createQuery()
            ->update($db->quoteName('#__bsms_servers'))
            ->set($db->quoteName('params') . ' = :params')
            ->where($db->quoteName('id') . ' = ' . (int) $serverId)
            ->bind(':params', $paramsJson, ParameterType::STRING);
        $db->setQuery($update);
        $db->execute();

        return $details;
    }

    /**
     * Save OAuth tokens to server params.
     *
     * @param   int    $serverId   Server ID
     * @param   array  $tokenData  Token data from Google Client
     *
     * @return  bool  True on success
     *
     * @since   10.2.0
     */
    public function saveOAuthTokens(int $serverId, array $tokenData): bool
    {
        $db    = Factory::getContainer()->get(DatabaseInterface::class);
        $query = $db->createQuery()
            ->select($db->quoteName('params'))
            ->from($db->quoteName('#__bsms_servers'))
            ->where($db->quoteName('id') . ' = ' . (int) $serverId);
        $db->setQuery($query);
        $paramsJson = $db->loadResult();

        $params = new Registry($paramsJson ?: '{}');
        $params->set('oauth_token', $tokenData);

        // Persist refresh_token separately — Google only sends it on first authorization
        if (!empty($tokenData['refresh_token'])) {
            $params->set('oauth_refresh_token', $tokenData['refresh_token']);
        } elseif ($params->get('oauth_refresh_token')) {
            // Ensure refresh token is in the token data for future use
            $tokenData['refresh_token'] = $params->get('oauth_refresh_token');
            $params->set('oauth_token', $tokenData);
        }

        // The media edit form reads this only as a connected flag, so the live
        // access token is not copied here.
        $params->set('access_token', '1');

        $paramsJson = $params->toString();
        $update     = $db->createQuery()
            ->update($db->quoteName('#__bsms_servers'))
            ->set($db->quoteName('params') . ' = :params')
            ->where($db->quoteName('id') . ' = ' . (int) $serverId)
            ->bind(':params', $paramsJson, ParameterType::STRING);
        $db->setQuery($update);
        $db->execute();

        return true;
    }

    /**
     * Remove OAuth tokens from server params.
     *
     * @param   int  $serverId  Server ID
     *
     * @return  bool  True on success
     *
     * @since   10.2.0
     */
    public function disconnectOAuth(int $serverId): bool
    {
        $db    = Factory::getContainer()->get(DatabaseInterface::class);
        $query = $db->createQuery()
            ->select($db->quoteName('params'))
            ->from($db->quoteName('#__bsms_servers'))
            ->where($db->quoteName('id') . ' = ' . (int) $serverId);
        $db->setQuery($query);
        $paramsJson = $db->loadResult();

        $params = new Registry($paramsJson ?: '{}');

        // Tell Google to drop the grant before the only copy of the refresh token goes
        $refreshToken = (string) ($params->get('oauth_refresh_token') ?: $params->get('oauth_token.refresh_token', ''));

        if ($refreshToken !== '') {
            try {
                $this->revokeOAuthToken($serverId, $refreshToken);
            } catch (\Throwable $e) {
                CwmyoutubeLogHelper::log(
                    CwmyoutubeLogHelper::LEVEL_WARNING,
                    'YouTube OAuth token revoke failed: ' . $e->getMessage(),
                    ['server_id' => $serverId]
                );
            }
        }

        self::clearOAuthParams($params);

        $paramsJson = $params->toString();
        $update     = $db->createQuery()
            ->update($db->quoteName('#__bsms_servers'))
            ->set($db->quoteName('params') . ' = :params')
            ->where($db->quoteName('id') . ' = ' . (int) $serverId)
            ->bind(':params', $paramsJson, ParameterType::STRING);
        $db->setQuery($update);
        $db->execute();

        return true;
    }

    /**
     * Revoke a refresh token at Google.
     *
     * @param   int     $serverId      Server ID
     * @param   string  $refreshToken  The refresh token to revoke
     *
     * @return  bool  True when Google accepted the revocation
     *
     * @since   __DEPLOY_VERSION__
     */
    protected function revokeOAuthToken(int $serverId, string $refreshToken): bool
    {
        $client = $this->createOAuthClient($serverId);

        if ($client === null) {
            return false;
        }

        return (bool) $client->revokeToken($refreshToken);
    }

    /**
     * Remove everything a connection stored on a server's params.
     *
     * The persistent live stream belongs to the connected account, so its id,
     * key and ingest URL go with the tokens.
     *
     * @param   Registry  $params  The server params, changed in place
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function clearOAuthParams(Registry $params): void
    {
        foreach (['oauth_token', 'oauth_refresh_token', 'access_token', 'live_stream_id', 'live_stream_key', 'live_rtmp_url'] as $key) {
            $params->remove($key);
        }
    }

    /**
     * Check whether OAuth is connected for a given server.
     *
     * @param   int  $serverId  Server ID
     *
     * @return  bool
     *
     * @since   10.2.0
     */
    public function isOAuthConnected(int $serverId): bool
    {
        return self::hasOAuthToken($this->getServerConfig($serverId));
    }

    /**
     * Whether stored server params hold an OAuth token.
     *
     * The one test of a YouTube connection, on the token saveOAuthTokens()
     * stores and disconnectOAuth() removes.
     *
     * @param   array  $params  The server's stored params.
     *
     * @return  bool  True when a token is stored
     *
     * @since   10.7.16
     */
    public static function hasOAuthToken(array $params): bool
    {
        return !empty($params['oauth_token']);
    }

    /**
     * The credentials this server has filled in, for the Servers list: its API
     * key, and its OAuth connection once a token is stored.
     *
     * @param   array  $params  The server's stored params.
     *
     * @return  string[]  Language keys, one per credential that is filled in
     *
     * @since   10.7.16
     */
    #[\Override]
    public function getConnectionBadges(array $params): array
    {
        $badges = [];

        if (static::paramsFilled($params, 'api_key')) {
            $badges[] = 'JBS_SVR_CONNECTION_API_KEY';
        }

        if (self::hasOAuthToken($params)) {
            $badges[] = 'JBS_SVR_CONNECTION_OAUTH';
        }

        return $badges;
    }

    /**
     * Handle disconnectOAuth AJAX action.
     *
     * @return  array  Response data
     *
     * @throws  \Exception
     * @since   10.2.0
     */
    protected function handleDisconnectOAuthAction(): array
    {
        $serverId = Factory::getApplication()->getInput()->getInt('server_id', 0);

        if (!$serverId) {
            return ['success' => false, 'error' => 'No server ID provided'];
        }

        $this->disconnectOAuth($serverId);

        return ['success' => true];
    }

    // ─── Capability Flags ───────────────────────────────────────────────

    /**
     * YouTube supports description sync via OAuth.
     *
     * @return  bool
     *
     * @since   10.2.0
     */
    #[\Override]
    public function supportsDescriptionSync(): bool
    {
        return true;
    }

    /**
     * YouTube supports chapter import from video descriptions.
     *
     * @return  bool
     *
     * @since   10.2.0
     */
    #[\Override]
    public function supportsChapters(): bool
    {
        return true;
    }

    /**
     * YouTube supports caption download via OAuth (Captions API).
     *
     * @return  bool
     *
     * @since   10.2.0
     */
    #[\Override]
    public function supportsCaptions(): bool
    {
        return true;
    }

    /**
     * YouTube needs an OAuth connection and remaining quota before it can
     * update a video.
     *
     * ⚠️ Deliberately inspects the stored credentials rather than calling
     * `createOAuthClient()`, which is not a read: it refreshes an expired
     * token over the network and writes the new one back to the server
     * record. This runs once per server while rendering an analytics page, so
     * it must not perform a token refresh, spend an API round trip, or write
     * anything.
     *
     * An expired-but-refreshable token still counts as ready. The refresh
     * belongs at the point of use, in `syncDescription()`, which does it
     * anyway — the question here is only whether this server has what a push
     * would need.
     *
     * @param   int  $serverId  The server record ID.
     *
     * @return  bool
     *
     * @since   10.6.0
     */
    #[\Override]
    public function isDescriptionSyncReady(int $serverId): bool
    {
        $config = $this->getServerConfig($serverId);

        // The same three things createOAuthClient() needs before it can
        // produce a usable client, checked without building one.
        if (empty($config['client_id']) || empty($config['client_secret'])) {
            return false;
        }

        if (empty($config['oauth_token'])) {
            return false;
        }

        $cost = CwmyoutubeQuota::COST_VIDEOS + CwmyoutubeQuota::COST_VIDEO_UPDATE;

        return CwmyoutubeQuota::hasQuota($serverId, $cost);
    }

    /**
     * Push a description to a YouTube video via the Data API v3.
     *
     * Requires OAuth — videos.update needs the full snippet (title, description,
     * tags, categoryId), so we fetch it first then modify the description only.
     *
     * @param   int     $mediaId      The media file ID
     * @param   string  $description  The description text
     *
     * @return  array{success: bool, error?: string}
     *
     * @since   10.2.0
     */
    #[\Override]
    public function syncDescription(int $mediaId, string $description): array
    {
        $db    = Factory::getContainer()->get(DatabaseInterface::class);
        $query = $db->createQuery()
            ->select([$db->quoteName('params'), $db->quoteName('server_id')])
            ->from($db->quoteName('#__bsms_mediafiles'))
            ->where($db->quoteName('id') . ' = ' . (int) $mediaId);
        $db->setQuery($query);
        $row = $db->loadObject();

        if (!$row) {
            return ['success' => false, 'error' => 'Media file not found'];
        }

        try {
            $params = json_decode($row->params ?? '{}', true, 512, JSON_THROW_ON_ERROR) ?: [];
        } catch (\JsonException) {
            return ['success' => false, 'error' => 'Invalid media params JSON'];
        }

        $videoId = static::extractMediaId($params['filename'] ?? '');

        if (!$videoId) {
            return ['success' => false, 'error' => 'Could not extract YouTube video ID'];
        }

        $serverId = (int) $row->server_id;
        $client   = $this->createOAuthClient($serverId);

        if (!$client || !$client->getAccessToken()) {
            return ['success' => false, 'error' => 'YouTube OAuth not connected. Connect in server settings.'];
        }

        // Quota check: videos.list (1) + videos.update (50)
        $cost = CwmyoutubeQuota::COST_VIDEOS + CwmyoutubeQuota::COST_VIDEO_UPDATE;

        if (!CwmyoutubeQuota::hasQuota($serverId, $cost)) {
            return ['success' => false, 'error' => 'YouTube daily quota exhausted'];
        }

        try {
            $youtube = new YouTube($client);

            // Fetch current video snippet (required — update replaces full snippet)
            $response = $youtube->videos->listVideos('snippet', ['id' => $videoId]);

            if (empty($response->items)) {
                CwmyoutubeQuota::recordUsage($serverId, CwmyoutubeQuota::COST_VIDEOS);

                return ['success' => false, 'error' => 'Video not found on YouTube'];
            }

            $video = $response->items[0];
            $video->getSnippet()->setDescription($description);

            $youtube->videos->update('snippet', $video);
            CwmyoutubeQuota::recordUsage($serverId, $cost);

            return ['success' => true];
        } catch (Exception $e) {
            if ($e->getCode() === 403 && CwmyoutubeQuota::isQuotaExceededError($e->getMessage())) {
                CwmyoutubeQuota::markExhausted($serverId);
            }

            return ['success' => false, 'error' => 'YouTube API error: ' . $e->getMessage()];
        } catch (\Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * YouTube supports playlist write-back via the playlists.update endpoint
     * (OAuth, youtube.force-ssl scope). The live OAuth connection is verified at
     * call time inside pushPlaylistTitle().
     *
     * @return  bool
     *
     * @since   10.3.3
     */
    #[\Override]
    public function supportsPlaylistWriteback(): bool
    {
        return true;
    }

    /**
     * YouTube can create live broadcasts. Capability only — the
     * server's Direct stream mode and the per-record opt-in are separate
     * gates enforced by the caller and re-checked in createLiveEvent().
     *
     * @return  bool
     *
     * @since   10.4.0
     */
    #[\Override]
    public function supportsLiveEvents(): bool
    {
        return true;
    }

    /**
     * Create a scheduled YouTube live broadcast via liveBroadcasts.insert
     * (Phase 1 — broadcast only; the ingestion stream and bind are
     * phase 2).
     *
     * Requires OAuth — youtube.force-ssl already covers liveBroadcasts.*,
     * so a connected server needs no re-authorisation. Re-checks the
     * server's Direct stream mode: a broadcast must never be created for a
     * restreamer-managed setup, even by a confused caller.
     *
     * @param   Input  $input  serverId, title, description, scheduledStart
     *                         (RFC3339), privacy (public|unlisted|private).
     *
     * @return  array{success: bool, broadcast_id?: string, watch_url?: string, error?: string}
     *
     * @since   10.4.0
     */
    #[\Override]
    public function createLiveEvent(Input $input): array
    {
        $serverId       = $input->getInt('serverId');
        $title          = trim($input->getString('title', ''));
        $description    = $input->getString('description', '');
        $scheduledStart = $input->getString('scheduledStart', '');
        $privacy        = $input->getCmd('privacy', 'unlisted');

        if ($serverId === 0 || $title === '' || $scheduledStart === '') {
            return ['success' => false, 'error' => Text::_('JBS_ADDON_YOUTUBE_LIVE_MISSING_INPUT')];
        }

        if (!\in_array($privacy, ['public', 'unlisted', 'private'], true)) {
            $privacy = 'unlisted';
        }

        // Defence in depth: never create a broadcast for an External /
        // restreamer server — the restreamer owns the broadcast there.
        $serverConfig = $this->getServerConfig($serverId);

        if (($serverConfig['stream_mode'] ?? 'external') !== 'direct') {
            return ['success' => false, 'error' => Text::_('JBS_ADDON_YOUTUBE_LIVE_NOT_DIRECT')];
        }

        $client = $this->createOAuthClient($serverId);

        if (!$client || !$client->getAccessToken()) {
            return ['success' => false, 'error' => Text::_('JBS_ADDON_YOUTUBE_LIVE_OAUTH_REQUIRED')];
        }

        if (!CwmyoutubeQuota::hasQuota($serverId, CwmyoutubeQuota::COST_BROADCAST_INSERT)) {
            return ['success' => false, 'error' => 'YouTube daily quota exhausted'];
        }

        try {
            $youtube = new YouTube($client);

            $snippet = new LiveBroadcastSnippet();
            $snippet->setTitle($title);
            $snippet->setScheduledStartTime($scheduledStart);

            if ($description !== '') {
                $snippet->setDescription($description);
            }

            $status = new LiveBroadcastStatus();
            $status->setPrivacyStatus($privacy);
            // Not made-for-kids by default; a church can adjust on YouTube.
            $status->setSelfDeclaredMadeForKids(false);

            $contentDetails = new LiveBroadcastContentDetails();
            // Auto-start is a per-server opt-in (phase 3): with it on,
            // the broadcast goes live the moment the encoder starts sending —
            // no Studio visit, which is the whole point for a volunteer AV
            // team. Off by default, because an encoder started early for a
            // sound check would go live early too.
            $contentDetails->setEnableAutoStart(((string) ($serverConfig['live_auto_start'] ?? '0')) === '1');
            $contentDetails->setEnableAutoStop(true);

            $broadcast = new LiveBroadcast();
            $broadcast->setSnippet($snippet);
            $broadcast->setStatus($status);
            $broadcast->setContentDetails($contentDetails);

            $response = $youtube->liveBroadcasts->insert('snippet,status,contentDetails', $broadcast);
            CwmyoutubeQuota::recordUsage($serverId, CwmyoutubeQuota::COST_BROADCAST_INSERT);

            $broadcastId = (string) $response->getId();

            $result = [
                'success'      => true,
                'broadcast_id' => $broadcastId,
                'watch_url'    => 'https://www.youtube.com/watch?v=' . $broadcastId,
            ];

            // Phase 2: bind the server's persistent ingestion stream so the
            // encoder can actually go live. The broadcast already exists at
            // this point, so stream/bind trouble degrades to a warning
            // rather than failing — the administrator can still bind in
            // YouTube Studio, and a failed save here would leak an orphaned
            // broadcast the record knows nothing about.
            try {
                $stream = $this->ensurePersistentStream($serverId, $youtube);

                if (CwmyoutubeQuota::hasQuota($serverId, CwmyoutubeQuota::COST_BROADCAST_BIND)) {
                    $youtube->liveBroadcasts->bind($broadcastId, 'id,contentDetails', ['streamId' => $stream['stream_id']]);
                    CwmyoutubeQuota::recordUsage($serverId, CwmyoutubeQuota::COST_BROADCAST_BIND);

                    $result['stream_id']  = $stream['stream_id'];
                    $result['rtmp_url']   = $stream['rtmp_url'];
                    $result['stream_key'] = $stream['stream_key'];
                } else {
                    $result['warning'] = Text::_('JBS_ADDON_YOUTUBE_LIVE_BIND_QUOTA');
                }
            } catch (\Exception $e) {
                $result['warning'] = Text::sprintf('JBS_ADDON_YOUTUBE_LIVE_BIND_FAILED', $e->getMessage());
            }

            return $result;
        } catch (Exception $e) {
            if ($e->getCode() === 403 && CwmyoutubeQuota::isQuotaExceededError($e->getMessage())) {
                CwmyoutubeQuota::markExhausted($serverId);
            }

            return ['success' => false, 'error' => 'YouTube API error: ' . $e->getMessage()];
        } catch (\Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Push a locally-authoritative playlist title to YouTube.
     *
     * Requires OAuth. playlists.update replaces the full snippet, so we fetch the
     * current snippet first then change the title only — mirroring syncDescription.
     *
     * @param   int     $serverId          The server record ID.
     * @param   string  $remotePlaylistId  The YouTube playlist ID.
     * @param   string  $title             The new title to set.
     *
     * @return  array{success: bool, error?: string}
     *
     * @since   10.3.3
     */
    #[\Override]
    public function pushPlaylistTitle(int $serverId, string $remotePlaylistId, string $title): array
    {
        if ($remotePlaylistId === '') {
            return ['success' => false, 'error' => 'Missing YouTube playlist ID'];
        }

        $client = $this->createOAuthClient($serverId);

        if (!$client || !$client->getAccessToken()) {
            return ['success' => false, 'error' => 'YouTube OAuth not connected. Connect in server settings.'];
        }

        // Quota: playlists.list (1) + playlists.update (50).
        $cost = CwmyoutubeQuota::COST_PLAYLISTS + CwmyoutubeQuota::COST_PLAYLIST_UPDATE;

        if (!CwmyoutubeQuota::hasQuota($serverId, $cost)) {
            return ['success' => false, 'error' => 'YouTube daily quota exhausted'];
        }

        try {
            $youtube = new YouTube($client);

            // Fetch current snippet (update replaces the full snippet).
            $response = $youtube->playlists->listPlaylists('snippet', ['id' => $remotePlaylistId]);

            if (empty($response->items)) {
                CwmyoutubeQuota::recordUsage($serverId, CwmyoutubeQuota::COST_PLAYLISTS);

                return ['success' => false, 'error' => 'Playlist not found on YouTube'];
            }

            $playlist = $response->items[0];
            $playlist->getSnippet()->setTitle($title);

            $youtube->playlists->update('snippet', $playlist);
            CwmyoutubeQuota::recordUsage($serverId, $cost);

            return ['success' => true];
        } catch (Exception $e) {
            if ($e->getCode() === 403 && CwmyoutubeQuota::isQuotaExceededError($e->getMessage())) {
                CwmyoutubeQuota::markExhausted($serverId);
            }

            return ['success' => false, 'error' => 'YouTube API error: ' . $e->getMessage()];
        } catch (\Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Push a locally-authoritative playlist description to YouTube.
     *
     * Requires OAuth. playlists.update replaces the full snippet, so we fetch the
     * current snippet first then change the description only — preserving the
     * remote title — mirroring pushPlaylistTitle().
     *
     * @param   int     $serverId          The server record ID.
     * @param   string  $remotePlaylistId  The YouTube playlist ID.
     * @param   string  $description       The new description to set.
     *
     * @return  array{success: bool, error?: string}
     *
     * @since   10.3.3
     */
    #[\Override]
    public function pushPlaylistDescription(int $serverId, string $remotePlaylistId, string $description): array
    {
        if ($remotePlaylistId === '') {
            return ['success' => false, 'error' => 'Missing YouTube playlist ID'];
        }

        $client = $this->createOAuthClient($serverId);

        if (!$client || !$client->getAccessToken()) {
            return ['success' => false, 'error' => 'YouTube OAuth not connected. Connect in server settings.'];
        }

        // Quota: playlists.list (1) + playlists.update (50).
        $cost = CwmyoutubeQuota::COST_PLAYLISTS + CwmyoutubeQuota::COST_PLAYLIST_UPDATE;

        if (!CwmyoutubeQuota::hasQuota($serverId, $cost)) {
            return ['success' => false, 'error' => 'YouTube daily quota exhausted'];
        }

        try {
            $youtube = new YouTube($client);

            // Fetch current snippet (update replaces the full snippet).
            $response = $youtube->playlists->listPlaylists('snippet', ['id' => $remotePlaylistId]);

            if (empty($response->items)) {
                CwmyoutubeQuota::recordUsage($serverId, CwmyoutubeQuota::COST_PLAYLISTS);

                return ['success' => false, 'error' => 'Playlist not found on YouTube'];
            }

            $playlist = $response->items[0];
            $playlist->getSnippet()->setDescription($description);

            $youtube->playlists->update('snippet', $playlist);
            CwmyoutubeQuota::recordUsage($serverId, $cost);

            return ['success' => true];
        } catch (Exception $e) {
            if ($e->getCode() === 403 && CwmyoutubeQuota::isQuotaExceededError($e->getMessage())) {
                CwmyoutubeQuota::markExhausted($serverId);
            }

            return ['success' => false, 'error' => 'YouTube API error: ' . $e->getMessage()];
        } catch (\Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Add a video to a YouTube playlist (membership write-back) via
     * playlistItems.insert. Requires OAuth (youtube.force-ssl).
     *
     * @param   int     $serverId          The server record ID.
     * @param   string  $remotePlaylistId  The YouTube playlist ID.
     * @param   string  $remoteVideoId     The YouTube video ID to add.
     *
     * @return  array{success: bool, error?: string}
     *
     * @since   10.3.3
     */
    #[\Override]
    public function addPlaylistMembership(int $serverId, string $remotePlaylistId, string $remoteVideoId): array
    {
        if ($remotePlaylistId === '' || $remoteVideoId === '') {
            return ['success' => false, 'error' => 'Missing YouTube playlist or video ID'];
        }

        $client = $this->createOAuthClient($serverId);

        if (!$client || !$client->getAccessToken()) {
            return ['success' => false, 'error' => 'YouTube OAuth not connected. Connect in server settings.', 'fatal' => true];
        }

        if (!CwmyoutubeQuota::hasQuota($serverId, CwmyoutubeQuota::COST_PLAYLIST_INSERT)) {
            return ['success' => false, 'error' => 'YouTube daily quota exhausted', 'fatal' => true];
        }

        try {
            $youtube = new YouTube($client);

            $resourceId = new ResourceId();
            $resourceId->setKind('youtube#video');
            $resourceId->setVideoId($remoteVideoId);

            $snippet = new PlaylistItemSnippet();
            $snippet->setPlaylistId($remotePlaylistId);
            $snippet->setResourceId($resourceId);

            $item = new PlaylistItem();
            $item->setSnippet($snippet);

            $youtube->playlistItems->insert('snippet', $item);
            CwmyoutubeQuota::recordUsage($serverId, CwmyoutubeQuota::COST_PLAYLIST_INSERT);

            return ['success' => true];
        } catch (Exception $e) {
            $fatal = false;

            if ($e->getCode() === 403 && CwmyoutubeQuota::isQuotaExceededError($e->getMessage())) {
                CwmyoutubeQuota::markExhausted($serverId);
                $fatal = true;
            } elseif ($e->getCode() === 401) {
                // Token revoked/expired mid-run — every further call would fail
                // identically until the admin reconnects OAuth.
                $fatal = true;
            }

            return ['success' => false, 'error' => 'YouTube API error: ' . $e->getMessage(), 'fatal' => $fatal];
        } catch (\Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Remove a video from a YouTube playlist (membership write-back) via
     * playlistItems.delete. Requires OAuth (youtube.force-ssl). The playlistItem ID
     * is not the video ID, so we first list the playlist item(s) for this video then
     * delete them. A video already absent is treated as success (idempotent).
     *
     * @param   int     $serverId          The server record ID.
     * @param   string  $remotePlaylistId  The YouTube playlist ID.
     * @param   string  $remoteVideoId     The YouTube video ID to remove.
     *
     * @return  array{success: bool, error?: string}
     *
     * @since   10.3.3
     */
    #[\Override]
    public function removePlaylistMembership(int $serverId, string $remotePlaylistId, string $remoteVideoId): array
    {
        if ($remotePlaylistId === '' || $remoteVideoId === '') {
            return ['success' => false, 'error' => 'Missing YouTube playlist or video ID'];
        }

        $client = $this->createOAuthClient($serverId);

        if (!$client || !$client->getAccessToken()) {
            return ['success' => false, 'error' => 'YouTube OAuth not connected. Connect in server settings.', 'fatal' => true];
        }

        // Quota: playlistItems.list (1) + playlistItems.delete (50).
        $cost = CwmyoutubeQuota::COST_PLAYLIST_ITEMS + CwmyoutubeQuota::COST_PLAYLIST_DELETE;

        if (!CwmyoutubeQuota::hasQuota($serverId, $cost)) {
            return ['success' => false, 'error' => 'YouTube daily quota exhausted', 'fatal' => true];
        }

        try {
            $youtube = new YouTube($client);

            // Find the playlist item(s) for this video in this playlist.
            $response = $youtube->playlistItems->listPlaylistItems('id', [
                'playlistId' => $remotePlaylistId,
                'videoId'    => $remoteVideoId,
                'maxResults' => 50,
            ]);
            CwmyoutubeQuota::recordUsage($serverId, CwmyoutubeQuota::COST_PLAYLIST_ITEMS);

            if (empty($response->items)) {
                // Already absent from the playlist — nothing to do.
                return ['success' => true];
            }

            foreach ($response->items as $item) {
                $youtube->playlistItems->delete($item->id);
                CwmyoutubeQuota::recordUsage($serverId, CwmyoutubeQuota::COST_PLAYLIST_DELETE);
            }

            return ['success' => true];
        } catch (Exception $e) {
            $fatal = false;

            if ($e->getCode() === 403 && CwmyoutubeQuota::isQuotaExceededError($e->getMessage())) {
                CwmyoutubeQuota::markExhausted($serverId);
                $fatal = true;
            } elseif ($e->getCode() === 401) {
                // Token revoked/expired mid-run — every further call would fail
                // identically until the admin reconnects OAuth.
                $fatal = true;
            }

            return ['success' => false, 'error' => 'YouTube API error: ' . $e->getMessage(), 'fatal' => $fatal];
        } catch (\Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    // ─── Import Chapters ────────────────────────────────────────────────

    /**
     * Handle importChapters AJAX action — pull chapters from YouTube video description.
     *
     * @return  array  Response data with chapters array
     *
     * @throws  \Exception
     * @since   10.2.0
     */
    protected function handleImportChaptersAction(): array
    {
        $app     = Factory::getApplication();
        $mediaId = $app->getInput()->getInt('media_id', 0);

        if (!$mediaId) {
            return ['success' => false, 'error' => 'No media ID provided'];
        }

        $db    = Factory::getContainer()->get(DatabaseInterface::class);
        $query = $db->createQuery()
            ->select([$db->quoteName('params'), $db->quoteName('server_id')])
            ->from($db->quoteName('#__bsms_mediafiles'))
            ->where($db->quoteName('id') . ' = ' . (int) $mediaId);
        $db->setQuery($query);
        $row = $db->loadObject();

        if (!$row) {
            return ['success' => false, 'error' => 'Media file not found'];
        }

        try {
            $params = json_decode($row->params ?? '{}', true, 512, JSON_THROW_ON_ERROR) ?: [];
        } catch (\JsonException) {
            return ['success' => false, 'error' => 'Invalid media params JSON'];
        }

        $videoId = static::extractMediaId($params['filename'] ?? '');

        if (!$videoId) {
            return ['success' => false, 'error' => 'Could not extract YouTube video ID'];
        }

        $serverId = (int) $row->server_id;
        $config   = $this->getServerConfig($serverId);
        $apiKey   = $config['api_key'] ?? '';

        if (empty($apiKey)) {
            return ['success' => false, 'error' => 'No YouTube API key configured'];
        }

        if (!CwmyoutubeQuota::hasQuota($serverId, CwmyoutubeQuota::COST_VIDEOS)) {
            return ['success' => false, 'error' => 'YouTube daily quota exhausted'];
        }

        try {
            $client = self::newGoogleClient();
            $client->setApplicationName('Proclaim');
            $client->setDeveloperKey($apiKey);

            $youtube  = new YouTube($client);
            $response = $youtube->videos->listVideos('snippet', ['id' => $videoId]);
            CwmyoutubeQuota::recordUsage($serverId, CwmyoutubeQuota::COST_VIDEOS);

            if (empty($response->items)) {
                return ['success' => false, 'error' => 'Video not found on YouTube'];
            }

            $description = $response->items[0]->getSnippet()->getDescription();
            $chapters    = \CWM\Component\Proclaim\Administrator\Helper\CwmaiHelper::parseYouTubeChapters($description);

            if (empty($chapters)) {
                return ['success' => false, 'error' => 'No valid chapters found in the YouTube video description. YouTube requires at least 3 chapters, the first at 0:00, each at least 10 seconds apart.'];
            }

            return ['success' => true, 'chapters' => $chapters];
        } catch (Exception $e) {
            return ['success' => false, 'error' => 'YouTube API error: ' . $e->getMessage()];
        }
    }

    // ─── Captions / Subtitles ───────────────────────────────────────────

    /**
     * Handle listCaptions AJAX action — list available caption tracks for a video.
     *
     * @return  array  Response data with tracks array
     *
     * @throws  \Exception
     * @since   10.2.0
     */
    protected function handleListCaptionsAction(): array
    {
        $app     = Factory::getApplication();
        $mediaId = $app->getInput()->getInt('media_id', 0);

        if (!$mediaId) {
            return ['success' => false, 'error' => 'No media ID provided'];
        }

        $db    = Factory::getContainer()->get(DatabaseInterface::class);
        $query = $db->createQuery()
            ->select([$db->quoteName('params'), $db->quoteName('server_id')])
            ->from($db->quoteName('#__bsms_mediafiles'))
            ->where($db->quoteName('id') . ' = ' . (int) $mediaId);
        $db->setQuery($query);
        $row = $db->loadObject();

        if (!$row) {
            return ['success' => false, 'error' => 'Media file not found'];
        }

        try {
            $params = json_decode($row->params ?? '{}', true, 512, JSON_THROW_ON_ERROR) ?: [];
        } catch (\JsonException) {
            return ['success' => false, 'error' => 'Invalid media params JSON'];
        }

        $videoId = static::extractMediaId($params['filename'] ?? '');

        if (!$videoId) {
            return ['success' => false, 'error' => 'Could not extract YouTube video ID'];
        }

        $serverId = (int) $row->server_id;
        $client   = $this->createOAuthClient($serverId);

        if (!$client || !$client->getAccessToken()) {
            return ['success' => false, 'error' => 'YouTube OAuth required for caption access. Connect in server settings.'];
        }

        if (!CwmyoutubeQuota::hasQuota($serverId, CwmyoutubeQuota::COST_CAPTIONS_LIST)) {
            return ['success' => false, 'error' => 'YouTube daily quota exhausted'];
        }

        try {
            $youtube  = new YouTube($client);
            $response = $youtube->captions->listCaptions('snippet', $videoId);
            CwmyoutubeQuota::recordUsage($serverId, CwmyoutubeQuota::COST_CAPTIONS_LIST);

            $tracks = [];

            foreach ($response->items as $item) {
                $snippet  = $item->getSnippet();
                $tracks[] = [
                    'id'        => $item->getId(),
                    'language'  => $snippet->getLanguage(),
                    'name'      => $snippet->getName(),
                    'trackKind' => $snippet->getTrackKind(),
                ];
            }

            return ['success' => true, 'tracks' => $tracks];
        } catch (Exception $e) {
            return ['success' => false, 'error' => 'YouTube API error: ' . $e->getMessage()];
        }
    }

    /**
     * Handle downloadCaption AJAX action — download a caption track as VTT.
     *
     * @return  array  Response data with file path
     *
     * @throws  \Exception
     * @since   10.2.0
     */
    protected function handleDownloadCaptionAction(): array
    {
        $app       = Factory::getApplication();
        $captionId = $app->getInput()->getString('caption_id', '');
        $mediaId   = $app->getInput()->getInt('media_id', 0);
        $srclang   = $app->getInput()->getString('srclang', 'en');
        $label     = $app->getInput()->getString('label', '');

        if (empty($captionId) || !$mediaId) {
            return ['success' => false, 'error' => 'Missing caption_id or media_id'];
        }

        $db    = Factory::getContainer()->get(DatabaseInterface::class);
        $query = $db->createQuery()
            ->select([$db->quoteName('params'), $db->quoteName('server_id'), $db->quoteName('study_id')])
            ->from($db->quoteName('#__bsms_mediafiles'))
            ->where($db->quoteName('id') . ' = ' . (int) $mediaId);
        $db->setQuery($query);
        $row = $db->loadObject();

        if (!$row) {
            return ['success' => false, 'error' => 'Media file not found'];
        }

        $serverId = (int) $row->server_id;
        $client   = $this->createOAuthClient($serverId);

        if (!$client || !$client->getAccessToken()) {
            return ['success' => false, 'error' => 'YouTube OAuth required for caption download'];
        }

        if (!CwmyoutubeQuota::hasQuota($serverId, CwmyoutubeQuota::COST_CAPTIONS_DOWNLOAD)) {
            return ['success' => false, 'error' => 'YouTube daily quota exhausted (caption download costs 200 units)'];
        }

        try {
            $youtube = new YouTube($client);

            // Download caption in VTT format
            $response = $youtube->captions->download($captionId, ['tfmt' => 'vtt']);
            CwmyoutubeQuota::recordUsage($serverId, CwmyoutubeQuota::COST_CAPTIONS_DOWNLOAD);

            // Save VTT file
            $subtitleDir = JPATH_ROOT . '/media/biblestudy/subtitles';

            // Re-check after mkdir: a concurrent request may have created it
            // between the test and the call, which is not a failure.
            if (!is_dir($subtitleDir) && !mkdir($subtitleDir, 0755, true) && !is_dir($subtitleDir)) {
                return ['success' => false, 'error' => 'Could not create the subtitle directory'];
            }

            $safeLang = preg_replace('/[^a-zA-Z0-9_-]/', '', $srclang);
            $filename = 'study' . (int) $row->study_id . '-media' . (int) $mediaId . '-' . $safeLang . '.vtt';
            $filePath = $subtitleDir . '/' . $filename;

            // The download response body contains the VTT content
            $vttContent = (string) $response->getBody();
            file_put_contents($filePath, $vttContent);

            $relativePath = 'media/biblestudy/subtitles/' . $filename;

            return [
                'success' => true,
                'src'     => $relativePath,
                'srclang' => $safeLang,
                'label'   => $label ?: $srclang,
                'kind'    => 'captions',
            ];
        } catch (Exception $e) {
            return ['success' => false, 'error' => 'YouTube API error: ' . $e->getMessage()];
        }
    }

    // ─── Push Chapters ──────────────────────────────────────────────────

    /**
     * Format chapters array as YouTube description timestamp block.
     *
     * @param   array  $chapters  Chapters from media params
     *
     * @return  string  Formatted timestamp block
     *
     * @since   10.2.0
     *
     * @deprecated  10.2.0  Use CWMAddon::formatChaptersForDescription() — same format works on all platforms
     */
    public static function formatChaptersForYouTube(array $chapters): string
    {
        return parent::formatChaptersForDescription($chapters);
    }

    /**
     * Insert a plain-text transcript as a caption track on a YouTube video.
     *
     * Uses `sync=true` so YouTube generates timecodes from the audio rather
     * than honoring any timecodes in the upload. The `sync` parameter is
     * marked deprecated in current API docs but remains functional and is
     * the only path for syncing plain-text transcripts — pre-timed captions
     * use the regular upload flow that already exists in this addon.
     *
     * @param   YouTube  $service     Authenticated YouTube service.
     * @param   string   $videoId     YouTube video id (must be owned by the
     *                                authenticated channel).
     * @param   string   $transcript  Plain-text transcript bytes.
     * @param   string   $language    BCP-47 language tag (default 'en').
     *
     * @return  string  The new caption resource id.
     *
     * @throws  Exception            Wraps the Google SDK error with the
     *                               original status code preserved.
     * @throws  \RuntimeException    For local pre-flight failures (empty
     *                               transcript, etc.).
     *
     * @since   10.3.3
     */
    public function insertTranscriptAsCaption(
        YouTube $service,
        string $videoId,
        string $transcript,
        string $language = 'en'
    ): string {
        if (trim($transcript) === '') {
            throw new \RuntimeException(Text::_('JBS_MED_GENERATE_CAPTIONS_NO_TRANSCRIPT'));
        }

        $snippet = new CaptionSnippet();
        $snippet->setVideoId($videoId);
        $snippet->setLanguage($language);
        $snippet->setName('Proclaim transcript');

        $caption = new Caption();
        $caption->setSnippet($snippet);

        $inserted = $service->captions->insert(
            'snippet',
            $caption,
            [
                'data'       => $transcript,
                'mimeType'   => 'text/plain',
                'uploadType' => 'multipart',
                'sync'       => true,
            ]
        );

        return (string) $inserted->getId();
    }

    /**
     * Poll `captions.list` until the caption leaves `syncing` status, or
     * timeout. YouTube's transcript→captions sync is eventually consistent
     * and typically takes 30–90 seconds for a sermon-length transcript.
     *
     * @param   YouTube  $service     Authenticated YouTube service.
     * @param   string   $videoId     YouTube video id.
     * @param   string   $captionId   Caption id returned by an earlier insert.
     * @param   int      $timeoutSec  Total wait budget. Defaults to 90s.
     *
     * @return  string  Final status — typically `serving`; may be `failed`
     *                  when YouTube cannot produce timecodes from the audio.
     *
     * @throws  \RuntimeException  When polling exceeds the timeout budget
     *                             without leaving `syncing`.
     *
     * @since   10.3.3
     */
    public function awaitCaptionReady(
        YouTube $service,
        string $videoId,
        string $captionId,
        int $timeoutSec = 90
    ): string {
        $deadline = time() + max(1, $timeoutSec);
        $delay    = 5;
        $status   = 'syncing';

        while (time() < $deadline) {
            $resp  = $service->captions->listCaptions('snippet', $videoId, ['id' => $captionId]);
            $items = $resp->getItems();

            if ($items === [] || $items[0] === null) {
                throw new \RuntimeException(Text::_('JBS_MED_GENERATE_CAPTIONS_TIMEOUT'));
            }

            $status = (string) $items[0]->getSnippet()->getStatus();

            if ($status !== 'syncing') {
                return $status;
            }

            sleep($delay);
        }

        throw new \RuntimeException(Text::_('JBS_MED_GENERATE_CAPTIONS_TIMEOUT'));
    }

    /**
     * Download a caption track in the requested target format.
     *
     * @param   YouTube  $service    Authenticated YouTube service.
     * @param   string   $captionId  Caption id (from insert or list).
     * @param   string   $tfmt       Target format — one of vtt|srt|sbv|scc|ttml.
     *
     * @return  string  Raw caption bytes.
     *
     * @throws  Exception  Wraps the Google SDK error with the original
     *                     status code preserved.
     *
     * @since   10.3.3
     */
    public function downloadCaption(YouTube $service, string $captionId, string $tfmt = 'vtt'): string
    {
        $response = $service->captions->download(
            $captionId,
            ['tfmt' => $tfmt, 'alt' => 'media']
        );

        // SDK returns Psr\Http\Message\ResponseInterface when alt=media.
        if (\is_object($response) && method_exists($response, 'getBody')) {
            return (string) $response->getBody();
        }

        return (string) $response;
    }

    /**
     * High-level orchestrator: insert transcript → poll until ready → download VTT.
     *
     * Returns the WebVTT bytes ready to hand to the controller's storage
     * pipeline. Translates documented Google API errors into localized
     * RuntimeException messages so the caller can echo them straight to
     * the user without leaking SDK-internal vocabulary.
     *
     * Quota cost: insert (400) + N×list (50) + download (200) ≈ 650 + 50N units.
     *
     * @param   int     $serverId    Proclaim server id whose OAuth tokens
     *                               authorize the caption operations.
     * @param   string  $videoId     YouTube video id (must be owned by the
     *                               authenticated channel).
     * @param   string  $transcript  Plain-text transcript bytes.
     * @param   string  $language    BCP-47 language tag (default 'en').
     *
     * @return  string  WebVTT body for the generated caption track.
     *
     * @throws  \RuntimeException  Localized error messages for the documented
     *                             failure modes — OAuth not connected,
     *                             channel not owned, duplicate caption,
     *                             quota exhausted, sync timeout.
     *
     * @since   10.3.3
     */
    public function generateCaptionsFromTranscript(
        int $serverId,
        string $videoId,
        string $transcript,
        string $language = 'en'
    ): string {
        $client = $this->createOAuthClient($serverId);

        if ($client === null || $client->getAccessToken() === null) {
            throw new \RuntimeException(Text::_('JBS_MED_GENERATE_CAPTIONS_OAUTH_REQUIRED'));
        }

        $service = new YouTube($client);

        try {
            $captionId = $this->insertTranscriptAsCaption($service, $videoId, $transcript, $language);
            $this->awaitCaptionReady($service, $videoId, $captionId);

            return $this->downloadCaption($service, $captionId, 'vtt');
        } catch (Exception $e) {
            $code    = (int) $e->getCode();
            $message = (string) $e->getMessage();

            // Forbidden — caller doesn't own the channel hosting the video.
            if ($code === 403 && CwmyoutubeQuota::isQuotaExceededError($message)) {
                throw new \RuntimeException(Text::_('JBS_MED_GENERATE_CAPTIONS_QUOTA'));
            }

            if ($code === 403) {
                throw new \RuntimeException(Text::_('JBS_MED_GENERATE_CAPTIONS_NOT_OWNED'));
            }

            // Caption with this language+name already exists on the video.
            if ($code === 409) {
                throw new \RuntimeException(Text::_('JBS_MED_GENERATE_CAPTIONS_DUPLICATE'));
            }

            throw new \RuntimeException($message, $code, $e);
        }
    }
}
