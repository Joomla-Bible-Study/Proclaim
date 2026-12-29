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

/**
 * Single policy for server-side requests to editor-supplied URLs.
 *
 * A URL is acceptable only when it is http or https and every address its host
 * resolves to is a public, globally routable one. Loopback, private, link-local,
 * carrier-grade NAT (100.64.0.0/10, which includes the 100.100.100.200 cloud
 * metadata address), benchmarking, documentation, multicast and NAT64 ranges
 * are all refused. The checked address is returned so the caller can pin the
 * connection to it and give DNS no second chance to answer differently.
 *
 * @package  Proclaim.Admin
 * @since    __DEPLOY_VERSION__
 * */
final class CwmoutboundUrlPolicy
{
    /**
     * Largest number of redirect hops safeHead() will follow.
     *
     * @var    int
     * @since  __DEPLOY_VERSION__
     */
    public const MAX_REDIRECTS = 3;

    /**
     * Address ranges that FILTER_FLAG_GLOBAL_RANGE still lets through and that
     * must be refused anyway: multicast and the NAT64 translation prefixes.
     *
     * @return  array<int, array{0: string, 1: int}>  Each entry: address text and prefix length
     *
     * @since   __DEPLOY_VERSION__
     */
    private static function extraBlockedRanges(): array
    {
        return [
            ['224.0.0.0', 4],
            ['ff00::', 8],
            ['64:ff9b::', 96],
            ['64:ff9b:1::', 48],
        ];
    }

    /**
     * Check a URL and return the connection details to use for it.
     *
     * @param   string  $url  Absolute http or https URL
     *
     * @return  ?array{host: string, ip: string, port: int, scheme: string}  Details to pin the request to, or null when the URL must not be fetched
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function check(string $url): ?array
    {
        $parts = parse_url(trim($url));

        if (!\is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            return null;
        }

        $scheme = strtolower($parts['scheme']);

        if ($scheme !== 'http' && $scheme !== 'https') {
            return null;
        }

        $host = trim($parts['host'], '[]');

        if ($host === '') {
            return null;
        }

        $ip = self::resolvePublicIp($host);

        if ($ip === null) {
            return null;
        }

        return [
            'host'   => $host,
            'ip'     => $ip,
            'port'   => (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80)),
            'scheme' => $scheme,
        ];
    }

    /**
     * Tell whether an address is a public, globally routable one.
     *
     * @param   string  $ip  IPv4 or IPv6 address literal
     *
     * @return  bool  True when the address may be contacted
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function isPublicIp(string $ip): bool
    {
        if (filter_var($ip, \FILTER_VALIDATE_IP, \FILTER_FLAG_GLOBAL_RANGE) === false) {
            return false;
        }

        $packed = inet_pton($ip);

        if ($packed === false) {
            return false;
        }

        foreach (self::extraBlockedRanges() as [$prefix, $bits]) {
            $base = inet_pton($prefix);

            if ($base !== false && \strlen($base) === \strlen($packed) && self::inPrefix($packed, $base, $bits)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Resolve a host name to one address, requiring every address it has to be public.
     *
     * @param   string  $host  Host name or IP literal
     *
     * @return  ?string  The address to connect to, or null when the host is unresolvable or has any non-public address
     *
     * @since   __DEPLOY_VERSION__
     */
    private static function resolvePublicIp(string $host): ?string
    {
        if (filter_var($host, \FILTER_VALIDATE_IP) !== false) {
            return self::isPublicIp($host) ? $host : null;
        }

        $addresses = [];
        $v4        = @gethostbynamel($host);

        if (\is_array($v4)) {
            $addresses = $v4;
        }

        if (\function_exists('dns_get_record')) {
            $records = @dns_get_record($host, DNS_AAAA);

            if (\is_array($records)) {
                foreach ($records as $record) {
                    if (!empty($record['ipv6'])) {
                        $addresses[] = $record['ipv6'];
                    }
                }
            }
        }

        if ($addresses === []) {
            return null;
        }

        foreach ($addresses as $address) {
            if (!self::isPublicIp($address)) {
                return null;
            }
        }

        return $addresses[0];
    }

    /**
     * Tell whether a packed address falls inside a prefix.
     *
     * @param   string  $address  Packed address
     * @param   string  $base     Packed prefix address, same length as the address
     * @param   int     $bits     Prefix length in bits
     *
     * @return  bool  True when the first $bits bits match
     *
     * @since   __DEPLOY_VERSION__
     */
    private static function inPrefix(string $address, string $base, int $bits): bool
    {
        $bytes = intdiv($bits, 8);

        if ($bytes > 0 && substr($address, 0, $bytes) !== substr($base, 0, $bytes)) {
            return false;
        }

        $remainder = $bits % 8;

        if ($remainder === 0) {
            return true;
        }

        $mask = (0xFF << (8 - $remainder)) & 0xFF;

        return (\ord($address[$bytes]) & $mask) === (\ord($base[$bytes]) & $mask);
    }

    /**
     * Resolve a Location header value against the URL it answered.
     *
     * @param   string  $base      URL that returned the redirect
     * @param   string  $location  Raw Location header value
     *
     * @return  ?string  Absolute http or https URL, or null when it cannot be built
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function resolveLocation(string $base, string $location): ?string
    {
        $location = trim($location);
        $parts    = parse_url($base);

        if ($location === '' || !\is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            return null;
        }

        if (preg_match('#^[a-z][a-z0-9+.-]*:#i', $location) === 1) {
            return preg_match('#^https?://#i', $location) === 1 ? $location : null;
        }

        $origin = $parts['scheme'] . '://' . (str_contains($parts['host'], ':') ? '[' . $parts['host'] . ']' : $parts['host'])
            . (isset($parts['port']) ? ':' . $parts['port'] : '');

        if (str_starts_with($location, '//')) {
            return $parts['scheme'] . ':' . $location;
        }

        if (str_starts_with($location, '/')) {
            return $origin . $location;
        }

        $path = $parts['path'] ?? '/';
        $dir  = substr($path, 0, (int) strrpos($path, '/') + 1);

        return $origin . ($dir === '' ? '/' : $dir) . $location;
    }

    /**
     * Send a HEAD request, checking and pinning every hop of any redirect chain.
     *
     * Each hop must pass check(); the connection goes to the address that
     * check() returned. At most MAX_REDIRECTS redirects are followed. A final
     * response of any status is returned, so callers decide what a 4xx means.
     *
     * @param   string               $url      Absolute http or https URL
     * @param   int                  $timeout  Total seconds allowed for each hop
     * @param   array<string,string> $headers  Request headers, name => value
     *
     * @return  ?array{status: int, headers: array<string,string>, url: string}  Final status, lowercase-named response headers and the URL that answered; null when a hop is refused, the chain is too long or the transfer fails
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function safeHead(string $url, int $timeout = 10, array $headers = []): ?array
    {
        if (!\function_exists('curl_init')) {
            return null;
        }

        $current = $url;

        for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
            $target = self::check($current);

            if ($target === null) {
                return null;
            }

            $requestHeaders = [];

            foreach ($headers as $name => $value) {
                $requestHeaders[] = $name . ': ' . $value;
            }

            $responseHeaders = [];
            $address         = str_contains($target['ip'], ':') ? '[' . $target['ip'] . ']' : $target['ip'];
            $ch              = curl_init($current);

            curl_setopt_array($ch, [
                CURLOPT_NOBODY         => true,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_PROTOCOLS      => CURLPROTO_HTTP | CURLPROTO_HTTPS,
                CURLOPT_RESOLVE        => [$target['host'] . ':' . $target['port'] . ':' . $address],
                CURLOPT_HTTPHEADER     => $requestHeaders,
                CURLOPT_CONNECTTIMEOUT => min($timeout, 10),
                CURLOPT_TIMEOUT        => $timeout,
                CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$responseHeaders): int {
                    $pos = strpos($line, ':');

                    if ($pos !== false && $pos > 0) {
                        $responseHeaders[strtolower(trim(substr($line, 0, $pos)))] = trim(substr($line, $pos + 1));
                    }

                    return \strlen($line);
                },
            ]);

            $ok     = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);

            curl_close($ch);

            if ($ok === false) {
                return null;
            }

            if ($status >= 300 && $status < 400 && isset($responseHeaders['location'])) {
                $next = self::resolveLocation($current, $responseHeaders['location']);

                if ($next === null) {
                    return null;
                }

                $current = $next;

                continue;
            }

            return ['status' => $status, 'headers' => $responseHeaders, 'url' => $current];
        }

        return null;
    }
}
