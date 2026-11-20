<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 How long each piece of text on a code can be, and the one check every admin code
 form runs before it saves anything. A strict server refuses a longer value with an
 error page, and a loose one cuts it short without a word.
*/

declare(strict_types=1);

namespace Luster\Support;

/**
 * The widths of the code tables' text columns, in characters: a utf8mb4 VARCHAR
 * counts characters, the way mb_strlen() does. Keep these in step with
 * install/index.php:
 *
 *   lstr_codes.name, lstr_codes.submitter_name, lstr_code_donors.name    150
 *   lstr_code_categories.name, lstr_code_sizes.label                     100
 *   lstr_codes.submitter_email, lstr_code_donors.email                   255
 *   lstr_codes.submitter_url                                             255
 *   lstr_code_donors.url                                                 500
 *
 * The forms check everything they were sent before their first write, so a value
 * that's too long saves nothing at all, rather than half a change.
 */
final class CodeTextLimits
{
    public const LABEL         = 150;
    public const PERSON_NAME   = 150;
    public const CATEGORY      = 100;
    public const SIZE          = 100;
    public const EMAIL         = 255;
    public const SUBMITTER_URL = 255;
    public const DONOR_URL     = 500;

    /**
     * The first value that's too long, as the sentence the form shows, or null when
     * everything fits.
     *
     * @param array<string, array{0: string, 1: int}> $checks What it is, as the start of
     *        a sentence ("A label") => [the value, its limit].
     */
    public static function problem(array $checks): ?string
    {
        foreach ($checks as $what => [$value, $limit]) {
            if (mb_strlen($value, 'UTF-8') > $limit) {
                return "{$what} can be up to {$limit} characters, so nothing was saved.";
            }
        }

        return null;
    }
}
