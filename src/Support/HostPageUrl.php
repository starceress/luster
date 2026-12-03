<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Builds the links an embed draws back to the page it's on: the members
 list's sort, country and page links, and the owned/joined category links
 and dropdowns. A site that picks its page or listing from the address
 (index.php?view=members&listing=moon) keeps those values; only the
 parameters the embed itself uses are replaced. Those links used to keep
 just the page's path, so the first click lost the site's own values.
*/

declare(strict_types=1);

namespace Luster\Support;

/**
 * The host page's address with its own query kept and the embed's parameters
 * swapped in. The embed's parameters ($owned) always win over the site's: a site
 * that uses ?sort= or ?cat= for itself can't keep them on these links.
 *
 * Luster's own one-off parameters (anything starting with "_luster" or "luster_",
 * such as a sign-out or image request) are never carried along.
 */
final class HostPageUrl
{
    /**
     * $requestUri's path and query, without the names in $owned and Luster's own
     * one-off parameters, plus $set. Returns the plain path when nothing's left.
     *
     * @param list<string>                $owned the parameters this embed uses
     * @param array<string, string|int>   $set   this link's values for them
     */
    public static function to(string $requestUri, array $owned, array $set = []): string
    {
        [$path, $query] = self::split($requestUri);

        $params = array_merge(self::kept($query, $owned), $set);

        return $params === [] ? $path : $path . '?' . http_build_query($params);
    }

    /**
     * The same address split for a GET form: [the path, for its action, and hidden
     * inputs holding the site's own query]. A browser drops the query from a GET
     * form's action, so the values have to travel as fields. The HTML is escaped.
     *
     * @param list<string> $owned the parameters this embed uses (the form's own fields)
     * @return array{0: string, 1: string}
     */
    public static function forForm(string $requestUri, array $owned): array
    {
        [$path, $query] = self::split($requestUri);

        $fields = '';
        foreach (self::flatten(self::kept($query, $owned)) as [$name, $value]) {
            $fields .= '<input type="hidden" name="' . self::e($name) . '" value="' . self::e($value) . '">';
        }

        return [$path, $fields];
    }

    /** @return array{0: string, 1: string} the path ('/' when blank) and the raw query */
    private static function split(string $requestUri): array
    {
        [$path, $query] = array_pad(explode('?', $requestUri, 2), 2, '');
        $query = explode('#', $query, 2)[0];

        return [$path !== '' ? $path : '/', $query];
    }

    /**
     * @param list<string> $owned
     * @return array<string, mixed>
     */
    private static function kept(string $query, array $owned): array
    {
        $params = [];
        parse_str($query, $params);

        foreach (array_keys($params) as $name) {
            $name = (string) $name;
            if (in_array($name, $owned, true) || str_starts_with($name, '_luster') || str_starts_with($name, 'luster_')) {
                unset($params[$name]);
            }
        }

        return $params;
    }

    /**
     * The query's values as name/value pairs the way a form posts them back
     * (b[x]=1 stays "b[x]"; a[]=1&a[]=2 comes back as "a[0]" and "a[1]", which
     * PHP reads the same way).
     *
     * @param array<string, mixed> $params
     * @return list<array{0: string, 1: string}>
     */
    private static function flatten(array $params, string $prefix = ''): array
    {
        $pairs = [];
        foreach ($params as $key => $value) {
            $name = $prefix === '' ? (string) $key : $prefix . '[' . $key . ']';
            if (is_array($value)) {
                $pairs = array_merge($pairs, self::flatten($value, $name));
            } else {
                $pairs[] = [$name, (string) $value];
            }
        }

        return $pairs;
    }

    private static function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
