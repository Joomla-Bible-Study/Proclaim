<?php

/**
 * Part of Proclaim Package
 *
 * @package    Proclaim.Site
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 * */

namespace CWM\Component\Proclaim\Site\Helper;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;

// phpcs:enable PSR1.Files.SideEffects

use CWM\Component\Proclaim\Administrator\Addons\CWMAddon;
use CWM\Component\Proclaim\Administrator\Addons\Servers\Youtube\CWMAddonYoutube;
use CWM\Component\Proclaim\Administrator\Helper\Cwmhelper;
use CWM\Component\Proclaim\Administrator\Helper\CwmmediaCredit;
use CWM\Component\Proclaim\Administrator\Helper\CwmprotectedStorage;
use CWM\Component\Proclaim\Administrator\Service\HTML\CWMFancyBox;
use CWM\Component\Proclaim\Administrator\Service\HTML\CWMHtml5Inline;
use Joomla\CMS\Date\Date;
use Joomla\CMS\Factory;
use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Session\Session;
use Joomla\CMS\Uri\Uri;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\DatabaseQuery;
use Joomla\Registry\Registry;

/**
 * Joomla! Bible Study Media class.
 *
 * @since  7.0.0
 */
class Cwmmedia
{
    /**
     * @var int File Size
     *
     * @since    7.0
     */
    private int $fsize = 0;

    /**
     * Icon names that live in the Font Awesome Brands font, not Free/solid.
     *
     * The family comes from the style class, not the icon name: `.fa-brands`
     * selects "Font Awesome 6 Brands" while `.fa-solid` selects "Font Awesome 6
     * Free" at weight 900. A brand codepoint has no glyph in the Free font, so
     * `fa-solid fa-youtube` renders as tofu even though `.fa-youtube` exists and
     * carries the right codepoint.
     *
     * Extend this when a new brand icon starts being stored.
     *
     * @since   10.4.1
     */
    private const BRAND_ICONS = [
        'fa-youtube', 'fa-square-youtube', 'fa-vimeo', 'fa-vimeo-v', 'fa-square-vimeo',
        'fa-apple', 'fa-itunes', 'fa-itunes-note', 'fa-spotify', 'fa-soundcloud',
        'fa-google', 'fa-google-drive', 'fa-google-play', 'fa-facebook', 'fa-facebook-f',
        'fa-square-facebook', 'fa-twitter', 'fa-x-twitter', 'fa-instagram', 'fa-twitch',
        'fa-dropbox', 'fa-amazon', 'fa-mixcloud', 'fa-deezer', 'fa-rumble',
    ];

    /**
     * Style classes that select a non-brand family, and so must be replaced when
     * the icon turns out to be a brand.
     *
     * @since   10.4.1
     */
    private const NON_BRAND_STYLES = ['fa-solid', 'fa-regular', 'fa-light', 'fa-thin', 'fa', 'fas', 'far'];

    /**
     * Normalize a Font Awesome icon class from FA4/FA5 shorthand to FA6 canonical.
     *
     * Converts legacy DB values like "fas fa-play" or "fab fa-youtube" to their
     * FA6 equivalents ("fa-solid fa-play", "fa-brands fa-youtube"). Safe to call
     * on values that are already FA6 — returns them unchanged.
     *
     * Two rules the mapping has to honour:
     *
     * 1. ⚠️ Brands need the brand family, not `fa-solid`. `fa-solid fa-youtube`
     *    is tofu — the Free font has no glyph at that codepoint.
     * 2. Some FA4 names exist only as shims. `fa-video-camera` has no plain rule
     *    in joomla-fontawesome.css, only `.fa.fa-video-camera`, so it is renamed
     *    to the FA6 name `fa-video` rather than merely re-prefixed.
     *
     * The brand fix-up runs on the final token list, so it also repairs values
     * already stored as `fa-solid fa-youtube`.
     *
     * @param   string  $class  Icon CSS class string
     *
     * @return  string  Normalized FA6 class
     *
     * @since   10.3.0
     */
    public static function normalizeIconClass(string $class): string
    {
        // Prefix upgrades
        $class = str_replace(['fas ', 'far ', 'fab ', 'fa fa-'], ['fa-solid ', 'fa-regular ', 'fa-brands ', 'fa-solid fa-'], $class);

        // Common icon renames (FA5 → FA6 canonical)
        static $renames = [
            'fa-play-circle'          => 'fa-circle-play',
            'fa-check-circle'         => 'fa-circle-check',
            'fa-info-circle'          => 'fa-circle-info',
            'fa-exclamation-triangle' => 'fa-triangle-exclamation',
            'fa-times-circle'         => 'fa-circle-xmark',
            'fa-times'                => 'fa-xmark',
            'fa-external-link-alt'    => 'fa-up-right-from-square',
            'fa-map-marker-alt'       => 'fa-location-dot',
            'fa-file-alt'             => 'fa-file-lines',
            'fa-comment-alt'          => 'fa-comment-dots',
            'fa-calendar-alt'         => 'fa-calendar-days',
            'fa-shield-alt'           => 'fa-shield-halved',
            'fa-sync-alt'             => 'fa-arrows-rotate',
            'fa-cog'                  => 'fa-gear',
            'fa-home'                 => 'fa-house',
            'fa-shopping-cart'        => 'fa-cart-shopping',
            'fa-television'           => 'fa-tv',
            'fa-hdd'                  => 'fa-hard-drive',
            'fa-file-upload'          => 'fa-file-arrow-up',
            'fa-archive'              => 'fa-box-archive',
            'fa-bible'                => 'fa-book-bible',
            'fa-sticky-note'          => 'fa-note-sticky',
            'fa-word'                 => 'fa-file-word',
            // FA4 names with no plain FA6 rule — shim-only, so they must be renamed
            'fa-video-camera'    => 'fa-video',
            'fa-youtube-play'    => 'fa-youtube',
            'fa-youtube-square'  => 'fa-square-youtube',
            'fa-vimeo-square'    => 'fa-square-vimeo',
            'fa-facebook-square' => 'fa-square-facebook',
        ];

        $class = strtr($class, $renames);

        return self::applyBrandFamily($class);
    }

    /**
     * Force the brand family when the icon is a brand.
     *
     * Operates on whole class tokens rather than substrings: `fa-vimeo` is a
     * prefix of `fa-vimeo-v`, so a naive str_replace would corrupt one while
     * fixing the other.
     *
     * @param   string  $class  Icon CSS class string, already prefix- and rename-normalized
     *
     * @return  string  Class string whose style token is fa-brands when appropriate
     *
     * @since   10.4.1
     */
    private static function applyBrandFamily(string $class): string
    {
        $tokens = preg_split('/\s+/', trim($class), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        if ($tokens === [] || array_intersect($tokens, self::BRAND_ICONS) === []) {
            return $class;
        }

        foreach ($tokens as &$token) {
            if (\in_array($token, self::NON_BRAND_STYLES, true)) {
                $token = 'fa-brands';
            }
        }

        unset($token);

        if (!\in_array('fa-brands', $tokens, true)) {
            array_unshift($tokens, 'fa-brands');
        }

        return implode(' ', array_values(array_unique($tokens)));
    }

    /**
     *
     * @param   string  $url  url to process
     *
     * @return bool
     *
     * @since 10.0.0
     */
    public static function isExternal(string $url): bool
    {
        // Check for URLs stored without protocol (e.g., www.example.org/path or example.org/path)
        if (preg_match('/^(www\.)?[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z]{2,})+\//i', $url)) {
            // Looks like a domain - check if it's not the local site
            $root     = parse_url(Uri::root());
            $urlHost  = preg_replace('/^(www\.)?/', '', explode('/', $url)[0]);
            $rootHost = preg_replace('/^(www\.)?/', '', $root['host'] ?? '');

            // If it's a different host, it's external
            return strcasecmp($urlHost, $rootHost) !== 0;
        }

        // Check if the URL contains a website string, since it may just be a path to a local file.
        if (str_contains($url, "http") || str_contains($url, "https") || str_contains($url, "//")) {
            $components = parse_url($url);
            $root       = parse_url(Uri::root());

            // We will treat url like '/relative.php' as relative
            if (empty($components['host'])) {
                return false;
            }

            // Url host looks exactly like the local host
            if (strcasecmp($components['host'], $root['host']) === 0) {
                return false;
            }

            // Check if the URL host is a subdomain
            return strripos($components['host'], $root['host']) !== \strlen($components['host']) - \strlen($root['host']);
        }

        return false;
    }

    /**
     * Return Fluid Media row
     *
     * @param   Object                   $media     Media info
     * @param   Registry                 $params    Params
     * @param   object                   $template  Template object from Cwmparams::getTemplateparams()
     *
     * @return string|null
     *
     * @throws \Exception
     * @since 9.0.0
     */
    public function getFluidMedia(object $media, Registry $params, $template): ?string
    {
        $mediafile = null;
        $filesize  = 0;

        if (isset($media->smedia)) {
            // $smedia are the media settings for each server
            $registory = new Registry();
            $registory->loadString($media->smedia);
            $media->smedia = $registory;
        }

        // $params are the individual params for the media file record
        $registory = new Registry();
        $registory->loadString($media->params);
        $media->params = $registory;

        // Ssparams are the server parameters
        $registory = new Registry();
        $registory->loadString($media->sparams);
        $media->sparams = $registory;

        if ($media->params->get('media_use_button_icon') === '-1') {
            $imageparams = $media->smedia;
        } else {
            $imageparams = $media->params;
        }

        if ($imageparams->get('media_use_button_icon') >= 1 || (int)$params->get('simple_mode') === 1) {
            // mediaButton() has nothing to draw for media with no button setting and no recognised filename.
            $image = $this->mediaButton($imageparams, $params, $media->params) ?? '';
        } else {
            $mediaImage = (string)$imageparams->get('media_image');
            $image      = $this->useJImage(
                $mediaImage,
                $imageparams->get('media_button_text', $params->get('download_button_text', 'Audio'))
            );
        }

        // New Podcast Playlist cast Player code override option.
        $player       = $this->getPlayerAttributes($params, $media);
        $playerCode   = $this->getPlayerCode($params, $player, $image, $media);
        $downloadLink = $this->getFluidDownloadLink($media, $params, $template);

        // Generate a popout link for inline HTML5 audio/video players.
        // Moved out of CWMHtml5Inline::render() so it can be placed alongside
        // the download link in a row below the player (instead of inline with it).
        $popoutLink      = '';
        $filename        = (string) ($media->params->get('filename') ?? '');
        $isVideoPlatform = substr_count($filename, 'youtube') || substr_count($filename, 'youtu.be')
            || substr_count($filename, 'vimeo.com')
            || substr_count($filename, 'wistia.com') || substr_count($filename, 'wistia.net')
            || substr_count($filename, 'resi.io');
        // player 7 (compact audio) is internal-only now — no longer selectable,
        // but still produced by the playlist path and stored rows, so it stays
        // alongside player 1 here.
        $isHtml5Inline = ((int) $player->player === 7 || (int) $player->player === 1)
            && (int) $player->type === 2;

        if ($isHtml5Inline && !$isVideoPlatform && $params->get('media_popout_yes', true)) {
            $popoutText = $params->get('media_popout_text', Text::_('JBS_CMN_POPOUT'));

            if ($popoutText) {
                $tId          = Factory::getApplication()->getInput()->getInt('t', 1);
                $popoutWidth  = (int) $player->playerwidth + 20;
                $popoutHeight = (int) $player->playerheight + (int) $params->get('popupmargin', 50);
                $popoutLink   = '<a href="#"'
                    . ' title="' . htmlspecialchars($popoutText, ENT_QUOTES, 'UTF-8') . '"'
                    . " onclick=\"window.open('index.php?option=com_proclaim&amp;player="
                    . (int) $player->player . '&amp;view=cwmpopup&amp;t=' . $tId
                    . '&amp;mediaid=' . (int) $media->id
                    . "&amp;tmpl=component', 'newwindow', 'width="
                    . $popoutWidth . ',height=' . $popoutHeight . "'); return false\">"
                    . '<span class="fa-solid fa-up-right-from-square" aria-hidden="true"></span>'
                    . '</a>';
            }
        }

        $link_type = 0;

        if ($media->params->get('link_type') === '0' || $media->params->get('link_type')) {
            $link_type = $media->params->get('link_type', 3);
        } elseif ($params->get('download_show') !== '0' && !$media->params->get('link_type')) {
            $link_type = 3;
        }

        if ($params->get('simple_mode') === '1') {
            $link_type = 3;
        }

        // Podcast playlist mode forces a direct link.
        if ($params->get('pcplaylist')) {
            $link_type = 0;
        }

        $filesize = '';

        if ($link_type < 2 && $params->get('show_filesize') > 0) {
            $file_size = (int)$media->params->get('size', 0);

            if ($file_size > 1) {
                $file_size = $this->convertFileSize($file_size, $params, $media);
                $filesize  = '<span class="JBSMFilesize text-body-secondary small ms-1" style="white-space:nowrap;">' .
                $file_size . '</span>';
            }
        }

        switch ($link_type) {
            case 0:
                $mediafile = $playerCode;
                break;

            case 1:
                if ($downloadLink || $popoutLink) {
                    $actions   = '<div class="d-flex align-items-center gap-2">'
                        . $popoutLink . $downloadLink . $filesize . '</div>';
                    $mediafile = '<div class="d-flex flex-column gap-1">' . $playerCode . $actions . '</div>';
                } else {
                    $mediafile = $playerCode;
                }
                break;

            case 2:
                $mediafile = $downloadLink;
                break;

            case 3:
                if ($popoutLink) {
                    $actions   = '<div class="d-flex align-items-center gap-2">' . $popoutLink . $downloadLink . '</div>';
                    $mediafile = '<div class="d-flex flex-column gap-1">' . $playerCode . $actions . '</div>';
                } else {
                    $mediafile = $playerCode . $downloadLink;
                }
                break;
        }

        // An inline player shows its credit under it; a popup shows it with the player there
        if ((string) $mediafile !== '' && (int) $player->type === 2 && (int) $link_type !== 2) {
            $mediafile .= CwmmediaCredit::render($media->params);
        }

        return $mediafile;
    }

    /**
     * Get the button and/or icon for the media.
     *
     * @param   Registry  $imageparams  ?
     * @param   Registry  $params       ?
     * @param   object    $media        Media Object
     *
     * @return ?string
     *
     * @since 9.0.0
     */
    public function mediaButton(Registry $imageparams, Registry $params, object $media): ?string
    {
        $mediaimage = null;
        $button     = self::escape($imageparams->get('media_button_type', 'btn-link'));
        $buttontext = self::escape($imageparams->get('media_button_text', 'Audio'));

        if ($imageparams->get('media_button_color')) {
            $color = 'style="background-color:' . self::escape($imageparams->get('media_button_color')) . ';"';
        } else {
            $color = '';
        }

        switch ($imageparams->get('media_use_button_icon')) {
            case 1:
                // Button only
                $mediaimage = '<span class="btn ' . $button . '" title="' . $buttontext . '" ' . $color . '>' . $buttontext . '</span>';
                break;
            case 2:
                // Button and icon (text before icon)
                if ($imageparams->get('media_icon_type') === '1') {
                    $icon = self::escape($imageparams->get('media_custom_icon'));
                } else {
                    $icon = self::escape(self::normalizeIconClass($imageparams->get('media_icon_type', 'fa-solid fa-play')));
                }

                $mediaimage = '<span class="btn ' . $button . '" title="' . $buttontext . '" ' . $color . '>' .
                    $buttontext . ' <span class="' . $icon . '"></span></span>';
                break;
            case 3:
                // Icon only
                if ($imageparams->get('media_icon_type') === '1') {
                    $icon = self::escape($imageparams->get('media_custom_icon'));
                } else {
                    $icon = self::escape(self::normalizeIconClass($imageparams->get('media_icon_type', 'fa-solid fa-play')));
                }

                $mediaimage = '<span class="' . $icon . '" title="' . $buttontext . '"></span>';
                break;
        }

        if ($params->get('simple_mode') === '1') {
            $filename = $media->get('filename');

            switch ($filename) {
                case preg_match('/(youtube.com|youtu.be)/', $filename) === 1:
                    $mediaimage = '<span class="fa-brands fa-youtube" title="YouTube"></span>';
                    break;

                case preg_match('/(vimeo.com)/', $filename) === 1:
                    $mediaimage = '<span class="fa-brands fa-vimeo-v" title="Vimeo"></span>';
                    break;

                case preg_match('/(wistia.com|wistia.net)/', $filename) === 1:
                    $mediaimage = '<span class="fa-solid fa-circle-play" title="Wistia"></span>';
                    break;

                case preg_match('/(resi.io)/', $filename) === 1:
                    $mediaimage = '<span class="fa-solid fa-video" title="Resi"></span>';
                    break;

                case preg_match('/(pdf|PDF)/', $filename) === 1:
                    $mediaimage = '<span class="fa-solid fa-file-pdf" title="PDF"></span>';
                    break;

                case preg_match('/(mp3|MP3)/', $filename) === 1:
                    $mediaimage = '<span class="fa-solid fa-play" title="Audio"></span>';
                    break;

                case preg_match('/(mp4|MP4)/', $filename) === 1:
                case preg_match('/(m4v|M4V)/', $filename) === 1:
                    $mediaimage = '<span class="fa-solid fa-tv" title="Video"></span>';
                    break;

                case preg_match('/(pptx|ppt|PPTX|PPT)/', $filename) === 1:
                    $mediaimage = '<span class="fa-solid fa-file-powerpoint" title="Powerpoint"></span>';
                    break;
                case preg_match('/(docx|DOCX)/', $filename) === 1:
                    $mediaimage = '<span class="fa-solid fa-file-word" title="Word"></span>';
                    break;
                default:
                    $mediaimage = '<span class="fa-solid fa-file" title="' . self::escape($filename) . '"></span>';
                    break;
            }
        }

        return $mediaimage;
    }

    /**
     * Use JImage to create images
     *
     * @param   string  $path  Path to file
     * @param   string  $alt   Accessibility string
     *
     * @return string
     *
     * @since 9.0.0
     */
    public function useJImage(string $path, string $alt): string
    {
        if (!$path) {
            return $alt;
        }

        $image = Cwmimages::getImagePath($path);

        if (empty($image->path)) {
            return $alt;
        }

        return Cwmimages::renderPicture($image, $alt);
    }

    /**
     * Set up Player Attributes
     *
     * @param   Registry  $params  Params
     * @param   object    $media   Media info
     *
     * @return object
     *
     * @since 9.0.0
     */
    public function getPlayerAttributes(Registry $params, object $media): object
    {
        $player               = new \stdClass();
        $player->playerwidth  = $params->get('player_width');
        $player->playerheight = $params->get('player_height');

        if ($media->params->get('playerheight')) {
            $player->playerheight = $media->params->get('playerheight');
        }

        if ($media->params->get('playerwidth')) {
            $player->playerwidth = $media->params->get('playerwidth');
        }

        /**
         * @desc Players - from Template:
         * First, we check to see if in the template the user has set to use the HTML5 player for all media. This can be overridden by itemparams
         * popuptype = whether AVR should be a window or a lightbox (handled in AVR code)
         * internal_popup = whether direct or HTML5 player should be a popup/new window or inline
         * From media file:
         * player 0 = direct link (browser handles), 1 = HTML5 player, 4 = Docman, 5 = article, 6 = Virtuemart, 8 = embed code, 100 = use global
         * internal_popup 1 = popup/new window, 2 = inline, 3 = squeezebox
         *
         * Deprecated players (migrated to 1 on install): 3 = AV plugin, 7 = legacy
         * Get the $player->player: 0 = direct link, 1 = HTML5 player, 2 = AVR (unsupported),
         * 4 = Docman, 5 = article, 6 = Virtuemart, 8 = embed code
         * $player->type 1 = popup/new window, 2 = inline, 3 = use global settings (from params)
         */
        $player->player   = 0;
        $item_mediaplayer = (int)$media->params->get('player');

        // Check to see if the item player is set to 100 - that means use global settings which comes from $params
        if ($item_mediaplayer === 100) {
            // Player is set from the $params
            $player->player = $params->get('media_player', '0');
        } elseif ($params->get('pcplaylist')) {
            // Internal-only: player 7 is the compact audio render mode. It is no
            // longer a selectable player option, but the series-podcast page
            // forces it here and stored 9.x rows still carry it, so the player 7
            // branches below stay. Do not remove without repointing this.
            $player->player = 7;
        } elseif ($media->params->get('player', null) !== null) {
            $player->player = (int)$media->params->get('player');
        } else {
            $player->player = (int)$params->get('player', 0);
        }

        // @deprecated 10.1.0 Player type 3 mapped to 2 (AllVideos). Will be removed in 11.0.0.
        if ($player->player === 3) {
            $player->player = 2;
        }

        // @deprecated 10.1.0 Legacy docMan_id/article_id/virtueMart_id player overrides.
        //             Use core server addons (DOCman, Article, VirtueMart) instead.
        //             Will be removed in 11.0.0.
        if ((int)$params->get('docMan_id') !== 0) {
            $player->player = 4;
        }

        if ($params->get('article_id') > 0) {
            $player->player = 5;
        }

        if ($params->get('virtueMart_id') > 0) {
            $player->player = 6;
        }

        $player->type = 1;

        // This is the global parameter set in Template Display settings
        $param_playertype = $params->get('internal_popup', 1);

        if ($params->get('pcplaylist', false)) {
            $item_playertype = 2;
        } else {
            $item_playertype = $params->get('popup');
        }

        if ($param_playertype && !$media->params->get('popup') && !$params->get('pcplaylist', false)) {
            $player->type = $param_playertype;
        } else {
            $player->type = $media->params->get('popup');
        }

        switch ($item_playertype) {
            case 3:
                $player->type = $param_playertype;
                break;

            case 2:
                $player->type = 2;
                break;

            case 1:
                $player->type = 1;
                break;
        }

        return $player;
    }

    /**
     * Setup Player Code.
     *
     * @param   Registry  $params  Params are the merged system and items.
     * @param   object    $player  Player code
     * @param   String    $image   Image info
     * @param   object    $media   Media
     *
     * @return string
     *
     * @throws \Exception
     * @since 9.0.0
     */
    public function getPlayerCode(Registry $params, object $player, string $image, object $media): string
    {
        // Merging the item params into the global.
        $params = clone $params;
        $params->merge($media->params);

        $input      = Factory::getApplication()->getInput();
        $template   = $input->getInt('t', '1');
        $colorStyle = ($media->params->get("media_button_color")) ? ' style="color:' . self::escape($media->params->get("media_button_color")) . '"' : '';

        // Here we get more information about the particular media file
        $filesize = $this->getFluidFilesize($media, $params);

        $path = Cwmhelper::mediaBuildUrl($media->sparams->get('path'), $params->get('filename'), $params, true);

        // ⚠️ A file in the protected directory cannot be fetched by the browser
        // — the web server is configured to refuse it, which is the whole point
        // of putting it there. Play it through Proclaim instead, which serves
        // the same bytes after the same access check.
        //
        // Keyed on where the file actually is, not on a server setting: the
        // per-server option governs whether files may be *moved* there, and a
        // file already in the directory has to play whatever that option says.
        // Everything outside it keeps the direct URL it has always had.
        if (CwmprotectedStorage::holds($path)) {
            $path = Route::_(
                'index.php?option=com_proclaim&task=cwmsermons.stream&id=' . (int) $media->id,
                false
            );
        }

        switch ($player->player) {
            case 0: // Direct
                $playercode = '';

                switch ($player->type) {
                    case 2: // New window - popup code added here because new window code does not work (Tom 10-12-2022)
                        $return     = base64_encode($path);
                        self::useMediaPopupScript();
                        $playercode = '<a href="index.php?option=com_proclaim&amp;' .
                            'task=Cwmsermons.playHit&amp;return=' . $return . '&amp;' . Session::getFormToken(
                            ) . '=1" data-proclaim-popup="1" title="' .
                            self::escape($media->params->get("media_button_text") . ' - ' . $media->comment . ' ' . $filesize)
                            . '">' . $image . '</a>';
                        break;

                    case 3: // Squeezebox view
                        return $this->renderSB($media, $params, $player, $image, $path);

                    case 1: // Popup window
                        CWMFancyBox::framework();
                        self::useMediaPopupScript();
                        $playercode = "<a $colorStyle href=\"index.php?option=com_proclaim&amp;player="
                            . (int) $params->get('player') .
                            "&amp;view=cwmpopup&amp;t=" . $template . "&amp;mediaid=" . (int) $media->id . "&amp;tmpl=component\"" .
                            " data-proclaim-popup=\"1\" data-popup-width=\"" . self::escape($player->playerwidth) . "\" data-popup-height=\"" . self::escape($player->playerheight) . "\"" .
                            "  class=\"jbsmplayerlink playhit\" data-id=\"" . (int) $media->id . "\">"
                            . $image . "</a>";
                        break;
                }

                return $playercode;

                // case 7 (compact audio) is internal-only now — de-listed from the
                // UI but still forced by the playlist path and carried by stored
                // rows, so it shares the internal player's rendering.
            case 7:
            case 1: // Internal
                $playercode = '';

                switch ($player->type) {
                    case 3: // Squeezebox view
                        return $this->renderSB($media, $params, $player, $image, $path);

                    case 2: // Inline
                        CWMFancyBox::framework();

                        if ($player->player === 7) {
                            $player->playerheight    = '40';
                            $player->boxplayerheight = '40';
                            $player->mp3             = true;

                            if ($player->playerwidth <= '259') {
                                $player->playerwidth = null;
                            }
                        }

                        // Addon-owned rendering: resolve URL to addon, let it build embed + HTML
                        $addon = CWMAddon::resolveForUrl($path);

                        if ($addon) {
                            $playercode = $addon->renderInlinePlayer($path, $params, $media->id);
                        }

                        if (empty($playercode)) {
                            $playercode = CWMHtml5Inline::render($media, $params, $player, false, $template);
                        }

                        break;

                    case 1: // Popup
                        CWMFancyBox::framework();
                        // Add space for a pop-up window
                        $diff                 = $params->get('player_width') - $params->get('playerwidth');
                        $player->playerwidth += abs($diff) + 10;
                        $player->playerheight += $params->get('popupmargin', '50');
                        self::useMediaPopupScript();
                        $playercode           = "<a $colorStyle href=\"index.php?option=com_proclaim&amp;player="
                            . (int) $player->player
                            . "&amp;view=cwmpopup&amp;t=" . $template . "&amp;mediaid=" . (int) $media->id . "&amp;tmpl=component\""
                            . " data-proclaim-popup=\"1\" data-popup-width=\"" . self::escape($player->playerwidth)
                            . "\" data-popup-height=\"" . self::escape($player->playerheight) . "\""
                            . " class=\"jbsmplayerlink playhit\" data-id=\"" . (int) $media->id . "\">" . $image . "</a>";
                        break;
                }

                return $playercode;

                // @deprecated 10.1.0 AllVideos player types. Use the Embed server addon instead.
                //             Will be removed in 11.0.0.
            case 2: // All Videos Reloaded
            case 3:
                $playercode = '';

                switch ($player->type) {
                    case 1: // This goes to the popup view
                        CWMFancyBox::framework();
                        self::useMediaPopupScript();
                        $playercode = "<a $colorStyle href=\"index.php?option=com_proclaim"
                            . "&amp;view=cwmpopup&amp;player=3&amp;t=" . $template .
                            "&amp;mediaid=" . (int) $media->id . "&amp;tmpl=component\""
                            . " data-proclaim-popup=\"1\" data-popup-width=\"" . self::escape($player->playerwidth)
                            . "\" data-popup-height=\"" . self::escape($player->playerheight) . "\""
                            . " class=\"jbsmplayerlink playhit\" data-id=\"" . (int) $media->id . "\">" . $image . "</a>";
                        break;

                    case 2: // This plays the video inline
                        $mediacode  = $this->getAVmediacode($media->mediacode, $media);
                        $playercode = HTMLHelper::_('content.prepare', $mediacode);
                        break;
                }

                return $playercode;

                // @deprecated 10.1.0 Legacy player types 4/5/6. Use DOCman, Article, VirtueMart
                //             server addons instead. Will be removed in 11.0.0.
            case 4: // Docman
                return $this->getDocman($media, $image);

            case 5: // Article
                return $this->getArticle($media, $image);

            case 6: // Virtuemart
                return $this->getVirtuemart($media, $image);

            case 8: // Embed code
                CWMFancyBox::framework();

                self::useMediaPopupScript();

                return "<a $colorStyle href=\"index.php?option=com_proclaim"
                    . "&amp;view=cwmpopup&amp;player=8&amp;t=" . $template .
                    "&amp;mediaid=" . (int) $media->id . "&amp;tmpl=component\""
                    . " data-proclaim-popup=\"1\" data-popup-width=\"" . self::escape($player->playerwidth)
                    . "\" data-popup-height=\"" . self::escape($player->playerheight) . "\""
                    . " class=\"jbsmplayerlink playhit\" data-id=\"" . (int) $media->id . "\">" . $image . "</a>";
        }

        return false;
    }

    /**
     * return $table
     *
     * @param   Object    $media   Media info
     * @param   Registry  $params  Params
     *
     * @return string file size with format
     *
     * @since 9.0.0
     */
    public function getFluidFilesize(object $media, Registry $params): string
    {
        $filesize = 0;

        // Check whether we need to look up the file size. By looking at whether the download is set.
        if ($media->params->get('link_type') === '0') {
            $this->fsize = $filesize;

            return $this->fsize;
        }

        $file_size = (int) $media->params->get('size', '0');

        if ($file_size > 1) {
            $file_size = $this->convertFileSize($file_size, $params, $media);
        }

        return (string) $file_size;
    }

    /**
     * Build File Size String Display
     *
     * @param   int       $file_size  Size of the file
     * @param   Registry  $params     Registry of parameters
     * @param   Object    $media      Media info
     *
     * @return string
     *
     * @since 10.0.0
     */
    public function convertFileSize(int $file_size, Registry $params, object $media): string
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB', 'PB'];

        $file_size = max($file_size, 0);
        $pow       = $file_size > 0 ? floor(log($file_size, 1024)) : 0;
        $pow       = min($pow, \count($units) - 1);

        $file_size /= 1024 ** $pow;

        $file_size_results = round($file_size, 2) . ' ' . $units[$pow];

        switch ($params->get('show_filesize')) {
            case 2:
                $file_size_results = $media->comment;
                break;
            case 3:
                if ($media->comment) {
                    $file_size_results = $media->comment;
                }
                break;
        }

        return $file_size_results;
    }

    /**
     * Render the Fancybox (lightbox) popup for a media item.
     *
     * @param   object    $media   Media
     * @param   Registry  $params  Params.
     * @param   object    $player  Player settings
     * @param   string    $image   The image
     * @param   string    $path    The path to the media
     *
     * @return string
     *
     * @since 9.1.2
     */
    public function renderSB(
        object $media,
        Registry $params,
        object $player,
        string $image,
        string $path
    ): string {
        CWMFancyBox::framework();

        if ($params->get('media_popout_yes', true)) {
            $popout = $params->get('media_popout_text', Text::_('JBS_CMN_POPOUT'));
        } else {
            $popout = '';
        }

        // Get popup header and footer text
        $headerText = htmlspecialchars($this->getPopupHeader($media, $params), ENT_QUOTES, 'UTF-8');
        $footerText = htmlspecialchars($this->getPopupFooter($media, $params), ENT_QUOTES, 'UTF-8');

        // Addon-owned rendering: resolve URL to addon for fancybox link
        $addon = CWMAddon::resolveForUrl($path);

        if ($addon) {
            return $addon->renderFancyboxLink($path, $params, $media->id, $image, $headerText, $footerText);
        }

        // Player attributes read by the Fancybox player (see media/js/fancybox.js).
        // These were the player_* fallbacks behind the retired jwplayer_* params;
        // the install migration carries any customised jwplayer value across to
        // the matching player_* key, so reading player_* directly here loses
        // nothing while dropping the JW Player names.
        $posterImage = $params->get('player_image', '');
        $muteOnStart = $params->get('player_mute', 'false');
        $logoImage   = $params->get('player_logo', '');
        $logoLink    = $params->get('player_logolink', Uri::base());

        // href is the media itself, not a javascript: placeholder: Fancybox reads
        // data-src and intercepts the click, and without JS the file is still
        // reachable rather than the control being inert.
        return '<a href="' . self::escape($path) . '" data-src="' . self::escape($path) . '" data-id="' . (int) $media->id
            . '" id="' . (int) $media->id . '" class="fancybox_player hitplay" potext="' . self::escape($popout)
            . '" ptype="' . self::escape($player->player) . '" pwidth="' . self::escape($player->playerwidth)
            . '" pheight="' . self::escape($player->playerheight) . '" autostart="' . self::escape($params->get('autostart', false))
            . '" controls="' . self::escape($params->get('controls')) . '" data-header="' . $headerText
            . '" data-footer="' . $footerText . '" data-image="' . self::escape($posterImage)
            . '" data-mute="' . self::escape($muteOnStart) . '" data-logo="' . self::escape($logoImage)
            . '" data-logolink="' . self::escape($logoLink) . '">' . $image . '</a>';
    }

    /**
     * Return AVMedia Code.
     *
     * @param   string  $mediacode  Media string
     * @param   object  $media      Media info
     *
     * @return string
     *
     * @deprecated  10.1.0  AllVideos support is no longer maintained.
     *              Use the Embed server addon for custom embed codes.
     *              Will be removed in 11.0.0.
     *
     * @since 9.0.0
     */
    public function getAVmediacode(string $mediacode, object $media): string
    {
        $bracketpos   = strpos($mediacode, '}');
        $bracketend   = strpos($mediacode, '{', $bracketpos);
        $dashposition = strpos($mediacode, '-', $bracketpos);
        $isonlydash   = substr_count($mediacode, '}-{');

        if ($isonlydash) {
            $mediacode = substr_replace(
                $mediacode,
                'https://' . Cwmhelper::mediaBuildUrl($media->spath, $media->filename, null),
                $dashposition,
                1
            );
        } elseif ($dashposition) {
            $mediacode = substr_replace(
                $mediacode,
                Cwmhelper::mediaBuildUrl($media->spath, $media->filename, null),
                $bracketend - 1,
                1
            );
        }

        return $mediacode;
    }

    /**
     * Return Docman Media
     *
     * @param   object  $media  Media
     * @param   string  $image  Image
     *
     * @return string
     *
     * @deprecated  10.1.0  Use the DOCman server addon instead.
     *              Legacy servers will be removed in 11.0.0.
     *
     * @throws \Exception
     * @since 9.0.0
     */
    public function getDocman(object $media, string $image): string
    {
        return '<a href="index.php?option=com_docman&amp;view=document&amp;slug=' .
            (int) $media->docMan_id . '" alt="' . self::escape($media->malttext . ' - ' . $media->comment) .
            '" target="' . self::escape($media->special) . '">' . $image . '</a>';
    }

    /**
     * Return Articles.
     *
     * @param   object  $media  Media
     * @param   string  $image  Image
     *
     * @return string
     *
     * @deprecated  10.1.0  Use the Article server addon instead.
     *              Legacy servers will be removed in 11.0.0.
     *
     * @since 9.0.0
     */
    public function getArticle(object $media, string $image): string
    {
        return '<a href="index.php?option=com_content&amp;view=article&amp;id=' . (int) $media->article_id . '"
		target="' . self::escape($media->special) . '">' . $image . '</a>';
    }

    /**
     * Set up Virtumart if Virtumart is installed.
     *
     * @param   object  $media  Media
     * @param   string  $image  Image
     *
     * @return string
     *
     * @deprecated  10.1.0  Use the VirtueMart server addon instead.
     *              Legacy servers will be removed in 11.0.0.
     *
     * @since 9.0.0
     */
    public function getVirtuemart(object $media, string $image): string
    {
        return '<a class="playhit" data-id="' . (int) $media->id
            . '" href="index.php?option=com_virtuemart&amp;view=productdetails&amp;virtuemart_product_id=' .
            (int) $media->virtueMart_id . '" target="' . self::escape($media->special) .
            '">' . $image . '</a>';
    }

    /**
     * Return download link
     *
     * @param   Object                   $media     Media
     * @param   Registry                 $params    Params
     * @param   object                   $template  Template object from Cwmparams::getTemplateparams()
     *
     * @return string
     *
     * @throws \Exception
     * @since 9.0.0
     */
    public function getFluidDownloadLink(object $media, Registry $params, $template): string
    {
        // Remove the download option from video platform URLs (YouTube, Vimeo, Wistia, Resi)
        $filename  = $media->params->get('filename') ?? '';
        $link_type = 0;

        if (substr_count($filename, 'youtube') || substr_count($filename, 'youtu.be') ||
            substr_count($filename, 'vimeo.com') ||
            substr_count($filename, 'wistia.com') || substr_count($filename, 'wistia.net') ||
            substr_count($filename, 'resi.io')) {
            return '';
        }

        $downloadLink = '';

        if ($params->get('download_use_button_icon') >= 2 && $params->get('simple_mode') === '1') {
            $download_image = $this->downloadButton($params);
        } elseif ($params->get('default_download_image')) {
            $d_image        = $params->get('default_download_image');
            $download_image = $this->useJImage($d_image, Text::_('JBS_MED_DOWNLOAD'));
        } else {
            $download_image = $this->downloadButton($params);
        }

        if ($media->params->get('link_type')) {
            $link_type = $media->params->get('link_type');
        }

        if (
            ($params->get('download_show')
                && (!$media->params->get('link_type')))
        ) {
            $link_type = 2;
        }

        if ($link_type > 0) {
            // ⚠️ aria-label on the anchor, not a title on whatever it wraps.
            // The name of a link comes from its contents, and every branch here
            // wraps an icon whose own title does not reliably become that name.
            // Naming the anchor means no future change to the image can leave
            // the link nameless again.
            $downloadLink = '<a style="color: #5F5A58;" aria-label="'
                . htmlspecialchars(Text::_('JBS_MED_DOWNLOAD'), ENT_QUOTES, 'UTF-8')
                . '" href="index.php?option=com_proclaim&amp;view=Cwmsermon&amp;id=' .
                $media->study_id . '&amp;mid=' . $media->id . '&amp;task=Cwmsermon.download">' . $download_image . '</a>';

            // Check to see if they want to use a popup
            $app   = Factory::getApplication();
            $input = $app->getInput();
            $opt   = $input->get('option');

            if (($opt === 'com_proclaim') && $params->get('useterms') > 0) {
                $downloadLink = '<a style="color: #5F5A58;" aria-label="'
                    . htmlspecialchars(Text::_('JBS_MED_DOWNLOAD'), ENT_QUOTES, 'UTF-8')
                    . '" href="#modal-test-modal" data-bs-toggle="modal" ' .
                    'class="btn btn-default btn-small btn-sm">' . $download_image . '</a>';
                $modalParams  = [
                    'title'       => Text::_('JBS_TERMS_TITLE'),
                    'closeButton' => true,
                    'height'      => '300px',
                    'width'       => '300px',
                    'backdrop'    => 'static',
                    'keyboard'    => true,
                    'modalWidth'  => 30,
                    'bodyHeight'  => 30,
                    'footer'      => '<div class="alert alert-secondary">' . Text::_('JBS_TERMS_FOOTER') . '</div>',
                ];

                $modalBody = '<div class="alert alert-success">' . $params->get('terms') .
                    '<a style="color: #5F5A58;" href="index.php?option=com_proclaim&task=Cwmsermons.download&id=' .
                    $media->study_id . '&mid=' . $media->id . '">'
                    . Text::_('JBS_CMN_CONTINUE_TO_DOWNLOAD') . '</a></div>';

                $downloadLink .= HTMLHelper::_('bootstrap.renderModal', 'modal-test-modal', $modalParams, $modalBody);
            }
        }

        return $downloadLink;
    }

    /**
     * Get the download button and/or icon.
     *
     * @param   Registry  $download  ?
     *
     * @return string|null
     *
     * @since 9.0.0
     */
    public function downloadButton(Registry $download): ?string
    {

        // btn-primary, not btn-outline-primary. Three things disagreed with that
        // outline default: the settings form offers only solid variants, so it
        // could not be chosen or restored; the setup wizard already writes
        // btn-primary for new sites; and download_button_color emits an inline
        // background-color, which fills in the very thing an outline button is.
        //
        // The combination was also unreadable. Registry::get() treats a stored
        // empty string as unset, so every site that never picked a variant got
        // the outline default -- and with the form's default colour saved, that
        // rendered #0a58ca on black, 3.26:1. As a solid button the label is
        // white on black instead.
        $button        = $download->get('download_button_type', 'btn-primary');
        $buttonText    = $download->get('download_button_text', 'Audio');
        $textSize      = $download->get('download_icon_text_size', '24');

        // ⚠️ A rendered default, not null. The switch below only answers 2, 3
        // and 4, and `download_use_button_icon` is not written by the installer
        // -- so a site that never chose a style matched no case and this
        // returned null. The caller wraps the result in an anchor, so that site
        // served `<a href="…"></a>`: zero-sized, invisible to a mouse, and an
        // unlabelled stop in the tab order for everyone else.
        $downloadImage = '<span class="fa-solid fa-circle-chevron-down" title="'
            . htmlspecialchars((string) $buttonText, ENT_QUOTES, 'UTF-8')
            . '" style="font-size:' . $textSize . 'px;"></span>';

        if ($download->get('download_button_color')) {
            $color = 'style="background-color:' . $download->get('download_button_color') . ';"';
        } else {
            $color = '';
        }

        switch ($download->get('download_use_button_icon')) {
            case 2:
                // Button only
                $downloadImage = '<button class="btn ' . $button . '" title="' . $buttonText . '" ' . $color . '>' . $buttonText . '</button>';
                break;
            case 3:
                // Button and icon
                if ($download->get('download_icon_type') === '1') {
                    $icon = $download->get('download_custom_icon');
                } else {
                    $icon = $download->get('download_icon_type', 'fa-solid fa-play');
                }

                $downloadImage = '<button class="btn ' . $button . '" title="' . $buttonText . '" ' . $color . '><span class="' .
                    $icon . '" title="' . $buttonText . '" style="font-size:' . $textSize . 'px;"></span></button>';
                break;
            case 4:
                // Icon only
                if ($download->get('download_icon_type') === '1') {
                    $icon = $download->get('download_custom_icon');
                } else {
                    $icon = $download->get('download_icon_type', 'fa-solid fa-play');
                }

                $downloadImage = '<span class="' . $icon . '" title="' . $buttonText . '" style="font-size:' . $textSize . 'px;"></span>';
                break;
        }

        if ($download->get('simple_mode') === '1') {
            $downloadImage = '<span class="fa-solid fa-circle-chevron-down" title="download" style="font-size: 24px;"></span>';
        }

        return $downloadImage;
    }

    /**
     * Update Hit count for plays.
     *
     * @param   int  $id  ID to apply the hit to.
     *
     * @return bool
     *
     * @since 9.0.0
     */
    public function hitPlay(int $id): bool
    {
        $db    = Factory::getContainer()->get(DatabaseInterface::class);
        $query = $db->createQuery();
        $query->update($db->quoteName('#__bsms_mediafiles'))
            ->set($db->quoteName('plays') . ' = ' . $db->quoteName('plays') . ' + 1')
            ->where($db->quoteName('id') . ' = ' . (int) $id);
        $db->setQuery($query);

        if ($db->execute()) {
            return true;
        }

        return false;
    }

    /**
     * Get multiple media rows in a single query (batch version of getMediaRows2).
     *
     * Uses WHERE IN(...) to load all requested media files at once,
     * avoiding the N+1 query pattern.
     *
     * @param   int[]  $ids  Array of media file IDs
     *
     * @return array  Associative array keyed by media file ID
     *
     * @throws \Exception
     * @since 10.1.0
     */
    public function getMediaRowsBatch(array $ids): array
    {
        if (empty($ids)) {
            return [];
        }

        // Deduplicate and sanitise
        $ids = array_unique(array_map('intval', $ids));
        $ids = array_filter($ids, static fn ($id) => $id > 0);

        if (empty($ids)) {
            return [];
        }

        $db    = Factory::getContainer()->get(DatabaseInterface::class);
        $query = $db->createQuery();
        $query->select(
            $db->quoteName('#__bsms_mediafiles') . '.*, ' . $db->quoteName('#__bsms_servers.params', 'sparams') . ','
            . $db->quoteName('s.studyintro') . ', ' . $db->quoteName('s.series_id') . ', '
            . $db->quoteName('s.studytitle') . ', ' . $db->quoteName('s.studydate') . ', '
            . $db->quoteName('t.teachername') . ', ' . $db->quoteName('t.teacher_thumbnail') . ', '
            . $db->quoteName('t.teacher_image') . ', '
            . $db->quoteName('t.teacher_thumbnail', 'thumb') . ', '
            . $db->quoteName('t.image') . ', ' . $db->quoteName('t.id', 'tid') . ', '
            . $db->quoteName('s.id', 'sid') . ', '
            . $db->quoteName('se.id', 'seriesid') . ', ' . $db->quoteName('se.series_text') . ', '
            . $db->quoteName('se.series_thumbnail')
        )
            ->from($db->quoteName('#__bsms_mediafiles'))
            ->leftJoin(
                $db->quoteName('#__bsms_servers') . ' ON ('
                . $db->quoteName('#__bsms_servers.id') . ' = ' . $db->quoteName('#__bsms_mediafiles.server_id') . ')'
            )
            ->leftJoin(
                $db->quoteName('#__bsms_studies', 's') . ' ON ('
                . $db->quoteName('s.id') . ' = ' . $db->quoteName('#__bsms_mediafiles.study_id') . ')'
            )
            ->leftJoin(
                $db->quoteName('#__bsms_study_teachers', 'stj') . ' ON ('
                . $db->quoteName('stj.study_id') . ' = ' . $db->quoteName('s.id')
                . ' AND ' . $db->quoteName('stj.ordering') . ' = 0)'
            )
            ->leftJoin(
                $db->quoteName('#__bsms_teachers', 't') . ' ON ('
                . $db->quoteName('t.id') . ' = ' . $db->quoteName('stj.teacher_id') . ')'
            )
            ->leftJoin(
                $db->quoteName('#__bsms_series', 'se') . ' ON ('
                . $db->quoteName('s.series_id') . ' = ' . $db->quoteName('se.id') . ')'
            )
            ->whereIn($db->quoteName('#__bsms_mediafiles.id'), $ids)
            ->where($db->quoteName('#__bsms_mediafiles.published') . ' IN (1, 2)')
            ->where(
                $db->quoteName('#__bsms_mediafiles.language') . ' IN ('
                . $db->quote(Factory::getApplication()->getLanguage()->getTag()) . ',' . $db->quote('*') . ')'
            )
            ->order($db->quoteName('ordering') . ' ASC');
        $this->applyVisibilityChain($query, $db);
        $db->setQuery($query);
        $rows = $db->loadObjectList();

        $result = [];

        foreach ($rows as $media) {
            $reg = new Registry();
            $reg->loadString($media->sparams);
            $sparams      = $reg->toObject();
            $media->spath = $sparams->path ?? '';

            $result[$media->id] = $media;
        }

        return $result;
    }

    /**
     * Get Media info Row2
     *
     * @param   int  $id  ID of Row
     *
     * @return object|bool
     *
     * @throws \Exception
     * @since 9.0.0
     */
    public function getMediaRows2(int $id): object|bool
    {
        // We use this for the popup view because it relies on the media file's id rather than the study_id field above
        $db    = Factory::getContainer()->get(DatabaseInterface::class);
        $query = $db->createQuery();
        $query->select(
            $db->quoteName('#__bsms_mediafiles') . '.*, ' . $db->quoteName('#__bsms_servers.params', 'sparams') . ','
            . $db->quoteName('s.studyintro') . ', ' . $db->quoteName('s.series_id') . ', '
            . $db->quoteName('s.studytitle') . ', ' . $db->quoteName('s.studydate') . ', '
            . $db->quoteName('t.teachername') . ', ' . $db->quoteName('t.teacher_thumbnail') . ', '
            . $db->quoteName('t.teacher_image') . ', '
            . $db->quoteName('t.teacher_thumbnail', 'thumb') . ', '
            . $db->quoteName('t.image') . ', ' . $db->quoteName('t.id', 'tid') . ', '
            . $db->quoteName('s.id', 'sid') . ', '
            . $db->quoteName('se.id', 'seriesid') . ', ' . $db->quoteName('se.series_text') . ', '
            . $db->quoteName('se.series_thumbnail')
        )
            ->from($db->quoteName('#__bsms_mediafiles'))
            ->leftJoin(
                $db->quoteName('#__bsms_servers') . ' ON ('
                . $db->quoteName('#__bsms_servers.id') . ' = ' . $db->quoteName('#__bsms_mediafiles.server_id') . ')'
            )
            ->leftJoin(
                $db->quoteName('#__bsms_studies', 's') . ' ON ('
                . $db->quoteName('s.id') . ' = ' . $db->quoteName('#__bsms_mediafiles.study_id') . ')'
            )
            ->leftJoin(
                $db->quoteName('#__bsms_study_teachers', 'stj') . ' ON ('
                . $db->quoteName('stj.study_id') . ' = ' . $db->quoteName('s.id')
                . ' AND ' . $db->quoteName('stj.ordering') . ' = 0)'
            )
            ->leftJoin(
                $db->quoteName('#__bsms_teachers', 't') . ' ON ('
                . $db->quoteName('t.id') . ' = ' . $db->quoteName('stj.teacher_id') . ')'
            )
            ->leftJoin(
                $db->quoteName('#__bsms_series', 'se') . ' ON ('
                . $db->quoteName('s.series_id') . ' = ' . $db->quoteName('se.id') . ')'
            )
            ->where($db->quoteName('#__bsms_mediafiles.id') . ' = ' . (int) $id)
            ->where($db->quoteName('#__bsms_mediafiles.published') . ' IN (1, 2)')
            ->where(
                $db->quoteName('#__bsms_mediafiles.language') . ' IN ('
                . $db->quote(Factory::getApplication()->getLanguage()->getTag()) . ',' . $db->quote('*') . ')'
            )
            ->order($db->quoteName('ordering') . ' ASC');
        $this->applyVisibilityChain($query, $db);
        $db->setQuery($query);
        $media = $db->loadObject();

        if ($media) {
            $reg = new Registry();
            $reg->loadString($media->sparams);
            $params = $reg->toObject();

            if (isset($params->path)) {
                $media->spath = $params->path;
            } else {
                $media->spath = '';
            }

            return $media;
        }

        return false;
    }

    /**
     * Restrict a media query to rows the current user may see.
     *
     * Requires the media file, its message and its series to be within the user's view levels,
     * and the message and series to be inside their publish windows unless the user can edit.
     * Media without a message and messages without a series stay visible. Expects the message
     * joined as "s" and the series as "se".
     *
     * @param   DatabaseQuery      $query  Query to restrict
     * @param   DatabaseInterface  $db     Database driver
     *
     * @return  void
     *
     * @throws \Exception
     * @since   10.7.21
     */
    private function applyVisibilityChain(DatabaseQuery $query, DatabaseInterface $db): void
    {
        $user = Factory::getApplication()->getIdentity();

        if (!$user->authorise('core.admin')) {
            $groups = implode(',', array_map('intval', $user->getAuthorisedViewLevels()));

            $query->where($db->quoteName('#__bsms_mediafiles.access') . ' IN (' . $groups . ')')
                ->where('(' . $db->quoteName('s.id') . ' IS NULL OR ' . $db->quoteName('s.access') . ' IN (' . $groups . '))')
                ->where('(' . $db->quoteName('se.id') . ' IS NULL OR ' . $db->quoteName('se.access') . ' IN (' . $groups . '))');
        }

        if ($user->authorise('core.edit.state', 'com_proclaim') || $user->authorise('core.edit', 'com_proclaim')) {
            return;
        }

        $nullDate = $db->quote($db->getNullDate());
        $nowDate  = $db->quote((new Date())->toSql());

        $query->where('(' . $db->quoteName('s.id') . ' IS NULL OR ' . $db->quoteName('s.published') . ' IN (1, 2))')
            ->where(
                '(' . $db->quoteName('s.id') . ' IS NULL OR ('
                . '(' . $db->quoteName('s.publish_up') . ' IS NULL OR ' . $db->quoteName('s.publish_up') . ' = ' . $nullDate
                . ' OR ' . $db->quoteName('s.publish_up') . ' <= ' . $nowDate . ')'
                . ' AND (' . $db->quoteName('s.publish_down') . ' IS NULL OR ' . $db->quoteName('s.publish_down') . ' = ' . $nullDate
                . ' OR ' . $db->quoteName('s.publish_down') . ' >= ' . $nowDate . ')))'
            )
            ->where(
                '(' . $db->quoteName('se.id') . ' IS NULL OR (' . $db->quoteName('se.published') . ' = 1'
                . ' AND (' . $db->quoteName('se.publish_up') . ' IS NULL OR ' . $db->quoteName('se.publish_up') . ' = ' . $nullDate
                . ' OR ' . $db->quoteName('se.publish_up') . ' <= ' . $nowDate . ')'
                . ' AND (' . $db->quoteName('se.publish_down') . ' IS NULL OR ' . $db->quoteName('se.publish_down') . ' = ' . $nullDate
                . ' OR ' . $db->quoteName('se.publish_down') . ' >= ' . $nowDate . ')))'
            );
    }

    /**
     * List of MimeTypes Supported
     *
     * @return array
     *
     * @since 9.0.12
     */
    public function getMimetypes(): array
    {
        return [
            // Image formats
            'jpg|jpeg|jpe' => 'image/jpeg',
            'gif'          => 'image/gif',
            'png'          => 'image/png',
            'bmp'          => 'image/bmp',
            'tif|tiff'     => 'image/tiff',
            'ico'          => 'image/x-icon',

            // Video formats
            'asf|asx'      => 'video/x-ms-asf',
            'wmv'          => 'video/x-ms-wmv',
            'wmx'          => 'video/x-ms-wmx',
            'wm'           => 'video/x-ms-wm',
            'avi'          => 'video/x-msvideo',
            'divx'         => 'video/divx',
            'flv'          => 'video/x-flv',
            'mov|qt'       => 'video/quicktime',
            'mpeg|mpg|mpe' => 'video/mpeg',
            'mp4|m4v'      => 'video/mp4',
            'ogv'          => 'video/ogg',
            'webm'         => 'video/webm',
            'mkv'          => 'video/x-matroska',

            // Text formats
            'txt|asc|c|cc|h' => 'text/plain',
            'csv'            => 'text/csv',
            'tsv'            => 'text/tab-separated-values',
            'ics'            => 'text/calendar',
            'rtx'            => 'text/richtext',
            'css'            => 'text/css',
            'htm|html'       => 'text/html',

            // Audio formats
            // Registered types, matching Cwmmime::MAP. 'audio/mp3' was offered here
            // for years and is not IANA-registered — it is how feeds came to declare
            // it on every episode. M4A is MPEG-4 audio, not MPEG audio.
            'm4a|m4b'  => 'audio/mp4',
            'mp3'      => 'audio/mpeg',
            'ra|ram'   => 'audio/x-realaudio',
            'wav'      => 'audio/wav',
            'ogg|oga'  => 'audio/ogg',
            'mid|midi' => 'audio/midi',
            'wma'      => 'audio/x-ms-wma',
            'wax'      => 'audio/x-ms-wax',
            'mka'      => 'audio/x-matroska',

            // Misc application formats
            'rtf'     => 'application/rtf',
            'js'      => 'application/javascript',
            'pdf'     => 'application/pdf',
            'swf'     => 'application/x-shockwave-flash',
            'class'   => 'application/java',
            'tar'     => 'application/x-tar',
            'zip'     => 'application/zip',
            'gz|gzip' => 'application/x-gzip',
            'rar'     => 'application/rar',
            '7z'      => 'application/x-7z-compressed',
            'exe'     => 'application/octet-stream',

            // MS Office formats
            'doc'                          => 'application/msword',
            'pot|pps|ppt'                  => 'application/vnd.ms-powerpoint',
            'wri'                          => 'application/vnd.ms-write',
            'xla|xls|xlt|xlw'              => 'application/vnd.ms-excel',
            'mdb'                          => 'application/vnd.ms-access',
            'mpp'                          => 'application/vnd.ms-project',
            'docx'                         => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'docm'                         => 'application/vnd.ms-word.document.macroEnabled.12',
            'dotx'                         => 'application/vnd.openxmlformats-officedocument.wordprocessingml.template',
            'dotm'                         => 'application/vnd.ms-word.template.macroEnabled.12',
            'xlsx'                         => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'xlsm'                         => 'application/vnd.ms-excel.sheet.macroEnabled.12',
            'xlsb'                         => 'application/vnd.ms-excel.sheet.binary.macroEnabled.12',
            'xltx'                         => 'application/vnd.openxmlformats-officedocument.spreadsheetml.template',
            'xltm'                         => 'application/vnd.ms-excel.template.macroEnabled.12',
            'xlam'                         => 'application/vnd.ms-excel.addin.macroEnabled.12',
            'pptx'                         => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
            'pptm'                         => 'application/vnd.ms-powerpoint.presentation.macroEnabled.12',
            'ppsx'                         => 'application/vnd.openxmlformats-officedocument.presentationml.slideshow',
            'ppsm'                         => 'application/vnd.ms-powerpoint.slideshow.macroEnabled.12',
            'potx'                         => 'application/vnd.openxmlformats-officedocument.presentationml.template',
            'potm'                         => 'application/vnd.ms-powerpoint.template.macroEnabled.12',
            'ppam'                         => 'application/vnd.ms-powerpoint.addin.macroEnabled.12',
            'sldx'                         => 'application/vnd.openxmlformats-officedocument.presentationml.slide',
            'sldm'                         => 'application/vnd.ms-powerpoint.slide.macroEnabled.12',
            'onetoc|onetoc2|onetmp|onepkg' => 'application/onenote',

            // OpenOffice formats
            'odt' => 'application/vnd.oasis.opendocument.text',
            'odp' => 'application/vnd.oasis.opendocument.presentation',
            'ods' => 'application/vnd.oasis.opendocument.spreadsheet',
            'odg' => 'application/vnd.oasis.opendocument.graphics',
            'odc' => 'application/vnd.oasis.opendocument.chart',
            'odb' => 'application/vnd.oasis.opendocument.database',
            'odf' => 'application/vnd.oasis.opendocument.formula',

            // WordPerfect formats
            'wp|wpd' => 'application/wordperfect',

            // Apple formats
            'key'     => 'application/vnd.apple.keynote',
            'numbers' => 'application/vnd.apple.numbers',
            'pages'   => 'application/vnd.apple.pages',
        ];
    }

    /**
     * List of Icons Supported
     *
     * @return array
     *
     * @since 9.1.3
     */
    public function getIcons(): array
    {
        return [
            'JBS_MED_PLAY'      => 'fa-solid fa-play',
            'JBS_MED_YOUTUBE'   => 'fa-brands fa-youtube',
            'JBS_MED_VIDEO'     => 'fa-solid fa-video',
            'JBS_MED_BROADCAST' => 'fa-solid fa-tv',
            'JBS_MED_FILE'      => 'fa-solid fa-file',
            'JBS_MED_FILE_PDF'  => 'fa-solid fa-file-pdf',
            'JBS_MED_VIMEO'     => 'fa-brands fa-vimeo',
            'JBS_MED_CUSTOM'    => '1',
        ];
    }

    /**
     * Convert YouTube URLs
     *
     * @param   string  $path
     *
     * @return string
     *
     * @since 10.0.0
     */
    public function convertYoutube(string $path): string
    {
        return $this->ensureHttpJoomla((new CWMAddonYoutube())->convertYoutube($path));
    }

    /**
     * Ensure URLs have HTTPS at the beginning.
     *
     * @param   string  $url  URL
     *
     * @return string
     *
     * @since 10.0.0
     */
    public function ensureHttpJoomla(string $url): string
    {
        $uri = new Uri($url);
        if (!$uri->getScheme()) {
            $url = "https:" . $url; // Default to HTTPS
        }
        return $url;
    }

    /**
     * Process pop-up text template with placeholders
     *
     * Replaces template placeholders like {{title}}, {{teacher}}, {{scripture}}, etc.
     * with actual values from the media object.
     *
     * @param   string    $text    Template text with placeholders
     * @param   object    $media   Media object with study data
     * @param   Registry  $params  Template parameters
     *
     * @return string Processed text with placeholders replaced
     *
     * @since 10.0.0
     */
    public function processPopupText(string $text, object $media, Registry $params): string
    {
        if (empty($text)) {
            return '';
        }

        // Get scripture reference
        $listing   = new Cwmlisting();
        $scripture = '';
        if (Cwmlisting::hasScripture($media, 1)) {
            $savedId   = $media->id ?? null;
            $media->id = $media->study_id ?? $media->id;
            $scripture = $listing->getScripture($params, $media, 0, 1);
            if ($savedId !== null) {
                $media->id = $savedId;
            }
        }

        // Get formatted date
        $date = '';
        if (isset($media->studydate)) {
            $date = $listing->getStudyDate($params, $media->studydate);
        }

        // Replace placeholders
        $replacements = [
            '{{title}}'       => $media->studytitle ?? '',
            '{{teacher}}'     => $media->teachername ?? '',
            '{{scripture}}'   => $scripture,
            '{{studydate}}'   => $date,
            '{{series}}'      => $media->series_text ?? '',
            '{{description}}' => $media->studyintro ?? '',
            '{{filename}}'    => $params->get('filename', ''),
        ];

        return str_replace(array_keys($replacements), array_values($replacements), $text);
    }

    /**
     * Get popup header text from params
     *
     * @param   object    $media   Media object
     * @param   Registry  $params  Template parameters
     *
     * @return string Processed header text
     *
     * @since 10.0.0
     */
    public function getPopupHeader(object $media, Registry $params): string
    {
        $template = $params->get('popuptitle', '{{title}}');
        return $this->processPopupText($template, $media, $params);
    }

    /**
     * Get popup footer text from params
     *
     * @param   object    $media   Media object
     * @param   Registry  $params  Template parameters
     *
     * @return string Processed footer text
     *
     * @since 10.0.0
     */
    public function getPopupFooter(object $media, Registry $params): string
    {
        $template = $params->get('popupfooter', '');
        return $this->processPopupText($template, $media, $params);
    }

    /**
     * Register the script that upgrades a popup link into a sized window.
     *
     * The links work without it — they carry the real URL and simply open in
     * the same tab — so this is an enhancement, not a requirement. Registered
     * per emitting site rather than globally because most pages have no media
     * controls on them at all.
     *
     * @return  void
     *
     * @since   10.5.8
     */
    private static function useMediaPopupScript(): void
    {
        try {
            $wa = Factory::getApplication()->getDocument()->getWebAssetManager();
            $wa->getRegistry()->addExtensionRegistryFile('com_proclaim');
            $wa->useScript('com_proclaim.media-popup');
        } catch (\Exception) {
            // No document to attach to (CLI, or a raw response). The links
            // still resolve; only the sized window is lost.
        }
    }

    /**
     * A value made safe to print inside a quoted attribute or as text. A media
     * file's form strips tags but keeps quotes, so its settings can't be
     * printed raw.
     *
     * @param   mixed  $value  A setting or field; anything that isn't a scalar prints as nothing.
     *
     * @return  string
     *
     * @since   10.7.10
     */
    private static function escape(mixed $value): string
    {
        return htmlspecialchars(\is_scalar($value) ? (string) $value : '', ENT_QUOTES, 'UTF-8');
    }
}
