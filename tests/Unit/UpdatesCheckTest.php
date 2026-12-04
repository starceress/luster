<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Addons\Wishlist\Watcher\MatchingLock;
use Luster\Addons\Wishlist\Watcher\WatchRun;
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
use Luster\Support\NetworkUpdates\FeedsRun;
use Luster\Support\NetworkUpdates\NetworkUpdatesRepo;
use Luster\Support\NetworkUpdates\PostReading;
use Luster\Support\NetworkUpdates\UpdateFeeds;
use Luster\Support\NetworkUpdates\UpdateMention;
use Luster\Support\NetworkUpdates\UpdatePost;
use Luster\Support\NetworkUpdates\UpdatesCheck;
use Luster\Support\NetworkUpdates\UpdatesListener;
use Luster\Support\NetworkUpdates\UpdatesRun;
use Luster\Support\NetworkUpdates\UpdatesTurn;
use Luster\Support\ScheduledChecks;
use Luster\Tests\Unit\Support\NetworkUpdatesTables;
use Luster\Tests\Unit\Support\TracingPdo;
use PHPUnit\Framework\TestCase;

/**
 * The feed check moved to core (Wishlist Watcher plan W5, unit W5a): UpdatesCheck
 * reads the TFL/TAFL feeds for every switched-on feature, and the scheduled job is
 * there while any of them is on. The Wishlist Watcher is one feature; the other here is
 * a stand-in (UpdatesCheckTestFeature) with its own switch.
 *
 * UpdateFeeds and the Watcher run for real, the two networks faked behind
 * GuardedFetch's transport; TracingPdo (SQLite) plays the database and its locks.
 */
final class UpdatesCheckTest extends TestCase
{
    private const START = 1_800_000_000;
    private const HOUR  = 3600;
    private const DAY   = 86400;

    private const OTHER_SWITCH = 'test_feature_enabled';

    private int $now = self::START;
    private float $clock = 0.0;

    private TracingPdo $pdo;
    private Database $db;
    private Config $config;
    private NetworkUpdatesRepo $updates;

    /** @var list<string> network and page of every request */
    private array $requests = [];

    /** @var list<string> subjects of every email sent */
    private array $sent = [];

    /** How old TFL's one post is. */
    private int $postAge = self::HOUR;

    private UpdatesCheckTestFeature $other;

    protected function setUp(): void
    {
        defined('LUSTER_BASE') || define('LUSTER_BASE', dirname(__DIR__, 2));

        $cfgPath = tempnam(sys_get_temp_dir(), 'lstr_updatescheck_');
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
        $this->pdo->quiet('CREATE TABLE lstr_test_refs (mention_id INTEGER NOT NULL)');

        $this->db = new Database($this->config);
        (new \ReflectionProperty(Database::class, 'pdo'))->setValue($this->db, $this->pdo);
        $this->updates = new NetworkUpdatesRepo($this->db);

        // Only the feed check, unless a test switches another job on.
        $this->setting('overdue_notify_enabled', '0');
        $this->setting('pending_digest_enabled', '0');
        $this->setting('update_email_notify', '0');

        $this->other = new UpdatesCheckTestFeature(fn(): bool => $this->value(self::OTHER_SWITCH) === '1');

        NetworkAddressGuard::useResolverForTests(static fn(string $host): array => ['93.184.215.14']);
    }

    protected function tearDown(): void
    {
        NetworkAddressGuard::useResolverForTests(null);
        parent::tearDown();
    }

    // -----------------------------------------------------------------------
    // The scheduled job
    // -----------------------------------------------------------------------

    public function testWithTheWatcherOffAnotherFeatureStillHasTheFeedsRead(): void
    {
        $this->setting(self::OTHER_SWITCH, '1');
        $this->wish('Moonlit Harbor');

        $run = $this->runner()->run('task');

        self::assertSame(['wishlist_watch' => 'done'], $run['ran']);
        self::assertSame(['tfl 1', 'tafl 1', 'tfl 2', 'tafl 2'], $this->requests);
        self::assertSame(1, $this->rowCount('lstr_network_update_posts'), 'stored');
        self::assertSame(['read automatic', 'email'], $this->other->calls);
        self::assertSame(0, $this->rowCount('lstr_wishlist_watch_matches'), 'the watcher is off: nothing matched');
        self::assertSame((string) $this->now, $this->value(UpdatesCheck::LAST_SUCCESS));
        self::assertSame((string) $this->now, $this->value(UpdatesCheck::LAST_ATTEMPT), 'the runner claimed it');
        self::assertSame([], $this->pdo->locksHeld, 'the run lock is let go');
    }

    public function testWithEveryFeatureOffThereIsNoJob(): void
    {
        foreach (['0', '', 'yes', ' 1'] as $value) {
            $this->setting(self::OTHER_SWITCH, $value);
            $this->setting(WishlistWatcher::ENABLED, $value);
            self::assertSame([], $this->runner()->run('task')['ran'], "'{$value}' is off");
        }
        self::assertSame(0, $this->nextDue());
        self::assertSame([], $this->requests);

        $this->setting(self::OTHER_SWITCH, '1');
        self::assertSame([], $this->runner(withWatch: false)->run('task')['ran'], 'nothing installed reads the feeds');
    }

    public function testASwitchThatIsntInstalledMakesNoJob(): void
    {
        $this->setting(self::OTHER_SWITCH, '1');

        self::assertSame([], $this->runner(switches: [WishlistWatcher::ENABLED])->run('task')['ran']);
        self::assertSame(0, $this->nextDue());
    }

    public function testTheIntervalIsTheWatchersWhileItsOnElseTwelveHours(): void
    {
        $this->setting(self::OTHER_SWITCH, '1');
        $this->setting(WishlistWatcher::EVERY, '24');
        $this->setting(UpdatesCheck::LAST_ATTEMPT, (string) $this->now);
        $this->setting(self::PAGE_ONE_AT, (string) $this->now);

        $this->runner()->writeNextDue();
        self::assertSame($this->now + 12 * self::HOUR, $this->nextDue(), 'the watcher is off: 12 hours');

        $this->setting(WishlistWatcher::ENABLED, '1');
        $this->runner()->writeNextDue();
        self::assertSame($this->now + 24 * self::HOUR, $this->nextDue(), "the watcher's own interval");

        $this->setting(self::OTHER_SWITCH, '0');
        $this->runner()->writeNextDue();
        self::assertSame($this->now + 24 * self::HOUR, $this->nextDue(), 'the watcher alone, as before');
    }

    public function testAFailureIsLoggedUnderTheChecksOwnName(): void
    {
        $this->setting(self::OTHER_SWITCH, '1');
        $this->other->whenRead = static function (): never {
            throw new \RuntimeException('the stand-in broke');
        };

        $run = $this->runner()->run('task');

        self::assertSame(['wishlist_watch' => 'failed'], $run['ran']);
        self::assertSame(['TFL/TAFL updates failed: the stand-in broke'], $this->errors());
    }

    // -----------------------------------------------------------------------
    // One run
    // -----------------------------------------------------------------------

    public function testTheLookBackIsTheLargestAndTheWatcherMatchesOnlyWithinItsOwn(): void
    {
        $this->setting(WishlistWatcher::ENABLED, '1');
        $this->setting(WishlistWatcher::DAYS, '14');
        $this->setting(self::OTHER_SWITCH, '1');
        $this->other->days = 30;
        $this->postAge     = 20 * self::DAY;
        $this->wish('Moonlit Harbor');

        $run = $this->check()->run('automatic', true, 24, $this->deadline());

        self::assertSame(UpdatesRun::DONE, $run->outcome);
        self::assertSame(30, $this->state('tfl')['lookback_days_done'], 'read for the larger look-back');
        self::assertSame(1, $this->rowCount('lstr_network_update_mentions'), 'the 20-day-old post is stored');
        self::assertSame(0, $this->rowCount('lstr_wishlist_watch_matches'), 'but the watcher only matches its own 14 days');
    }

    public function testTheWatchersLookBackAloneWhenTheOtherIsOff(): void
    {
        $this->setting(WishlistWatcher::ENABLED, '1');
        $this->setting(WishlistWatcher::DAYS, '14');
        $this->other->days = 30;

        $this->check()->run('automatic', true, 24, $this->deadline());

        self::assertSame(14, $this->state('tfl')['lookback_days_done']);
        self::assertSame([], $this->other->calls, 'switched off: no turn');
    }

    public function testAFeatureThatThrowsDoesntStopTheOthers(): void
    {
        $this->setting(self::OTHER_SWITCH, '1');
        $this->other->whenRead = static function (): never {
            throw new \RuntimeException('first one broke');
        };
        $second = new UpdatesCheckTestFeature(static fn(): bool => true);

        try {
            $this->check([$this->other, $second])->run('automatic', true, 24, $this->deadline(), $this->send());
            self::fail('the failure is thrown once everyone had a turn');
        } catch (\RuntimeException $e) {
            self::assertSame('first one broke', $e->getMessage());
        }

        self::assertSame(['read automatic'], $second->calls, 'the other still had its turn (but no email)');
        self::assertNull($this->value(UpdatesCheck::LAST_SUCCESS), 'nothing recorded');
        self::assertNull($this->value(UpdatesCheck::CATCHING_UP));
        self::assertSame([], $this->pdo->locksHeld, 'the run lock is let go');
    }

    public function testAFeatureWhoseSettingsCantBeReadDoesntStopTheOthers(): void
    {
        $this->setting(WishlistWatcher::ENABLED, '1');
        $this->setting(self::OTHER_SWITCH, '1');
        $this->pdo->failOn = self::WATCHER_SETTINGS;

        try {
            $this->check()->run('automatic', true, 24, $this->deadline(), $this->send());
            self::fail("the watcher's failure is thrown once the other had its turn");
        } catch (\PDOException $e) {
            self::assertStringContainsString('Simulated failure', $e->getMessage());
        }

        self::assertSame(['tfl 1', 'tafl 1', 'tfl 2', 'tafl 2'], $this->requests, 'the feeds were read for the other');
        self::assertSame(['read automatic'], $this->other->calls, 'its turn, but no email');
        self::assertNull($this->value(UpdatesCheck::LAST_SUCCESS), 'nothing recorded');
        self::assertSame([], $this->pdo->locksHeld, 'the run lock is let go');
    }

    public function testASettingsReadThatFailsOnceDoesntStopCheckNowOrTheAutomaticCheck(): void
    {
        $this->setting(WishlistWatcher::ENABLED, '1');
        $this->setting(self::OTHER_SWITCH, '1');
        $this->wish('Moonlit Harbor');

        // The first look at the watcher's settings fails: the one that asks whether
        // anything is on. The other is, so the check goes ahead, and the watcher's
        // settings read fine inside the run.
        $this->pdo->failOn    = self::WATCHER_SETTINGS;
        $this->pdo->failTimes = 1;
        $run = $this->check()->checkNow();

        self::assertSame(UpdatesRun::DONE, $run->outcome);
        self::assertSame(['read check_now'], $this->other->calls);
        self::assertSame(1, $this->rowCount('lstr_wishlist_watch_matches'), 'the watcher matched too');

        $this->other->calls   = [];
        $this->pdo->failTimes = 1;
        self::assertSame('done', $this->check()->runAutomatic(true, 24, $this->deadline(), $this->send()));
        self::assertSame(['read automatic', 'email'], $this->other->calls);
    }

    public function testWhenNoFeatureCanSayItsOnTheFailureIsThrown(): void
    {
        $this->setting(WishlistWatcher::ENABLED, '1');
        $this->pdo->failOn = self::WATCHER_SETTINGS;

        foreach (['checkNow', 'runAutomatic', 'run'] as $way) {
            try {
                match ($way) {
                    'checkNow'     => $this->check()->checkNow(),
                    'runAutomatic' => $this->check()->runAutomatic(true, 24, $this->deadline()),
                    'run'          => $this->check()->run('automatic', true, 24, $this->deadline()),
                };
                self::fail($way . ' says nothing is off when it can\'t tell');
            } catch (\PDOException) {
                // As before W5a: a watcher whose settings can't be read fails the check.
            }
        }

        self::assertSame([], $this->requests);
        self::assertNull($this->value(UpdatesCheck::LAST_ATTEMPT), 'Check Now claimed nothing');
        self::assertSame([], $this->pdo->locksHeld);
    }

    public function testTheCleanUpKeepsWhatASwitchedOffFeatureStillPointsAt(): void
    {
        [$kept, $gone] = $this->oldMentions();
        $this->pdo->quiet('INSERT INTO lstr_test_refs (mention_id) VALUES (' . $kept . ')');
        $off       = new UpdatesCheckTestFeature(static fn(): bool => false);
        $off->refs = [['lstr_test_refs', 'mention_id']];
        $on        = new UpdatesCheckTestFeature(static fn(): bool => true);

        $run = $this->check([$off, $on])->run('automatic', true, 24, $this->deadline());

        self::assertSame(UpdatesRun::DONE, $run->outcome);
        self::assertSame([], $off->calls, 'off: no turn, but its rows still count');
        self::assertSame([$kept], $this->mentionIds([$kept, $gone]));
    }

    public function testTheWatchersMatchesAreKeptWhileOnlyTheOtherIsOn(): void
    {
        [$kept, $gone] = $this->oldMentions();
        $this->pdo->quiet("INSERT INTO lstr_wishlist (id, subject, url, type, active) VALUES (1, 'Old', '', 'wanted', 1)");
        $this->pdo->quiet(
            'INSERT INTO lstr_wishlist_watch_matches (wishlist_id, mention_id, kind, found_at, found_by)'
            . " VALUES (1, {$kept}, 'name', 1, 'automatic')"
        );
        $this->setting(self::OTHER_SWITCH, '1');

        $this->check()->run('automatic', true, 24, $this->deadline());

        self::assertSame([$kept], $this->mentionIds([$kept, $gone]));
    }

    public function testAFeatureThatCantStartLeavesTheCleanUpForLater(): void
    {
        [$kept, $gone] = $this->oldMentions();
        $this->setting(self::OTHER_SWITCH, '1');
        $this->other->whenRead = static fn(): string => UpdatesTurn::BUSY;

        $run = $this->check()->run('automatic', true, 24, $this->deadline(), $this->send());

        self::assertSame(UpdatesRun::OUT_OF_TIME, $run->outcome);
        self::assertSame([$kept, $gone], $this->mentionIds([$kept, $gone]), 'nothing cleaned up');
        self::assertSame('0', $this->value(UpdatesCheck::CATCHING_UP), 'the reading is recorded');
        self::assertSame((string) $this->now, $this->value(UpdatesCheck::LAST_SUCCESS));
        self::assertSame(['read automatic', 'email'], $this->other->calls, 'its email still has its turn');
    }

    public function testALockLostBeforeAFeaturesTurnEndsTheRun(): void
    {
        [$kept, $gone] = $this->oldMentions();
        $first           = new UpdatesCheckTestFeature(static fn(): bool => true);
        $first->whenRead = function (): string {
            $this->pdo->locksHeld = [];
            return UpdatesTurn::DONE;
        };
        $second = new UpdatesCheckTestFeature(static fn(): bool => true);

        $run = $this->check([$first, $second])->run('automatic', true, 24, $this->deadline(), $this->send());

        self::assertSame(UpdatesRun::LOCK_LOST, $run->outcome);
        self::assertSame(['read automatic'], $first->calls, 'no email');
        self::assertSame([], $second->calls, 'no turn');
        self::assertSame([$kept, $gone], $this->mentionIds([$kept, $gone]), 'nothing cleaned up');
        self::assertNull($this->value(UpdatesCheck::CATCHING_UP), 'nothing recorded');
    }

    public function testALockLostDuringTheLastTurnLeavesTheCleanUpAndTheRecord(): void
    {
        [$kept, $gone] = $this->oldMentions();
        $only           = new UpdatesCheckTestFeature(static fn(): bool => true);
        $only->whenRead = function (): string {
            $this->pdo->locksHeld = [];
            return UpdatesTurn::DONE;
        };

        $run = $this->check([$only])->run('automatic', true, 24, $this->deadline(), $this->send());

        self::assertSame(UpdatesRun::LOCK_LOST, $run->outcome);
        self::assertSame(['read automatic'], $only->calls, 'no email');
        self::assertSame([$kept, $gone], $this->mentionIds([$kept, $gone]), 'nothing cleaned up');
        self::assertNull($this->value(UpdatesCheck::CATCHING_UP), 'nothing recorded');
        self::assertNull($this->value(UpdatesCheck::LAST_SUCCESS));
    }

    public function testAFeatureThatFindsTheLockGoneEndsTheRun(): void
    {
        $first           = new UpdatesCheckTestFeature(static fn(): bool => true);
        $first->whenRead = static fn(): string => UpdatesTurn::LOCK_LOST;
        $second          = new UpdatesCheckTestFeature(static fn(): bool => true);

        $run = $this->check([$first, $second])->run('automatic', true, 24, $this->deadline());

        self::assertSame(UpdatesRun::LOCK_LOST, $run->outcome);
        self::assertSame([], $second->calls);
        self::assertNull($this->value(UpdatesCheck::LAST_SUCCESS));
    }

    public function testCheckNowNeverEmailsAndTheAutomaticCheckAsksEachFeature(): void
    {
        $this->setting(self::OTHER_SWITCH, '1');
        $this->other->emailSays = 'sent 1';

        $now = $this->check()->checkNow();
        self::assertSame(UpdatesRun::DONE, $now->outcome);
        self::assertSame(['read check_now'], $this->other->calls);
        self::assertSame((string) $this->now, $this->value(UpdatesCheck::LAST_ATTEMPT), 'Check Now claims the attempt itself');

        $this->other->calls = [];
        self::assertSame('done, sent 1', $this->check()->runAutomatic(true, 24, $this->deadline(), $this->send()));
        self::assertSame(['read automatic', 'email'], $this->other->calls);
    }

    public function testCheckNowWithinTwoMinutesIsRefused(): void
    {
        $this->setting(self::OTHER_SWITCH, '1');
        $this->setting(UpdatesCheck::LAST_ATTEMPT, (string) ($this->now - 60));

        $run = $this->check()->checkNow();

        self::assertSame(UpdatesRun::TOO_SOON, $run->outcome);
        self::assertSame($this->now - 60, $run->startedAt);
        self::assertSame([], $this->requests);
    }

    public function testWithEveryFeatureOffNothingIsAskedOfAnyone(): void
    {
        self::assertSame(UpdatesRun::OFF, $this->check()->checkNow()->outcome);
        self::assertSame('off', $this->check()->runAutomatic(true, 24, $this->deadline(), $this->send()));
        self::assertSame(UpdatesRun::OFF, $this->check()->run('automatic', true, 24, $this->deadline())->outcome, 'switched off after the runner looked');
        self::assertSame([], $this->requests);
        self::assertNull($this->value(UpdatesCheck::LAST_ATTEMPT));
        self::assertSame([], $this->pdo->locksHeld);
    }

    public function testWhileAnotherRunHoldsTheFeedsNothingIsRead(): void
    {
        $this->setting(self::OTHER_SWITCH, '1');
        $this->setting(UpdatesCheck::LAST_ATTEMPT, (string) ($this->now - 5));
        $this->pdo->lockAnswers[(new FeedRunLock($this->db, ''))->lockName()] = 0;

        $run = $this->check()->run('automatic', true, 24, $this->deadline());

        self::assertSame(UpdatesRun::STILL_RUNNING, $run->outcome);
        self::assertSame($this->now - 5, $run->startedAt);
        self::assertSame([], $this->requests);
        self::assertSame([], $this->other->calls);
    }

    public function testOnlyCheckNowAndAutomaticAreKnown(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->check()->run('wish_saved', true, 24, $this->deadline());
    }

    public function testTheWatchersCheckNowGivesTheOtherFeatureItsTurnToo(): void
    {
        $this->setting(WishlistWatcher::ENABLED, '1');
        $this->setting(self::OTHER_SWITCH, '1');
        $this->wish('Moonlit Harbor');

        $run = $this->watcher([$this->other])->checkNow();

        self::assertSame(WatchRun::DONE, $run->outcome);
        self::assertSame(1, $run->matched?->sureNew, 'the watcher matched');
        self::assertSame(['read check_now'], $this->other->calls, 'and the other had its turn after it');
    }

    public function testTheWatchersCheckNowIsOffWhileTheWatcherIsOff(): void
    {
        $this->setting(self::OTHER_SWITCH, '1');

        self::assertSame(WatchRun::OFF, $this->watcher([$this->other])->checkNow()->outcome);
        self::assertSame([], $this->requests);
    }

    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

    private const PAGE_ONE_AT = 'wishlist_watch_page_one_at';

    /** The watcher's own settings read (WishlistWatcher::settings(): eight keys). */
    private const WATCHER_SETTINGS = '/setting_key IN \(\?(?:, \?){7}\)$/';

    /** @param list<string>|null $switches */
    private function runner(bool $withWatch = true, ?array $switches = null): ScheduledChecks
    {
        $watch = fn(bool $askPageOne, int $maxOlderPages, Deadline $deadline, \Closure $send): string
            => $this->check()->runAutomatic($askPageOne, $maxOlderPages, $deadline, $send);

        return new ScheduledChecks(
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
            watchSwitches: $switches ?? [WishlistWatcher::ENABLED, self::OTHER_SWITCH],
        );
    }

    /**
     * The check with the real watcher, then the stand-in: the way Application builds it.
     *
     * @param list<UpdatesListener>|null $listeners
     */
    private function check(?array $listeners = null): UpdatesCheck
    {
        $updates = new NetworkUpdatesRepo($this->db);

        return new UpdatesCheck(
            $this->db,
            new FeedRunLock($this->db, ''),
            new UpdateFeeds($updates, $this->fetch()),
            $updates,
            $listeners ?? [$this->watcher(), $this->other],
            fn(): int => $this->now,
            fn(): float => $this->clock,
        );
    }

    /** @param list<UpdatesListener> $others */
    private function watcher(array $others = []): WishlistWatcher
    {
        $updates = new NetworkUpdatesRepo($this->db);
        $repo    = new WishlistWatchRepo($this->db);

        return new WishlistWatcher(
            $this->db,
            new FeedRunLock($this->db, ''),
            new UpdateFeeds($updates, $this->fetch()),
            $updates,
            $repo,
            new WishlistWatchMatcher($this->db, $repo),
            new MatchingLock($this->db, ''),
            fn(): int => $this->now,
            fn(): float => $this->clock,
            others: $others,
        );
    }

    /** TFL's page 1 opens Moonlit Harbor ($postAge old); TAFL's has nothing; there's no page 2. */
    private function fetch(): GuardedFetch
    {
        return new GuardedFetch(UpdateFeeds::USER_AGENT, function (array $request): array {
            $network          = str_contains($request['url'], 'animefanlistings') ? 'tafl' : 'tfl';
            $page             = preg_match('/[?&]paged=(\d+)/', $request['url'], $m) === 1 ? (int) $m[1] : 1;
            $this->requests[] = $network . ' ' . $page;
            if ($page > 1) {
                return ['status' => 404, 'body' => 'Not found', 'headers' => ['HTTP/1.1 404 Not Found']];
            }

            $items = $network === 'tfl'
                ? '<item><title>Movies: F/U/C/O</title>'
                    . '<link>https://thefanlistings.org/updates/2026/11/5000/</link>'
                    . '<pubDate>' . gmdate('D, d M Y H:i:s', $this->now - $this->postAge) . ' +0000</pubDate>'
                    . '<category><![CDATA[Movies]]></category>'
                    . '<guid isPermaLink="false">https://thefanlistings.org/updates/?p=5000</guid>'
                    . '<content:encoded><![CDATA[<p><strong>Closed Movies (open for applications)</strong><br />Moonlit Harbor</p>]]></content:encoded></item>'
                : '';

            return ['status' => 200, 'body' => '<?xml version="1.0" encoding="UTF-8"?><rss version="2.0" xmlns:content="http://purl.org/rss/1.0/modules/content/">'
                . '<channel><title>Updates</title>' . $items . '</channel></rss>', 'headers' => ['HTTP/1.1 200 OK']];
        });
    }

    private function deadline(): Deadline
    {
        return new Deadline(60.0, fn(): float => $this->clock);
    }

    /** @return \Closure(string, string, string): void */
    private function send(): \Closure
    {
        return function (string $to, string $subject, string $body): void {
            $this->sent[] = $subject;
        };
    }

    /**
     * Two mentions in a post older than the retention, so the clean-up would take both.
     *
     * @return array{0: int, 1: int}
     */
    private function oldMentions(): array
    {
        $post   = new UpdatePost('tfl', 4000, 'Old', 'https://thefanlistings.org/updates/?p=4000', $this->now - (NetworkUpdatesRepo::RETENTION_DAYS + 5) * self::DAY, ['Movies'], '<p>old</p>');
        $stored = $this->updates->storePost($post, new PostReading([
            new UpdateMention(UpdateMention::AVAILABLE, 'Kept Subject', '', '', 'Open', null),
            new UpdateMention(UpdateMention::AVAILABLE, 'Gone Subject', '', '', 'Open', null),
        ], []), $this->now - (NetworkUpdatesRepo::RETENTION_DAYS + 5) * self::DAY);

        return [$stored->added[0], $stored->added[1]];
    }

    /**
     * Which of these mentions are still stored.
     *
     * @param list<int> $ids
     * @return list<int>
     */
    private function mentionIds(array $ids): array
    {
        $rows = $this->pdo->query('SELECT id FROM lstr_network_update_mentions WHERE id IN (' . implode(', ', $ids) . ') ORDER BY id')->fetchAll(\PDO::FETCH_COLUMN);
        array_pop($this->pdo->statements);

        return array_map('intval', $rows);
    }

    /** @return array<string, mixed> */
    private function state(string $network): array
    {
        return $this->updates->readState($network);
    }

    private function wish(string $subject): void
    {
        $this->db->prepare('INSERT INTO lstr_wishlist (subject, url, type, active) VALUES (?, ?, ?, 1)')->execute([$subject, '', 'wanted']);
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

    private function rowCount(string $table): int
    {
        $count = (int) $this->pdo->query('SELECT COUNT(*) FROM ' . $table)->fetchColumn();
        array_pop($this->pdo->statements);

        return $count;
    }

    /** @return list<string> */
    private function errors(): array
    {
        $rows = $this->pdo->query('SELECT message FROM lstr_error_log ORDER BY id')->fetchAll(\PDO::FETCH_COLUMN);
        array_pop($this->pdo->statements);

        return array_map('strval', $rows);
    }
}

/** A feature that reads the feeds, for UpdatesCheckTest: it notes each turn and email. */
final class UpdatesCheckTestFeature implements UpdatesListener
{
    public int $days = 30;

    /** @var list<array{0: string, 1: string}> */
    public array $refs = [];

    /** @var list<string> */
    public array $calls = [];

    /** @var (\Closure(): string)|null what afterReading() does; DONE when null */
    public ?\Closure $whenRead = null;

    public string $emailSays = '';

    /** @param \Closure(): bool $isOn */
    public function __construct(private readonly \Closure $isOn) {}

    public function references(): array
    {
        return $this->refs;
    }

    public function begin(): ?UpdatesTurn
    {
        if (!($this->isOn)()) {
            return null;
        }
        $feature = $this;

        return new class ($feature) implements UpdatesTurn {
            public function __construct(private readonly UpdatesCheckTestFeature $feature) {}

            public function lookBackDays(): int
            {
                return $this->feature->days;
            }

            public function afterReading(FeedsRun $feeds, string $foundBy, int $now, Deadline $deadline, \Closure $stillHeld): string
            {
                $this->feature->calls[] = 'read ' . $foundBy;

                return $this->feature->whenRead !== null ? ($this->feature->whenRead)() : self::DONE;
            }

            public function email(\Closure $send, int $now): string
            {
                $this->feature->calls[] = 'email';

                return $this->feature->emailSays;
            }
        };
    }
}
