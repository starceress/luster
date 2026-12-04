<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 One switched-on feature's part of one run of UpdatesCheck.
*/

declare(strict_types=1);

namespace Luster\Support\NetworkUpdates;

use Luster\Support\Deadline;

/**
 * Made by UpdatesListener::begin() once the run lock is held, and kept for that run
 * only: its settings are the ones the run started with.
 */
interface UpdatesTurn
{
    /** It did its work. */
    public const DONE = 'done';

    /**
     * It couldn't start its work this run (another part of Luster held what it needs):
     * what was read stays stored for the next run, and the run leaves the clean-up out.
     */
    public const BUSY = 'busy';

    /** It found the run lock gone: the run stops writing. */
    public const LOCK_LOST = 'lock_lost';

    /** How many days of updates it wants read. */
    public function lookBackDays(): int;

    /**
     * Its work, after the feeds were read and stored. DONE, BUSY or LOCK_LOST.
     *
     * @param string             $foundBy   'check_now' or 'automatic'
     * @param \Closure(): bool   $stillHeld whether the run still holds the run lock
     */
    public function afterReading(FeedsRun $feeds, string $foundBy, int $now, Deadline $deadline, \Closure $stillHeld): string;

    /**
     * The automatic check's email, once everything else is done, through the scheduled
     * checks' own send. What it did, for the checking link's report; '' for nothing.
     *
     * @param \Closure(string, string, string): void $send to, subject, body
     */
    public function email(\Closure $send, int $now): string;
}
