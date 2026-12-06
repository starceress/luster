<?php

declare(strict_types=1);

namespace Luster\Tests\RealDatabase;

use Luster\Core\Database;
use Luster\Core\PendingItemsDigest;
use Luster\Core\UpdateChecker;
use Luster\Repositories\ListingRepo;
use Luster\Repositories\SiteSettingsRepo;
use Luster\Support\CheckingLink;
use Luster\Support\OwnListings\OwnListingsWatch;
use Luster\Support\ScheduledChecks;
use Luster\Support\VisitorChecks;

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
 * A visitor's request (public/cron/visit.php) over HTTP: the image, a due check run
 * as a visitor, nothing when nothing's due, nothing when switched off in Settings.
 * Before it, every embed on the stand-in host page carries the script tag that asks
 * for it while a check is due, and after it, with nothing due, none does.
 *
 * The checking link (public/cron/run.php), as a scheduling site opens it: the link
 * Settings shows runs a due check and says so in JSON, and without its token, with a
 * wrong one, or after "Make a New Link", it's turned away.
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
        VisitorChecks::SWITCH,
        CheckingLink::TOKEN, // "Make a New Link" changes it
        'stale_days',   // the Notifications form saves these too
        'overdue_days',
        OwnListingsWatch::ENABLED, // and the warnings for your own listings, off when not ticked
    ];

    /** @param array<string, int|string> $ids for the embeds: the listing they draw */
    public static function run(Report $report, DatabaseServer $server, LusterSite $site, array $ids = []): void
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
            self::visits($report, $site, (int) ($ids['listing'] ?? 0));
            self::checkingLink($report, $site);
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
     * public/cron/visit.php over HTTP, asked for the way a visitor's browser asks.
     *
     * With the overdue check due, and no next-due time or switch saved (as on an
     * install updated from before these checks), it answers with a 1x1 image that
     * isn't kept and sets no cookie, and runs the check as a visitor. Asked again
     * straight away, nothing is due, and nothing changes. Switched off through the
     * real Settings > Notifications form, it runs nothing even with a check due.
     */
    private static function visits(Report $report, LusterSite $site, int $listing): void
    {
        self::set($site, 'overdue_notify_enabled', '1');
        self::set($site, 'pending_digest_enabled', '0');
        self::set($site, 'update_email_notify', '0');
        foreach (['overdue_notify_last_sent', 'scheduled_checks_next_due', 'scheduled_checks_last_run', 'scheduled_checks_last_trigger', VisitorChecks::SWITCH] as $key) {
            self::remove($site, $key);
        }

        if ($listing > 0) {
            self::embedsWhileDue($report, $site, $listing);
        }

        $before = time();
        $first  = self::askAsAVisitor($site);
        $after  = self::read($site, self::TOUCHED);
        $due    = self::nextDue($site);
        $report->check(
            'a visitor\'s request (cron/visit.php) answers with an image that isn\'t kept, and runs a due check as a visitor',
            $first['status'] === 200
                && $first['type'] === 'image/gif'
                && str_contains($first['cache'], 'no-store')
                && !$first['cookie']
                && str_starts_with($first['body'], 'GIF89a')
                && $after['scheduled_checks_last_trigger'] === 'visitor'
                && is_string($after['overdue_notify_last_sent']) && (int) $after['overdue_notify_last_sent'] >= $before
                && $due !== null && $due[0] > $before,
            json_encode(['response' => ['body' => bin2hex(substr($first['body'], 0, 6))] + $first, 'after' => $after, 'next_due' => $due], JSON_INVALID_UTF8_SUBSTITUTE),
        );

        $second = self::askAsAVisitor($site);
        $again  = self::read($site, self::TOUCHED);
        $report->check(
            'asked again straight away, with nothing due, it answers and changes nothing',
            $second['status'] === 200 && str_starts_with($second['body'], 'GIF89a') && $again === $after,
            json_encode(['before' => $after, 'after' => $again]),
        );

        if ($listing > 0) {
            $members = self::openEmbed($site, 'members', $listing);
            $report->check(
                'with nothing due after that visit, a page\'s embeds carry no script tag',
                $members['status'] === 200 && str_contains($members['body'], 'fl-embed') && !str_contains($members['body'], 'luster-checks.js'),
                self::excerpt($members['body']),
            );
        }

        // The Settings page first, as the owner would open it: its form's token.
        $site->browser->get('/public/admin/settings');
        $page = $site->browser->post('/public/admin/settings/notifications', [
            'update_email_notify'    => '0',
            'pending_digest_enabled' => '0',
            'overdue_notify_enabled' => '1',
            'stale_days'             => '45',
            'overdue_days'           => '55',
            VisitorChecks::SWITCH    => '0',
        ]);
        // Due again, and never worked out: only the switch can stop it now.
        self::remove($site, 'overdue_notify_last_sent');
        self::remove($site, 'scheduled_checks_next_due');
        $off     = self::askAsAVisitor($site);
        $stopped = self::read($site, self::TOUCHED);
        $report->check(
            'switched off in Settings > Notifications, a visitor\'s request runs nothing',
            $stopped[VisitorChecks::SWITCH] === '0'
                && $off['status'] === 200
                && $stopped['overdue_notify_last_sent'] === false
                && $stopped['scheduled_checks_next_due'] === false,
            json_encode(['saved' => $page->status, 'settings' => $stopped]),
        );
    }

    /**
     * The checking link over HTTP. The real Settings page shows it (making its token the
     * first time), and opened with that token it runs the due overdue check as the link
     * and answers JSON saying so. Without a token, or with a wrong one, it's a 403 and
     * nothing runs. "Make a New Link" on the real Notifications form makes a new token:
     * the old link is turned away and the new one works. Settings then says the link
     * ran last.
     */
    private static function checkingLink(Report $report, LusterSite $site): void
    {
        self::set($site, 'overdue_notify_enabled', '1');
        self::set($site, 'pending_digest_enabled', '0');
        self::set($site, 'update_email_notify', '0');

        $settings = $site->browser->get('/public/admin/settings');
        $shown    = preg_match('#/cron/run\.php\?token=([0-9a-f]{32})#', $settings->body, $found) === 1 ? $found[1] : '';
        $report->check(
            'Settings > Notifications shows the checking link, with its token',
            $shown !== '' && $shown === self::read($site, [CheckingLink::TOKEN])[CheckingLink::TOKEN],
            $settings->excerpt(),
        );

        // Opening an admin page runs the checks too (as the signed-in admin), so the
        // overdue check is made due again only now, for the link to find.
        foreach (['overdue_notify_last_sent', 'scheduled_checks_last_trigger'] as $key) {
            self::remove($site, $key);
        }

        $none  = self::openLink($site, null);
        $wrong = self::openLink($site, str_repeat('0', 32));
        $report->check(
            'the checking link without its token, or with a wrong one, is turned away and runs nothing',
            $none['status'] === 403 && $wrong['status'] === 403
                && str_contains($none['body'], 'Forbidden')
                && self::read($site, ['scheduled_checks_last_trigger'])['scheduled_checks_last_trigger'] === false,
            json_encode(['none' => $none, 'wrong' => $wrong]),
        );

        $before = time();
        $ran    = self::openLink($site, $shown);
        $json   = json_decode($ran['body'], true);
        $after  = self::read($site, ['scheduled_checks_last_trigger', 'overdue_notify_last_sent']);
        $report->check(
            'opened with its token, the checking link runs the due check as the link and says so',
            $ran['status'] === 200
                && str_starts_with($ran['type'], 'application/json')
                && str_contains($ran['cache'], 'no-store')
                && !$ran['cookie']
                && is_array($json) && ($json['ok'] ?? false) === true && array_key_exists('overdue', (array) ($json['ran'] ?? []))
                && $after['scheduled_checks_last_trigger'] === 'link'
                && is_string($after['overdue_notify_last_sent']) && (int) $after['overdue_notify_last_sent'] >= $before,
            json_encode(['response' => $ran, 'after' => $after]),
        );

        $site->browser->get('/public/admin/settings');
        $page = $site->browser->post('/public/admin/settings/notifications', [
            'update_email_notify'    => '0',
            'pending_digest_enabled' => '0',
            'overdue_notify_enabled' => '1',
            'stale_days'             => '45',
            'overdue_days'           => '55',
            VisitorChecks::SWITCH    => '1',
            'new_checking_link'      => '1',
        ]);
        $new     = (string) self::read($site, [CheckingLink::TOKEN])[CheckingLink::TOKEN];
        $old     = self::openLink($site, $shown);
        $current = self::openLink($site, $new);
        $report->check(
            '"Make a New Link" turns the old checking link away, and the new one works',
            $new !== $shown && preg_match('/^[0-9a-f]{32}$/', $new) === 1
                && $old['status'] === 403 && $current['status'] === 200
                && str_contains($page->body, 'Your checking link is new'),
            json_encode(['saved' => $page->status, 'old' => $old['status'], 'new' => $current['status']]),
        );

        $card = $site->browser->get('/public/admin/settings');
        $report->check(
            'Settings says the checks last ran by the checking link',
            str_contains($card->text(), 'by your checking link'),
            $card->excerpt(),
        );
    }

    /**
     * One GET of public/cron/run.php, as a scheduling site opens it: no cookies, and
     * the token, or none.
     *
     * @return array{status: int, type: string, cache: string, cookie: bool, body: string}
     */
    private static function openLink(LusterSite $site, ?string $token): array
    {
        $headers = [];
        $curl    = curl_init($site->url . '/public/cron/run.php' . ($token === null ? '' : '?token=' . rawurlencode($token)));
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 120,
            CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$headers): int {
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) {
                    $headers[strtolower(trim($parts[0]))] = trim($parts[1]);
                }
                return strlen($line);
            },
        ]);
        $body = curl_exec($curl);

        return [
            'status' => (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE),
            'type'   => $headers['content-type'] ?? '',
            'cache'  => $headers['cache-control'] ?? '',
            'cookie' => isset($headers['set-cookie']),
            'body'   => is_string($body) ? $body : '',
        ];
    }

    /**
     * Every embed on the stand-in host page while a check is due (no next-due time yet,
     * as on an install updated from before these checks). An embed that shows its page
     * carries VisitorChecks' script tag exactly once: at the end of its HTML, or inside
     * it where an embed draws another one's form within its own. An empty answer, an
     * HTML comment or a lone error line carries none. The five the unit tests can't draw
     * (codes, the joined lists and collective-stats need MySQL or tables the harness
     * doesn't make) have to show their page with it. Each is its own visit, so each gets
     * its own tag; these requests carry no cookies and run no script, so nothing runs.
     */
    private static function embedsWhileDue(Report $report, LusterSite $site, int $listing): void
    {
        $wrong = [];
        $shown = [];
        foreach (glob(LusterSite::repoRoot() . '/public/embed/*.php') ?: [] as $file) {
            $embed = basename($file, '.php');
            $page  = self::openEmbed($site, $embed, $listing);
            $body  = trim($page['body']);
            $tags  = substr_count($body, 'luster-checks.js');
            $blank = $body === ''
                || str_starts_with($body, '<!--')
                || (preg_match('#^<p class="fl-(?:errors|empty)">.*</p>$#s', $body) === 1 && substr_count($body, '<p') === 1);
            if ($page['status'] !== 200 || $tags !== ($blank ? 0 : 1)) {
                $wrong[] = "{$embed}: HTTP {$page['status']}, {$tags} tags" . ($blank ? ' on an empty or error answer' : '') . ' (' . self::excerpt($body) . ')';
            }
            if (!$blank) {
                $shown[] = $embed;
            }
        }
        $report->check(
            'with a check due, every embed that shows its page carries the visit\'s script tag once, and an empty or error answer none',
            $wrong === [],
            implode('; ', $wrong),
        );

        $missing = array_diff(['codes', 'joined', 'latest-joined-listing', 'random-joined-listing', 'collective-stats'], $shown);
        $report->check(
            'among them codes, the joined lists and collective-stats, which only this check draws',
            $missing === [],
            'not shown: ' . implode(', ', $missing),
        );
    }

    /**
     * One embed on the stand-in host page, for the given listing, as a new visitor.
     *
     * @return array{status: int, body: string}
     */
    private static function openEmbed(LusterSite $site, string $embed, int $listing): array
    {
        $curl = curl_init($site->url . '/embed-host.php?embed=' . rawurlencode($embed) . '&listing=' . $listing);
        curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60]);
        $body = curl_exec($curl);

        return [
            'status' => (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE),
            'body'   => is_string($body) ? $body : '',
        ];
    }

    private static function excerpt(string $html): string
    {
        return substr(trim((string) preg_replace('/\s+/', ' ', strip_tags($html))), 0, 120);
    }

    /**
     * One GET of public/cron/visit.php, with no cookies, like an image a visitor's
     * page asks for.
     *
     * @return array{status: int, type: string, cache: string, cookie: bool, body: string}
     */
    private static function askAsAVisitor(LusterSite $site): array
    {
        $headers = [];
        $curl    = curl_init($site->url . '/public/cron/visit.php');
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 60,
            CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$headers): int {
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) {
                    $headers[strtolower(trim($parts[0]))] = trim($parts[1]);
                }
                return strlen($line);
            },
        ]);
        $body = curl_exec($curl);

        return [
            'status' => (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE),
            'type'   => $headers['content-type'] ?? '',
            'cache'  => $headers['cache-control'] ?? '',
            'cookie' => isset($headers['set-cookie']),
            'body'   => is_string($body) ? $body : '',
        ];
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
