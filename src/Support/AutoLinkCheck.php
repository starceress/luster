<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 The automatic link check behind public/cron/link-check.php. Each visit to the
 Cron URL checks affiliates and joined listings for about two minutes, saves
 where it got to, and the next visit carries on, until the whole list is done.
 Affiliates get the same deep backlink search as the Link Checker page.
*/

declare(strict_types=1);

namespace Luster\Support;

use Luster\Core\Application;
use Luster\Core\Database;
use Luster\Core\LinkChecker;
use Luster\Repositories\ActivityRepo;
use Luster\Repositories\AffiliateRepo;
use Luster\Repositories\ErrorLogRepo;
use Luster\Repositories\JoinedListingRepo;
use Luster\Repositories\ListingRepo;
use Luster\Repositories\SiteSettingsRepo;

/**
 * Runs the automatic link check a slice at a time.
 *
 * One run goes through every approved affiliate, then every joined listing, in
 * id order. A call starts new records only during its first SLICE_SECONDS; the
 * record under way then finishes (an affiliate within its own RECORD_SECONDS),
 * the call saves its place, lets go, and the next call carries on. When nothing
 * is left, the run finishes: auto_link_check_last_run is saved and the Activity
 * Log gets one line. A new run starts RUN_EVERY after that.
 *
 * Where the run is lives in one setting, auto_link_check_run (see
 * AutoLinkCheckState), and every save of it is a claim: it changes the setting
 * only if it still says exactly what this call last read or wrote. So only one
 * call can work at a time, a call another one took over from stops at its next
 * save, and a record's results are saved in the same transaction as the claim
 * that moves the place past it, so a stale call can never save an old result.
 *
 * A call holds the run for HOLD_SECONDS at a time. One that stops normally, or
 * on an error it caught, lets go at once (held until 0). Only a call that was
 * cut off (by the host, PHP's time limit or a fatal error) leaves a hold behind,
 * and the call that takes over after it runs out counts a cut against the
 * record that was being checked. A record cut off on CUTS_BEFORE_SKIP times is
 * skipped, with an Error Log line, so a host that stops calls early can't hold
 * the run on one site for ever.
 */
final class AutoLinkCheck
{
    public const STATE_KEY    = 'auto_link_check_run';
    public const LAST_RUN_KEY = 'auto_link_check_last_run';
    public const ENABLED_KEY  = 'auto_link_check_enabled';

    /** How long after a run finished the next one starts. */
    public const RUN_EVERY = 2592000; // 30 days

    /** A call starts no new record after this many seconds. */
    public const SLICE_SECONDS = 120;

    /** Each affiliate's whole check (link, then backlink) gets this many seconds. */
    public const RECORD_SECONDS = 60;

    /** How long a call's hold lasts before another call may take over. */
    public const HOLD_SECONDS = 900; // 15 minutes

    /** A record that this many calls were cut off on is skipped. */
    public const CUTS_BEFORE_SKIP = 2;

    private const KEYS = [self::STATE_KEY, self::LAST_RUN_KEY, self::ENABLED_KEY];

    private readonly AffiliateRepo $affiliates;
    private readonly JoinedListingRepo $joined;
    private readonly SiteSettingsRepo $settings;
    private readonly ActivityRepo $activity;
    private readonly ErrorLogRepo $errors;

    /** @var \Closure(string): array{status: string, redirect_url: ?string} the link check, LinkChecker::check() */
    private readonly \Closure $checkLink;

    /**
     * @var \Closure(string, string, float, list<string>): string the backlink search,
     *      LinkChecker::checkReciprocalDeep(): the page, the Reciprocal URL, the deadline,
     *      and the affiliate's other addresses (its listing's, from $listingAddresses)
     */
    private readonly \Closure $checkBacklink;

    /** @var \Closure(?int): list<string> an affiliate's listing's addresses, ReciprocalUrl::listingAddresses() */
    private readonly \Closure $listingAddresses;

    /** @var \Closure(): int Unix time, for holds, the 30 days and the saved dates */
    private readonly \Closure $now;

    /** @var \Closure(): float the clock for the slice and each affiliate's deadline, LinkChecker::now() */
    private readonly \Closure $clock;

    /**
     * public/cron/link-check.php builds it with for(). Without $listingAddresses only
     * the Reciprocal URL counts as a back-link.
     *
     * @param string $ownerUrl the address to look for on affiliates' pages (ReciprocalUrl::resolve())
     * @param (\Closure(string): array{status: string, redirect_url: ?string})|null $checkLink
     * @param (\Closure(string, string, float, list<string>): string)|null $checkBacklink
     * @param (\Closure(): int)|null $now
     * @param (\Closure(): float)|null $clock
     * @param (\Closure(?int): list<string>)|null $listingAddresses
     */
    public function __construct(
        private readonly Database $db,
        private readonly string $ownerUrl,
        ?\Closure $checkLink = null,
        ?\Closure $checkBacklink = null,
        ?\Closure $now = null,
        ?\Closure $clock = null,
        ?\Closure $listingAddresses = null,
    ) {
        $this->affiliates = new AffiliateRepo($db);
        $this->joined     = new JoinedListingRepo($db);
        $this->settings   = new SiteSettingsRepo($db);
        $this->activity   = new ActivityRepo($db);
        $this->errors     = new ErrorLogRepo($db);

        $this->checkLink     = $checkLink ?? static fn (string $url): array => LinkChecker::check($url);
        $this->checkBacklink = $checkBacklink
            ?? static fn (string $url, string $owner, float $deadline, array $also = []): string => LinkChecker::checkReciprocalDeep($url, $owner, $deadline, $also);
        $this->listingAddresses = $listingAddresses ?? static fn (?int $listingId): array => [];
        $this->now   = $now ?? static fn (): int => time();
        $this->clock = $clock ?? static fn (): float => LinkChecker::now();
    }

    /**
     * The real thing, as the Cron URL runs it: the Reciprocal URL the Link Checker page
     * uses, and each listing affiliate's listing address too (ReciprocalUrl), so the two
     * never look for different addresses.
     */
    public static function for(Application $app): self
    {
        $db       = $app->getDatabase();
        $listings = new ListingRepo($db, $app->getConfig());

        return new self(
            $db,
            ReciprocalUrl::resolve($app->getConfig()),
            listingAddresses: static fn (?int $listingId): array => ReciprocalUrl::listingAddresses($listingId, $listings),
        );
    }

    /**
     * One visit to the Cron URL. Returns what to reply, as an array for JSON:
     * either why nothing was done ('skipped' and 'reason'), or what this call
     * did. $force starts a new run even when one isn't due; a run part-way is
     * carried on either way.
     *
     * @return array<string, mixed>
     */
    public function run(bool $force = false): array
    {
        $read = $this->readSettings();
        if ($read[self::ENABLED_KEY]['value'] !== '1') {
            return ['skipped' => true, 'reason' => 'Auto-check is disabled'];
        }

        $seen  = $read[self::STATE_KEY];
        $state = AutoLinkCheckState::parse($seen['value']);
        $now   = ($this->now)();

        if ($state->isRunning()) {
            if ($state->heldUntil > $now) {
                return self::turnedAway();
            }
            // Held until 0: the last call let go. Anything else that has run out:
            // the last call was cut off before it could.
            $taken = $state->takenOver($now + self::HOLD_SECONDS, $state->heldUntil !== 0);
        } else {
            if (!$force) {
                $lastRun = $read[self::LAST_RUN_KEY]['value'];
                $lastTs  = $lastRun === null || $lastRun === '' ? false : strtotime($lastRun);
                if ($lastTs !== false && $now - $lastTs < self::RUN_EVERY) {
                    return [
                        'skipped'  => true,
                        'reason'   => 'Not due yet',
                        'next_run' => date('Y-m-d H:i:s', $lastTs + self::RUN_EVERY),
                    ];
                }
            }
            $taken = AutoLinkCheckState::newRun($state, $now, $now + self::HOLD_SECONDS);
        }

        if (!$this->claim($seen, $taken->toString())) {
            return self::turnedAway();
        }

        return $this->work($taken);
    }

    // -----------------------------------------------------------------------
    // The slice
    // -----------------------------------------------------------------------

    /**
     * Checks records until the slice is used up or nothing is left. $committed
     * is always the state this call last saved, the one the next claim starts
     * from.
     *
     * @return array<string, mixed>
     */
    private function work(AutoLinkCheckState $committed): array
    {
        $reply = [
            'ok'                 => true,
            'finished'           => false,
            'affiliates_checked' => 0,
            'joined_checked'     => 0,
            'skipped_records'    => [],
            'errors'             => [],
        ];
        $sliceStart = ($this->clock)();

        try {
            while (true) {
                if (($this->clock)() - $sliceStart >= self::SLICE_SECONDS) {
                    if (!$this->claim(self::seen($committed), $committed->released()->toString())) {
                        $reply['taken_over'] = true;
                    }
                    return $reply;
                }

                $next = $this->nextRecord($committed);
                if ($next === null) {
                    if ($this->finish($committed)) {
                        $reply['finished']   = true;
                        $reply['checked_at'] = date('Y-m-d H:i:s', ($this->now)());
                    } else {
                        $reply['taken_over'] = true;
                    }
                    return $reply;
                }

                if ($committed->cutOffOn($next['stage'], $next['id'], self::CUTS_BEFORE_SKIP)) {
                    $after = $this->skip($committed, $next);
                    if ($after === null) {
                        $reply['taken_over'] = true;
                        return $reply;
                    }
                    $committed = $after;
                    $reply['skipped_records'][] = self::label($next['stage']) . ' #' . $next['id'];
                    continue;
                }

                // 1. Say which record, before any fetch, with no transaction open.
                $checking = $committed->checking($next['stage'], $next['id'], ($this->now)() + self::HOLD_SECONDS);
                if (!$this->claim(self::seen($committed), $checking->toString())) {
                    $reply['taken_over'] = true;
                    return $reply;
                }
                $committed = $checking;

                // 2. Fetch, still with no transaction open.
                [$link, $backlink] = $this->checkRecord($next);

                // 3-7. Move the place and save the results together.
                $after = $this->saveRecord($committed, $next, $link, $backlink);
                if ($after === null) {
                    $reply['taken_over'] = true;
                    return $reply;
                }
                $committed = $after;
                $reply[$next['stage'] === AutoLinkCheckState::AFFILIATES ? 'affiliates_checked' : 'joined_checked']++;
            }
        } catch (\Throwable $e) {
            $reply['errors'][] = $e->getMessage();
            $this->letGoAfterError($committed, $reply);

            return $reply;
        }
    }

    /**
     * The next record after the saved place: the next approved affiliate, or,
     * once those are done, the next joined listing.
     *
     * @return array{stage: string, id: int, url: string, listing_id: ?int}|null
     */
    private function nextRecord(AutoLinkCheckState $state): ?array
    {
        if ($state->stage === AutoLinkCheckState::AFFILIATES) {
            $affiliate = $this->affiliates->nextForAutoCheck($state->lastId);
            if ($affiliate !== null) {
                return ['stage' => AutoLinkCheckState::AFFILIATES, 'id' => $affiliate->id, 'url' => $affiliate->url, 'listing_id' => $affiliate->listingId];
            }
            $joined = $this->joined->nextForAutoCheck(0);
        } else {
            $joined = $this->joined->nextForAutoCheck($state->lastId);
        }

        return $joined === null ? null : ['stage' => AutoLinkCheckState::JOINED, 'id' => $joined->id, 'url' => $joined->url, 'listing_id' => null];
    }

    /**
     * The checks for one record, with nothing saved yet. An affiliate gets the
     * link check and then, unless the link is dead, the deep backlink search,
     * both within RECORD_SECONDS of starting. A joined listing gets the link
     * check only.
     *
     * An affiliate of one listing also counts a link to that listing's own address
     * ($listingAddresses), as the Link Checker page does.
     *
     * @param array{stage: string, id: int, url: string, listing_id: ?int} $record
     * @return array{0: array{status: string, redirect_url: ?string}, 1: ?string} [link result, backlink result or null]
     */
    private function checkRecord(array $record): array
    {
        if ($record['stage'] !== AutoLinkCheckState::AFFILIATES) {
            return [($this->checkLink)($record['url']), null];
        }

        $deadline = ($this->clock)() + self::RECORD_SECONDS;
        $link     = ($this->checkLink)($record['url']);
        $backlink = $link['status'] === 'dead'
            ? null
            : ($this->checkBacklink)($record['url'], $this->ownerUrl, $deadline, ($this->listingAddresses)($record['listing_id']));

        return [$link, $backlink];
    }

    /**
     * Steps 3 to 7: in one transaction, claim the state past this record and save
     * its results. Null when the claim lost (another call took over), with
     * nothing saved. A failure rolls everything back and is thrown on.
     *
     * A backlink search that ran out of time leaves the saved backlink result and
     * its date as they were: the search didn't finish, so it can't say anything.
     *
     * @param array{stage: string, id: int, url: string, listing_id: ?int} $record
     * @param array{status: string, redirect_url: ?string} $link
     */
    private function saveRecord(AutoLinkCheckState $committed, array $record, array $link, ?string $backlink): ?AutoLinkCheckState
    {
        $after = $committed->checked($record['stage'], $record['id'], ($this->now)() + self::HOLD_SECONDS);

        $this->db->beginTransaction();
        try {
            if (!$this->claim(self::seen($committed), $after->toString())) {
                $this->db->rollBack();
                return null;
            }

            if ($record['stage'] === AutoLinkCheckState::AFFILIATES) {
                $this->affiliates->updateLinkStatus($record['id'], $link['status'], $link['redirect_url']);
                if ($backlink !== null && $backlink !== LinkChecker::OUT_OF_TIME) {
                    $this->affiliates->updateReciprocalStatus($record['id'], $backlink);
                }
            } else {
                $this->joined->updateLinkStatus($record['id'], $link['status'], $link['redirect_url']);
            }

            $this->db->commit();
        } catch (\Throwable $e) {
            $this->rollBackIfOpen();
            throw $e;
        }

        return $after;
    }

    /**
     * A record cut off on too many times: in one transaction, claim the state
     * past it and write the Error Log line, so it's never skipped without one.
     * Null when the claim lost. A failure rolls both back and is thrown on.
     *
     * @param array{stage: string, id: int, url: string, listing_id: ?int} $record
     */
    private function skip(AutoLinkCheckState $committed, array $record): ?AutoLinkCheckState
    {
        $after = $committed->skipped($record['stage'], $record['id'], ($this->now)() + self::HOLD_SECONDS);

        $this->db->beginTransaction();
        try {
            if (!$this->claim(self::seen($committed), $after->toString())) {
                $this->db->rollBack();
                return null;
            }

            $this->errors->log(
                sprintf('Auto link check skipped %s #%d: two checks were cut off on it.', self::label($record['stage']), $record['id']),
                'error',
                'AutoLinkCheck',
            );

            $this->db->commit();
        } catch (\Throwable $e) {
            $this->rollBackIfOpen();
            throw $e;
        }

        return $after;
    }

    /**
     * Nothing is left: in one transaction, claim the state to idle, save the
     * date the run finished and write the Activity Log line. False when the
     * claim lost. A failure rolls all three back and is thrown on.
     */
    private function finish(AutoLinkCheckState $committed): bool
    {
        $done = $committed->finished();

        $this->db->beginTransaction();
        try {
            if (!$this->claim(self::seen($committed), $done->toString())) {
                $this->db->rollBack();
                return false;
            }

            $this->settings->setStrict(self::LAST_RUN_KEY, date('Y-m-d H:i:s', ($this->now)()));
            $this->activity->log(
                null,
                'link-checker',
                sprintf('Auto-check completed: %d affiliates, %d joined listings checked', $done->affiliatesDone, $done->joinedDone),
            );

            $this->db->commit();
        } catch (\Throwable $e) {
            $this->rollBackIfOpen();
            throw $e;
        }

        return true;
    }

    /**
     * After an error this call caught: let go of the run, starting from the last
     * state this call saved. The place, the target and its cuts stay, and the
     * record isn't in flight any more, so the next call carries straight on and
     * the error never counts as a cut. If another call has taken over, this
     * changes nothing.
     *
     * @param array<string, mixed> $reply
     */
    private function letGoAfterError(AutoLinkCheckState $committed, array &$reply): void
    {
        try {
            $this->claim(self::seen($committed), $committed->released()->toString());
        } catch (\Throwable $e) {
            $reply['errors'][] = 'Could not let go of the run: ' . $e->getMessage();
        }
    }

    // -----------------------------------------------------------------------
    // Settings and claims
    // -----------------------------------------------------------------------

    /**
     * The three settings a call reads, in one query, telling a missing row from
     * one holding NULL (a claim needs to know which). One query means a call
     * never sees a finished run's idle state next to the date from before it
     * finished. Throws when the read fails, so nothing runs on a guess.
     *
     * @return array<string, array{exists: bool, value: ?string}>
     */
    private function readSettings(): array
    {
        $marks = implode(', ', array_fill(0, count(self::KEYS), '?'));
        $stmt  = $this->db->prepare("SELECT setting_key, setting_value FROM lstr_site_settings WHERE setting_key IN ({$marks})");
        $stmt->execute(self::KEYS);

        $found = [];
        foreach ($stmt->fetchAll() as $row) {
            $found[(string) $row['setting_key']] = $row['setting_value'] === null ? null : (string) $row['setting_value'];
        }

        $settings = [];
        foreach (self::KEYS as $key) {
            $settings[$key] = ['exists' => array_key_exists($key, $found), 'value' => $found[$key] ?? null];
        }

        return $settings;
    }

    /**
     * Moves the state from the value this call read or last saved ($seen) to
     * $value, and says whether this call did it. Only one call can: the others
     * find the value already changed and leave it. The same claim as
     * ScheduledChecks::claim():
     *
     * - A value: UPDATE ... WHERE the value is still the one read. One row
     *   changed means it's ours. $value always has a higher save count, so it
     *   never equals $seen.
     * - A row holding NULL: the same, with IS NULL.
     * - No row: an INSERT. Only a duplicate key means someone else got there
     *   first; any other error is thrown.
     *
     * Inside a transaction on MySQL/MariaDB, the UPDATE's row lock holds any
     * other call's claim until the commit.
     *
     * @param array{exists: bool, value: ?string} $seen
     */
    private function claim(array $seen, string $value): bool
    {
        if ($seen['value'] === $value) {
            return false;
        }

        if (!$seen['exists']) {
            try {
                $this->db->prepare('INSERT INTO lstr_site_settings (setting_key, setting_value) VALUES (:key, :value)')
                    ->execute(['key' => self::STATE_KEY, 'value' => $value]);
            } catch (\PDOException $e) {
                if (self::isDuplicateKey($e)) {
                    return false;
                }
                throw $e;
            }
            return true;
        }

        if ($seen['value'] === null) {
            $stmt = $this->db->prepare('UPDATE lstr_site_settings SET setting_value = :value WHERE setting_key = :key AND setting_value IS NULL');
            $stmt->execute(['value' => $value, 'key' => self::STATE_KEY]);
        } else {
            $stmt = $this->db->prepare('UPDATE lstr_site_settings SET setting_value = :value WHERE setting_key = :key AND setting_value = :seen');
            $stmt->execute(['value' => $value, 'key' => self::STATE_KEY, 'seen' => $seen['value']]);
        }

        return $stmt->rowCount() === 1;
    }

    /** MySQL's duplicate key (1062), or SQLite's unique constraint for the tests. */
    private static function isDuplicateKey(\PDOException $e): bool
    {
        $info = $e->errorInfo;
        if (!is_array($info) || ($info[0] ?? null) !== '23000') {
            return false;
        }
        $code = (int) ($info[1] ?? 0);

        return $code === 1062 || ($code === 19 && str_contains((string) ($info[2] ?? ''), 'UNIQUE constraint failed'));
    }

    /** @return array{exists: bool, value: ?string} a state this call saved, as a claim's starting point */
    private static function seen(AutoLinkCheckState $state): array
    {
        return ['exists' => true, 'value' => $state->toString()];
    }

    private function rollBackIfOpen(): void
    {
        try {
            if ($this->db->pdo()->inTransaction()) {
                $this->db->rollBack();
            }
        } catch (\Throwable) {
            // The rollback failed too; the caller reports the first error.
        }
    }

    /** @return array<string, mixed> */
    private static function turnedAway(): array
    {
        return ['skipped' => true, 'reason' => 'Another check is still running'];
    }

    private static function label(string $stage): string
    {
        return $stage === AutoLinkCheckState::AFFILIATES ? 'affiliate' : 'joined listing';
    }
}
