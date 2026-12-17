<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Which saved websites a page may link to, and which a form or an import may save:
 http:// and https:// addresses only.
*/

declare(strict_types=1);

namespace Luster\Support;

/**
 * A website is an http:// or https:// address with a host a browser accepts, and nothing in
 * it a browser would quietly drop: no spaces or control characters, which can hide another
 * scheme ("java\tscript:"). Anything else (javascript:, data:, ftp:, a bare host) is never
 * linked and never saved.
 *
 * The host follows the URL Standard's rule (WHATWG), the one browsers use: an IPv6 address
 * in brackets, or a name that, with its %-escapes decoded, has none of the "forbidden domain
 * code points" (controls, space, # % / : < > ? @ [ \ ] ^ |, DEL). Letters in any script,
 * "l·l.cat" and a full-width dot ("example。com") are fine; "https://%" or
 * "https://exa<mple.com/" aren't.
 *
 * The standard also maps the name through Unicode's IDNA rules (UTS46) first, which needs
 * the intl extension; Luster doesn't require it. The parts of that step that matter here
 * are done by hand: invisible characters it removes (zero-width spaces and joiners, soft
 * hyphens, the byte-order mark) are removed before the checks, so a name of nothing but
 * those is empty; the full-width, small, vertical and other compatibility forms that turn
 * into a forbidden character are refused ("a／b.example", "a﹫b.example", "℅"), while
 * full-width and half-width letters and digits are fine ("ｅｘａｍｐｌｅ", "ｶﾌｪ"); and a label
 * can't start with a combining mark. What this still gets
 * wrong is only whether an http(s) address is linked: no other kind is ever let through.
 *
 * Not FILTER_VALIDATE_URL: it turns down addresses with non-ASCII letters, such as
 * "https://café.example/", which donors and members really use.
 */
final class WebLink
{
    /** The address when it's a website a link may point at, else null. */
    public static function http(?string $url): ?string
    {
        if ($url === null || $url === '' || preg_match('/[\x00-\x20\x7F]/', $url) === 1) {
            return null;
        }
        $parts = parse_url($url);
        if (!is_array($parts)) {
            return null;
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if (($scheme !== 'http' && $scheme !== 'https') || !self::isHost((string) ($parts['host'] ?? ''))) {
            return null;
        }

        return $url;
    }

    /**
     * Compatibility characters that Unicode's mapping turns into a forbidden host character:
     * the full-width # % / : < > ? @ [ \ ] ^ |, their small and vertical forms, and the
     * letterlike ℀ ℁ ℅ ℆ (which hold a "/").
     */
    private const TURN_FORBIDDEN = '\x{FF03}\x{FF05}\x{FF0F}\x{FF1A}\x{FF1C}\x{FF1E}\x{FF1F}\x{FF20}\x{FF3B}-\x{FF3E}\x{FF5C}'
        . '\x{FE5F}\x{FE6A}\x{FE6B}\x{FE55}\x{FE56}\x{FE64}\x{FE65}\x{FE68}\x{FE13}\x{FE16}\x{2100}\x{2101}\x{2105}\x{2106}';

    private static function isHost(string $host): bool
    {
        if (str_starts_with($host, '[')) {
            return str_ends_with($host, ']') && filter_var(substr($host, 1, -1), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
        }
        $name = preg_replace('/[\x{00AD}\x{200B}-\x{200D}\x{2060}\x{FEFF}]/u', '', rawurldecode($host));

        return is_string($name)
            && preg_replace('/[.\x{3002}\x{FF0E}\x{FF61}]/u', '', $name) !== ''
            && preg_match('/[\x00-\x20\x7F#%\/:<>?@\[\\\\\]^|]/u', $name) === 0
            && preg_match('/[' . self::TURN_FORBIDDEN . ']/u', $name) === 0
            && preg_match('/(?:^|[.\x{3002}\x{FF0E}\x{FF61}])\p{M}/u', $name) === 0;
    }

    /**
     * An import report's line for the websites it didn't keep, or null for none. $one and
     * $many name them ("donor website", "donor websites").
     */
    public static function notKept(int $count, string $one, string $many): ?string
    {
        if ($count <= 0) {
            return null;
        }

        return $count === 1
            ? "1 {$one} wasn't kept: it doesn't start with http:// or https://."
            : "{$count} {$many} weren't kept: they don't start with http:// or https://.";
    }
}
