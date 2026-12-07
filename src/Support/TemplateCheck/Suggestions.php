<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 "Did you mean {fan_name}?": the token a mistyped one was most likely meant to be.
*/

declare(strict_types=1);

namespace Luster\Support\TemplateCheck;

final class Suggestions
{
    /** Names this long or longer may be two edits away; shorter ones only one. */
    private const LONG_NAME = 6;

    /**
     * The known token closest to one that isn't known, or null when none is close.
     *
     * In order: the same token in lower case ({Fan_Name}); then the closest spelling,
     * one edit away for a name under six characters and two otherwise (an edit being a
     * letter added, left out, changed, or two letters swapped: {titel}), or the same
     * once underscores and a plural "s" are left out ({fanname}, {fan_names}). A
     * closing tag is only compared with closing tags, and anything else with anything
     * else that isn't one. Ties go to the earlier token in $known.
     *
     * Each comparison spends $budget->suggest, by how long the two names are (and more
     * for the slower count); the caller stops asking once it's spent.
     *
     * @param list<string> $known tokens as written, such as '{fan_name}' or '{/if_x}'
     */
    public static function closest(string $raw, array $known, ?WorkBudget $budget = null): ?string
    {
        $lower = strtolower($raw);
        if ($lower !== $raw && in_array($lower, $known, true)) {
            return $lower;
        }

        $closing = str_starts_with($raw, '{/');
        $name    = self::inner($lower);
        $limit   = strlen($name) < self::LONG_NAME ? 1 : 2;
        $loose   = self::loose($name);

        $best     = null;
        $bestCost = PHP_INT_MAX;
        foreach ($known as $candidate) {
            if (str_starts_with($candidate, '{/') !== $closing || $candidate === $raw) {
                continue;
            }
            $other = self::inner(strtolower($candidate));
            if ($budget !== null) {
                $budget->suggest -= 1 + intdiv(strlen($name) * strlen($other), 64);
            }
            if (self::loose($other) === $loose) {
                $cost = 0;
            } else {
                // PHP's own levenshtein() is quick, and a swap is the only edit it counts
                // as two, so this distance lies between half of it and all of it: it
                // rules out what's too far. Under 2 there's no swap in it, so it's the
                // answer; otherwise the slower count says how close it really is.
                $cost = levenshtein($name, $other);
                if ($cost > 2 * $limit) {
                    continue;
                }
                if ($cost >= 2) {
                    if ($budget !== null) {
                        $budget->suggest -= strlen($name) * (2 * $limit + 1);
                    }
                    $cost = self::distance($name, $other, $limit);
                }
            }
            if ($cost <= $limit && $cost < $bestCost) {
                $best     = $candidate;
                $bestCost = $cost;
            }
        }

        return $best;
    }

    /**
     * Edits between two names, where swapping two letters next to each other is one
     * edit, not two (the "optimal string alignment" distance; PHP's levenshtein()
     * counts a swap as two).
     *
     * The usual grid of counts, a row at a time. With $stopAbove, only the band of
     * cells within that many of the diagonal is worked out (a cell further off is
     * always past it), and it gives up once a whole row is past it, returning
     * $stopAbove + 1. Plain comparisons instead of min(), since this runs for many
     * pairs of names.
     */
    public static function distance(string $a, string $b, ?int $stopAbove = null): int
    {
        $lengthA = strlen($a);
        $lengthB = strlen($b);
        $limit   = $stopAbove ?? max($lengthA, $lengthB);
        $tooFar  = $limit + 1;
        if (abs($lengthA - $lengthB) > $limit) {
            return $tooFar;
        }

        $before = [];
        $last   = [];
        for ($j = 0; $j <= $lengthB; $j++) {
            $last[$j] = $j <= $limit ? $j : $tooFar;
        }
        for ($i = 1; $i <= $lengthA; $i++) {
            $row    = array_fill(0, $lengthB + 1, $tooFar);
            $row[0] = $i <= $limit ? $i : $tooFar;
            $lowest = $row[0];
            $to     = min($lengthB, $i + $limit);
            for ($j = max(1, $i - $limit); $j <= $to; $j++) {
                $best = $last[$j - 1] + ($a[$i - 1] === $b[$j - 1] ? 0 : 1);
                if ($last[$j] + 1 < $best) {
                    $best = $last[$j] + 1;
                }
                if ($row[$j - 1] + 1 < $best) {
                    $best = $row[$j - 1] + 1;
                }
                if ($i > 1 && $j > 1 && $a[$i - 1] === $b[$j - 2] && $a[$i - 2] === $b[$j - 1] && $before[$j - 2] + 1 < $best) {
                    $best = $before[$j - 2] + 1;
                }
                $row[$j] = $best > $tooFar ? $tooFar : $best;
                if ($row[$j] < $lowest) {
                    $lowest = $row[$j];
                }
            }
            if ($lowest > $limit) {
                return $tooFar;
            }
            $before = $last;
            $last   = $row;
        }
        return $last[$lengthB] > $limit ? $tooFar : $last[$lengthB];
    }

    /** The name between the braces, without a closing slash. */
    private static function inner(string $raw): string
    {
        return ltrim(substr($raw, 1, -1), '/');
    }

    /** A name without underscores or a final "s", for {fanname} and {fan_names}. */
    private static function loose(string $name): string
    {
        $name = str_replace('_', '', $name);
        return str_ends_with($name, 's') ? substr($name, 0, -1) : $name;
    }
}
