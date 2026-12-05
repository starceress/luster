<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 How a subject's name and a listing's address are compared: the same rules for
 what a network update says and what's on the owner's Wishlist.
*/

declare(strict_types=1);

namespace Luster\Support\NetworkUpdates;

/**
 * Normalised names and addresses, and which post categories are about people.
 *
 * Names: entities decoded, lower case, accents taken off when PHP's intl extension
 * is there (Normalizer), "&" read as "and", apostrophes dropped, any other
 * punctuation read as a space, spaces squashed. "Pokémon: Mew & Mewtwo" and
 * "pokemon mew and mewtwo" are the same name (with intl).
 *
 * Addresses: the scheme doesn't matter; the host is lower case without "www."; the
 * path is kept as written (paths can be case-sensitive) without a trailing "/" or a
 * last index.php / index.html / index.htm; the query is kept, its parameters sorted
 * and utm_* ones dropped, because "?id=1" and "?id=2" are two listings; the
 * fragment is dropped.
 *
 * Exact names (exact(), for your own listings at risk): entities decoded, lower case,
 * accents taken off (only with intl, like name()), curly quotes and dashes made plain,
 * spaces squashed, and every other character kept: "C++" isn't "C#", and
 * "Mercury (planet)" isn't "Mercury".
 */
final class SubjectName
{
    /**
     * Post categories in which the networks write people's names "Surname, Given".
     * Compared ignoring case. Read whenever matching runs, so adding one here applies
     * to posts already stored.
     *
     * @var list<string>
     */
    public const PEOPLE_CATEGORIES = [
        // TFL
        'Actors',
        'Actresses',
        'Authors/Writers',
        'Directors/Producers',
        'History/Royalty',
        'Models',
        'Musicians: Female',
        'Musicians: Male',
        'People Miscellany',
        'Personalities',
        'Sports',
        // TAFL (its feed names the category without the "Anime/Manga: " in front)
        'Manga-ka & Directors',
        'Anime/Manga: Manga-ka & Directors',
        'Seiyuu',
        'Anime/Manga: Seiyuu',
    ];

    /**
     * Post categories that say nothing about which category a listing is in. Left out
     * when your own listings' warnings are told apart by category; read whenever that
     * runs, so adding one here applies to posts already stored.
     *
     * @var list<string>
     */
    public const CATCH_ALL_CATEGORIES = ['General', 'Uncategorized', 'Uncategorised'];

    public static function name(string $name): string
    {
        return self::normalised(html_entity_decode($name, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    /**
     * name() for a name whose entities are already decoded: decoding again would turn
     * "D&amp;apos;Angelo", once decoded, into "D'Angelo", other words than name() gives.
     */
    public static function normalised(string $name): string
    {
        $name = mb_strtolower($name, 'UTF-8');

        if (class_exists(\Normalizer::class)) {
            $decomposed = \Normalizer::normalize($name, \Normalizer::FORM_D);
            if (is_string($decomposed)) {
                $name = preg_replace('/\p{Mn}+/u', '', $decomposed) ?? $name;
            }
        }

        $name = str_replace('&', ' and ', $name);
        $name = preg_replace("/['`\x{2018}\x{2019}\x{02BC}]/u", '', $name) ?? $name;
        $name = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $name) ?? $name;

        return trim($name);
    }

    /**
     * A name as the network writes it, only small differences aside: entities decoded,
     * lower case, accents off (with intl), curly quotes and dashes plain, spaces
     * squashed. Brackets, punctuation and "&" stay as they are.
     */
    public static function exact(string $name): string
    {
        $name = html_entity_decode($name, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $name = mb_strtolower($name, 'UTF-8');

        if (class_exists(\Normalizer::class)) {
            $decomposed = \Normalizer::normalize($name, \Normalizer::FORM_D);
            if (is_string($decomposed)) {
                $name = preg_replace('/\p{Mn}+/u', '', $decomposed) ?? $name;
                $name = \Normalizer::normalize($name, \Normalizer::FORM_C) ?: $name;
            }
        }

        $name = preg_replace("/[\x{2018}\x{2019}\x{201A}\x{201B}\x{02BC}]/u", "'", $name) ?? $name;
        $name = preg_replace('/[\x{201C}\x{201D}\x{201E}\x{201F}]/u', '"', $name) ?? $name;
        $name = preg_replace('/[\x{2010}-\x{2015}\x{2212}]/u', '-', $name) ?? $name;
        $name = preg_replace('/[\s\x{00A0}\x{2000}-\x{200B}\x{202F}\x{205F}\x{3000}]+/u', ' ', $name) ?? $name;

        return trim($name);
    }

    /**
     * A post's categories as one context: each by name(), catch-alls left out, sorted,
     * each once.
     *
     * @param list<string> $categories
     * @return list<string>
     */
    public static function contextCategories(array $categories): array
    {
        $catchAll = array_map(static fn(string $c): string => self::name($c), self::CATCH_ALL_CATEGORIES);
        $found    = [];
        foreach ($categories as $category) {
            $name = self::name((string) $category);
            if ($name !== '' && !in_array($name, $catchAll, true)) {
                $found[$name] = true;
            }
        }
        $names = array_keys($found);
        sort($names, SORT_STRING);

        return array_map('strval', $names);
    }

    /** '' for anything that isn't an absolute (or "//host") address. */
    public static function address(string $url): string
    {
        $url   = trim(html_entity_decode($url, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $parts = parse_url($url);
        if (!is_array($parts) || !isset($parts['host']) || $parts['host'] === '') {
            return '';
        }

        $host = strtolower($parts['host']);
        if (str_starts_with($host, 'www.')) {
            $host = substr($host, 4);
        }

        $port = '';
        if (isset($parts['port']) && $parts['port'] !== 80 && $parts['port'] !== 443) {
            $port = ':' . $parts['port'];
        }

        $path = (string) ($parts['path'] ?? '');
        $path = preg_replace('#/index\.(?:php|html?)$#i', '', $path) ?? $path;
        $path = rtrim($path, '/');

        $query = '';
        if (isset($parts['query']) && $parts['query'] !== '') {
            $pairs = [];
            foreach (explode('&', $parts['query']) as $pair) {
                if ($pair === '' || stripos(explode('=', $pair, 2)[0], 'utm_') === 0) {
                    continue;
                }
                $pairs[] = $pair;
            }
            sort($pairs, SORT_STRING);
            if ($pairs !== []) {
                $query = '?' . implode('&', $pairs);
            }
        }

        return $host . $port . $path . $query;
    }

    /**
     * Whether any of a post's categories is about people.
     *
     * @param list<string> $categories
     */
    public static function isAboutPeople(array $categories): bool
    {
        $people = array_map(static fn(string $c): string => mb_strtolower($c, 'UTF-8'), self::PEOPLE_CATEGORIES);

        foreach ($categories as $category) {
            if (in_array(mb_strtolower(trim($category), 'UTF-8'), $people, true)) {
                return true;
            }
        }

        return false;
    }
}
