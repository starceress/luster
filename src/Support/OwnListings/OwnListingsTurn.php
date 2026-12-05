<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Your own listings at risk: its part of one check of the update feeds.
*/

declare(strict_types=1);

namespace Luster\Support\OwnListings;

use Luster\Support\Deadline;
use Luster\Support\NetworkUpdates\FeedsRun;
use Luster\Support\NetworkUpdates\UpdatesTurn;

/**
 * Notes what it finds after the feeds are read; never sends anything (its email is a
 * job of its own).
 */
final class OwnListingsTurn implements UpdatesTurn
{
    /** How many warnings this turn found that weren't noted before. */
    public int $found = 0;

    public function __construct(private readonly OwnListingsWatch $watch) {}

    public function lookBackDays(): int
    {
        return OwnListingsWatch::LOOK_BACK_DAYS;
    }

    public function afterReading(FeedsRun $feeds, string $foundBy, int $now, Deadline $deadline, \Closure $stillHeld): string
    {
        if (!$stillHeld()) {
            return self::LOCK_LOST;
        }
        $this->found = $this->watch->record($foundBy, $now);

        return self::DONE;
    }

    public function email(\Closure $send, int $now): string
    {
        return '';
    }
}
