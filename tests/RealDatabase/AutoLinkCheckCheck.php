<?php

declare(strict_types=1);

namespace Luster\Tests\RealDatabase;

use Luster\Core\Database;
use Luster\Repositories\AffiliateRepo;
use Luster\Support\AutoLinkCheck;
use Luster\Support\AutoLinkCheckState;
use PDOException;
use RuntimeException;

/**
 * The automatic link check's runner (Support\AutoLinkCheck) on a real server,
 * where the claims and transactions it relies on are the server's own: how many
 * rows an UPDATE changed, MySQL's duplicate key for an INSERT that lost, InnoDB's
 * row lock, and what a second connection reads while a transaction is open.
 *
 * The link and backlink checks are fakes, so nothing here goes on the network.
 * A second connection acts at an exact point in the first one's work through
 * HookedPdo, as ScheduledChecksCheck does:
 *
 * - two calls take a run at once, with no state row and with one: one wins;
 * - a stale call, taken over while it was fetching, can't save its old result;
 * - while a record's save is in its transaction, another connection can't
 *   change the state row: the claim's row lock holds it until the commit;
 * - a call arriving while a run finishes is turned away, never starts a new run;
 * - a failure while recording the finish rolls back the date and the log line.
 *
 * And public/cron/link-check.php over HTTP, in the cases that check nothing:
 * the wrong token, switched off, another call holding the run, not due yet.
 *
 * Everything it changes is put back: the settings, the link results of the
 * affiliates and joined listings already there, its own rows and log lines.
 */
final class AutoLinkCheckCheck
{
    private const OWNER = 'https://owner.test/';

    /** The settings this check changes, put back when it's done. */
    private const TOUCHED = [
        AutoLinkCheck::ENABLED_KEY,
        AutoLinkCheck::STATE_KEY,
        AutoLinkCheck::LAST_RUN_KEY,
        'auto_link_check_token',
    ];

    public static function run(Report $report, DatabaseServer $server, LusterSite $site): void
    {
        $report->section('Automatic link check');

        $before    = self::everySetting($site);
        $saved     = self::read($site, self::TOUCHED);
        $results   = self::linkResults($site);
        $activity  = (int) $site->value('SELECT COALESCE(MAX(id), 0) FROM lstr_activity_log');
        $errors    = (int) $site->value('SELECT COALESCE(MAX(id), 0) FROM lstr_error_log');
        $added     = [];
        $addedJoin = [];
        try {
            $added[]     = self::addAffiliate($site, 'https://alc-one.test/');
            $added[]     = self::addAffiliate($site, 'https://alc-two.test/');
            $addedJoin[] = self::addJoined($site, 'https://alc-joined.test/');
            self::set($site, AutoLinkCheck::ENABLED_KEY, '1');

            foreach (['no state row' => false, 'an idle state row' => 'idle 4 0 affiliates 0 - 0 0 0 0 0 0'] as $label => $start) {
                self::startRace($report, $server, $site, $label, $start);
            }
            self::staleCall($report, $server, $site);
            self::rowLock($report, $server, $site);
            self::arrivingWhileFinishing($report, $server, $site);
            self::failedFinish($report, $server, $site);
            self::overHttp($report, $site);
        } finally {
            foreach ($added as $id) {
                $site->pdo()->prepare('DELETE FROM lstr_affiliates WHERE id = ?')->execute([$id]);
            }
            foreach ($addedJoin as $id) {
                $site->pdo()->prepare('DELETE FROM lstr_joined WHERE id = ?')->execute([$id]);
            }
            self::restoreLinkResults($site, $results);
            $site->pdo()->prepare("DELETE FROM lstr_activity_log WHERE id > ? AND action = 'link-checker'")->execute([$activity]);
            $site->pdo()->prepare("DELETE FROM lstr_error_log WHERE id > ? AND source = 'AutoLinkCheck'")->execute([$errors]);
            foreach ($saved as $key => $value) {
                $value === false ? self::remove($site, $key) : self::set($site, $key, $value);
            }
        }

        $after   = self::everySetting($site);
        $changed = array_keys(array_diff_assoc($after, $before) + array_diff_assoc($before, $after));
        $report->check(
            'the automatic link check leaves every setting and link result as it found them',
            $changed === [] && self::linkResults($site) === $results,
            'changed settings: ' . implode(', ', $changed),
        );
    }

    /**
     * Connection A reads the state and finds the run due. Just before A's claim,
     * connection B takes the run and does all of it. A's claim then loses (an
     * UPDATE that changes no row, or an INSERT that hits the duplicate key) and A
     * is turned away without checking anything.
     *
     * @param string|false $start the state row before: its value, or no row (false)
     */
    private static function startRace(Report $report, DatabaseServer $server, LusterSite $site, string $label, string|false $start): void
    {
        self::remove($site, AutoLinkCheck::LAST_RUN_KEY);
        $start === false ? self::remove($site, AutoLinkCheck::STATE_KEY) : self::set($site, AutoLinkCheck::STATE_KEY, $start);

        $checkedByA = 0;
        $bReply     = null;
        [$a, $hooked] = self::hookedConnection($server, $site);
        $hooked->beforeStatement = static function (string $sql) use (&$bReply, $hooked, $site): void {
            if (str_contains($sql, 'lstr_site_settings') && (str_starts_with($sql, 'UPDATE') || str_starts_with($sql, 'INSERT'))) {
                $hooked->beforeStatement = null;
                $bReply = self::runner($site->luster())->run();
            }
        };
        $aReply = self::runner($a, checked: $checkedByA)->run();

        $report->check(
            "two calls take a run at once, from {$label}: one does it all, the other is turned away",
            $aReply === ['skipped' => true, 'reason' => 'Another check is still running']
                && is_array($bReply) && ($bReply['finished'] ?? false) === true
                && $checkedByA === 0
                && !AutoLinkCheckState::parse(self::stateValue($site))->isRunning(),
            json_encode(['a' => $aReply, 'b' => $bReply, 'checked by a' => $checkedByA]),
        );
    }

    /**
     * A stalls inside its backlink search on the first affiliate until its hold
     * has run out. B takes over on its own connection, finds the backlink, and
     * finishes. A then comes back with "missing": its save's claim changes no
     * row, the transaction rolls back, and B's "found" stays.
     *
     * The first affiliate is the one the run reaches first (approved, lowest id,
     * AffiliateRepo::nextForAutoCheck()), not necessarily one this check added: in
     * the full run, EverydayWorkCheck's affiliate comes before this check's two.
     */
    private static function staleCall(Report $report, DatabaseServer $server, LusterSite $site): void
    {
        self::remove($site, AutoLinkCheck::LAST_RUN_KEY);
        self::remove($site, AutoLinkCheck::STATE_KEY);

        $first = (new AffiliateRepo($site->luster()))->nextForAutoCheck(0);
        if ($first === null) {
            throw new RuntimeException('No approved affiliate for the stale call to stall on.');
        }
        $affiliateId = $first->id;
        $site->pdo()->prepare("UPDATE lstr_affiliates SET reciprocal_status = 'unchecked' WHERE id = ?")->execute([$affiliateId]);

        $now     = time();
        $bReply  = null;
        $stalled = false;
        $url     = $first->url;
        [$a]     = self::hookedConnection($server, $site);

        $aReply = (new AutoLinkCheck(
            $a,
            self::OWNER,
            checkLink: static fn (string $checking): array => ['status' => 'ok', 'redirect_url' => null],
            checkBacklink: static function (string $checking) use (&$bReply, &$now, &$stalled, $url, $site): string {
                if ($checking !== $url || $stalled) {
                    return 'found';
                }
                // A stalls here past its hold, and B does the whole run meanwhile.
                $stalled = true;
                $now += AutoLinkCheck::HOLD_SECONDS + 60;
                $bReply = self::runner($site->luster(), now: $now)->run();

                return 'missing';
            },
            now: static function () use (&$now): int {
                return $now;
            },
            clock: static fn (): float => 0.0,
        ))->run();

        $status = (string) $site->value('SELECT reciprocal_status FROM lstr_affiliates WHERE id = ?', [$affiliateId]);
        $report->check(
            'a call taken over while it was fetching can\'t save its old result over the newer one',
            ($aReply['taken_over'] ?? false) === true
                && ($aReply['affiliates_checked'] ?? null) === 0
                && is_array($bReply) && ($bReply['finished'] ?? false) === true
                && $status === 'found',
            json_encode(['a' => $aReply, 'b' => $bReply, 'reciprocal_status' => $status]),
        );
    }

    /**
     * While A's record save is inside its transaction (its claim has run, the
     * results are being written), B tries to change the state row on another
     * connection, giving up after a second. It has to wait for A's row lock and
     * gives up (lock wait timeout, 1205); A then commits as usual.
     */
    private static function rowLock(Report $report, DatabaseServer $server, LusterSite $site): void
    {
        self::remove($site, AutoLinkCheck::LAST_RUN_KEY);
        self::remove($site, AutoLinkCheck::STATE_KEY);

        $b = $server->connect($site->database);
        $b->exec('SET SESSION innodb_lock_wait_timeout = 1');
        $bError = null;
        $bRows  = null;

        [$a, $hooked] = self::hookedConnection($server, $site);
        $hooked->beforeStatement = static function (string $sql) use (&$bError, &$bRows, $hooked, $b): void {
            if (str_starts_with($sql, 'UPDATE lstr_affiliates')) {
                $hooked->beforeStatement = null;
                try {
                    $bRows = $b->exec("UPDATE lstr_site_settings SET setting_value = 'running 999 0 affiliates 0 - 0 0 0 0 0 0' WHERE setting_key = 'auto_link_check_run'");
                } catch (PDOException $e) {
                    $bError = (int) ($e->errorInfo[1] ?? 0);
                }
            }
        };
        $aReply = self::runner($a)->run();

        $report->check(
            'while a record\'s save is in its transaction, another connection can\'t change the state row: it waits on the lock',
            $bError === 1205 && $bRows === null && ($aReply['finished'] ?? false) === true,
            json_encode(['b error' => $bError, 'b rows' => $bRows, 'a' => $aReply]),
        );
    }

    /**
     * Inside A's finishing transaction (the state claimed idle, the date saved,
     * the Activity Log line about to be written), B makes a call on its own
     * connection. B reads what's committed, a run held by A, and is turned
     * away. Once A commits, a call finds it not due.
     */
    private static function arrivingWhileFinishing(Report $report, DatabaseServer $server, LusterSite $site): void
    {
        self::remove($site, AutoLinkCheck::LAST_RUN_KEY);
        self::remove($site, AutoLinkCheck::STATE_KEY);

        $bReply = null;
        $checkedByB = 0;
        [$a, $hooked] = self::hookedConnection($server, $site);
        $hooked->beforeStatement = static function (string $sql) use (&$bReply, &$checkedByB, $hooked, $site): void {
            if (str_starts_with($sql, 'INSERT INTO lstr_activity_log')) {
                $hooked->beforeStatement = null;
                $bReply = self::runner($site->luster(), checked: $checkedByB)->run();
            }
        };
        $aReply = self::runner($a)->run();
        $later  = self::runner($site->luster())->run();

        $report->check(
            'a call arriving while a run finishes is turned away, and never starts a new run',
            ($aReply['finished'] ?? false) === true
                && $bReply === ['skipped' => true, 'reason' => 'Another check is still running']
                && $checkedByB === 0
                && ($later['reason'] ?? null) === 'Not due yet',
            json_encode(['a' => $aReply, 'b' => $bReply, 'later' => $later]),
        );
    }

    /**
     * The Activity Log line fails inside the finishing transaction: the claim to
     * idle and the date roll back with it, the run is let go (held until 0), and
     * the next call finishes it.
     */
    private static function failedFinish(Report $report, DatabaseServer $server, LusterSite $site): void
    {
        self::remove($site, AutoLinkCheck::LAST_RUN_KEY);
        self::remove($site, AutoLinkCheck::STATE_KEY);
        $lines = static fn (): int => (int) $site->value("SELECT COUNT(*) FROM lstr_activity_log WHERE action = 'link-checker' AND description LIKE 'Auto-check completed%'");
        $linesBefore = $lines();

        [$a, $hooked] = self::hookedConnection($server, $site);
        $hooked->beforeStatement = static function (string $sql) use ($hooked): void {
            if (str_starts_with($sql, 'INSERT INTO lstr_activity_log')) {
                $hooked->beforeStatement = null;
                throw new RuntimeException('the log is full');
            }
        };
        $first = self::runner($a)->run();
        $state = AutoLinkCheckState::parse(self::stateValue($site));
        $date  = self::read($site, [AutoLinkCheck::LAST_RUN_KEY])[AutoLinkCheck::LAST_RUN_KEY];
        $afterFirst = $lines();

        $second = self::runner($site->luster())->run();

        $report->check(
            'a failure while recording a finished run rolls back the date and the log line, and the next call finishes it',
            ($first['finished'] ?? true) === false && ($first['errors'] ?? []) !== []
                && $state->isRunning() && $state->heldUntil === 0
                && $date === false
                && $afterFirst === $linesBefore
                && ($second['finished'] ?? false) === true
                && $lines() === $linesBefore + 1,
            json_encode(['first' => $first, 'state' => $state->toString(), 'date' => $date, 'second' => $second]),
        );
    }

    /**
     * public/cron/link-check.php over HTTP, only in the cases that check nothing,
     * so nothing goes on the network.
     */
    private static function overHttp(Report $report, LusterSite $site): void
    {
        $token = bin2hex(random_bytes(16));
        self::set($site, 'auto_link_check_token', $token);
        $path = '/public/cron/link-check.php?token=';

        $wrong = $site->browser->get($path . 'nope');

        self::set($site, AutoLinkCheck::ENABLED_KEY, '0');
        $off = $site->browser->get($path . $token);

        self::set($site, AutoLinkCheck::ENABLED_KEY, '1');
        self::set($site, AutoLinkCheck::STATE_KEY, 'running 50 ' . (time() + 600) . ' affiliates 0 - 0 0 0 0 0 ' . time());
        $held = $site->browser->get($path . $token);

        self::set($site, AutoLinkCheck::STATE_KEY, 'idle 51 0 affiliates 0 - 0 0 0 0 0 ' . time());
        self::set($site, AutoLinkCheck::LAST_RUN_KEY, date('Y-m-d H:i:s'));
        $notDue = $site->browser->get($path . $token);

        $answers = [
            'wrong token' => [$wrong->status, json_decode($wrong->body, true)],
            'off'         => [$off->status, json_decode($off->body, true)],
            'held'        => [$held->status, json_decode($held->body, true)],
            'not due'     => [$notDue->status, json_decode($notDue->body, true)],
        ];
        $report->check(
            'the Cron URL turns away a wrong token, and says when it\'s switched off, already running, or not due',
            $answers['wrong token'] === [403, ['error' => 'Forbidden']]
                && $answers['off'] === [200, ['skipped' => true, 'reason' => 'Auto-check is disabled']]
                && $answers['held'] === [200, ['skipped' => true, 'reason' => 'Another check is still running']]
                && $answers['not due'][0] === 200 && ($answers['not due'][1]['reason'] ?? null) === 'Not due yet',
            json_encode($answers),
        );
    }

    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

    /**
     * A runner whose checks answer at once without going anywhere: every link is
     * fine, and every backlink is found. $checked counts its link checks.
     */
    private static function runner(Database $db, int &$checked = 0, ?int $now = null): AutoLinkCheck
    {
        $now ??= time();

        return new AutoLinkCheck(
            $db,
            self::OWNER,
            checkLink: static function (string $url) use (&$checked): array {
                $checked++;
                return ['status' => 'ok', 'redirect_url' => null];
            },
            checkBacklink: static fn (string $url, string $owner, float $deadline): string => 'found',
            now: static fn (): int => $now,
            clock: static fn (): float => 0.0,
        );
    }

    /** @return array{0: Database, 1: HookedPdo} */
    private static function hookedConnection(DatabaseServer $server, LusterSite $site): array
    {
        /** @var HookedPdo $hooked */
        $hooked = $server->connect($site->database, HookedPdo::class);
        $db     = new Database($site->config());
        $pdo    = new \ReflectionProperty(Database::class, 'pdo');
        $pdo->setAccessible(true);
        $pdo->setValue($db, $hooked);

        return [$db, $hooked];
    }

    private static function addAffiliate(LusterSite $site, string $url): int
    {
        $site->pdo()->prepare("INSERT INTO lstr_affiliates (name, url, pending) VALUES (?, ?, 0)")->execute(['Auto check ' . $url, $url]);

        return (int) $site->pdo()->lastInsertId();
    }

    private static function addJoined(LusterSite $site, string $url): int
    {
        $site->pdo()->prepare('INSERT INTO lstr_joined (name, url) VALUES (?, ?)')->execute(['Auto check ' . $url, $url]);

        return (int) $site->pdo()->lastInsertId();
    }

    /**
     * The link results of every affiliate and joined listing, to put back the
     * ones this check's runs overwrite on rows that were already there.
     *
     * @return array{affiliates: list<array<string, mixed>>, joined: list<array<string, mixed>>}
     */
    private static function linkResults(LusterSite $site): array
    {
        return [
            'affiliates' => $site->rows('SELECT id, link_status, link_checked_at, link_redirect_url, reciprocal_status, reciprocal_checked_at FROM lstr_affiliates ORDER BY id'),
            'joined'     => $site->rows('SELECT id, link_status, link_checked_at, link_redirect_url FROM lstr_joined ORDER BY id'),
        ];
    }

    /** @param array{affiliates: list<array<string, mixed>>, joined: list<array<string, mixed>>} $results */
    private static function restoreLinkResults(LusterSite $site, array $results): void
    {
        $affiliate = $site->pdo()->prepare(
            'UPDATE lstr_affiliates SET link_status = ?, link_checked_at = ?, link_redirect_url = ?, reciprocal_status = ?, reciprocal_checked_at = ? WHERE id = ?'
        );
        foreach ($results['affiliates'] as $row) {
            $affiliate->execute([$row['link_status'], $row['link_checked_at'], $row['link_redirect_url'], $row['reciprocal_status'], $row['reciprocal_checked_at'], $row['id']]);
        }

        $joined = $site->pdo()->prepare('UPDATE lstr_joined SET link_status = ?, link_checked_at = ?, link_redirect_url = ? WHERE id = ?');
        foreach ($results['joined'] as $row) {
            $joined->execute([$row['link_status'], $row['link_checked_at'], $row['link_redirect_url'], $row['id']]);
        }
    }

    private static function stateValue(LusterSite $site): ?string
    {
        $value = self::read($site, [AutoLinkCheck::STATE_KEY])[AutoLinkCheck::STATE_KEY];

        return is_string($value) ? $value : null;
    }

    /**
     * Every row of lstr_site_settings, a NULL value as the string 'NULL' so it compares.
     *
     * @return array<string, string>
     */
    private static function everySetting(LusterSite $site): array
    {
        $all = [];
        foreach ($site->rows('SELECT setting_key, setting_value FROM lstr_site_settings') as $row) {
            $all[(string) $row['setting_key']] = $row['setting_value'] === null ? 'NULL' : (string) $row['setting_value'];
        }

        return $all;
    }

    /**
     * Each of $keys: its value, null when the row holds NULL, false when there's no row.
     *
     * @param list<string> $keys
     * @return array<string, string|null|false>
     */
    private static function read(LusterSite $site, array $keys): array
    {
        $found = [];
        foreach ($site->rows('SELECT setting_key, setting_value FROM lstr_site_settings') as $row) {
            $found[(string) $row['setting_key']] = $row['setting_value'] === null ? null : (string) $row['setting_value'];
        }

        $values = [];
        foreach ($keys as $key) {
            $values[$key] = array_key_exists($key, $found) ? $found[$key] : false;
        }

        return $values;
    }

    private static function set(LusterSite $site, string $key, ?string $value): void
    {
        self::remove($site, $key);
        $site->pdo()->prepare('INSERT INTO lstr_site_settings (setting_key, setting_value) VALUES (?, ?)')->execute([$key, $value]);
    }

    private static function remove(LusterSite $site, string $key): void
    {
        $site->pdo()->prepare('DELETE FROM lstr_site_settings WHERE setting_key = ?')->execute([$key]);
    }
}
