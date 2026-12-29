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
use CWM\Library\Scripture\Renderer\ScriptureRenderer;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Log\Log;
use Joomla\Registry\Registry;

/**
 * Passage lookup with provider fallback for the scripture AJAX endpoint.
 *
 * @since  10.5.6
 */
class CwmscriptureLookupHelper
{
    /**
     * Fetch a passage, falling back through local providers when the
     * configured provider has no text for the requested translation.
     *
     * The library's lookup serves it: each copy of the requested text, the
     * site's own first, then the admin default version and the bundled KJV
     * locally.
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
