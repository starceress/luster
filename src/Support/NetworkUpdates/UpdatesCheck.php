<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 One check of the TFL and TAFL update feeds, for every feature that reads them:
 the run lock, the reading, the clean-up, and each switched-on feature's turn.
*/

declare(strict_types=1);

namespace Luster\Support\NetworkUpdates;

use Luster\Core\Config;
use Luster\Core\Database;
use Luster\Core\GuardedFetch;
use Luster\Support\Deadline;
use Luster\Support\SettingClaim;

/**
 * Who claims, and one run at a time:
 *
 *  - Check Now (checkNow()) claims `wishlist_watch_last_attempt` (SettingClaim), only
 *    when the last attempt is over 2 minutes old, then runs. Two at once run once.
 *  - The automatic job is claimed by the scheduled-checks runner (job
 *    `wishlist_watch`), which then calls runAutomatic(). run() never claims, and
 *    never writes the attempt time.
 *  - run() takes the run lock (FeedRunLock) first and lets go in a finally: without
 *    it nothing is read or stored ("still running"). A run that loses it partway stops
 *    writing: UpdateFeeds asks before each page, and the run asks again before each
 *    feature's turn and before the clean-up.
 *
 * The features (UpdatesListener) take their turns in the order given. One that throws,
 * whether reading its settings (begin()) or in its turn, doesn't stop the others; the
 * first failure is thrown again once they've all had their turn, and the run then
 * records nothing and cleans nothing up.
 *
 * The settings keep the Wishlist Watcher's names (`wishlist_watch_*`): it was the
 * only feature reading the feeds when they were made.
 */
final class UpdatesCheck
{
    public const LAST_ATTEMPT = 'wishlist_watch_last_attempt';
    public const LAST_SUCCESS = 'wishlist_watch_last_success';
    public const CATCHING_UP  = 'wishlist_watch_catching_up';

    /** Check Now is refused while the last check started this recently. */
    public const CHECK_NOW_GAP = 120;

    /** How long Check Now may take, and how many older pages it may read. */
    public const CHECK_NOW_SECONDS = 20.0;
    public const MAX_OLDER_PAGES   = 24;

    /** @var \Closure(): int */
    private readonly \Closure $now;

    /** @var \Closure(): float */
    private readonly \Closure $clock;

    /**
     * @param list<UpdatesListener>   $listeners The installed features that read the feeds, in turn order.
     * @param (\Closure(): int)|null   $now       Unix time (tests move it).
     * @param (\Closure(): float)|null $clock     Check Now's deadline clock (Deadline's own by default).
     */
    public function __construct(
        private readonly Database $db,
        private readonly FeedRunLock $lock,
        private readonly UpdateFeeds $feeds,
        private readonly NetworkUpdatesRepo $updates,
        private readonly array $listeners,
        ?\Closure $now = null,
        ?\Closure $clock = null,
    ) {
        $this->now   = $now ?? static fn(): int => time();
        $this->clock = $clock ?? static fn(): float => hrtime(true) / 1e9;
    }

    /**
     * The real thing, for this install.
     *
     * @param list<UpdatesListener> $listeners
     */
    public static function for(Database $db, Config $config, array $listeners): self
    {
        $updates = new NetworkUpdatesRepo($db);

        return new self(
            $db,
            new FeedRunLock($db, (string) $config->get('db_name', '')),
            new UpdateFeeds($updates, new GuardedFetch(UpdateFeeds::USER_AGENT)),
            $updates,
            $listeners,
        );
    }

    /**
     * The Check Now button: claims the attempt timer, then runs with Check Now's own
     * deadline. OFF while every feature is switched off; TOO_SOON (with when the last
     * one started) while the last attempt is under 2 minutes old or another request
     * claimed it first.
     */
    public function checkNow(): UpdatesRun
    {
        if (!$this->anyOn()) {
            return new UpdatesRun(UpdatesRun::OFF);
        }

        $now  = ($this->now)();
        $seen = SettingClaim::read($this->db, self::LAST_ATTEMPT);
        $last = self::whole($seen['value']);
        if ($last !== null && $now - $last < self::CHECK_NOW_GAP) {
            return new UpdatesRun(UpdatesRun::TOO_SOON, startedAt: $last);
        }
        if (!SettingClaim::take($this->db, self::LAST_ATTEMPT, $seen, (string) $now)) {
            return new UpdatesRun(UpdatesRun::TOO_SOON, startedAt: self::whole(SettingClaim::read($this->db, self::LAST_ATTEMPT)['value']) ?? $now);
        }

        return $this->run('check_now', true, self::MAX_OLDER_PAGES, new Deadline(self::CHECK_NOW_SECONDS, $this->clock));
    }

    /**
     * The scheduled-checks runner's job (Support\ScheduledChecks, 'wishlist_watch'): the
     * runner has already claimed the attempt timer and picked the deadline and older-page
     * limit for what started it. Says what happened for the checking link's report:
     * 'done', 'out of time', 'still running', 'lock lost', or 'off' when every feature
     * was switched off after the runner looked (nothing is read then).
     *
     * @param (\Closure(string, string, string): void)|null $send
     */
    public function runAutomatic(bool $askPageOne, int $maxOlderPages, Deadline $deadline, ?\Closure $send = null): string
    {
        if (!$this->anyOn()) {
            return 'off';
        }

        $run = $this->run('automatic', $askPageOne, $maxOlderPages, $deadline, $send);

        return str_replace('_', ' ', $run->outcome) . ($run->email !== '' ? ', ' . $run->email : '');
    }

    /**
     * One run, for whoever already holds the attempt claim (Check Now, or the
     * scheduled-checks runner). Never claims.
     *
     * @param string $foundBy       'check_now' or 'automatic'.
     * @param bool   $askPageOne    Ask each network for its page 1 this run.
     * @param int    $maxOlderPages The most older pages this run may read.
     * @param (\Closure(string, string, string): void)|null $send The automatic check's send; Check Now never emails.
     */
    public function run(string $foundBy, bool $askPageOne, int $maxOlderPages, Deadline $deadline, ?\Closure $send = null): UpdatesRun
    {
        if ($foundBy !== 'check_now' && $foundBy !== 'automatic') {
            throw new \InvalidArgumentException('Unknown way of running: ' . $foundBy);
        }
        if ($foundBy !== 'automatic') {
            // Check Now never emails: the owner is looking at the page.
            $send = null;
        }
        if (!$this->lock->take()) {
            return new UpdatesRun(UpdatesRun::STILL_RUNNING, startedAt: self::whole($this->updates->readSetting(self::LAST_ATTEMPT)));
        }

        try {
            // Each feature's switches as they are now that this run holds the lock. One
            // whose settings can't be read sits this run out, like a turn that throws.
            $turns  = [];
            $failed = null;
            foreach ($this->listeners as $listener) {
                try {
                    $turn = $listener->begin();
                } catch (\Throwable $e) {
                    $failed ??= $e;
                    continue;
                }
                if ($turn !== null) {
                    $turns[] = $turn;
                }
            }
            if ($turns === []) {
                if ($failed !== null) {
                    throw $failed;
                }
                return new UpdatesRun(UpdatesRun::OFF);
            }

            // Migration 122's ask to read every stored post again, under this run's lock.
            $this->updates->readAgainIfAsked();

            $days      = max(array_map(static fn(UpdatesTurn $turn): int => $turn->lookBackDays(), $turns));
            $now       = ($this->now)();
            $stillHeld = fn(): bool => $this->lock->stillHeld();
            $feeds     = $this->feeds->run($askPageOne, $days, $maxOlderPages, $deadline, $stillHeld, $now);

            if ($feeds->outcome === FeedsRun::LOCK_LOST || !$this->lock->stillHeld()) {
                return new UpdatesRun(UpdatesRun::LOCK_LOST, $feeds, $turns);
            }

            $busy = false;
            foreach ($turns as $turn) {
                if (!$this->lock->stillHeld()) {
                    return new UpdatesRun(UpdatesRun::LOCK_LOST, $feeds, $turns);
                }
                try {
                    $done = $turn->afterReading($feeds, $foundBy, $now, $deadline, $stillHeld);
                } catch (\Throwable $e) {
                    $failed ??= $e;
                    continue;
                }
                if ($done === UpdatesTurn::LOCK_LOST) {
                    return new UpdatesRun(UpdatesRun::LOCK_LOST, $feeds, $turns);
                }
                $busy = $busy || $done === UpdatesTurn::BUSY;
            }
            if ($failed !== null) {
                throw $failed;
            }
            if (!$this->lock->stillHeld()) {
                return new UpdatesRun(UpdatesRun::LOCK_LOST, $feeds, $turns);
            }

            // A feature that couldn't start leaves the clean-up for a run where it can.
            if (!$busy) {
                $this->updates->removeOld($now - NetworkUpdatesRepo::RETENTION_DAYS * 86400, $this->references());
            }
            $this->recordReading($feeds, $now);

            return new UpdatesRun(
                $busy || $feeds->outcome === FeedsRun::OUT_OF_TIME ? UpdatesRun::OUT_OF_TIME : UpdatesRun::DONE,
                $feeds,
                $turns,
                email: $this->emails($turns, $send, $now),
            );
        } finally {
            $this->lock->release();
        }
    }

    /**
     * Whether any installed feature that reads the feeds is switched on now. One whose
     * settings can't be read doesn't keep the others from running; when none is on and
     * one couldn't be read, that failure is thrown.
     */
    public function anyOn(): bool
    {
        $failed = null;
        foreach ($this->listeners as $listener) {
            try {
                if ($listener->begin() !== null) {
                    return true;
                }
            } catch (\Throwable $e) {
                $failed ??= $e;
            }
        }
        if ($failed !== null) {
            throw $failed;
        }

        return false;
    }

    /**
     * Every installed feature's tables that point at mentions, on or off.
     *
     * @return list<array{0: string, 1: string}>
     */
    private function references(): array
    {
        $found = [];
        foreach ($this->listeners as $listener) {
            array_push($found, ...$listener->references());
        }

        return $found;
    }

    /**
     * What the run's reading means for the next one: whether older pages are still owed
     * (the automatic job comes back sooner while they are), and when both networks were
     * last read fine.
     */
    private function recordReading(FeedsRun $feeds, int $now): void
    {
        $this->updates->saveSetting(self::CATCHING_UP, $feeds->catchingUp ? '1' : '0');
        if ($feeds->allRead()) {
            $this->updates->saveSetting(self::LAST_SUCCESS, (string) $now);
        }
    }

    /**
     * Each feature's automatic email, only while this run still holds the run lock: one
     * that has lost it sends nothing.
     *
     * @param list<UpdatesTurn>                             $turns
     * @param (\Closure(string, string, string): void)|null $send
     */
    private function emails(array $turns, ?\Closure $send, int $now): string
    {
        if ($send === null) {
            return '';
        }

        $said = [];
        foreach ($turns as $turn) {
            if (!$this->lock->stillHeld()) {
                break;
            }
            $what = $turn->email($send, $now);
            if ($what !== '') {
                $said[] = $what;
            }
        }

        return implode(', ', $said);
    }

    private static function whole(?string $value): ?int
    {
        return $value !== null && preg_match('/^\d{1,12}$/', $value) === 1 ? (int) $value : null;
    }
}
