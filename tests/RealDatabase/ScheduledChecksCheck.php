<?php

declare(strict_types=1);

namespace Luster\Tests\RealDatabase;

use Luster\Core\Database;
use Luster\Core\PendingItemsDigest;
use Luster\Core\UpdateChecker;
use Luster\Repositories\ListingRepo;
use Luster\Repositories\SiteSettingsRepo;
use Luster\Support\ScheduledChecks;

/**
 * The reminder emails' runner (Support\ScheduledChecks) on a real server.
 *
 * Two connections go for one timer, the second acting exactly between the first's
 * read and its claim (HookedPdo): only one may win, from a timer holding a time,
 * one holding NULL, and no row at all. That leans on what the server says: how many
 * rows an UPDATE changed, and MySQL's duplicate key (1062) for an INSERT that lost.
 *
 * The same for when the next check is due: a switch saved between one request's read
 * and its save of that time keeps its check due, even when it works out the same time.
 *
 * And the scheduled task (public/cron.php) runs a due check and records that it ran.
 *
 * Every setting it touches is put back afterwards, for the checks that follow.
 */
final class ScheduledChecksCheck
{
    /** The settings this check changes, put back when it's done. */
    private const TOUCHED = [
        'overdue_notify_enabled',
        'pending_digest_enabled',
        'update_email_notify',
        'overdue_notify_last_sent',
        'overdue_notify_last_emailed', // when the site has overdue listings, the cron probe sends
        'pending_digest_last_sent',
        'pending_digest_last_checked',
        'scheduled_checks_last_run',
        'scheduled_checks_last_trigger',
        'scheduled_checks_next_due',
    ];

    public static function run(Report $report, DatabaseServer $server, LusterSite $site): void
    {
        $report->section('Scheduled checks');

        $before = self::everySetting($site);
        $saved  = self::read($site, self::TOUCHED);
        try {
            self::scheduledTask($report, $site);

            self::set($site, 'overdue_notify_enabled', '0');
            self::set($site, 'update_email_notify', '0');
            self::set($site, 'pending_digest_enabled', '1');
            foreach (['a time' => '1000', 'NULL' => null, 'no row' => false] as $label => $start) {
                self::race($report, $server, $site, $label, $start);
            }
            self::nextDueRace($report, $server, $site);
        } finally {
            foreach ($saved as $key => $value) {
                $value === false ? self::remove($site, $key) : self::set($site, $key, $value);
            }
        }

        // Every setting, not just TOUCHED, so one this check changes and forgets to put
        // back (like the next due time) is caught too.
        $after   = self::everySetting($site);
        $changed = array_keys(array_diff_assoc($after, $before) + array_diff_assoc($before, $after));
        $report->check(
            'the scheduled checks leave every setting as they found it, for the checks that follow',
            $changed === [],
            'changed: ' . implode(', ', $changed),
        );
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
     * cron.php with an overdue check due: it claims the day and records 'task'. Only
     * the overdue check is on: the digest and the update email would change settings
     * this check doesn't put back (a GitHub check writes the update cache).
     */
    private static function scheduledTask(Report $report, LusterSite $site): void
    {
        self::set($site, 'overdue_notify_enabled', '1');
        self::set($site, 'pending_digest_enabled', '0');
        self::set($site, 'update_email_notify', '0');
        foreach (['overdue_notify_last_sent', 'scheduled_checks_last_run', 'scheduled_checks_last_trigger'] as $key) {
            self::remove($site, $key);
        }

        $before = time();
        $code   = $site->runCron();
        $after  = self::read($site, self::TOUCHED);

        $report->check(
            'the scheduled task (cron.php) runs a due check and records that it ran',
            $code === 0
                && $after['scheduled_checks_last_trigger'] === 'task'
                && is_string($after['scheduled_checks_last_run']) && (int) $after['scheduled_checks_last_run'] >= $before
                && is_string($after['overdue_notify_last_sent']) && (int) $after['overdue_notify_last_sent'] >= $before,
            'exit ' . $code . ', ' . json_encode($after),
        );
    }

    /**
     * Connection A reads the digest's timer, then, just before A's claim, connection
     * B runs the whole digest: claims, gathers and sends. A's claim then finds the
     * timer moved and leaves it.
     *
     * @param string|null|false $start the timer before: a value, NULL, or no row (false)
     */
    private static function race(Report $report, DatabaseServer $server, LusterSite $site, string $label, string|null|false $start): void
    {
        self::remove($site, 'pending_digest_last_sent');
        self::remove($site, 'pending_digest_last_checked');
        if ($start !== false) {
            $site->pdo()->prepare('INSERT INTO lstr_site_settings (setting_key, setting_value) VALUES (?, ?)')
                ->execute(['pending_digest_last_checked', $start]);
        }

        $gathered = 0;
        $sent     = 0;
        $runner   = static function (Database $db, int $now) use ($site, &$gathered, &$sent): ScheduledChecks {
            return self::runner($site, $db, $now, $gathered, $sent);
        };

        [$a, $hooked] = self::hookedConnection($server, $site);
        $b       = $site->luster();
        $bResult = null;
        $hooked->beforeStatement = static function (string $sql) use (&$bResult, $hooked, $b, $runner): void {
            if (str_starts_with($sql, 'UPDATE lstr_site_settings SET setting_value = :value WHERE') || str_ends_with($sql, 'VALUES (:key, :value)')) {
                $hooked->beforeStatement = null;
                $bResult = $runner($b, 1_900_000_002)->run(ScheduledChecks::TASK);
            }
        };
        $aResult = $runner($a, 1_900_000_001)->run(ScheduledChecks::TASK);
        $timer   = self::read($site, self::TOUCHED)['pending_digest_last_checked'];

        $report->check(
            "two connections claim one timer holding {$label}: exactly one wins and sends",
            ($aResult['ran']['digest'] ?? null) === 'claimed elsewhere'
                && ($bResult['ran']['digest'] ?? null) === 'sent'
                && $gathered === 1 && $sent === 1
                && $timer === '1900000002',
            json_encode(['a' => $aResult, 'b' => $bResult, 'gathered' => $gathered, 'sent' => $sent, 'timer' => $timer]),
        );
    }

    /**
     * Connection A sends the digest, and just before A saves when the next check is
     * due, connection B switches on an overdue check that's been due exactly as long
     * as the saved time says, and saves. B works out the very time already saved, but
     * its save still changes the row (the count moves on), so A's save, worked out
     * with the overdue check off, fails, and A works the time out again. The overdue
     * check stays due now instead of a week away.
     */
    private static function nextDueRace(Report $report, DatabaseServer $server, LusterSite $site): void
    {
        $due = 1_900_000_000;
        self::set($site, 'overdue_notify_enabled', '0');
        self::set($site, 'update_email_notify', '0');
        self::set($site, 'pending_digest_enabled', '1');
        self::set($site, 'overdue_notify_last_sent', (string) ($due - ScheduledChecks::OVERDUE_EVERY));
        self::set($site, 'pending_digest_last_sent', (string) ($due - ScheduledChecks::DIGEST_EVERY));
        self::remove($site, 'pending_digest_last_checked');

        $gathered = 0;
        $sent     = 0;
        $b        = $site->luster();
        self::runner($site, $b, $due, $gathered, $sent)->writeNextDue();
        $first = self::nextDue($site);

        [$a, $hooked] = self::hookedConnection($server, $site);
        $second = null;
        $hooked->beforeStatement = static function (string $sql) use (&$second, &$gathered, &$sent, $hooked, $b, $site, $due): void {
            if ($sent > 0 && str_contains($sql, 'AND setting_value = :seen')) {
                $hooked->beforeStatement = null;
                self::set($site, 'overdue_notify_enabled', '1');
                self::runner($site, $b, $due + 2, $gathered, $sent)->writeNextDue();
                $second = self::nextDue($site);
            }
        };
        $aResult = self::runner($site, $a, $due + 1, $gathered, $sent)->run(ScheduledChecks::TASK);
        $last    = self::nextDue($site);

        $report->check(
            'a switch saved between a run\'s read and its next-due save keeps its check due, even when it works out the time already saved',
            ($aResult['ran']['digest'] ?? null) === 'sent'
                && $first !== null && $first[0] === $due
                && $second !== null && $second[0] === $due && $second[1] > $first[1]
                && $last !== null && $last[0] === $due && $last[1] > $second[1],
            json_encode(['a' => $aResult, 'first' => $first, 'second' => $second, 'last' => $last]),
        );
    }

    /**
     * scheduled_checks_next_due as [time, count], or null when it isn't saved that way.
     *
     * @return array{0: int, 1: int}|null
     */
    private static function nextDue(LusterSite $site): ?array
    {
        $value = self::read($site, ['scheduled_checks_next_due'])['scheduled_checks_next_due'];
        if (!is_string($value) || preg_match('/^(\d+) (\d+)$/', $value, $m) !== 1) {
            return null;
        }

        return [(int) $m[1], (int) $m[2]];
    }

    /**
     * A runner on $db at the time $now: emails and the digest's gather are stand-ins
     * that count into $sent and $gathered (one member waiting), and GitHub is never asked.
     */
    private static function runner(LusterSite $site, Database $db, int $now, int &$gathered, int &$sent): ScheduledChecks
    {
        $config = $site->config();

        return new ScheduledChecks(
            $db,
            $config,
            new ListingRepo($db, $config),
            new PendingItemsDigest($db, $config, false, false),
            new UpdateChecker(new SiteSettingsRepo($db), static fn(): bool => false),
            send: static function () use (&$sent): void {
                $sent++;
            },
            gather: static function () use (&$gathered): array {
                $gathered++;
                return [
                    'members'     => ['total' => 1, 'by_listing' => [['subject' => 'Race', 'count' => 1]]],
                    'affiliates'  => ['total' => 0],
                    'codes'       => ['total' => 0],
                    'updates'     => ['total' => 0],
                    'kim'         => null,
                    'adoption'    => null,
                    'grand_total' => 1,
                ];
            },
            now: static fn(): int => $now,
        );
    }

    /**
     * A second connection to the site's database whose statements can be held up
     * (HookedPdo), wrapped as a Database.
     *
     * @return array{0: Database, 1: HookedPdo}
     */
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
