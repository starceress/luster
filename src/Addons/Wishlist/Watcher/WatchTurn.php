<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 The Wishlist Watcher's part of one check of the update feeds.
*/

declare(strict_types=1);

namespace Luster\Addons\Wishlist\Watcher;

use Luster\Support\Deadline;
use Luster\Support\NetworkUpdates\FeedsRun;
use Luster\Support\NetworkUpdates\UpdatesTurn;

/**
 * Made by WishlistWatcher::begin() with the settings the run found, and kept for that
 * run only. Matching runs under MatchingLock, so it never writes what it judged from a
 * wish saved meanwhile; the run lock is asked about again once that lock is held
 * (older MySQL drops a connection's first named lock when it takes a second), and it
 * waits for the lock no longer than the run has left.
 */
final class WatchTurn implements UpdatesTurn
{
    /** What matching found, once it has run. */
    public ?MatchOutcome $matched = null;

    /**
     * @param array{enabled: bool, every: int, days: int, email_open: bool, email_risk: bool, last_attempt: ?int, last_success: ?int, catching_up: bool} $settings
     * @param \Closure(int, array<string, mixed>, string): MatchOutcome    $match the watcher's matching pass (now, settings, found by)
     * @param \Closure(\Closure, int): string                             $send  the watcher's email (send, now)
     */
    public function __construct(
        private readonly array $settings,
        private readonly MatchingLock $matching,
        private readonly \Closure $match,
        private readonly \Closure $send,
    ) {}

    public function lookBackDays(): int
    {
        return $this->settings['days'];
    }

    public function afterReading(FeedsRun $feeds, string $foundBy, int $now, Deadline $deadline, \Closure $stillHeld): string
    {
        try {
            $matched = $this->matching->run(fn(): ?MatchOutcome => $stillHeld()
                ? ($this->match)($now, $this->settings, $foundBy)
                : null, $deadline->remaining());
        } catch (MatchingBusy) {
            // What was read is stored and recorded; the next run matches it.
            return $stillHeld() ? self::BUSY : self::LOCK_LOST;
        }
        if ($matched === null) {
            return self::LOCK_LOST;
        }
        $this->matched = $matched;

        return self::DONE;
    }

    public function email(\Closure $send, int $now): string
    {
        return ($this->send)($send, $now);
    }
}
