<?php

/**
 * Part of Proclaim Package
 *
 * @package    Proclaim.Admin
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

namespace CWM\Component\Proclaim\Administrator\Helper;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;

// phpcs:enable PSR1.Files.SideEffects

use Joomla\Registry\Registry;

/**
 * The credit a media file shows with its player: plain text, and an optional
 * https link, kept in the media file's params as `credit` and `credit_url`.
 *
 * One set of rules for the three places that touch it: the media file's save
 * cleans what an editor typed, the content importer refuses what doesn't pass,
 * and the site prints it escaped.
 *
 * @since  __DEPLOY_VERSION__
 */
final class CwmmediaCredit
{
    /**
     * The longest credit text kept, in characters.
     *
     * @var    int
     * @since  __DEPLOY_VERSION__
     */
    public const int MAX_TEXT = 255;

    /**
     * The longest credit link kept, in characters.
     *
     * @var    int
     * @since  __DEPLOY_VERSION__
     */
    public const int MAX_URL = 2048;

    /**
     * Credit text as it is kept: no markup or control characters, whitespace
     * runs made single spaces, trimmed and cut to {@see MAX_TEXT}.
     *
     * @param   mixed  $text  What was entered; anything that isn't a scalar counts as empty.
     *
     * @return  string  The text to keep, or '' for none
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function cleanText(mixed $text): string
    {
        if (!\is_scalar($text)) {
            return '';
        }

        $text = CwmproclaimHelper::stripMarkup((string) $text);
        $text = (string) preg_replace('/[\p{Cc}\s]+/u', ' ', $text);

        return mb_substr(trim($text), 0, self::MAX_TEXT);
    }

    /**
     * Whether a credit link may be kept: an absolute https URL with a host and
     * no credentials, without whitespace, control characters, quotes, angle
     * brackets, backticks or backslashes, and no longer than {@see MAX_URL}.
     *
     * @param   mixed  $url  The link.
     *
     * @return  bool  True when it may be kept
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function isValidUrl(mixed $url): bool
    {
        if (!\is_string($url) || $url === '' || \strlen($url) > self::MAX_URL) {
            return false;
        }

        // Quotes, angle brackets, backticks and backslashes are never in a link unencoded
        if (preg_match('/[\s\x00-\x1F\x7F"\'<>`\\\\]/', $url) === 1 || filter_var($url, FILTER_VALIDATE_URL) === false) {
            return false;
        }

        $parts = parse_url($url);

        return \is_array($parts)
            && strtolower($parts['scheme'] ?? '') === 'https'
            && ($parts['host'] ?? '') !== ''
            && !isset($parts['user'])
            && !isset($parts['pass']);
    }

    /**
     * The credit line to print under a player, or '' when the media file has
     * no credit text. The text is escaped, and linked when a valid link is set.
     *
     * @param   Registry  $params  The media file's params.
     * @param   bool      $muted   Print it in the page's secondary text colour. A popup
     *                             passes false, so the credit takes the colour of its footer.
     *
     * @return  string  HTML
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function render(Registry $params, bool $muted = true): string
    {
        $text = self::cleanText($params->get('credit', ''));

        if ($text === '') {
            return '';
        }

        $html = htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
        $url  = $params->get('credit_url', '');

        if (self::isValidUrl($url)) {
            $html = '<a href="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '" target="_blank" rel="noopener noreferrer">'
                . $html . '</a>';
        }

        return '<p class="proclaim-media-credit small' . ($muted ? ' text-body-secondary' : '') . ' mt-1 mb-0">'
            . $html . '</p>';
    }
}
