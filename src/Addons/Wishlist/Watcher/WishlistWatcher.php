<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 The Wishlist Watcher: its settings, Check Now, one run (read the networks'
 update feeds, then match the Wishlist), and what the owner does with a match.
*/

declare(strict_types=1);

namespace Luster\Addons\Wishlist\Watcher;

use Luster\Core\Config;
use Luster\Core\Database;
use Luster\Core\GuardedFetch;
use Luster\Support\Deadline;
use Luster\Support\NetworkUpdates\FeedRunLock;
use Luster\Support\NetworkUpdates\FeedsRun;
use Luster\Support\NetworkUpdates\NetworkUpdatesRepo;
use Luster\Support\NetworkUpdates\UpdateFeeds;
use Luster\Support\ScheduledChecks;
use Luster\Support\SettingClaim;

/**
 * Who claims and one run at a time (Wishlist Watcher plan, "How a check works"):
 *
 *  - Check Now claims `wishlist_watch_last_attempt` (SettingClaim), only when the last
 *    attempt is over 2 minutes old, then calls runClaimed(). Two at once run once.
 *  - The automatic job is claimed by the scheduled-checks runner, which then calls
 *    runAutomatic(), and that runClaimed() straight away. runClaimed() never claims.
 *  - runClaimed() takes the run lock (FeedRunLock) first and lets go in a finally:
 *    without it nothing is read, stored or matched ("still running"). A run that loses
 *    it partway stops writing (UpdateFeeds asks before each page; matching asks first).
 *
 * The watcher is off unless `wishlist_watch_enabled` is '1': it makes outside requests,
 * so a missing or unreadable setting is off, and Check Now does nothing while it's off.
 */
final class WishlistWatcher
{
    public const ENABLED      = 'wishlist_watch_enabled';
    public const EVERY        = 'wishlist_watch_every';
    public const DAYS         = 'wishlist_watch_days';
    public const EMAIL_OPEN   = 'wishlist_watch_email_open';
    public const EMAIL_RISK   = 'wishlist_watch_email_risk';
    public const LAST_ATTEMPT = 'wishlist_watch_last_attempt';
    public const LAST_SUCCESS = 'wishlist_watch_last_success';
    public const CATCHING_UP  = 'wishlist_watch_catching_up';

    /** Hours between automatic checks (the scheduled-checks runner's, which times them)... */
    public const EVERY_CHOICES = ScheduledChecks::WATCH_EVERY_CHOICES;
    public const EVERY_DEFAULT = ScheduledChecks::WATCH_EVERY_DEFAULT;

    /** ...and days of updates to look back over. */
    public const DAYS_CHOICES = [14, 30, 60, 90];
    public const DAYS_DEFAULT = 30;

    /** Check Now is refused while the last check started this recently. */
    public const CHECK_NOW_GAP = 120;

    /** How long Check Now may take, and how many older pages it may read. */
    public const CHECK_NOW_SECONDS = 20.0;
    public const MAX_OLDER_PAGES   = 24;

    /** @var \Closure(): int */
    private \Closure $now;

    /** @var \Closure(): float */
    private \Closure $clock;

    private readonly WatchDelivery $delivery;

    /**
     * @param (\Closure(): int)|null   $now      Unix time (tests move it).
     * @param (\Closure(): float)|null $clock    The deadline's clock (Deadline's own by default).
     * @param WatchDelivery|null       $delivery Which matches wait for an email (built from $db and $repo by default).
     */
    public function __construct(
        private readonly Database $db,
        private readonly FeedRunLock $lock,
        private readonly UpdateFeeds $feeds,
        private readonly NetworkUpdatesRepo $updates,
        private readonly WishlistWatchRepo $repo,
        private readonly WishlistWatchMatcher $matcher,
        private readonly MatchingLock $matching,
        ?\Closure $now = null,
        ?\Closure $clock = null,
        ?WatchDelivery $delivery = null,
        private readonly ?Config $config = null,
    ) {
        $this->now      = $now ?? static fn(): int => time();
        $this->clock    = $clock ?? static fn(): float => hrtime(true) / 1e9;
        $this->delivery = $delivery ?? new WatchDelivery($db, $repo);
    }

    /** The real thing, for this install. */
    public static function for(Database $db, Config $config): self
    {
        $updates   = new NetworkUpdatesRepo($db);
        $repo      = new WishlistWatchRepo($db);
        $installId = (string) $config->get('db_name', '');

        return new self(
            $db,
            new FeedRunLock($db, $installId),
            new UpdateFeeds($updates, new GuardedFetch(UpdateFeeds::USER_AGENT)),
            $updates,
            $repo,
            new WishlistWatchMatcher($db, $repo),
            new MatchingLock($db, $installId),
            config: $config,
        );
    }

    // -----------------------------------------------------------------------
    // Settings
    // -----------------------------------------------------------------------

    /**
     * The settings, each checked against what it may be (anything else is its default).
     * Throws when they can't be read.
     *
     * @return array{enabled: bool, every: int, days: int, email_open: bool, email_risk: bool, last_attempt: ?int, last_success: ?int, catching_up: bool}
     */
    public function settings(): array
    {
        $keys   = [self::ENABLED, self::EVERY, self::DAYS, self::EMAIL_OPEN, self::EMAIL_RISK, self::LAST_ATTEMPT, self::LAST_SUCCESS, self::CATCHING_UP];
        $marks  = implode(', ', array_fill(0, count($keys), '?'));
        $stmt   = $this->db->prepare("SELECT setting_key, setting_value FROM lstr_site_settings WHERE setting_key IN ({$marks})");
        $stmt->execute($keys);
        $saved = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $saved[(string) $row['setting_key']] = $row['setting_value'] === null ? null : (string) $row['setting_value'];
        }

        $every = self::whole($saved[self::EVERY] ?? null);
        $days  = self::whole($saved[self::DAYS] ?? null);

        return [
            'enabled'      => ($saved[self::ENABLED] ?? null) === '1',
            'every'        => in_array($every, self::EVERY_CHOICES, true) ? $every : self::EVERY_DEFAULT,
            'days'         => in_array($days, self::DAYS_CHOICES, true) ? $days : self::DAYS_DEFAULT,
            'email_open'   => ($saved[self::EMAIL_OPEN] ?? '1') !== '0',
            'email_risk'   => ($saved[self::EMAIL_RISK] ?? '1') !== '0',
            'last_attempt' => self::whole($saved[self::LAST_ATTEMPT] ?? null),
            'last_success' => self::whole($saved[self::LAST_SUCCESS] ?? null),
            'catching_up'  => ($saved[self::CATCHING_UP] ?? null) === '1',
        ];
    }

    /**
     * Saves what the settings card sends. Only an allowed value is saved; anything else
     * leaves that setting as it was. Returns the settings it saved.
     *
     * @param array{enabled?: bool, every?: int, days?: int, email_open?: bool, email_risk?: bool} $input
     * @return list<string>
     */
    public function saveSettings(array $input): array
    {
        $save = [];
        if (array_key_exists('enabled', $input)) {
            $save[self::ENABLED] = $input['enabled'] ? '1' : '0';
        }
        if (isset($input['every']) && in_array($input['every'], self::EVERY_CHOICES, true)) {
            $save[self::EVERY] = (string) $input['every'];
        }
        if (isset($input['days']) && in_array($input['days'], self::DAYS_CHOICES, true)) {
            $save[self::DAYS] = (string) $input['days'];
        }
        foreach (['email_open' => self::EMAIL_OPEN, 'email_risk' => self::EMAIL_RISK] as $field => $key) {
            if (array_key_exists($field, $input)) {
                $save[$key] = $input[$field] ? '1' : '0';
            }
        }

        foreach ($save as $key => $value) {
            $this->updates->saveSetting($key, $value);
        }

        return array_keys($save);
    }

    // -----------------------------------------------------------------------
    // Running
    // -----------------------------------------------------------------------

    /**
     * The Check Now button: claims the attempt timer, then runs with Check Now's own
     * deadline. Refused (TOO_SOON, with when the last one started) while the last
     * attempt is under 2 minutes old or another request claimed it first.
     */
    public function checkNow(): WatchRun
    {
        if (!$this->settings()['enabled']) {
            return new WatchRun(WatchRun::OFF);
        }

        $now  = ($this->now)();
        $seen = SettingClaim::read($this->db, self::LAST_ATTEMPT);
        $last = self::whole($seen['value']);
        if ($last !== null && $now - $last < self::CHECK_NOW_GAP) {
            return new WatchRun(WatchRun::TOO_SOON, startedAt: $last);
        }
        if (!SettingClaim::take($this->db, self::LAST_ATTEMPT, $seen, (string) $now)) {
            return new WatchRun(WatchRun::TOO_SOON, startedAt: self::whole(SettingClaim::read($this->db, self::LAST_ATTEMPT)['value']) ?? $now);
        }

        return $this->runClaimed('check_now', true, self::MAX_OLDER_PAGES, new Deadline(self::CHECK_NOW_SECONDS, $this->clock));
    }

    /**
     * The scheduled-checks runner's job (Support\ScheduledChecks, 'wishlist_watch'): the
     * runner has already claimed the attempt timer and picked the deadline and older-page
     * limit for what started it. Says what happened for the checking link's report:
     * 'done', 'out of time', 'still running', 'lock lost', or 'off' when the watcher was
     * switched off after the runner looked (nothing is read then).
     */
    public function runAutomatic(bool $askPageOne, int $maxOlderPages, Deadline $deadline, ?\Closure $send = null): string
    {
        if (!$this->settings()['enabled']) {
            return 'off';
        }

        $run = $this->runClaimed('automatic', $askPageOne, $maxOlderPages, $deadline, $send);

        return str_replace('_', ' ', $run->outcome) . ($run->email !== '' ? ', ' . $run->email : '');
    }

    /**
     * One run, for whoever already holds the attempt claim (Check Now, or the
     * scheduled-checks runner). Never claims.
     *
     * @param string $foundBy       'check_now' or 'automatic' (how new matches are marked).
     * @param bool   $askPageOne    Ask each network for its page 1 this run.
     * @param int    $maxOlderPages The most older pages this run may read.
     */
    public function runClaimed(string $foundBy, bool $askPageOne, int $maxOlderPages, Deadline $deadline, ?\Closure $send = null): WatchRun
    {
        if ($foundBy !== 'automatic') {
            // Check Now never emails: the owner is looking at the page.
            $send = null;
        }
        if ($foundBy !== 'check_now' && $foundBy !== 'automatic') {
            throw new \InvalidArgumentException('Unknown way of running: ' . $foundBy);
        }
        if (!$this->lock->take()) {
            return new WatchRun(WatchRun::STILL_RUNNING, startedAt: $this->settings()['last_attempt']);
        }

        try {
            $settings = $this->settings();
            $now      = ($this->now)();
            $feeds    = $this->feeds->run($askPageOne, $settings['days'], $maxOlderPages, $deadline, fn(): bool => $this->lock->stillHeld(), $now);

            if ($feeds->outcome === FeedsRun::LOCK_LOST || !$this->lock->stillHeld()) {
                return new WatchRun(WatchRun::LOCK_LOST, $feeds);
            }

            // Matching under MatchingLock, so it never writes what it judged from a wish
            // saved meanwhile. The run lock is asked about again once that lock is held:
            // older MySQL drops a connection's first named lock when it takes a second.
            // It waits for the lock no longer than the run has left.
            try {
                $matched = $this->matching->run(fn(): ?MatchOutcome => $this->lock->stillHeld()
                    ? $this->matchLocked($now, $settings, $foundBy)
                    : null, $deadline->remaining());
            } catch (MatchingBusy) {
                // What was read is stored and recorded; the next run matches it.
                if (!$this->lock->stillHeld()) {
                    return new WatchRun(WatchRun::LOCK_LOST, $feeds);
                }
                $this->recordReading($feeds, $now);

                return new WatchRun(WatchRun::OUT_OF_TIME, $feeds, email: $this->sendWaiting($send, $now));
            }
            if ($matched === null) {
                return new WatchRun(WatchRun::LOCK_LOST, $feeds);
            }

            $this->updates->removeOld($now - NetworkUpdatesRepo::RETENTION_DAYS * 86400, [[WishlistWatchRepo::MATCHES, 'mention_id']]);
            $this->recordReading($feeds, $now);

            return new WatchRun(
                $feeds->outcome === FeedsRun::OUT_OF_TIME ? WatchRun::OUT_OF_TIME : WatchRun::DONE,
                $feeds,
                $matched,
                email: $this->sendWaiting($send, $now),
            );
        } finally {
            $this->lock->release();
        }
    }

    /**
     * Matches one wish against what's stored, straight after the owner saved it (its
     * matches count as seen). It waits for a check that's matching right now, then judges
     * the wish as saved. Null while the watcher is off, or when matching stayed busy (the
     * next check matches it).
     */
    public function matchWish(int $wishId): ?MatchOutcome
    {
        $settings = $this->settings();
        if (!$settings['enabled']) {
            return null;
        }

        try {
            return $this->matching->run(fn(): MatchOutcome => $this->matchLocked(($this->now)(), $settings, 'wish_saved', [$wishId]));
        } catch (MatchingBusy) {
            return null;
        }
    }

    // -----------------------------------------------------------------------
    // What the owner does with a match
    // -----------------------------------------------------------------------

    /**
     * Marks these matches seen (a waiting email for them is cancelled: the owner has
     * seen it). Returns how many changed.
     *
     * @param list<int> $matchIds
     */
    public function markSeen(array $matchIds): int
    {
        return $this->stamp('seen_at', 'seen', $matchIds);
    }

    /** Every unseen match, seen. */
    public function markAllSeen(): int
    {
        $stmt = $this->db->prepare('SELECT id FROM ' . WishlistWatchRepo::MATCHES . ' WHERE seen_at IS NULL');
        $stmt->execute();

        return $this->markSeen(array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN)));
    }

    /**
     * Hides these matches from Open, At risk and Worth a look (History keeps them), and
     * cancels their waiting email. Returns how many changed.
     *
     * @param list<int> $matchIds
     */
    public function dismiss(array $matchIds): int
    {
        return $this->stamp('dismissed_at', 'dismissed', $matchIds);
    }

    /**
     * "This is it" on a possible match: the network's spelling becomes one of the wish's
     * "also known as" names, and the wish is matched again (that mention is now a sure
     * match, and so is any other with the same name). False when it isn't a possible match.
     *
     * @throws MatchingBusy when matching stayed busy; nothing was saved.
     */
    public function thisIsIt(int $matchId): bool
    {
        return $this->nameFromMatch($matchId, WishlistWatchRepo::ALIAS);
    }

    /**
     * "Not this" on a possible match: the network's spelling is saved as never this
     * wish, and the wish is matched again, which takes that possible match away (kept as
     * history if it was already seen). False when it isn't a possible match.
     *
     * @throws MatchingBusy when matching stayed busy; nothing was saved.
     */
    public function notThis(int $matchId): bool
    {
        return $this->nameFromMatch($matchId, WishlistWatchRepo::NOT_THIS);
    }

    /**
     * The sidebar badge: sure matches not seen or dismissed whose listing is open now
     * (its newest mention, not withdrawn, says so). 0 while the watcher is off.
     */
    public function badgeCount(): int
    {
        if (!$this->settings()['enabled']) {
            return 0;
        }

        return (new WatchPage($this->db, $this->updates))->badgeCount();
    }

    /** @param list<int> $matchIds */
    private function stamp(string $column, string $cancelReason, array $matchIds): int
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $matchIds), static fn(int $id): bool => $id > 0)));
        $now = ($this->now)();

        $changed = 0;
        foreach ($ids as $id) {
            $stmt = $this->db->prepare('UPDATE ' . WishlistWatchRepo::MATCHES . " SET {$column} = :now WHERE id = :id AND {$column} IS NULL");
            $stmt->execute(['now' => $now, 'id' => $id]);
            if ($stmt->rowCount() === 1) {
                $changed++;
                $this->repo->cancelWaiting($id, $cancelReason);
            }
        }

        return $changed;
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

    /** Reads the match, saves the name and matches the wish again, all under MatchingLock. */
    private function nameFromMatch(int $matchId, string $kind): bool
    {
        return $this->matching->run(fn(): bool => $this->nameFromMatchLocked($matchId, $kind));
    }

    private function nameFromMatchLocked(int $matchId, string $kind): bool
    {
        $stmt = $this->db->prepare(
            'SELECT w.wishlist_id, w.mention_id, w.kind, m.subject
               FROM ' . WishlistWatchRepo::MATCHES . ' w
               JOIN lstr_network_update_mentions m ON m.id = w.mention_id
              WHERE w.id = :id'
        );
        $stmt->execute(['id' => $matchId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        if ($row === false || (string) $row['kind'] !== WatchMatchRules::POSSIBLE) {
            return false;
        }

        $wishId = (int) $row['wishlist_id'];
        $now    = ($this->now)();
        $this->repo->addName($wishId, (string) $row['subject'], $kind, $now);
        // That match's own mention is judged again however old it is: the page shows it.
        $this->matchLocked($now, $this->settings(), 'wish_saved', [$wishId], [(int) $row['mention_id']]);

        return true;
    }

    /**
     * The automatic check's email (WatchDelivery::send()), only while this run still holds
     * the run lock: one that has lost it sends nothing. Through $send, the scheduled-checks
     * runner's own sendEmail(), so its one-email-per-visitor rule holds.
     *
     * @param (\Closure(string, string, string): void)|null $send
     */
    private function sendWaiting(?\Closure $send, int $now): string
    {
        if ($send === null || !$this->lock->stillHeld()) {
            return '';
        }
        // The switches as they are now, not as the run found them: the owner may have
        // turned a kind of news, or the whole watcher, off while it read the feeds.
        $settings = $this->settings();
        if (!$settings['enabled']) {
            return '';
        }

        return $this->delivery->send(
            $send,
            $settings,
            trim((string) ($this->config?->get('owner_email', '') ?? '')),
            (string) ($this->config?->get('site_name', 'your collective') ?? ''),
            rtrim((string) ($this->config?->get('app_url', '') ?? ''), '/') . '/admin/wishlist/watcher',
            $now,
        );
    }

    /**
     * One matching pass, then delivery brought in line with it (WatchDelivery), so a
     * pass never leaves an email waiting that its own findings rule out. Only ever
     * called inside MatchingLock.
     *
     * @param array{days: int, email_open: bool, email_risk: bool} $settings
     * @param list<int>|null $wishIds
     * @param list<int>      $alsoMentions
     */
    private function matchLocked(int $now, array $settings, string $foundBy, ?array $wishIds = null, array $alsoMentions = []): MatchOutcome
    {
        $outcome = $this->matcher->match($now, $settings['days'], $foundBy, $wishIds, $alsoMentions);
        $this->delivery->afterMatching($settings);

        return $outcome;
    }

    private static function whole(?string $value): ?int
    {
        return $value !== null && preg_match('/^\d{1,12}$/', $value) === 1 ? (int) $value : null;
    }
}
