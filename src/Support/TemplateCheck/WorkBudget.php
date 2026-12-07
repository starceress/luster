<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 How much counting of HTML tags one check may still do.
*/

declare(strict_types=1);

namespace Luster\Support\TemplateCheck;

/**
 * Shared by everything one check does, so a template checked several times
 * (TemplateChecker) can't take several times as long: once the HTML steps are spent,
 * the rest is counted the short way, with HtmlBalance's Tip; once the bytes (or the
 * bytes walked for pieces) are, no more texts are checked, and once the suggestion
 * work is, no more tokens get a suggestion, each with TemplateChecker's.
 */
final class WorkBudget
{
    public function __construct(
        /** Steps left for finding the blocks that are balanced every way. */
        public int $prepare = 100000,
        /** Steps left for trying combinations of conditions. */
        public int $work = 250000,
        /** Bytes of text left to check, over every way and look (the first two always run). */
        public int $bytes = 262144,
        /** Work left for "Did you mean" suggestions (Suggestions::closest() says what it costs). */
        public int $suggest = 1000000,
        /** Bytes of text left to walk for what blocks put together or break up (PieceCheck; the first two ways always are). */
        public int $pieces = 1048576,
    ) {}
}
