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

use CWM\Library\Scripture\Bible\AbstractBibleProvider;
use CWM\Library\Scripture\Bible\BibleProviderFactory;
use CWM\Library\Scripture\Helper\ScriptureHelper;
use CWM\Library\Scripture\Renderer\ScriptureRenderer;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Log\Log;
use Joomla\Database\DatabaseInterface;
use Joomla\Registry\Registry;

/**
 * Passage lookup with provider fallback for the scripture AJAX endpoint.
 *
 * @since  10.5.6
 */
class CwmscriptureLookupHelper
{
    /**
     * The longest reference, in characters, a request may carry.
     *
     * @var    int
     * @since  __DEPLOY_VERSION__
     */
    public const MAX_REFERENCE_LENGTH = 100;

    /**
     * What a Bible version abbreviation looks like.
     *
     * @var    string
     * @since  __DEPLOY_VERSION__
     */
    private const VERSION_PATTERN = '/^[\p{L}\p{N}][\p{L}\p{N} ._-]{0,31}$/u';

    /**
     * Check a passage request and rebuild its reference in canonical form.
     *
     * The reference must be short enough, must parse as a scripture reference,
     * and is rebuilt from the parse, so the text a request sent never reaches a
     * provider, the cache or the log. The version must look like a translation
     * abbreviation and be one the site serves.
     *
     * @param   string    $reference        Reference as requested
     * @param   string    $version          Version as requested
     * @param   Registry  $scriptureParams  Scripture library params (default_version)
     *
     * @return  string|null  The canonical, "+" separated reference, or null when the request is refused
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function canonicalRequest(string $reference, string $version, Registry $scriptureParams): ?string
    {
        if ($reference === '' || mb_strlen($reference) > self::MAX_REFERENCE_LENGTH) {
            return null;
        }

        $ref = ScriptureHelper::parseReference($reference);

        if ($ref === null) {
            return null;
        }

        $formatted = ScriptureHelper::formatReference(
            $ref->booknumber,
            $ref->chapterBegin,
            $ref->verseBegin,
            $ref->chapterEnd,
            $ref->verseEnd
        );

        if ($formatted === '' || !preg_match(self::VERSION_PATTERN, $version)) {
            return null;
        }

        if (!self::servesVersion($version, $scriptureParams)) {
            return null;
        }

        return str_replace(' ', '+', $formatted);
    }

    /**
     * The reply for a request that was refused.
     *
     * @param   string  $version  Version as requested
     *
     * @return  array  Response payload, in the shape of an unavailable passage
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function refusedReply(string $version): array
    {
        return [
            'success'   => false,
            'retryable' => false,
            'message'   => Text::_('COM_PROCLAIM_SCRIPTURE_AJAX_NO_PASSAGE_TEXT'),
            'requested' => mb_substr($version, 0, 32),
        ];
    }

    /**
     * Whether the site serves a Bible version: its default, or one in the
     * translation catalog that the version pickers list.
     *
     * Without this, anyone could ask the site to fetch, and cache, translations
     * it never shows. It fails closed: when the catalog can't be read, only the
     * default is served.
     *
     * @param   string                  $version          Bible version abbreviation
     * @param   Registry                $scriptureParams  Scripture library params (default_version)
     * @param   DatabaseInterface|null  $db               Database, or null for the site's
     *
     * @return  bool
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function servesVersion(string $version, Registry $scriptureParams, ?DatabaseInterface $db = null): bool
    {
        if ($version === (string) $scriptureParams->get('default_version', 'kjv')) {
            return true;
        }

        try {
            $db ??= Factory::getContainer()->get(DatabaseInterface::class);
            $query = $db->createQuery()
                ->select('1')
                ->from($db->quoteName('#__bsms_bible_translations'))
                ->where($db->quoteName('abbreviation') . ' = :abbreviation')
                ->bind(':abbreviation', $version);

            return (bool) $db->setQuery($query, 0, 1)->loadResult();
        } catch (\Throwable $e) {
            Log::add('Could not read the translation catalog: ' . $e->getMessage(), Log::ERROR, 'com_proclaim.bible');

            return false;
        }
    }

    /**
     * Fetch a passage, falling back through local providers when the
     * configured provider has no text for the requested translation.
     *
     * The library's lookup serves it: each copy of the requested text, the
     * site's own first, then the admin default version and the bundled KJV
     * locally.
     *
     * The reference and version are taken as given; getPassageXHR() sends a
     * request through canonicalRequest() first. The reply's `copyright` is
     * plain text, as the library's result holds it: a renderer escapes it, or
     * writes it as a text node.
     *
     * @param   string    $reference        Scripture reference (e.g. "John 3:16")
     * @param   string    $version          Requested translation code
     * @param   Registry  $scriptureParams  Scripture library params (cache_days, default_version)
     *
     * @return  array  Response payload, ready to serialize as the AJAX response
     *
     * @since   10.5.6
     */
    public static function lookupPassage(string $reference, string $version, Registry $scriptureParams): array
    {
        try {
            AbstractBibleProvider::registerLogger();

            if (method_exists(BibleProviderFactory::class, 'lookup')) {
                // The library tries each copy of the text, the site's own first,
                // then the default version and the KJV locally.
                $lookup       = BibleProviderFactory::lookup($reference, $version, $scriptureParams);
                $result       = $lookup->result;
                $usedVersion  = $lookup->version;
                $providerName = $lookup->provider;
                $fallback     = $lookup->fallback;
                $transient    = $lookup->transient;
            } else {
                // A library older than the one Proclaim ships with.
                $provider     = BibleProviderFactory::getProviderForTranslation($version, $scriptureParams);
                $result       = $provider->getPassage($reference, $version);
                $usedVersion  = $version;
                $providerName = $provider->getName();
                $fallback     = false;
                $transient    = ($provider instanceof AbstractBibleProvider) && $provider->isLastErrorTransient();
            }

            if ($result->hasText()) {
                // The library's tooltip and version switcher show `credit`,
                // such as API.Bible's linked credit, after the copyright.
                // `translation` is the copy that served the text, which may be
                // another copy of the requested one, such as "kjv" for "engkjv".
                return [
                    'success'     => true,
                    'text'        => $result->text,
                    'copyright'   => $result->copyright,
                    'credit'      => ScriptureRenderer::creditHtml($result),
                    'translation' => $usedVersion,
                    'fallback'    => $fallback,
                    'provider'    => $providerName,
                    'requested'   => $version,
                ];
            }

            return [
                'success'   => false,
                'retryable' => $transient,
                'message'   => Text::_('COM_PROCLAIM_SCRIPTURE_AJAX_NO_PASSAGE_TEXT'),
                'provider'  => $providerName,
                'requested' => $version,
            ];
        } catch (\Throwable $e) {
            Log::add(
                'Passage lookup failed for "' . $reference . '" (' . $version . '): ' . $e->getMessage(),
                Log::ERROR,
                'com_proclaim.bible'
            );

            return [
                'success'   => false,
                'retryable' => false,
                'message'   => Text::_('COM_PROCLAIM_SCRIPTURE_AJAX_PROVIDER_ERROR_GENERIC'),
                'requested' => $version,
            ];
        }
    }
}
