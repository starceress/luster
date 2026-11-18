<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Turns a date from an old script's database into one Luster can store, or into
 "no date". Old servers stored 0000-00-00 (and sometimes 1970-01-01) for "no
 date", and let through dates that don't exist, like 2009-05-00. A strict server
 refuses all of those, and a loose one, or an INSERT IGNORE, stores 0000-00-00.
*/

declare(strict_types=1);

namespace Luster\Import;

/**
 * The same rule as EnthusiastImportSource's and ListingAdminImportSource's own
 * normalizeImportDate(), for code outside those importers (Import Members).
 */
final class ImportDate
{
    private function __construct()
    {
    }

    /**
     * YYYY-MM-DD from $raw, or null for no date: nothing, a blank, 0000-00-00,
     * 1970-01-01, anything that doesn't start with YYYY-MM-DD, or a date that
     * doesn't exist (2009-05-00, 2024-02-30). A time after the date is dropped.
     */
    public static function normalize(mixed $raw): ?string
    {
        if ($raw === null) {
            return null;
        }
        $s = trim((string) $raw);
        if ($s === '' || $s === '0000-00-00' || $s === '1970-01-01') {
            return null;
        }
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $s, $m) === 1 && checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return substr($s, 0, 10);
        }
        return null;
    }
}
