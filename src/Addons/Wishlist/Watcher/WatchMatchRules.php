<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 How sure Luster is that a network update is about a wish: the same address,
 the same name, one of the wish's "also known as" names, or only possibly.
*/

declare(strict_types=1);

namespace Luster\Addons\Wishlist\Watcher;

use Luster\Support\NetworkUpdates\SubjectName;
use Luster\Support\NetworkUpdates\UpdateMention;

/**
 * The kinds, strongest first (Wishlist Watcher plan, "Matching"):
 *
 *  - address: the wish's URL and the mention's link are the same normalised address.
 *  - name: the normalised names are equal; in a post about people, also after the
 *    "Surname, Given" swap (exactly one comma, the two sides swapped whole).
 *  - alias: the same, against one of the wish's "also known as" names.
 *  - possible: only for open and at-risk mentions, never one the owner marked "Not
 *    this": equal once a (...) is dropped from either side; the comma swap outside a
 *    post about people (one comma doesn't prove a surname comes first there); the same
 *    words in another order; or one name inside the other as whole words (the shorter
 *    has 2+ words or 5+ letters).
 *
 * Only address, name and alias count for the badge and emails. A name's profile()
 * is worked out once and compared many times.
 */
final class WatchMatchRules
{
    public const ADDRESS  = 'address';
    public const NAME     = 'name';
    public const ALIAS    = 'alias';
    public const POSSIBLE = 'possible';

    /**
     * Not a kind the rules give: a match row kept as history after the wish stopped
     * matching (it was seen or emailed). Never on Open or At risk.
     */
    public const NO_LONGER = 'no_longer';

    /** Kinds that are sure enough for the badge and emails. */
    public const SURE = [self::ADDRESS, self::NAME, self::ALIAS];

    private const STRENGTH = [self::ADDRESS => 4, self::NAME => 3, self::ALIAS => 2, self::POSSIBLE => 1];

    /**
     * Everything the rules compare about one name.
     *
     * @return array{norm: string, swapped: ?string, unbracketed: string, sorted: string, words: int, letters: int}
     */
    public static function profile(string $name): array
    {
        // Entities decoded once, before anything looks for a comma or a bracket, so
        // "&#44;" and "&#40;...&#41;" count; every form below is from this one decoding.
        $decoded     = html_entity_decode($name, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $norm        = SubjectName::normalised($decoded);
        $words       = $norm === '' ? [] : explode(' ', $norm);
        $unbracketed = SubjectName::normalised(self::withoutBrackets($decoded));
        $sorted      = $words;
        sort($sorted, SORT_STRING);

        return [
            'norm'        => $norm,
            'swapped'     => self::swapped($decoded),
            'unbracketed' => $unbracketed,
            'sorted'      => implode(' ', $sorted),
            'words'       => count($words),
            'letters'     => mb_strlen(str_replace(' ', '', $norm), 'UTF-8'),
            // For WishlistWatchMatcher's index: each word once.
            'word_set'        => array_values(array_unique($words)),
            'unbracketed_set' => $unbracketed === '' ? [] : array_values(array_unique(explode(' ', $unbracketed))),
        ];
    }

    /**
     * The kind of match between a wish and a mention, or null for none.
     *
     * @param array{norm: string, swapped: ?string, unbracketed: string, sorted: string, words: int, letters: int}       $wish
     * @param list<array{norm: string, swapped: ?string, unbracketed: string, sorted: string, words: int, letters: int}> $aliases
     * @param string       $wishAddressHash  sha256 of the wish URL's normalised address, or '' when it has none.
     * @param list<string> $notThis          Normalised names the owner said this wish is never.
     * @param array{norm: string, swapped: ?string, unbracketed: string, sorted: string, words: int, letters: int}       $mention
     */
    public static function kind(
        array $wish,
        array $aliases,
        string $wishAddressHash,
        array $notThis,
        string $mentionStatus,
        array $mention,
        string $mentionLinkHash,
        bool $aboutPeople,
    ): ?string {
        if ($wishAddressHash !== '' && $wishAddressHash === $mentionLinkHash) {
            return self::ADDRESS;
        }
        if (self::sameName($wish, $mention, $aboutPeople)) {
            return self::NAME;
        }
        foreach ($aliases as $alias) {
            if (self::sameName($alias, $mention, $aboutPeople)) {
                return self::ALIAS;
            }
        }

        if ($mentionStatus !== UpdateMention::AVAILABLE && $mentionStatus !== UpdateMention::AT_RISK) {
            return null;
        }
        if ($mention['norm'] === '' || in_array($mention['norm'], $notThis, true)) {
            return null;
        }
        foreach ([$wish, ...$aliases] as $name) {
            if (self::possibly($name, $mention, $aboutPeople)) {
                return self::POSSIBLE;
            }
        }

        return null;
    }

    public static function stronger(string $kind, string $than): bool
    {
        return self::STRENGTH[$kind] > self::STRENGTH[$than];
    }

    /**
     * @param array{norm: string, swapped: ?string, unbracketed: string, sorted: string, words: int, letters: int} $a
     * @param array{norm: string, swapped: ?string, unbracketed: string, sorted: string, words: int, letters: int} $b
     */
    private static function sameName(array $a, array $b, bool $aboutPeople): bool
    {
        if ($a['norm'] === '' || $b['norm'] === '') {
            return false;
        }
        if ($a['norm'] === $b['norm']) {
            return true;
        }

        return $aboutPeople && self::swapMatches($a, $b);
    }

    /**
     * @param array{norm: string, swapped: ?string, unbracketed: string, sorted: string, words: int, letters: int} $a
     * @param array{norm: string, swapped: ?string, unbracketed: string, sorted: string, words: int, letters: int} $b
     */
    private static function possibly(array $a, array $b, bool $aboutPeople): bool
    {
        if ($a['norm'] === '' || $b['norm'] === '') {
            return false;
        }

        // A bracket dropped from either side: "Example (film)" and "Example".
        foreach ([[$a['unbracketed'], $b['norm']], [$a['norm'], $b['unbracketed']], [$a['unbracketed'], $b['unbracketed']]] as [$x, $y]) {
            if ($x !== '' && $x === $y) {
                return true;
            }
        }

        // The comma swap where one comma doesn't prove a surname comes first.
        if (!$aboutPeople && self::swapMatches($a, $b)) {
            return true;
        }

        // The same words in another order.
        if ($a['sorted'] === $b['sorted']) {
            return true;
        }

        // One inside the other as whole words.
        [$short, $long] = $a['words'] <= $b['words'] ? [$a, $b] : [$b, $a];
        if ($short['norm'] !== $long['norm'] && ($short['words'] >= 2 || $short['letters'] >= 5)) {
            return str_contains(' ' . $long['norm'] . ' ', ' ' . $short['norm'] . ' ');
        }

        return false;
    }

    /**
     * @param array{norm: string, swapped: ?string, unbracketed: string, sorted: string, words: int, letters: int} $a
     * @param array{norm: string, swapped: ?string, unbracketed: string, sorted: string, words: int, letters: int} $b
     */
    private static function swapMatches(array $a, array $b): bool
    {
        return ($a['swapped'] !== null && $a['swapped'] === $b['norm'])
            || ($b['swapped'] !== null && $b['swapped'] === $a['norm']);
    }

    /**
     * "Surname, Given" as the normalised "given surname", or null unless there's
     * exactly one comma. Takes the name with its entities decoded (see profile()), and
     * doesn't decode them again.
     */
    private static function swapped(string $decoded): ?string
    {
        if (substr_count($decoded, ',') !== 1) {
            return null;
        }

        [$first, $second] = explode(',', $decoded);
        if (trim($first) === '' || trim($second) === '') {
            return null;
        }

        $swapped = SubjectName::normalised(trim($second) . ' ' . trim($first));

        return $swapped === '' ? null : $swapped;
    }

    /**
     * The name with every (...) group taken out, nested ones whole: "Up (Film (2009))"
     * is "Up". Takes the name with its entities decoded (see profile()).
     */
    private static function withoutBrackets(string $name): string
    {
        // Innermost groups first, until none is left.
        do {
            $before = $name;
            $name   = preg_replace('/\s*\([^()]*\)/u', ' ', $name) ?? $before;
        } while ($name !== $before);

        return $name;
    }
}
