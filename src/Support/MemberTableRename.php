<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 What happened when a listing's member table was renamed, checked rather
 than assumed: renamed, nothing changed, or something that needs a look.
*/

declare(strict_types=1);

namespace Luster\Support;

/**
 * The outcome of ListingRepo::renameMemberTable().
 *
 * "Nothing changed" is only ever said after Luster looked and saw the old table
 * still there, the new one not, and the listing still pointing at the old name.
 * Anything it couldn't confirm is NEEDS_ATTENTION, with what it saw.
 */
final class MemberTableRename
{
    public const RENAMED         = 'renamed';
    public const NOTHING_CHANGED = 'nothing_changed';
    public const NEEDS_ATTENTION = 'needs_attention';

    /** @param list<string> $lines What to tell the owner, in order. */
    private function __construct(
        public readonly string $outcome,
        public readonly string $oldTable,
        public readonly string $newTable,
        public readonly array $lines,
    ) {}

    public static function renamed(string $oldTable, string $newTable): self
    {
        return new self(self::RENAMED, $oldTable, $newTable, [
            "The member table is now `{$newTable}` (it was `{$oldTable}`).",
        ]);
    }

    /** @param list<string> $why */
    public static function nothingChanged(string $oldTable, string $newTable, array $why): self
    {
        return new self(self::NOTHING_CHANGED, $oldTable, $newTable, [
            ...$why,
            "Nothing was changed: the member table is still `{$oldTable}`.",
        ]);
    }

    /** @param list<string> $seen */
    public static function needsAttention(string $oldTable, string $newTable, array $seen): self
    {
        return new self(self::NEEDS_ATTENTION, $oldTable, $newTable, [
            ...$seen,
            "Please look at this listing's Member Storage Name and your database before trying again: "
                . "this listing's members should be in `{$oldTable}` or `{$newTable}`.",
        ]);
    }
}
