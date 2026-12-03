<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Hands out the id="" values of public form fields, one page at a time. Two
 forms on one page (two listings' join forms, or a join form and an update
 form) used to repeat ids like join-name and f-fave, so clicking a label in
 the second form put the cursor in the first. The first form on a page keeps
 the usual ids; a repeat gets "-2", "-3" and so on.
*/

declare(strict_types=1);

namespace Luster\Support;

/**
 * One page's form field ids. Every embed on a page runs in the same PHP request,
 * so a static list is that page's list.
 *
 * FormFieldBuilder::build() claims the id of every field it draws. A field drawn
 * from ready-made HTML (a descriptor's raw_input, like the country list) claims
 * its own id with claim() before making that HTML, and passes the id it got.
 */
final class FormIds
{
    /** @var array<string, true> Every id handed out on this page so far. */
    private static array $used = [];

    /**
     * $id the first time a page asks for it, then $id-2, $id-3 and so on. An empty
     * id (a checkbox or radio group has none) stays empty.
     */
    public static function claim(string $id): string
    {
        if ($id === '') {
            return '';
        }

        $candidate = $id;
        for ($n = 2; isset(self::$used[$candidate]); $n++) {
            $candidate = $id . '-' . $n;
        }
        self::$used[$candidate] = true;

        return $candidate;
    }

    /** Forgets every id handed out, for tests that draw many pages in one process. */
    public static function forget(): void
    {
        self::$used = [];
    }
}
