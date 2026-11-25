<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 What happened when Luster made a listing's member table, and what to tell the
 owner about it. ListingRepo::provisionMemberTable() returns one once a table
 exists. Anything that stops it before then throws, with nothing made.
*/

declare(strict_types=1);

namespace Luster\Support;

/**
 * A table this attempt made is never dropped, whichever way it went. An Enthusiast
 * import adopts a member table no listing claims (EnthusiastListingPlan), so checking
 * that a table is empty and unclaimed can't make a later DROP safe.
 */
final class MemberTableSetup
{
    /** Made, and the listing uses it. */
    public const MADE = 'made';
    /** Made, but another attempt gave the listing a table first. */
    public const LOST = 'lost';
    /** Made, and the read that would show whether the listing uses it failed. */
    public const UNVERIFIED = 'unverified';
    /** Made, and the listing still has no table. */
    public const NOT_RECORDED = 'not_recorded';
    /** Made, and the listing was deleted in the meantime. */
    public const LISTING_GONE = 'listing_gone';

    public const HOST_HINT = 'If it fails again, ask your host whether your database login is allowed to create tables.';

    /**
     * @param string       $madeTable           The table this attempt made.
     * @param string       $usedTable           The table the listing is using, when the read-back saw one.
     * @param list<string> $fieldsWithoutColumn Fields that have nowhere to save answers.
     * @param list<string> $logLines            What went wrong, for the error log and not the page.
     */
    public function __construct(
        public readonly string $outcome,
        public readonly string $madeTable,
        public readonly string $usedTable = '',
        public readonly array $fieldsWithoutColumn = [],
        public readonly array $logLines = [],
    ) {}

    /** True when there's nothing the owner needs to be told. */
    public function isComplete(): bool
    {
        return $this->outcome === self::MADE && $this->fieldsWithoutColumn === [];
    }

    /** The first sentence of the report. */
    public function summary(): string
    {
        return match ($this->outcome) {
            self::MADE         => $this->isComplete()
                ? 'The member table is set up, so this listing is ready for members.'
                : 'The member table was made, but setup is only partly finished.',
            self::LOST         => "Another attempt finished first, so this listing uses {$this->usedTable}.",
            self::UNVERIFIED   => "Luster made the member table {$this->madeTable}, but couldn't read this listing back to check that it's using it.",
            self::NOT_RECORDED => "Luster made the table {$this->madeTable}, but couldn't connect it to this listing.",
            default            => 'This listing no longer exists.',
        };
    }

    /** @return list<string> The rest of the report, one thing per line. */
    public function lines(): array
    {
        $unused = "The table this attempt made, {$this->madeTable}, isn't used by anything and has been left in place.";

        $lines = match ($this->outcome) {
            self::LOST, self::LISTING_GONE => [$unused],
            self::UNVERIFIED               => ['Please reload this listing to check.'],
            self::NOT_RECORDED             => [$unused, 'Click Finish setting up to try again. ' . self::HOST_HINT],
            default                        => [],
        };

        // Columns on a table nothing uses aren't worth mentioning.
        if ($this->fieldsWithoutColumn !== [] && in_array($this->outcome, [self::MADE, self::UNVERIFIED], true)) {
            $lines[] = 'These fields have nowhere to save answers: ' . implode(', ', $this->fieldsWithoutColumn)
                . ". Their definitions are kept, and Additional Fields on the Forms tab marks them as Can't save answers.";
        }

        return $lines;
    }
}
