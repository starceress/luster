<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Turns the page a visitor came from into a full address that's safe to put in
 an email, such as a reset or verification link. Pure functions with no DB calls.
*/

declare(strict_types=1);

namespace Luster\Support;

/**
 * An embed remembers the page it's on as a return address, and that comes from
 * the request. It's fine for sending the visitor back, but an email carries a
 * real token, so a crafted request must never be able to choose where it points.
 *
 * Only the path and query are ever used, and the address is put together here
 * from the configured site. It deliberately doesn't go through the page URL
 * resolvers, because those accept a full address.
 */
final class ReturnPageAddress
{
    /**
     * @param string $returnTo The embed's return address.
     * @param string $siteUrl  The Website Public URL.
     * @return string The full address, or '' when there's no usable path.
     */
    public static function forEmail(string $returnTo, string $siteUrl): string
    {
        // Whitespace, control characters and backslashes aren't in any real page address.
        if (preg_match('/[\s\x00-\x1F\x7F\\\\]/', $returnTo) === 1) {
            return '';
        }

        $parts = parse_url($returnTo);
        $path  = is_array($parts) ? (string) ($parts['path'] ?? '') : '';

        // parse_url() reports "https://evil.test/x" as the path of "x:https://evil.test/x".
        if ($path === '' || str_contains($path, '://')) {
            return '';
        }

        $query = isset($parts['query']) ? '?' . $parts['query'] : '';
        $base  = str_starts_with($path, '/') ? (self::originOf($siteUrl) ?? $siteUrl) : $siteUrl;

        return rtrim($base, '/') . '/' . ltrim($path, '/') . $query;
    }

    /**
     * The scheme, domain and port of a URL, or null when it has no domain.
     */
    public static function originOf(string $url): ?string
    {
        $parts = parse_url($url);
        if (!is_array($parts) || empty($parts['host'])) {
            return null;
        }

        $origin = ($parts['scheme'] ?? 'https') . '://' . $parts['host'];

        return isset($parts['port']) ? $origin . ':' . $parts['port'] : $origin;
    }
}
