<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 The Wishlist Watcher: its settings, Check Now, its turn in a check of the
 networks' update feeds (match the Wishlist, then its email), and what the owner
 does with a match.
*/

declare(strict_types=1);

namespace Luster\Addons\Wishlist\Watcher;

use Luster\Core\Config;
use Luster\Core\Database;
use Luster\Core\GuardedFetch;
use Luster\Support\Deadline;
use Luster\Support\NetworkUpdates\FeedRunLock;
use Luster\Support\NetworkUpdates\NetworkUpdatesRepo;
use Luster\Support\NetworkUpdates\UpdateFeeds;
use Luster\Support\NetworkUpdates\UpdatesCheck;
use Luster\Support\NetworkUpdates\UpdatesListener;
use Luster\Support\NetworkUpdates\UpdatesRun;
use Luster\Support\NetworkUpdates\UpdatesTurn;
use Luster\Support\ScheduledChecks;

/**
 * Reading the feeds is core (UpdatesCheck: the claim, the run lock, the reading, the
 * clean-up); the watcher is one of the features it reads them for (UpdatesListener),
 * and its turn matches the Wishlist and sends its email (WatchTurn). Check Now,
 * runAutomatic() and runClaimed() here run that same check, with every other
 * switched-on feature having its turn too.
 *
 * The watcher is off unless `wishlist_watch_enabled` is '1': it makes outside requests,
 * so a missing or unreadable setting is off, and Check Now does nothing while it's off.
 */
final class WishlistWatcher implements UpdatesListener
{
    public const ENABLED      = 'wishlist_watch_enabled';
    public const EVERY        = 'wishlist_watch_every';
    public const DAYS         = 'wishlist_watch_days';
    public const EMAIL_OPEN   = 'wishlist_watch_email_open';
    public const EMAIL_RISK   = 'wishlist_watch_email_risk';
    public const LAST_ATTEMPT = UpdatesCheck::LAST_ATTEMPT;
    public const LAST_SUCCESS = UpdatesCheck::LAST_SUCCESS;
    public const CATCHING_UP  = UpdatesCheck::CATCHING_UP;

    /** Hours between automatic checks (the scheduled-checks runner's, which times them)... */
    public const EVERY_CHOICES = ScheduledChecks::WATCH_EVERY_CHOICES;
    public const EVERY_DEFAULT = ScheduledChecks::WATCH_EVERY_DEFAULT;

    /** ...and days of updates to look back over. */
    public const DAYS_CHOICES = [14, 30, 60, 90];
    public const DAYS_DEFAULT = 30;

    /** Check Now is refused while the last check started this recently. */
    public const CHECK_NOW_GAP = UpdatesCheck::CHECK_NOW_GAP;

    /** How long Check Now may take, and how many older pages it may read. */
    public const CHECK_NOW_SECONDS = UpdatesCheck::CHECK_NOW_SECONDS;
    public const MAX_OLDER_PAGES   = UpdatesCheck::MAX_OLDER_PAGES;

    /** @var \Closure(): int */
    private \Closure $now;

    private readonly WatchDelivery $delivery;

    /** The check of the feeds, with this watcher's turn first. */
    private readonly UpdatesCheck $check;

    /**
     * @param (\Closure(): int)|null   $now      Unix time (tests move it).
     * @param (\Closure(): float)|null $clock    The deadline's clock (Deadline's own by default).
     * @param WatchDelivery|null       $delivery Which matches wait for an email (built from $db and $repo by default).
     * @param list<UpdatesListener>    $others   The other features a check reads the feeds for, after this one.
     */
    public function __construct(
        private readonly Database $db,
        FeedRunLock $lock,
        UpdateFeeds $feeds,
        private readonly NetworkUpdatesRepo $updates,
        private readonly WishlistWatchRepo $repo,
        private readonly WishlistWatchMatcher $matcher,
        private readonly MatchingLock $matching,
        ?\Closure $now = null,
        ?\Closure $clock = null,
        ?WatchDelivery $delivery = null,
        private readonly ?Config $config = null,
        array $others = [],
    ) {
        $this->now      = $now ?? static fn(): int => time();
        $this->delivery = $delivery ?? new WatchDelivery($db, $repo);
        $this->check    = new UpdatesCheck($db, $lock, $feeds, $updates, [$this, ...$others], $now, $clock);
    }

    /**
     * The real thing, for this install.
     *
     * @param list<UpdatesListener> $others The other features a check reads the feeds for.
     */
    public static function for(Database $db, Config $config, array $others = []): self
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
            others: $others,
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
     * The Check Now button (UpdatesCheck::checkNow()): claims the attempt timer, then
     * runs with Check Now's own deadline. OFF while the watcher is off; TOO_SOON (with
     * when the last one started) while the last attempt is under 2 minutes old or
     * another request claimed it first.
     */
    public function checkNow(): WatchRun
    {
        if (!$this->settings()['enabled']) {
            return new WatchRun(WatchRun::OFF);
        }

        return $this->watchRun($this->check->checkNow());
    }

    /**
     * The automatic check (UpdatesCheck::runAutomatic()), for a runner that has already
     * claimed the attempt timer: 'off' when the watcher was switched off after the
     * runner looked (nothing is read then).
     */
    public function runAutomatic(bool $askPageOne, int $maxOlderPages, Deadline $deadline, ?\Closure $send = null): string
    {
        if (!$this->settings()['enabled']) {
            return 'off';
        }

        return $this->check->runAutomatic($askPageOne, $maxOlderPages, $deadline, $send);
    }

    /**
     * One run (UpdatesCheck::run()), for whoever already holds the attempt claim (Check
     * Now, or the scheduled-checks runner). Never claims.
     *
     * @param string $foundBy       'check_now' or 'automatic' (how new matches are marked).
     * @param bool   $askPageOne    Ask each network for its page 1 this run.
     * @param int    $maxOlderPages The most older pages this run may read.
     */
    public function runClaimed(string $foundBy, bool $askPageOne, int $maxOlderPages, Deadline $deadline, ?\Closure $send = null): WatchRun
    {
        return $this->watchRun($this->check->run($foundBy, $askPageOne, $maxOlderPages, $deadline, $send));
    }

    // -----------------------------------------------------------------------
    // Its turn in a check of the feeds
    // -----------------------------------------------------------------------

    /** @return list<array{0: string, 1: string}> */
    public function references(): array
    {
        return [[WishlistWatchRepo::MATCHES, 'mention_id']];
    }

    public function begin(): ?UpdatesTurn
    {
        $settings = $this->settings();
        if (!$settings['enabled']) {
            return null;
        }

        return new WatchTurn(
            $settings,
            $this->matching,
            fn(int $now, array $settings, string $foundBy): MatchOutcome => $this->matchLocked($now, $settings, $foundBy),
            fn(\Closure $send, int $now): string => $this->sendWaiting($send, $now),
        );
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

    /** A check's run, as the watcher's page and tests read it: with what its own turn matched. */
    private function watchRun(UpdatesRun $run): WatchRun
    {
        $matched = null;
        foreach ($run->turns as $turn) {
            if ($turn instanceof WatchTurn) {
                $matched = $turn->matched;
            }
        }

        return new WatchRun($run->outcome, $run->feeds, $matched, $run->startedAt, $run->email);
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
     * The automatic check's email (WatchDelivery::send()). UpdatesCheck only asks while
     * the run still holds the run lock: one that has lost it sends nothing. Through
     * $send, the scheduled-checks runner's own sendEmail(), so its
     * one-email-per-visitor rule holds.
     *
     * @param \Closure(string, string, string): void $send
     */
    private function sendWaiting(\Closure $send, int $now): string
    {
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
