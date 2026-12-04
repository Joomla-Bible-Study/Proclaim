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

/**
 * Removes credentials from text that people read, such as error messages.
 *
 * An HTTP library's error names the request URL. An API key or token sent in
 * the query string goes with it, to whoever is shown that error.
 *
 * @since  __DEPLOY_VERSION__
 */
final class CwmsecretRedactor
{
    /**
     * What a removed credential is replaced with.
     *
     * @var    string
     * @since  __DEPLOY_VERSION__
     */
    public const string MASK = '***';

    /**
     * Query parameters whose value is a credential.
     *
     * @var    string
     * @since  __DEPLOY_VERSION__
     */
    private const string PARAMETERS = 'key|api_?key|access_token|refresh_token|id_token|client_secret|api_password|password|token';

    /**
     * The text with its credentials replaced by the mask: the value of a
     * credential query parameter, a Google API key wherever it appears, and a
     * bearer token.
     *
     * @param   string  $text  The text
     *
     * @return  string  The text without credentials, or only the mask if the
     *                  expressions fail
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function redact(string $text): string
    {
        $patterns = [
            '/([?&;](?:' . self::PARAMETERS . ')=)[^&#\s"\'<>()]+/i' => '$1' . self::MASK,
            '/AIza[0-9A-Za-z_\-]{35}/'                               => self::MASK,
            '/(\bBearer\s+)[A-Za-z0-9._~+\/=\-]+/i'                  => '$1' . self::MASK,
        ];

        return preg_replace(array_keys($patterns), array_values($patterns), $text) ?? self::MASK;
    }

    /**
     * Removes credentials from an exception's message, and from the messages
     * of the exceptions before it.
     *
     * The message is rewritten in place, so the exception keeps its class,
     * code, request and response, and code that catches it by type, or reads
     * its response, works as it did.
     *
     * @param   \Throwable  $error  The exception
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function scrub(\Throwable $error): void
    {
        for ($current = $error; $current !== null; $current = $current->getPrevious()) {
            $message = $current->getMessage();
            $clean   = self::redact($message);

            if ($clean !== $message) {
                (new \ReflectionProperty($current instanceof \Exception ? \Exception::class : \Error::class, 'message'))
                    ->setValue($current, $clean);
            }
        }
    }
}
