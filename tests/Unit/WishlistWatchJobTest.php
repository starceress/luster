<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Addons\Wishlist\Watcher\MatchingLock;
use Luster\Addons\Wishlist\Watcher\WishlistWatchMatcher;
use Luster\Addons\Wishlist\Watcher\WishlistWatchRepo;
use Luster\Addons\Wishlist\Watcher\WishlistWatcher;
use Luster\Core\Config;
use Luster\Core\Database;
use Luster\Core\GuardedFetch;
use Luster\Core\NetworkAddressGuard;
use Luster\Core\PendingItemsDigest;
use Luster\Core\UpdateChecker;
use Luster\Repositories\ListingRepo;
use Luster\Repositories\SiteSettingsRepo;
use Luster\Support\Deadline;
use Luster\Support\NetworkUpdates\FeedRunLock;
use Luster\Support\NetworkUpdates\NetworkUpdatesRepo;
use Luster\Support\NetworkUpdates\UpdateFeeds;
use Luster\Tests\Unit\Support\NetworkUpdatesTables;
use Luster\Tests\Unit\Support\TracingPdo;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Wishlist Watcher, unit W3: its automatic check as the scheduled-checks runner's
 * fifth job. When it's due (switched on, the add-on installed, its interval or the
 * 10 minutes while catching up), who may start it (never an admin page), what each
 * way of starting it may spend, the runner's claim as the only one, and the visitor's
 * one email.
 *
 * Most tests hand the runner a fake check that records what it was given; the ones
 * about the claim and the run lock hand it the real watcher, its two networks faked
 * behind GuardedFetch's transport.
 */
final class WishlistWatchJobTest extends TestCase
{
    private const START = 1_800_000_000;
    private const HOUR  = 3600;

    /** When a check last asked the networks for page 1 (the runner's own setting). */
    private const PAGE_ONE_AT = 'wishlist_watch_page_one_at';

    private int $now = self::START;
    private float $clock = 0.0;

    private TracingPdo $pdo;
    private Database $db;
    private Config $config;

    /** @var list<array{page_one: bool, pages: int, seconds: float, claimed: ?string}> what the fake check was given */
    private array $checks = [];

    /** What the fake check does while it runs, and what it says after. */
    private ?\Closure $whileChecking = null;
    private string $outcome = 'done';

    /** @var list<string> subjects of the emails sent */
    private array $sent = [];

    /** @var list<string> the real watcher's requests, "network page" */
    private array $requests = [];

    protected function setUp(): void
    {
        defined('LUSTER_BASE') || define('LUSTER_BASE', dirname(__DIR__, 2));

        $cfgPath = tempnam(sys_get_temp_dir(), 'lstr_watchjob_');
        file_put_contents($cfgPath, '<?php return ' . var_export([
            'owner_email'       => 'owner@example.com',
            'site_name'         => 'Test Site',
            'app_url'           => 'https://example.com/luster',
            'enth_table_prefix' => '',
        ], true) . ';');
        $this->config = new Config($cfgPath);
        unlink($cfgPath);

        $this->pdo            = TracingPdo::memory();
        $this->pdo->upsertKey = 'setting_key';
        foreach (array_filter(array_map('trim', explode(';', NetworkUpdatesTables::DDL . ';' . NetworkUpdatesTables::WISHLIST_DDL))) as $sql) {
            $this->pdo->quiet($sql);
        }
        $this->pdo->quiet(
            "CREATE TABLE lstr_error_log (
                id INTEGER PRIMARY KEY AUTOINCREMENT, level TEXT NOT NULL DEFAULT 'error',
                message TEXT NOT NULL, source TEXT NULL, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            )"
        );
        $this->pdo->quiet(
            'CREATE TABLE lstr_activity_log (
                id INTEGER PRIMARY KEY AUTOINCREMENT, admin_user_id INTEGER NULL, action TEXT NOT NULL,
                description TEXT NOT NULL, ip_address TEXT NULL, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            )'
        );
        $this->pdo->quiet(
            "CREATE TABLE owned (
                listingid INTEGER PRIMARY KEY, title TEXT NOT NULL DEFAULT '', subject TEXT NOT NULL DEFAULT '',
                url TEXT NOT NULL DEFAULT '', status INTEGER NOT NULL DEFAULT 2
            )"
        );
        $this->pdo->quiet('CREATE TABLE lstr_fanlisting_settings (fanlisting_id INTEGER PRIMARY KEY, last_updated TEXT NULL)');

        $this->db = new Database($this->config);
        (new \ReflectionProperty(Database::class, 'pdo'))->setValue($this->db, $this->pdo);

        // Only the watcher, unless a test switches another job on.
        $this->setting('overdue_notify_enabled', '0');
        $this->setting('pending_digest_enabled', '0');
        $this->setting('update_email_notify', '0');

        NetworkAddressGuard::useResolverForTests(static fn(string $host): array => ['93.184.215.14']);
    }

    protected function tearDown(): void
    {
        NetworkAddressGuard::useResolverForTests(null);
        parent::tearDown();
    }

    // -----------------------------------------------------------------------
    // When there's a job at all
    // -----------------------------------------------------------------------

    public function testTheJobIsOnlyThereWhileTheWatcherIsSwitchedOnExactly(): void
    {
        $run = $this->runner()->run('task');
        self::assertSame([], $run['ran'], 'never switched on: off');
        self::assertSame(0, $this->nextDue(), 'and nothing is due, ever');

        foreach (['0', '', 'yes', '2', ' 1'] as $value) {
            $this->setting(WishlistWatcher::ENABLED, $value);
            self::assertSame([], $this->runner()->run('task')['ran'], "'{$value}' is off");
        }
        self::assertSame([], $this->checks);

        $this->setting(WishlistWatcher::ENABLED, '1');
        self::assertSame(['wishlist_watch' => 'done'], $this->runner()->run('task')['ran']);
    }

    public function testWithoutTheWishlistAddonThereIsNoJob(): void
    {
        $this->setting(WishlistWatcher::ENABLED, '1');

        $run = $this->runner(withWatch: false)->run('task');

        self::assertSame([], $run['ran']);
        self::assertSame(0, $this->nextDue(), 'nothing switched on that this install can run');
        self::assertNull($this->value(WishlistWatcher::LAST_ATTEMPT));
    }

    public function testSwitchingItOnMakesItDueStraightAway(): void
    {
        $this->runner()->writeNextDue();
        self::assertSame(0, $this->nextDue());

        $this->setting(WishlistWatcher::ENABLED, '1');
        $this->runner()->writeNextDue();

        self::assertSame(12 * self::HOUR, $this->nextDue(), 'never checked: an interval after 1970, so due now; visits go by this');
    }

    // -----------------------------------------------------------------------
    // Who starts it, and what it may spend
    // -----------------------------------------------------------------------

    public function testAnAdminPageNeverRunsItButSaysItsDue(): void
    {
        $this->setting(WishlistWatcher::ENABLED, '1');

        $admin = $this->runner()->run('admin');

        self::assertSame([], $admin['ran']);
        self::assertSame([], $admin['left'], "it isn't left over either: it's not the admin page's to run");
        self::assertSame([], $this->checks);
        self::assertNull($this->value(WishlistWatcher::LAST_ATTEMPT), 'its timer is untouched');
        self::assertSame(12 * self::HOUR, $this->nextDue(), 'still due for the next visit, link or task');

        self::assertSame(['wishlist_watch' => 'done'], $this->runner()->run('visitor')['ran']);
    }

    /** @return array<string, array{0: string, 1: int, 2: float}> */
    public static function triggers(): array
    {
        return [
            'a visitor'     => ['visitor', 4, 12.0],
            'the link'      => ['link', 24, 60.0],
            'the task'      => ['task', 24, 60.0],
        ];
    }

    #[DataProvider('triggers')]
    public function testEachWayOfStartingItHasItsOwnDeadlineAndOlderPageLimit(string $trigger, int $pages, float $seconds): void
    {
        $this->setting(WishlistWatcher::ENABLED, '1');
        $this->clock = 500.0; // the run's clock has been going a while: the deadline starts with the job

        $this->runner()->run($trigger);

        self::assertCount(1, $this->checks);
        self::assertSame($pages, $this->checks[0]['pages']);
        self::assertSame($seconds, $this->checks[0]['seconds']);
    }

    // -----------------------------------------------------------------------
    // How often
    // -----------------------------------------------------------------------

    public function testTheFirstCheckAsksForPageOne(): void
    {
        $this->setting(WishlistWatcher::ENABLED, '1');

        $this->runner()->run('task');

        self::assertTrue($this->checks[0]['page_one']);
    }

    /** @return array<string, array{0: ?string, 1: int}> */
    public static function intervals(): array
    {
        return [
            'the default'      => [null, 12],
            'every 6 hours'    => ['6', 6],
            'every 48 hours'   => ['48', 48],
            'not a choice'     => ['7', 12],
            'not a number'     => ['twelve', 12],
        ];
    }

    #[DataProvider('intervals')]
    public function testItComesBackOnceItsIntervalHasPassed(?string $every, int $hours): void
    {
        $this->setting(WishlistWatcher::ENABLED, '1');
        if ($every !== null) {
            $this->setting(WishlistWatcher::EVERY, $every);
        }
        $last = $this->now - $hours * self::HOUR + 1;
        $this->setting(WishlistWatcher::LAST_ATTEMPT, (string) $last);

        self::assertSame([], $this->runner()->run('task')['ran'], 'a second early');
        self::assertSame($last + $hours * self::HOUR, $this->nextDue());

        $this->now++;
        self::assertSame(['wishlist_watch' => 'done'], $this->runner()->run('task')['ran']);
        self::assertTrue($this->checks[0]['page_one']);
        self::assertSame((string) $this->now, $this->value(WishlistWatcher::LAST_ATTEMPT));
        self::assertSame((string) $this->now, $this->value(self::PAGE_ONE_AT), 'it asked for page 1 now');
        self::assertSame($this->now + $hours * self::HOUR, $this->nextDue());
    }

    public function testWhileCatchingUpItComesBackAfterTenMinutesForOlderPagesOnly(): void
    {
        $this->setting(WishlistWatcher::ENABLED, '1');
        $this->setting(WishlistWatcher::CATCHING_UP, '1');
        $last = $this->now - 599;
        $this->setting(WishlistWatcher::LAST_ATTEMPT, (string) $last);
        $this->setting(self::PAGE_ONE_AT, (string) $last);

        self::assertSame([], $this->runner()->run('visitor')['ran']);
        self::assertSame($last + 600, $this->nextDue());

        $this->now++;
        self::assertSame(['wishlist_watch' => 'done'], $this->runner()->run('visitor')['ran']);
        self::assertFalse($this->checks[0]['page_one'], 'page 1 waits for the interval');
        self::assertSame((string) $last, $this->value(self::PAGE_ONE_AT), 'and its timer stays');
    }

    public function testCatchingUpPastTheIntervalAsksForPageOneToo(): void
    {
        $this->setting(WishlistWatcher::ENABLED, '1');
        $this->setting(WishlistWatcher::CATCHING_UP, '1');
        $this->setting(WishlistWatcher::LAST_ATTEMPT, (string) ($this->now - 600));
        $this->setting(self::PAGE_ONE_AT, (string) ($this->now - 12 * self::HOUR));

        $this->runner()->run('task');

        self::assertTrue($this->checks[0]['page_one'], 'an interval since page 1, though the last attempt was 10 minutes ago');
    }

    /**
     * An older page that keeps failing keeps the watcher catching up, so it comes back
     * every 10 minutes and each of those attempts moves the attempt timer on. Page 1 is
     * still asked for once an interval.
     */
    public function testRunsThatKeepCatchingUpStillAskForPageOneOnceAnInterval(): void
    {
        $this->setting(WishlistWatcher::ENABLED, '1');
        $this->whileChecking = fn() => $this->setting(WishlistWatcher::CATCHING_UP, '1');
        $start = $this->now;

        for ($run = 0; $run <= 6 * 13; $run++) {
            $this->runner()->run('task');
            $this->now += 600;
        }

        $asked = array_keys(array_filter(array_column($this->checks, 'page_one')));
        self::assertCount(79, $this->checks, 'a check every 10 minutes for 13 hours');
        self::assertSame([0, 72], $asked, 'page 1 at the start and again 12 hours later');
        self::assertSame((string) ($start + 72 * 600), $this->value(self::PAGE_ONE_AT));
    }

    /**
     * A check takes a few seconds. Page 1's timer counts from when the check was
     * claimed, like the attempt timer, so a run at the next due time asks for it.
     */
    public function testEachCheckOnTimeAsksForPageOneThoughChecksTakeTime(): void
    {
        $this->setting(WishlistWatcher::ENABLED, '1');
        $this->whileChecking = function (): void {
            $this->now += 4;
        };
        $claimed = [];

        for ($run = 0; $run < 4; $run++) {
            $claimed[] = $this->now;
            self::assertSame(['wishlist_watch' => 'done'], $this->runner()->run('task')['ran']);
            self::assertSame((string) $claimed[$run], $this->value(self::PAGE_ONE_AT), 'the claim\'s time, not when it finished');
            $this->now = $this->nextDue();
        }

        self::assertSame([true, true, true, true], array_column($this->checks, 'page_one'));
        self::assertSame(12 * self::HOUR, $claimed[3] - $claimed[2], 'every 12 hours, not 24');
    }

    public function testACheckThatReadNothingLeavesPageOneForTheNext(): void
    {
        $this->setting(WishlistWatcher::ENABLED, '1');
        $this->setting(WishlistWatcher::LAST_ATTEMPT, (string) ($this->now - 13 * self::HOUR));
        $this->setting(self::PAGE_ONE_AT, (string) ($this->now - 13 * self::HOUR));
        $this->outcome = 'still running';

        $this->runner()->run('task');
        self::assertTrue($this->checks[0]['page_one']);
        self::assertSame((string) ($this->now - 13 * self::HOUR), $this->value(self::PAGE_ONE_AT), 'nothing was asked');

        $this->now += 12 * self::HOUR;
        $this->outcome = 'out of time';
        $this->runner()->run('task');
        self::assertTrue($this->checks[1]['page_one'], 'so the next check asks for it');
        self::assertSame((string) $this->now, $this->value(self::PAGE_ONE_AT), 'a check that ran, even out of time, did');
    }

    public function testTheNextDueTimeGoesByWhatTheCheckLeft(): void
    {
        $this->setting(WishlistWatcher::ENABLED, '1');
        $this->whileChecking = fn() => $this->setting(WishlistWatcher::CATCHING_UP, '1');

        $this->runner()->run('task');
        self::assertSame($this->now + 600, $this->nextDue(), 'older pages owed: back in 10 minutes');

        $this->now += 600;
        $this->whileChecking = fn() => $this->setting(WishlistWatcher::CATCHING_UP, '0');
        $this->runner()->run('task');
        self::assertSame($this->now + 12 * self::HOUR, $this->nextDue(), 'caught up: the interval again');
    }

    // -----------------------------------------------------------------------
    // One claim
    // -----------------------------------------------------------------------

    public function testTwoRunsInARowCheckOnce(): void
    {
        $this->setting(WishlistWatcher::ENABLED, '1');

        self::assertSame(['wishlist_watch' => 'done'], $this->runner()->run('task')['ran']);
        self::assertSame([], $this->runner()->run('visitor')['ran']);
        self::assertCount(1, $this->checks);
    }

    public function testTheCheckStartsOnlyOnceTheRunnerHoldsTheClaim(): void
    {
        $this->setting(WishlistWatcher::ENABLED, '1');
        $this->setting(WishlistWatcher::LAST_ATTEMPT, (string) ($this->now - 13 * self::HOUR));

        $this->runner()->run('task');

        self::assertSame((string) $this->now, $this->checks[0]['claimed']);
    }

    public function testAClaimTakenBetweenTheReadAndTheClaimChecksNothing(): void
    {
        $this->setting(WishlistWatcher::ENABLED, '1');
        $this->setting(WishlistWatcher::LAST_ATTEMPT, (string) ($this->now - 13 * self::HOUR));
        $other = false;
        $this->pdo->beforeStatement = function (string $sql) use (&$other): void {
            if (!$other && str_contains($sql, 'AND setting_value = :seen')) {
                $other = true;
                $this->pdo->quiet("UPDATE lstr_site_settings SET setting_value = '{$this->now}' WHERE setting_key = 'wishlist_watch_last_attempt'");
            }
        };

        $run = $this->runner()->run('task');

        self::assertTrue($other);
        self::assertSame(['wishlist_watch' => 'claimed elsewhere'], $run['ran']);
        self::assertSame([], $this->checks);
    }

    /** The runner claimed a moment ago, so this is the real watcher's "too soon" case: it must still run. */
    public function testTheRealWatcherRunsWhatTheRunnerClaimedWithoutClaimingAgain(): void
    {
        $this->setting(WishlistWatcher::ENABLED, '1');
        $this->setting(WishlistWatcher::LAST_ATTEMPT, (string) ($this->now - 13 * self::HOUR));
        $this->wish('Moonlit Harbor');

        $run = $this->runner(real: true)->run('task');

        self::assertSame(['wishlist_watch' => 'done'], $run['ran']);
        self::assertSame(['tfl 1', 'tafl 1', 'tfl 2', 'tafl 2'], $this->requests, "page 1, then the look-back on to page 2, which isn't there");
        self::assertSame([['Moonlit Harbor', 'automatic']], $this->matchRows());
        self::assertSame((string) $this->now, $this->value(WishlistWatcher::LAST_SUCCESS));
        self::assertSame([], $this->pdo->locksHeld, 'the run lock is let go');
        self::assertNotNull($this->value('scheduled_checks_last_run'), 'it counts as a run of the checks');
    }

    public function testWhileAnotherCheckHoldsTheNetworksItSaysSoAndReadsNothing(): void
    {
        $this->setting(WishlistWatcher::ENABLED, '1');
        $this->wish('Moonlit Harbor');
        $this->pdo->lockAnswers[(new FeedRunLock($this->db, ''))->lockName()] = 0;

        $run = $this->runner(real: true)->run('task');

        self::assertSame(['wishlist_watch' => 'still running'], $run['ran']);
        self::assertSame([], $this->requests);
        self::assertSame([], $this->matchRows());
        self::assertSame((string) $this->now, $this->value(WishlistWatcher::LAST_ATTEMPT), 'the turn was taken: it waits for its interval');
    }

    public function testSwitchedOffAfterTheRunnerLookedItReadsNothing(): void
    {
        $this->wish('Moonlit Harbor');

        $outcome = $this->watcher()->runAutomatic(true, 24, new Deadline(60.0, fn(): float => $this->clock));

        self::assertSame('off', $outcome);
        self::assertSame([], $this->requests);
    }

    public function testAFailedCheckIsLoggedAndWaitsForItsInterval(): void
    {
        $this->setting(WishlistWatcher::ENABLED, '1');
        $this->whileChecking = static function (): never {
            throw new \RuntimeException('the networks are gone');
        };

        $run = $this->runner()->run('task');

        self::assertSame(['wishlist_watch' => 'failed'], $run['ran']);
        self::assertSame(['Wishlist Watcher failed: the networks are gone'], $this->errors());
        self::assertSame([], $this->runner()->run('task')['ran'], 'its timer moved on');
        self::assertSame($this->now + 12 * self::HOUR, $this->nextDue());
    }

    // -----------------------------------------------------------------------
    // A visitor's one email
    // -----------------------------------------------------------------------

    public function testAfterAVisitorsEmailTheCheckWaitsForTheNextRequest(): void
    {
        $this->setting(WishlistWatcher::ENABLED, '1');
        $this->setting(WishlistWatcher::LAST_ATTEMPT, (string) ($this->now - 12 * self::HOUR));
        $this->overdueListing(); // never sent: due since forever, so it goes first

        $first = $this->runner()->run('visitor');

        self::assertSame(['overdue' => 'sent'], $first['ran']);
        self::assertSame(['wishlist_watch'], $first['left']);
        self::assertSame([], $this->checks);
        self::assertSame((string) ($this->now - 12 * self::HOUR), $this->value(WishlistWatcher::LAST_ATTEMPT), 'not claimed: due again straight away');

        self::assertSame(['wishlist_watch' => 'done'], $this->runner()->run('visitor')['ran']);
    }

    public function testACheckThatSentNothingLeavesTheVisitorsEmailFree(): void
    {
        $this->setting(WishlistWatcher::ENABLED, '1');
        $this->overdueListing();
        $this->setting('overdue_notify_last_sent', (string) ($this->now - 86400));

        $run = $this->runner()->run('visitor');

        self::assertSame(['wishlist_watch' => 'done', 'overdue' => 'sent'], $run['ran'], 'the watcher was due first');
        self::assertSame(['[Test Site] Overdue fanlistings'], $this->sent);
    }

    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

    private function runner(bool $withWatch = true, bool $real = false): \Luster\Support\ScheduledChecks
    {
        $watch = function (bool $askPageOne, int $maxOlderPages, Deadline $deadline): string {
            $this->checks[] = [
                'page_one' => $askPageOne,
                'pages'    => $maxOlderPages,
                'seconds'  => $deadline->remaining(),
                'claimed'  => $this->value(WishlistWatcher::LAST_ATTEMPT),
            ];
            if ($this->whileChecking !== null) {
                ($this->whileChecking)();
            }

            return $this->outcome;
        };
        if ($real) {
            $watch = fn(bool $askPageOne, int $maxOlderPages, Deadline $deadline): string
                => $this->watcher()->runAutomatic($askPageOne, $maxOlderPages, $deadline);
        }

        return new \Luster\Support\ScheduledChecks(
            $this->db,
            $this->config,
            new ListingRepo($this->db, $this->config),
            new PendingItemsDigest($this->db, $this->config, false, false),
            new UpdateChecker(new SiteSettingsRepo($this->db), static fn(string $url): string => '{}'),
            send: function (string $to, string $subject, string $body): void {
                $this->sent[] = $subject;
            },
            now: fn(): int => $this->now,
            clock: fn(): float => $this->clock,
            watch: $withWatch ? $watch : null,
        );
    }

    private function watcher(): WishlistWatcher
    {
        $updates = new NetworkUpdatesRepo($this->db);
        $repo    = new WishlistWatchRepo($this->db);
        $fetch   = new GuardedFetch(UpdateFeeds::USER_AGENT, function (array $request): array {
            $network          = str_contains($request['url'], 'animefanlistings') ? 'tafl' : 'tfl';
            $page             = preg_match('/[?&]paged=(\d+)/', $request['url'], $m) === 1 ? (int) $m[1] : 1;
            $this->requests[] = $network . ' ' . $page;
            if ($page > 1) {
                return ['status' => 404, 'body' => 'Not found', 'headers' => ['HTTP/1.1 404 Not Found']];
            }

            return ['status' => 200, 'body' => $this->feed($network), 'headers' => ['HTTP/1.1 200 OK']];
        });

        return new WishlistWatcher(
            $this->db,
            new FeedRunLock($this->db, ''),
            new UpdateFeeds($updates, $fetch),
            $updates,
            $repo,
            new WishlistWatchMatcher($this->db, $repo),
            new MatchingLock($this->db, ''),
            fn(): int => $this->now,
            fn(): float => $this->clock,
        );
    }

    /** Page 1 of each feed: TFL's opens Moonlit Harbor, TAFL's has nothing. There's no page 2. */
    private function feed(string $network): string
    {
        $items = $network === 'tfl'
            ? '<item><title>Movies: F/U/C/O</title>'
                . '<link>https://thefanlistings.org/updates/2026/11/5000/</link>'
                . '<pubDate>' . gmdate('D, d M Y H:i:s', $this->now - self::HOUR) . ' +0000</pubDate>'
                . '<category><![CDATA[Movies]]></category>'
                . '<guid isPermaLink="false">https://thefanlistings.org/updates/?p=5000</guid>'
                . '<content:encoded><![CDATA[<p><strong>Closed Movies (open for applications)</strong><br />Moonlit Harbor</p>]]></content:encoded></item>'
            : '';

        return '<?xml version="1.0" encoding="UTF-8"?><rss version="2.0" xmlns:content="http://purl.org/rss/1.0/modules/content/">'
            . '<channel><title>Updates</title>' . $items . '</channel></rss>';
    }

    private function wish(string $subject): void
    {
        $this->db->prepare('INSERT INTO lstr_wishlist (subject, url, type, active) VALUES (?, ?, ?, 1)')->execute([$subject, '', 'wanted']);
    }

    private function overdueListing(): void
    {
        $this->setting('overdue_notify_enabled', '1');
        $this->pdo->quiet("INSERT INTO owned (listingid, title, url, status) VALUES (1, 'Moon', 'https://example.com/moon/', 2)");
        $this->pdo->quiet("INSERT INTO lstr_fanlisting_settings (fanlisting_id, last_updated) VALUES (1, '2000-01-01')");
    }

    private function setting(string $key, string $value): void
    {
        $this->pdo->quiet('REPLACE INTO lstr_site_settings (setting_key, setting_value) VALUES (' . $this->pdo->quote($key) . ', ' . $this->pdo->quote($value) . ')');
    }

    private function value(string $key): ?string
    {
        $stmt = $this->pdo->prepare('SELECT setting_value FROM lstr_site_settings WHERE setting_key = ?');
        $stmt->execute([$key]);
        array_pop($this->pdo->statements);
        $value = $stmt->fetchColumn();

        return $value === false ? null : (string) $value;
    }

    /** scheduled_checks_next_due's time. */
    private function nextDue(): int
    {
        $value = (string) $this->value('scheduled_checks_next_due');
        self::assertMatchesRegularExpression('/^\d+ \d+$/', $value, 'saved as "<time> <count>"');

        return (int) explode(' ', $value)[0];
    }

    /** @return list<array{0: string, 1: string}> each match's mention subject and how it was found */
    private function matchRows(): array
    {
        $rows = $this->pdo->query(
            'SELECT m.subject, w.found_by FROM lstr_wishlist_watch_matches w
               JOIN lstr_network_update_mentions m ON m.id = w.mention_id ORDER BY w.id'
        )->fetchAll(\PDO::FETCH_NUM);
        array_pop($this->pdo->statements);

        return array_map(static fn(array $row): array => [(string) $row[0], (string) $row[1]], $rows);
    }

    /** @return list<string> */
    private function errors(): array
    {
        $rows = $this->pdo->query('SELECT message FROM lstr_error_log ORDER BY id')->fetchAll(\PDO::FETCH_COLUMN);
        array_pop($this->pdo->statements);

        return array_map('strval', $rows);
    }
}
