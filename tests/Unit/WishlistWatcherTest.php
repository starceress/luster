<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Addons\Wishlist\Watcher\MatchingBusy;
use Luster\Addons\Wishlist\Watcher\MatchingLock;
use Luster\Addons\Wishlist\Watcher\WatchMatchRules;
use Luster\Addons\Wishlist\Watcher\WatchPage;
use Luster\Addons\Wishlist\Watcher\WatchRun;
use Luster\Addons\Wishlist\Watcher\WishlistWatcher;
use Luster\Addons\Wishlist\Watcher\WishlistWatchMatcher;
use Luster\Addons\Wishlist\Watcher\WishlistWatchRepo;
use Luster\Core\Config;
use Luster\Core\Database;
use Luster\Core\GuardedFetch;
use Luster\Core\NetworkAddressGuard;
use Luster\Support\Deadline;
use Luster\Support\NetworkUpdates\FeedRunLock;
use Luster\Support\NetworkUpdates\NetworkUpdatesRepo;
use Luster\Support\NetworkUpdates\PostReading;
use Luster\Support\NetworkUpdates\UpdateFeeds;
use Luster\Support\NetworkUpdates\UpdateMention;
use Luster\Support\NetworkUpdates\UpdatePost;
use Luster\Tests\Unit\Support\NetworkUpdatesTables;
use Luster\Tests\Unit\Support\TracingPdo;
use PHPUnit\Framework\TestCase;

/**
 * Wishlist Watcher, unit W2c1: the settings, Check Now's claim, one run under the run
 * lock (UpdateFeeds and the matcher for real, the two networks faked behind
 * GuardedFetch's transport), the page's lists and the owner's actions.
 *
 * TracingPdo (SQLite) plays the database, its named locks scripted per test, and its
 * beforeStatement hook makes a second request act at an exact point.
 */
final class WishlistWatcherTest extends TestCase
{
    private const DAY = 86400;

    private int $now = 1_800_000_000;

    private float $clock = 0.0;

    /** Seconds each request takes on the fake clock. */
    private float $takes = 0.0;

    /** @var array<string, list<array{id: int, at: int, html: string}>> Newest first. */
    private array $feeds = ['tfl' => [], 'tafl' => []];

    /** @var list<array{0: string, 1: int}> network, page */
    private array $requests = [];

    /** Drop the run lock (its connection "dropped") when this request number is made. */
    private ?int $loseLockAt = null;

    private int $nextPost = 5000;

    private TracingPdo $pdo;

    private Database $db;

    private NetworkUpdatesRepo $updates;

    protected function setUp(): void
    {
        parent::setUp();
        $this->pdo = TracingPdo::memory();
        foreach (array_filter(array_map('trim', explode(';', NetworkUpdatesTables::DDL . ';' . NetworkUpdatesTables::WISHLIST_DDL))) as $sql) {
            $this->pdo->quiet($sql);
        }

        $cfg = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lstr_watcher_cfg_' . uniqid('', true) . '.php';
        file_put_contents($cfg, '<?php return [];');
        $this->db = new Database(new Config($cfg));
        unlink($cfg);
        $prop = new \ReflectionProperty(Database::class, 'pdo');
        $prop->setAccessible(true);
        $prop->setValue($this->db, $this->pdo);

        $this->updates = new NetworkUpdatesRepo($this->db);
        NetworkAddressGuard::useResolverForTests(static fn(string $host): array => ['93.184.215.14']);
    }

    protected function tearDown(): void
    {
        NetworkAddressGuard::useResolverForTests(null);
        parent::tearDown();
    }

    // -----------------------------------------------------------------------
    // Settings
    // -----------------------------------------------------------------------

    public function testTheWatcherIsOffWithItsDefaultsUntilSwitchedOn(): void
    {
        self::assertSame([
            'enabled'      => false,
            'every'        => 12,
            'days'         => 30,
            'email_open'   => true,
            'email_risk'   => true,
            'last_attempt' => null,
            'last_success' => null,
            'catching_up'  => false,
        ], $this->watcher()->settings());
    }

    public function testOnlyAllowedValuesAreSavedAndAnythingElseReadsAsItsDefault(): void
    {
        $watcher = $this->watcher();

        $saved = $watcher->saveSettings(['enabled' => true, 'every' => 7, 'days' => 60, 'email_open' => false]);

        self::assertSame([WishlistWatcher::ENABLED, WishlistWatcher::DAYS, WishlistWatcher::EMAIL_OPEN], $saved);
        $settings = $watcher->settings();
        self::assertTrue($settings['enabled']);
        self::assertSame(12, $settings['every'], '7 is not a choice');
        self::assertSame(60, $settings['days']);
        self::assertFalse($settings['email_open']);
        self::assertTrue($settings['email_risk']);

        $this->updates->saveSetting(WishlistWatcher::EVERY, 'often');
        $this->updates->saveSetting(WishlistWatcher::ENABLED, 'yes');
        self::assertSame(12, $watcher->settings()['every']);
        self::assertFalse($watcher->settings()['enabled'], "only '1' is on");
    }

    // -----------------------------------------------------------------------
    // Check Now and the run
    // -----------------------------------------------------------------------

    public function testCheckNowAsksNobodyAnythingWhileTheWatcherIsOff(): void
    {
        $this->addPost('tfl', 'Moonlit Harbor');

        self::assertSame(WatchRun::OFF, $this->watcher()->checkNow()->outcome);
        self::assertSame([], $this->requests);
        self::assertNull($this->updates->readSetting(WishlistWatcher::LAST_ATTEMPT));
    }

    public function testCheckNowReadsBothNetworksMatchesTheWishlistAndRecordsIt(): void
    {
        $this->switchOn();
        $wish = $this->wish('Moonlit Harbor');
        $this->addPost('tfl', 'Moonlit Harbor');
        $this->addPost('tafl', 'Velvet Comet');

        $run = $this->watcher()->checkNow();

        self::assertSame(WatchRun::DONE, $run->outcome);
        self::assertTrue($run->ran());
        self::assertSame(1, $run->matched?->sureNew);
        self::assertSame([[$wish, 'Moonlit Harbor', WatchMatchRules::NAME, 'check_now', null]], $this->matchRows());
        self::assertSame((string) $this->now, $this->updates->readSetting(WishlistWatcher::LAST_ATTEMPT));
        self::assertSame((string) $this->now, $this->updates->readSetting(WishlistWatcher::LAST_SUCCESS));
        self::assertSame('0', $this->updates->readSetting(WishlistWatcher::CATCHING_UP));
        self::assertSame([], $this->pdo->locksHeld, 'the run lock is let go');
    }

    public function testCheckNowWithinTwoMinutesOfTheLastCheckIsRefused(): void
    {
        $this->switchOn();
        $this->addPost('tfl', 'Moonlit Harbor');
        $this->updates->saveSetting(WishlistWatcher::LAST_ATTEMPT, (string) ($this->now - 60));

        $run = $this->watcher()->checkNow();

        self::assertSame(WatchRun::TOO_SOON, $run->outcome);
        self::assertSame($this->now - 60, $run->startedAt);
        self::assertSame([], $this->requests);

        $this->now += 61;
        self::assertSame(WatchRun::DONE, $this->watcher()->checkNow()->outcome, 'two minutes later it runs');
    }

    public function testTwoCheckNowsAtOnceRunOnce(): void
    {
        $this->switchOn();
        $this->addPost('tfl', 'Moonlit Harbor');
        $this->updates->saveSetting(WishlistWatcher::LAST_ATTEMPT, (string) ($this->now - 300));
        // The other request claims between this one's read and its claim.
        $other = false;
        $this->pdo->beforeStatement = function (string $sql) use (&$other): void {
            if (!$other && str_contains($sql, 'AND setting_value = :seen')) {
                $other = true;
                $this->pdo->quiet("UPDATE lstr_site_settings SET setting_value = '{$this->now}' WHERE setting_key = 'wishlist_watch_last_attempt'");
            }
        };

        $run = $this->watcher()->checkNow();

        self::assertTrue($other);
        self::assertSame(WatchRun::TOO_SOON, $run->outcome);
        self::assertSame($this->now, $run->startedAt, "the other request's start");
        self::assertSame([], $this->requests);
    }

    public function testARunThatCantGetTheRunLockReadsStoresAndMatchesNothing(): void
    {
        $this->switchOn();
        $this->wish('Moonlit Harbor');
        $this->addPost('tfl', 'Moonlit Harbor');
        $this->pdo->lockAnswers[(new FeedRunLock($this->db, ''))->lockName()] = 0;

        $run = $this->watcher()->checkNow();

        self::assertSame(WatchRun::STILL_RUNNING, $run->outcome);
        self::assertSame($this->now, $run->startedAt, 'Check Now claimed the attempt, then found the other run');
        self::assertSame([], $this->requests);
        self::assertSame(0, $this->rowCount('lstr_network_update_posts'));
        self::assertSame([], $this->matchRows());
        self::assertNull($this->updates->readSetting(WishlistWatcher::LAST_SUCCESS));
    }

    public function testARunThatLosesItsLockPartwayStopsWriting(): void
    {
        $this->switchOn();
        $this->wish('Moonlit Harbor');
        $this->addPost('tfl', 'Moonlit Harbor');
        $this->addPost('tafl', 'Moonlit Harbor');
        $this->loseLockAt = 1;

        $run = $this->watcher()->checkNow();

        self::assertSame(WatchRun::LOCK_LOST, $run->outcome);
        self::assertFalse($run->ran());
        self::assertSame(0, $this->rowCount('lstr_network_update_posts'), 'not even the page already fetched');
        self::assertSame([], $this->matchRows());
        self::assertNull($this->updates->readSetting(WishlistWatcher::LAST_SUCCESS));
        self::assertNull($this->updates->readSetting(WishlistWatcher::CATCHING_UP));
    }

    public function testARunThatLosesItsLockAfterReadingMatchesNothing(): void
    {
        $this->switchOn();
        $this->wish('Moonlit Harbor');
        $this->addPost('tfl', 'Moonlit Harbor');
        $this->addPost('tafl', 'Velvet Comet');
        // The last thing the feed run writes is whose turn it is next: lose the lock then.
        $this->pdo->sqliteCreateFunction('LOSE_RUN_LOCK', function (): int {
            $this->pdo->locksHeld = [];
            return 1;
        });
        $this->pdo->quiet("CREATE TRIGGER lose_lock AFTER INSERT ON lstr_site_settings WHEN NEW.setting_key = 'network_updates_turn' BEGIN SELECT LOSE_RUN_LOCK(); END");

        $run = $this->watcher()->checkNow();

        self::assertSame(WatchRun::LOCK_LOST, $run->outcome);
        self::assertSame(2, $this->rowCount('lstr_network_update_posts'), 'the feeds were read and stored');
        self::assertSame([], $this->matchRows(), 'but nothing was matched');
        self::assertNull($this->updates->readSetting(WishlistWatcher::LAST_SUCCESS));
        self::assertNull($this->updates->readSetting(WishlistWatcher::CATCHING_UP));
    }

    public function testARunOutOfTimeKeepsWhatItReadAndMatchesIt(): void
    {
        $this->switchOn();
        $wish = $this->wish('Moonlit Harbor');
        $this->addPost('tfl', 'Moonlit Harbor');
        $this->addPost('tafl', 'Velvet Comet');
        $this->takes = 19.0;

        $run = $this->watcher()->runClaimed('automatic', true, 24, new Deadline(20.0, fn(): float => $this->clock));

        self::assertSame(WatchRun::OUT_OF_TIME, $run->outcome);
        self::assertTrue($run->ran());
        self::assertCount(1, $this->requests, 'under 2 seconds were left for the second');
        self::assertSame([[$wish, 'Moonlit Harbor', WatchMatchRules::NAME, 'automatic', null]], $this->matchRows());
        self::assertNull($this->updates->readSetting(WishlistWatcher::LAST_SUCCESS), 'one network was never reached');
    }

    public function testRunClaimedOnlyKnowsCheckNowAndAutomatic(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->watcher()->runClaimed('wish_saved', true, 24, new Deadline(20.0, fn(): float => $this->clock));
    }

    public function testASavedWishIsMatchedAtOnceAndItsMatchesCountAsSeen(): void
    {
        $this->post([self::mention('Velvet Comet')]);
        $wish = $this->wish('Velvet Comet');

        self::assertNull($this->watcher()->matchWish($wish), 'nothing while the watcher is off');
        self::assertSame([], $this->matchRows());

        $this->switchOn();
        self::assertSame(1, $this->watcher()->matchWish($wish)?->sureNew);
        self::assertSame([[$wish, 'Velvet Comet', WatchMatchRules::NAME, 'wish_saved', $this->now]], $this->matchRows());
    }

    // -----------------------------------------------------------------------
    // The page
    // -----------------------------------------------------------------------

    public function testOpenAndAtRiskGoByEachListingsNewestMention(): void
    {
        $moved   = $this->wish('Moonlit Harbor');
        $open    = $this->wish('Velvet Comet');
        $safe    = $this->wish('Glass Orchard');
        $atRisk  = $this->wish('Paper Lanterns');
        $this->post([
            self::mention('Moonlit Harbor'),
            self::mention('Velvet Comet'),
            self::mention('Glass Orchard', UpdateMention::AT_RISK, section: 'Overdue', deadline: '2027-01-20'),
            self::mention('Paper Lanterns', UpdateMention::AT_RISK, section: 'Overdue', deadline: '2027-01-21'),
        ], $this->now - 10 * self::DAY);
        $this->post([
            self::mention('Moonlit Harbor', UpdateMention::TAKEN, section: 'Moved'),
            self::mention('Glass Orchard', UpdateMention::CLEARED, section: 'Removed from Troubles'),
        ], $this->now - 5 * self::DAY);
        $this->match();

        $lists = $this->page()->lists();

        self::assertSame([[$open, 'Velvet Comet']], self::pairs($lists['open']), 'moved since it opened');
        self::assertSame([[$atRisk, 'Paper Lanterns']], self::pairs($lists['at_risk']), 'cleared since it was overdue');
        self::assertSame('2027-01-21', $lists['at_risk'][0]['deadline']);

        $history = self::historyFor($lists['history'], $moved);
        self::assertSame([UpdateMention::TAKEN, UpdateMention::AVAILABLE], array_column($history, 'status'), 'every mention, newest first');
        self::assertSame([UpdateMention::CLEARED, UpdateMention::AT_RISK], array_column(self::historyFor($lists['history'], $safe), 'status'));
    }

    public function testTwoListingsWithOneNameKeepTheirOwnStatus(): void
    {
        $wish = $this->wish('Moonlit Harbor');
        $this->post([
            self::mention('Moonlit Harbor', link: 'https://one.example.org/harbor/'),
            self::mention('Moonlit Harbor', link: 'https://two.example.org/harbor/'),
        ], $this->now - 10 * self::DAY);
        $this->post([self::mention('Moonlit Harbor', UpdateMention::TAKEN, link: 'https://one.example.org/harbor/', section: 'Moved')], $this->now - 5 * self::DAY);
        $this->match();

        $open = $this->page()->lists()['open'];

        self::assertCount(1, $open);
        self::assertSame([$wish, 'https://two.example.org/harbor/'], [$open[0]['wish_id'], $open[0]['link_url']]);
    }

    public function testAnOpeningTakenOutOfAnEditedPostLeavesOpenAndStaysInHistory(): void
    {
        $wish = $this->wish('Velvet Comet');
        $post = $this->post([self::mention('Velvet Comet')]);
        $this->match();
        self::assertCount(1, $this->page()->lists()['open']);

        $edited = new UpdatePost('tfl', $post->postId, $post->title, $post->url, $post->publishedAt, $post->categories, '<p>edited</p>');
        $this->updates->storePost($edited, new PostReading([], []), $this->now);
        $lists = $this->page()->lists();

        self::assertSame([], $lists['open']);
        $history = self::historyFor($lists['history'], $wish);
        self::assertCount(1, $history);
        self::assertTrue($history[0]['withdrawn']);
    }

    public function testAMoveTakenBackOutOfItsPostMakesTheOpeningCurrentAgain(): void
    {
        $wish = $this->wish('Velvet Comet');
        $this->post([self::mention('Velvet Comet')], $this->now - 10 * self::DAY);
        $moved = $this->post([self::mention('Velvet Comet', UpdateMention::TAKEN, section: 'Moved')], $this->now - 5 * self::DAY);
        $this->match();
        self::assertSame([], $this->page()->lists()['open']);

        $edited = new UpdatePost('tfl', $moved->postId, $moved->title, $moved->url, $moved->publishedAt, $moved->categories, '<p>edited</p>');
        $this->updates->storePost($edited, new PostReading([], []), $this->now);

        self::assertSame([[$wish, 'Velvet Comet']], self::pairs($this->page()->lists()['open']));
    }

    public function testDismissedMatchesAndGrantedWishesLeaveTheLists(): void
    {
        $dismissed = $this->wish('Velvet Comet');
        $granted   = $this->wish('Moonlit Harbor');
        $this->post([self::mention('Velvet Comet'), self::mention('Moonlit Harbor')]);
        $this->match();
        $this->pdo->quiet("UPDATE lstr_wishlist SET type = 'granted' WHERE id = {$granted}");

        self::assertSame(1, $this->watcher()->dismiss([$this->matchIdFor($dismissed)]));
        $lists = $this->page()->lists();

        self::assertSame([], $lists['open']);
        self::assertCount(2, $lists['history'], 'History keeps both');
    }

    public function testWorthALookShowsAtMostFivePerWishAndCountsTheRest(): void
    {
        $wish = $this->wish('Harbor');
        $names = ['Harbor Lights', 'Harbor Moon', 'Harbor Glass', 'Harbor Paper', 'Harbor Velvet', 'Harbor Comet', 'Harbor Orchard'];
        $this->post(array_map(static fn(string $name): UpdateMention => self::mention($name), $names));
        $this->match();

        $worth = $this->page()->lists()['worth_a_look'];

        self::assertCount(1, $worth);
        self::assertSame($wish, $worth[0]['wish_id']);
        self::assertCount(WatchPage::WORTH_A_LOOK_PER_WISH, $worth[0]['matches']);
        self::assertSame(2, $worth[0]['more']);
        self::assertSame([], $this->page()->lists()['open'], 'possible matches are never in Open');
    }

    public function testTheBadgeCountsUnseenSureMatchesThatAreOpenNow(): void
    {
        $this->switchOn();
        $sure = $this->wish('Velvet Comet');
        $this->wish('Harbor');
        $this->wish('Paper Lanterns');
        $this->wish('Moonlit Harbor');
        $this->post([
            self::mention('Velvet Comet'),
            self::mention('Harbor Lights'),
            self::mention('Paper Lanterns', UpdateMention::AT_RISK, section: 'Overdue'),
            self::mention('Moonlit Harbor'),
        ], $this->now - 3 * self::DAY);
        $this->post([self::mention('Moonlit Harbor', UpdateMention::TAKEN, section: 'Moved')], $this->now - self::DAY);
        $this->match();
        $watcher = $this->watcher();

        self::assertSame(1, $watcher->badgeCount(), 'not the possible one, not the at-risk one, not the one that moved since');

        $watcher->markSeen([$this->matchIdFor($sure)]);
        self::assertSame(0, $watcher->badgeCount());

        $this->pdo->quiet('UPDATE lstr_wishlist_watch_matches SET seen_at = NULL');
        $watcher->saveSettings(['enabled' => false]);
        self::assertSame(0, $watcher->badgeCount(), 'no badge while the watcher is off');
    }

    // -----------------------------------------------------------------------
    // What the owner does
    // -----------------------------------------------------------------------

    public function testThisIsItMakesTheNetworksSpellingAnAlias(): void
    {
        $this->switchOn();
        $wish = $this->wish('Moonlit Harbor');
        $this->post([self::mention('Moonlit Harbor (2019)'), self::mention('Moonlit Harbor (2019)', link: 'https://other.example.org/')]);
        $this->match();
        [$first] = $this->matchIds();
        self::assertSame(WatchMatchRules::POSSIBLE, $this->kindOf($first));

        self::assertTrue($this->watcher()->thisIsIt($first));

        self::assertSame(['alias' => ['Moonlit Harbor (2019)'], 'not_this' => []], (new WishlistWatchRepo($this->db))->namesFor([$wish])[$wish]);
        self::assertSame([WatchMatchRules::ALIAS, WatchMatchRules::ALIAS], array_map(fn(int $id): string => $this->kindOf($id), $this->matchIds()), 'both listings with that spelling');
        self::assertFalse($this->watcher()->thisIsIt($first), 'only for a possible match');
    }

    public function testNotThisTakesAPossibleMatchAwayOrKeepsItAsHistoryWhenSeen(): void
    {
        $this->switchOn();
        $unseen = $this->wish('Moonlit Harbor');
        $seen   = $this->wish('Velvet Comet');
        $this->post([self::mention('Moonlit Harbor (2019)'), self::mention('Velvet Comet (Band)')]);
        $this->match();
        $seenMatch = $this->matchIdFor($seen);
        $this->watcher()->markSeen([$seenMatch]);

        self::assertTrue($this->watcher()->notThis($this->matchIdFor($unseen)));
        self::assertTrue($this->watcher()->notThis($seenMatch));

        self::assertSame([[$seen, 'Velvet Comet (Band)', WatchMatchRules::NO_LONGER, 'automatic', $this->now]], $this->matchRows());
        self::assertSame(['Moonlit Harbor (2019)'], (new WishlistWatchRepo($this->db))->namesFor([$unseen])[$unseen]['not_this']);
        self::assertSame([], $this->page()->lists()['worth_a_look']);
    }

    public function testThisIsItAndNotThisWorkOnAMatchOlderThanTheLookBack(): void
    {
        $this->switchOn();
        $alias  = $this->wish('Moonlit Harbor');
        $notIt  = $this->wish('Velvet Comet');
        $this->post([self::mention('Moonlit Harbor (2019)'), self::mention('Velvet Comet (Band)')]);
        $this->match();
        $this->now += 31 * self::DAY;
        self::assertCount(2, $this->page()->lists()['worth_a_look'], 'the page still shows both');

        self::assertTrue($this->watcher()->thisIsIt($this->matchIdFor($alias)));
        self::assertTrue($this->watcher()->notThis($this->matchIdFor($notIt)));

        self::assertSame([[$alias, 'Moonlit Harbor (2019)', WatchMatchRules::ALIAS, 'automatic', null]], $this->matchRows());
        self::assertSame([], $this->page()->lists()['worth_a_look']);
    }

    public function testASaveDuringACheckWaitsForItsMatchingThenJudgesTheWishAsSaved(): void
    {
        $this->switchOn();
        $wish = $this->wish('Moonlit Harbor');
        $this->addPost('tfl', 'Moonlit Harbor');
        $this->addPost('tafl', 'Velvet Comet');
        $matchingLock = (new MatchingLock($this->db, ''))->lockName();
        // Just as the check is about to insert its match (judged from "Moonlit Harbor"),
        // the owner renames the wish and saves. On a real server the save's matching waits
        // for the check's; here a second request finds the lock taken, so it gives way.
        $heldThen = null;
        $duringCheck = 'not tried';
        $this->pdo->beforeStatement = function (string $sql) use ($wish, $matchingLock, &$heldThen, &$duringCheck): void {
            if ($heldThen === null && str_starts_with(ltrim($sql), 'INSERT INTO lstr_wishlist_watch_matches')) {
                $heldThen = in_array($matchingLock, $this->pdo->locksHeld, true);
                $this->pdo->quiet("UPDATE lstr_wishlist SET subject = 'Velvet Comet' WHERE id = {$wish}");
                $this->pdo->lockAnswers[$matchingLock] = 0;
                $duringCheck = $this->watcher()->matchWish($wish);
                unset($this->pdo->lockAnswers[$matchingLock]);
            }
        };

        $run = $this->watcher()->checkNow();
        $this->pdo->beforeStatement = null;

        self::assertTrue($heldThen, "the check's matching holds the lock");
        self::assertNull($duringCheck, 'the save wrote nothing while the check was matching');
        self::assertSame(WatchRun::DONE, $run->outcome);
        self::assertSame((string) $this->now, $this->updates->readSetting(WishlistWatcher::LAST_SUCCESS));

        // Then the save's matching, after the check's: the wish as saved.
        self::assertSame(1, $this->watcher()->matchWish($wish)?->sureNew);
        self::assertSame([[$wish, 'Velvet Comet', WatchMatchRules::NAME, 'wish_saved', $this->now]], $this->matchRows());
    }

    public function testTwoMatchingPassesWritingAtOnceDontBreakEachOther(): void
    {
        // Behind the lock as well: the matcher itself copes with a pair inserted by another pass.
        $wish = $this->wish('Velvet Comet');
        $this->post([self::mention('Velvet Comet')]);
        $repo  = new WishlistWatchRepo($this->db);
        $inner = null;
        $this->pdo->beforeStatement = function (string $sql) use ($repo, &$inner): void {
            if ($inner === null && str_starts_with(ltrim($sql), 'INSERT INTO lstr_wishlist_watch_matches')) {
                $inner = false;
                $inner = (new WishlistWatchMatcher($this->db, $repo))->match($this->now, 30, 'wish_saved')->sureNew;
            }
        };

        $outer = (new WishlistWatchMatcher($this->db, $repo))->match($this->now, 30, 'automatic');

        self::assertSame(1, $inner);
        self::assertSame(0, $outer->sureNew);
        self::assertSame([[$wish, 'Velvet Comet', WatchMatchRules::NAME, 'wish_saved', $this->now]], $this->matchRows());
    }

    public function testWhileMatchingStaysBusyNothingIsMatchedAndNothingIsLost(): void
    {
        $this->switchOn();
        $wish = $this->wish('Moonlit Harbor');
        $this->wish('Velvet Comet');
        $this->addPost('tfl', 'Moonlit Harbor');
        $this->addPost('tafl', 'Velvet Comet (Band)');
        $this->pdo->lockAnswers[(new MatchingLock($this->db, ''))->lockName()] = 0;

        $run = $this->watcher()->checkNow();

        self::assertSame(WatchRun::OUT_OF_TIME, $run->outcome, 'the rest waits for the next run');
        self::assertSame(2, $this->rowCount('lstr_network_update_posts'), 'what was read is kept');
        self::assertSame([], $this->matchRows());
        self::assertNull($this->watcher()->matchWish($wish));

        $this->pdo->lockAnswers = [];
        $this->match();
        $possible = $this->matchIdFor($this->wishId('Velvet Comet'));
        $this->pdo->lockAnswers[(new MatchingLock($this->db, ''))->lockName()] = 0;
        try {
            $this->watcher()->thisIsIt($possible);
            self::fail('It should be busy');
        } catch (MatchingBusy $e) {
            self::assertSame(MatchingBusy::MESSAGE, $e->getMessage());
        }
        self::assertSame([], (new WishlistWatchRepo($this->db))->namesFor([$this->wishId('Velvet Comet')]), 'no name saved');
    }

    /** @return array<string, array{0: float, 1: int}> seconds each request takes, the wait the lock may be asked for */
    public static function timeLeft(): array
    {
        return ['a second left' => [19.0, 1], 'none left' => [21.0, 0]];
    }

    /** @dataProvider timeLeft */
    public function testWaitingForBusyMatchingNeverRunsPastTheDeadline(float $takes, int $wait): void
    {
        $this->switchOn();
        $this->wish('Moonlit Harbor');
        $this->addPost('tfl', 'Moonlit Harbor');
        $this->addPost('tafl', 'Velvet Comet');
        $this->takes = $takes;
        // Another request is matching for longer than this run has: the lock is asked
        // for with a wait, the wait passes on the clock, and the answer is no.
        $matchingLock = (new MatchingLock($this->db, ''))->lockName();
        $asked = [];
        $this->pdo->sqliteCreateFunction('GET_LOCK', function (string $name, mixed $timeout) use ($matchingLock, &$asked): int {
            if ($name === $matchingLock) {
                $asked[]      = (int) $timeout;
                $this->clock += (int) $timeout;
                return 0;
            }
            $this->pdo->locksHeld[] = $name;
            return 1;
        });

        $run = $this->watcher()->runClaimed('check_now', true, 24, new Deadline(20.0, fn(): float => $this->clock));

        self::assertSame([$wait], $asked, 'no longer than the time left');
        self::assertLessThanOrEqual(max(20.0, $takes), $this->clock);
        self::assertSame(WatchRun::OUT_OF_TIME, $run->outcome);
    }

    public function testBusyMatchingStillRecordsThatOlderPagesAreOwed(): void
    {
        $this->switchOn();
        $this->wish('Moonlit Harbor');
        for ($i = 0; $i < 11; $i++) {
            $this->addPost('tfl', 'Subject ' . $i);
        }
        $this->addPost('tafl', 'Velvet Comet');
        $this->pdo->lockAnswers[(new MatchingLock($this->db, ''))->lockName()] = 0;

        // No older pages this run, so the look-back still owes page 2.
        $run = $this->watcher()->runClaimed('automatic', true, 0, new Deadline(60.0, fn(): float => $this->clock));

        self::assertSame(WatchRun::OUT_OF_TIME, $run->outcome);
        self::assertTrue($run->feeds?->catchingUp);
        self::assertSame('1', $this->updates->readSetting(WishlistWatcher::CATCHING_UP), 'so the automatic job comes back soon');
        self::assertSame([], $this->matchRows());
    }

    public function testBusyMatchingAfterTheRunLockWentRecordsNothing(): void
    {
        $this->switchOn();
        $this->wish('Moonlit Harbor');
        $this->addPost('tfl', 'Moonlit Harbor');
        $this->addPost('tafl', 'Velvet Comet');
        // Older MySQL: asking for the matching lock lets go of the run lock, and the
        // matching lock is busy too.
        $this->pdo->oneLockAtATime = true;
        $this->pdo->lockAnswers[(new MatchingLock($this->db, ''))->lockName()] = 0;

        $run = $this->watcher()->checkNow();

        self::assertSame(WatchRun::LOCK_LOST, $run->outcome);
        self::assertNull($this->updates->readSetting(WishlistWatcher::CATCHING_UP));
        self::assertNull($this->updates->readSetting(WishlistWatcher::LAST_SUCCESS));
    }

    public function testOnOlderMySqlARunWhoseLockGoesWhenMatchingStartsMatchesNothing(): void
    {
        $this->switchOn();
        $this->wish('Moonlit Harbor');
        $this->addPost('tfl', 'Moonlit Harbor');
        $this->addPost('tafl', 'Velvet Comet');
        // Older MySQL lets go of a connection's named lock when it takes another.
        $this->pdo->oneLockAtATime = true;

        $run = $this->watcher()->checkNow();

        self::assertSame(WatchRun::LOCK_LOST, $run->outcome);
        self::assertSame([], $this->matchRows());
        self::assertNull($this->updates->readSetting(WishlistWatcher::LAST_SUCCESS));
    }

    public function testAMatchSeenJustAsItStopsMatchingIsKeptAsHistory(): void
    {
        $wish = $this->wish('Velvet Comet');
        $this->post([self::mention('Velvet Comet')]);
        $this->match();
        $this->pdo->quiet("UPDATE lstr_wishlist SET subject = 'Glass Orchard' WHERE id = {$wish}");
        // The owner marks it seen between the matcher's read and its delete.
        $this->pdo->beforeStatement = function (string $sql): void {
            if (str_starts_with(ltrim($sql), 'DELETE FROM lstr_wishlist_watch_matches')) {
                $this->pdo->quiet("UPDATE lstr_wishlist_watch_matches SET seen_at = {$this->now}");
            }
        };

        $this->match();

        self::assertSame([[$wish, 'Velvet Comet', WatchMatchRules::NO_LONGER, 'automatic', $this->now]], $this->matchRows());
    }

    public function testSeenAndDismissedCancelAWaitingEmailAndCountOnlyWhatChanged(): void
    {
        $this->wish('Velvet Comet');
        $this->wish('Moonlit Harbor');
        $this->post([self::mention('Velvet Comet'), self::mention('Moonlit Harbor')]);
        $this->match();
        [$a, $b] = $this->matchIds();
        $this->pdo->quiet("UPDATE lstr_wishlist_watch_matches SET email_state = 'waiting'");
        $watcher = $this->watcher();

        self::assertSame(1, $watcher->markSeen([$a, $a, 0, 999]));
        self::assertSame(0, $watcher->markSeen([$a]), 'already seen');
        self::assertSame(1, $watcher->dismiss([$b]));
        self::assertSame(1, $watcher->markAllSeen(), 'only b was still unseen');

        $rows = $this->pdo->query('SELECT id, email_state, cancel_reason FROM lstr_wishlist_watch_matches ORDER BY id')->fetchAll(\PDO::FETCH_NUM);
        self::assertSame([[$a, 'cancelled', 'seen'], [$b, 'cancelled', 'dismissed']], array_map(static fn(array $r): array => [(int) $r[0], $r[1], $r[2]], $rows));
    }

    public function testTheStatusCardReadsEachNetworksStateAndTheHeadingsLusterDidntKnow(): void
    {
        $this->updates->saveState('tfl', [
            'ok_at' => $this->now - 3600, 'error' => '', 'cut_off' => false, 'lookback_reached' => $this->now - 20 * self::DAY,
            'unrecognised' => [['post_id' => 7, 'title' => 'Odd post', 'url' => 'https://thefanlistings.org/updates/?p=7', 'published_at' => $this->now - 2 * self::DAY, 'heading' => 'Mystery Section']],
        ]);
        $this->updates->saveState('tafl', ['ok_at' => null, 'failed_at' => $this->now - 60, 'error' => "The site couldn't be reached.", 'cut_off' => true]);
        $this->wish('Moonlit Harbor');
        $this->wish('Velvet Comet');
        $this->pdo->quiet("UPDATE lstr_wishlist SET type = 'granted' WHERE subject = 'Velvet Comet'");
        $page = $this->page();

        self::assertSame([
            'tfl'  => ['ok_at' => $this->now - 3600, 'failed_at' => null, 'error' => '', 'cut_off' => false, 'reached' => $this->now - 20 * self::DAY],
            'tafl' => ['ok_at' => null, 'failed_at' => $this->now - 60, 'error' => "The site couldn't be reached.", 'cut_off' => true, 'reached' => null],
        ], $page->networks());
        self::assertSame([['network' => 'tfl', 'title' => 'Odd post', 'url' => 'https://thefanlistings.org/updates/?p=7', 'published_at' => $this->now - 2 * self::DAY, 'heading' => 'Mystery Section']], $page->unrecognised());
        self::assertSame(1, $page->watching(), 'Granted wishes are not watched');
    }

    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

    private function watcher(): WishlistWatcher
    {
        $repo  = new WishlistWatchRepo($this->db);
        $fetch = new GuardedFetch(UpdateFeeds::USER_AGENT, fn(array $request): array => $this->answer($request));

        return new WishlistWatcher(
            $this->db,
            new FeedRunLock($this->db, ''),
            new UpdateFeeds($this->updates, $fetch),
            $this->updates,
            $repo,
            new WishlistWatchMatcher($this->db, $repo),
            new MatchingLock($this->db, ''),
            fn(): int => $this->now,
            fn(): float => $this->clock,
        );
    }

    private function page(): WatchPage
    {
        return new WatchPage($this->db, $this->updates);
    }

    private function switchOn(): void
    {
        $this->updates->saveSetting(WishlistWatcher::ENABLED, '1');
    }

    private function match(): void
    {
        $repo = new WishlistWatchRepo($this->db);
        (new WishlistWatchMatcher($this->db, $repo))->match($this->now, 30, 'automatic');
    }

    private function wish(string $subject): int
    {
        $this->db->prepare('INSERT INTO lstr_wishlist (subject, url, type, active) VALUES (?, ?, ?, 1)')->execute([$subject, '', 'wanted']);

        return (int) $this->pdo->lastInsertId();
    }

    private static function mention(
        string $subject,
        string $status = UpdateMention::AVAILABLE,
        string $link = '',
        string $section = 'Closed Movies (open for applications)',
        ?string $deadline = null,
    ): UpdateMention {
        return new UpdateMention($status, $subject, $link, '', $section, $deadline);
    }

    /** @param list<UpdateMention> $mentions */
    private function post(array $mentions, ?int $publishedAt = null): UpdatePost
    {
        $id   = $this->nextPost++;
        $post = new UpdatePost('tfl', $id, 'Update ' . $id, 'https://thefanlistings.org/updates/?p=' . $id, $publishedAt ?? $this->now - self::DAY, ['Movies'], '<p>' . $id . '</p>');
        $this->updates->storePost($post, new PostReading($mentions, []), $this->now);

        return $post;
    }

    /** A post on a network's fake feed opening one subject. */
    private function addPost(string $network, string $subject): void
    {
        array_unshift($this->feeds[$network], [
            'id'   => $this->nextPost++,
            'at'   => $this->now - 3600,
            'html' => '<p><strong>Closed Movies (open for applications)</strong><br />' . htmlspecialchars($subject) . '</p>',
        ]);
    }

    /**
     * @param array{url: string, headers: list<string>, user_agent: string} $request
     * @return array<string, mixed>
     */
    private function answer(array $request): array
    {
        $network = str_contains($request['url'], 'animefanlistings') ? 'tafl' : 'tfl';
        $page    = preg_match('/[?&]paged=(\d+)/', $request['url'], $m) === 1 ? (int) $m[1] : 1;

        $this->requests[] = [$network, $page];
        $this->clock     += $this->takes;
        if ($this->loseLockAt === count($this->requests)) {
            $this->pdo->locksHeld = [];
        }

        $posts = array_slice($this->feeds[$network], ($page - 1) * 10, 10);
        if ($posts === [] && $page > 1) {
            return ['status' => 404, 'body' => 'Not found', 'headers' => ['HTTP/1.1 404 Not Found']];
        }

        $base  = $network === 'tfl' ? 'https://thefanlistings.org/updates/' : 'https://www.animefanlistings.com/updates/';
        $items = '';
        foreach ($posts as $post) {
            $items .= '<item><title>Movies: F/U/C/O</title>'
                . '<link>' . $base . '2026/11/' . $post['id'] . '/</link>'
                . '<pubDate>' . gmdate('D, d M Y H:i:s', $post['at']) . ' +0000</pubDate>'
                . '<category><![CDATA[Movies]]></category>'
                . '<guid isPermaLink="false">' . $base . '?p=' . $post['id'] . '</guid>'
                . '<content:encoded><![CDATA[' . $post['html'] . ']]></content:encoded></item>';
        }
        $body = '<?xml version="1.0" encoding="UTF-8"?><rss version="2.0" xmlns:content="http://purl.org/rss/1.0/modules/content/">'
            . '<channel><title>Updates</title>' . $items . '</channel></rss>';

        return ['status' => 200, 'body' => $body, 'headers' => ['HTTP/1.1 200 OK']];
    }

    /** @return list<array{0: int, 1: string, 2: string, 3: string, 4: ?int}> wish, mention subject, kind, found by, seen at */
    private function matchRows(): array
    {
        $rows = $this->pdo->query(
            'SELECT w.wishlist_id, m.subject, w.kind, w.found_by, w.seen_at FROM lstr_wishlist_watch_matches w
               JOIN lstr_network_update_mentions m ON m.id = w.mention_id ORDER BY w.wishlist_id, m.id'
        )->fetchAll(\PDO::FETCH_NUM);

        return array_map(static fn(array $r): array => [(int) $r[0], (string) $r[1], (string) $r[2], (string) $r[3], $r[4] === null ? null : (int) $r[4]], $rows);
    }

    /** @return list<int> */
    private function matchIds(): array
    {
        return array_map('intval', $this->pdo->query('SELECT id FROM lstr_wishlist_watch_matches ORDER BY id')->fetchAll(\PDO::FETCH_COLUMN));
    }

    private function wishId(string $subject): int
    {
        $stmt = $this->pdo->prepare('SELECT id FROM lstr_wishlist WHERE subject = ?');
        $stmt->execute([$subject]);

        return (int) $stmt->fetchColumn();
    }

    private function matchIdFor(int $wish): int
    {
        return (int) $this->pdo->query("SELECT id FROM lstr_wishlist_watch_matches WHERE wishlist_id = {$wish} ORDER BY id LIMIT 1")->fetchColumn();
    }

    private function kindOf(int $matchId): string
    {
        return (string) $this->pdo->query("SELECT kind FROM lstr_wishlist_watch_matches WHERE id = {$matchId}")->fetchColumn();
    }

    private function rowCount(string $table): int
    {
        return (int) $this->pdo->query("SELECT COUNT(*) FROM {$table}")->fetchColumn();
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array{0: int, 1: string}>
     */
    private static function pairs(array $rows): array
    {
        return array_map(static fn(array $row): array => [$row['wish_id'], $row['subject']], $rows);
    }

    /**
     * @param list<array<string, mixed>> $history
     * @return list<array<string, mixed>>
     */
    private static function historyFor(array $history, int $wish): array
    {
        foreach ($history as $group) {
            if ($group['wish_id'] === $wish) {
                return $group['mentions'];
            }
        }

        return [];
    }
}
