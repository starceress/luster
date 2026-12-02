<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 What one matching pass changed.
*/

declare(strict_types=1);

namespace Luster\Addons\Wishlist\Watcher;

final class MatchOutcome
{
    /**
     * @param list<int> $inserted  New match rows.
     * @param list<int> $removed   Rows deleted because the pair no longer matches and nobody had seen it.
     * @param list<int> $changed   Rows whose kind changed.
     * @param list<int> $kept      Rows that no longer match but stay as history (seen or emailed).
     * @param int       $sureNew   How many new rows are a sure match (address, name or alias).
     */
    public function __construct(
        public readonly array $inserted = [],
        public readonly array $removed = [],
        public readonly array $changed = [],
        public readonly array $kept = [],
        public readonly int $sureNew = 0,
    ) {}
}
