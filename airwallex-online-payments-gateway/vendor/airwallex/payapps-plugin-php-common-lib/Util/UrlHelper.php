<?php

namespace Airwallex\PayappsPlugin\CommonLibrary\Util;

class UrlHelper
{
    /**
     * Reduce a URL to its origin (scheme://host[:port]/), stripping any
     * path/query/fragment.
     *
     * Useful for the merchant_website_url Payment Intent field (Mastercard
     * AN 6022), but not tied to it. Returns an empty string when the input is
     * missing or not an http(s) URL, so callers can omit the value rather than
     * pass something malformed.
     *
     * @param string $url
     * @return string
     */
    public static function toOrigin(string $url): string
    {
        $url = trim($url);
        if ($url === '') {
            return '';
        }

        $scheme = parse_url($url, PHP_URL_SCHEME);
        $host = parse_url($url, PHP_URL_HOST);
        if (!$scheme || !$host) {
            return '';
        }

        $scheme = strtolower($scheme);
        if ($scheme !== 'http' && $scheme !== 'https') {
            return '';
        }

        // Bracket IPv6 literal hosts so the rebuilt origin is valid. parse_url()
        // keeps the brackets on current PHP, so only add them when missing to
        // avoid double-wrapping (e.g. "[::1]").
        if (strpos($host, ':') !== false && strpos($host, '[') === false) {
            $host = '[' . $host . ']';
        }

        $port = parse_url($url, PHP_URL_PORT);

        return $scheme . '://' . $host . ($port ? ':' . $port : '') . '/';
    }

    /**
     * Encode a resource id as one URL path segment.
     *
     * Slashes, backslashes, ".." and control characters are rejected so the id
     * cannot move the request onto another Airwallex path. Other characters,
     * including "?", are percent-encoded.
     *
     * @param string|null $id
     * @return string
     */
    public static function pathSegment($id): string
    {
        if (!is_string($id) || $id === '' || $id === '.' || strpos($id, '..') !== false
            || strpos($id, '/') !== false || strpos($id, '\\') !== false
            || preg_match('/[\x00-\x1F\x7F]/', $id)
        ) {
            throw new \InvalidArgumentException('Invalid resource id');
        }

        return rawurlencode($id);
    }

    public static function isPublicIp(string $ip): bool
    {
        $packed = filter_var($ip, FILTER_VALIDATE_IP) !== false ? inet_pton($ip) : false;
        if ($packed === false) {
            return false;
        }
        if (strlen($packed) === 16 && substr($packed, 0, 12) === str_repeat("\0", 10) . "\xff\xff") {
            $packed = substr($packed, 12);
        }
        $canonical = inet_ntop($packed);
        return $canonical !== false
            && filter_var($canonical, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
    }

    public static function isPublicHostname(string $host): bool
    {
        $bare = rtrim(strtolower($host), '.');
        if ($bare === '' || $host[0] === '.' || strlen($bare) > 253 || strpos($bare, '..') !== false || strpos($bare, '.') === false) {
            return false;
        }
        $labels = explode('.', $bare);
        foreach ($labels as $label) {
            if (!preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/D', $label)) {
                return false;
            }
        }
        $tld = $labels[count($labels) - 1];
        return preg_match('/^(?:[a-z]{2,63}|xn--[a-z0-9]{2,59})$/D', $tld) === 1
            && !in_array($tld, ['localhost', 'local', 'internal'], true);
    }

    public static function sanitizeHost($host, int $maxLength = 255): string
    {
        if (!is_string($host) || $maxLength <= 0) {
            return '';
        }
        $host = strtolower(trim($host));
        if ($host === '' || strlen($host) > $maxLength
            || !preg_match('/^(?:\[[0-9a-f:.]+\]|[a-z0-9](?:[a-z0-9-]*[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]*[a-z0-9])?)*\.?)(?::[1-9][0-9]{0,4})?$/D', $host)
        ) {
            return '';
        }
        return (string) preg_replace('/\.(?=:|$)/', '', $host);
    }
}
