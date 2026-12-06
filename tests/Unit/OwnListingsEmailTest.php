<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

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
use Luster\Support\NetworkUpdates\UpdatePost;
use Luster\Support\NetworkUpdates\UpdatePostReader;
use Luster\Support\NetworkUpdates\UpdatesCheck;
use Luster\Support\OwnListings\OwnListingsEmail;
use Luster\Support\OwnListings\OwnListingsRepo;
use Luster\Support\OwnListings\OwnListingsWatch;
use Luster\Support\ScheduledChecks;
use Luster\Tests\Unit\Support\NetworkUpdatesTables;
use Luster\Tests\Unit\Support\TracingPdo;
use PHPUnit\Framework\TestCase;

/**
 * Your own listings at risk, the email (own-listings plan W5c, 2.6): the starting point
 * at switch-on, which warnings wait for an email, the job (its lock, its groups, retries,
 * cancelling what's no longer true) and its place in the scheduled checks.
 */
final class OwnListingsEmailTest extends TestCase
{
    private const DAY  = 86400;
    private const HOUR = 3600;

    private int $now = 1_800_000_000;

    private TracingPdo $pdo;
    private Database $db;
    private Config $config;
    private NetworkUpdatesRepo $updates;

    private int $nextPost = 8000;

    /** @var list<array{0: string, 1: string, 2: string}> to, subject, body */
    private array $sent = [];

    /** Addresses whose emails fail. @var list<string> */
    private array $failing = [];

    /** Runs inside a send, before it "goes". */
    private ?\Closure $whileSending = null;

    protected function setUp(): void
    {
        defined('LUSTER_BASE') || define('LUSTER_BASE', dirname(__DIR__, 2));
        $cfgPath = tempnam(sys_get_temp_dir(), 'lstr_ownemail_');
        file_put_contents($cfgPath, '<?php return ' . var_export([
            'enth_table_prefix' => '',
            'owner_email'       => 'owner@example.com',
            'site_name'         => 'Test Site',
            'app_url'           => 'https://example.com/luster',
            'db_name'           => 'luster_test',
        ], true) . ';');
        $this->config = new Config($cfgPath);
        unlink($cfgPath);

        $this->pdo            = TracingPdo::memory();
        $this->pdo->upsertKey = 'setting_key';
        foreach (array_filter(array_map('trim', explode(';', NetworkUpdatesTables::DDL . ';' . NetworkUpdatesTables::OWN_LISTINGS_DDL . ';' . self::DDL))) as $sql) {
            $this->pdo->quiet($sql);
        }
        $this->db = new Database($this->config);
        (new \ReflectionProperty(Database::class, 'pdo'))->setValue($this->db, $this->pdo);
        $this->updates = new NetworkUpdatesRepo($this->db);

        NetworkAddressGuard::useResolverForTests(static fn(string $host): array => ['93.184.215.14']);
    }

    protected function tearDown(): void
    {
        NetworkAddressGuard::useResolverForTests(null);
        parent::tearDown();
    }

    // -----------------------------------------------------------------------
    // The starting point at switch-on
    // -----------------------------------------------------------------------

    public function testWarningsStoredBeforeSwitchingOnAreNeverEmailed(): void
    {
        $this->listing('Moon');
        $this->store('<p><strong>Overdue</strong><br />Moon</p>');

        $this->watch()->switchTo(true);
        self::assertTrue($this->watch()->startOwed());
        self::assertNull($this->email()->dueAt(), 'nothing goes while a starting point is owed');
        self::assertSame('starting point owed', $this->email()->run($this->send(), true));

        $this->watch()->record('automatic', $this->now);
        self::assertFalse($this->watch()->startOwed());
        self::assertSame([['switched_on', 'not_needed']], $this->rows('found_by, email_state'));
        self::assertNull($this->email()->dueAt());
        self::assertSame('nothing to send', $this->email()->run($this->send(), true));
        self::assertSame([], $this->sent);
    }

    public function testAWarningFoundAfterSwitchingOnIsEmailed(): void
    {
        $moon = $this->listing('Moon', email: 'moon@example.com');
        $this->switchedOnAndStarted();

        $this->store('<p><strong>Overdue</strong><br />Moon (Dec 12th)</p>', at: $this->now - self::HOUR);
        $this->watch()->record('automatic', $this->now);

        self::assertSame([['automatic', 'waiting']], $this->rows('found_by, email_state'));
        self::assertSame(1, $this->email()->dueAt(), 'due now');
        self::assertSame('sent 1', $this->email()->run($this->send(), false));
        self::assertSame('moon@example.com', $this->sent[0][0], "the listing's own email");
        self::assertSame('[Test Site] A network lists one of your listings', $this->sent[0][1]);
        self::assertStringContainsString('- Moon FL: TFL lists it under "Overdue". Date given: Dec 12, ', $this->sent[0][2]);
        self::assertStringContainsString("\n  https://thefanlistings.org/updates/?p=", $this->sent[0][2]);
        self::assertStringContainsString('https://example.com/luster/admin', $this->sent[0][2]);
        self::assertSame([['sent', $this->now]], $this->rows('email_state, emailed_at'));
        self::assertNull($this->email()->dueAt());
        unset($moon);
    }

    public function testWithoutItsOwnEmailItGoesToTheContactEmail(): void
    {
        $this->listing('Moon', email: '');
        $this->switchedOnAndStarted();
        $this->store('<p><strong>Overdue</strong><br />Moon</p>', at: $this->now - self::HOUR);
        $this->watch()->record('automatic', $this->now);

        $this->email()->run($this->send(), true);

        self::assertSame('owner@example.com', $this->sent[0][0]);
    }

    public function testAnOlderWarningThatOnlyStartsDecidingLaterIsNeverEmailed(): void
    {
        $this->listing('Moon');
        $this->store('<p><strong>Overdue</strong><br />Moon</p>', at: $this->now - 5 * self::DAY);
        $newer = $this->store('<p><strong>Overdue</strong><br />Moon<br />Sun</p>', at: $this->now - self::DAY);
        $this->switchedOnAndStarted();
        self::assertSame(2, $this->alertRows(), 'the starting point noted both, not only the deciding one');

        // The newer one is taken out of its post: the older one decides now.
        $this->store('<p><strong>Overdue</strong><br />Sun</p>', replacing: $newer);
        $this->watch()->record('automatic', $this->now);

        self::assertSame('nothing to send', $this->email()->run($this->send(), true));
        self::assertSame([], $this->sent);
    }

    public function testAnEditThatMakesAMentionAnotherListingsIsEmailedForIt(): void
    {
        $this->listing('C++');
        $sharp = $this->listing('C#');
        $post  = $this->store('<p><strong>Overdue</strong><br />C++</p>');
        $this->switchedOnAndStarted();

        // The same mention (same key, same id) now says C#: a new pair for the C# listing.
        $this->store('<p><strong>Overdue</strong><br />C#</p>', replacing: $post);
        $this->watch()->record('automatic', $this->now);

        self::assertSame('sent 1', $this->email()->run($this->send(), true));
        self::assertStringContainsString('- C# FL:', $this->sent[0][2]);
        self::assertStringNotContainsString('C++ FL', $this->sent[0][2]);
        unset($sharp);
    }

    public function testMailLeftWaitingBeforeASwitchOffNeverGoesOut(): void
    {
        $this->listing('Moon');
        $this->switchedOnAndStarted();
        $this->store('<p><strong>Overdue</strong><br />Moon</p>', at: $this->now - self::HOUR);
        $this->watch()->record('automatic', $this->now);
        self::assertSame([['waiting']], $this->rows('email_state'));

        $this->watch()->switchTo(false);
        self::assertSame('off', $this->email()->run($this->send(), true));
        $this->watch()->switchTo(true);
        self::assertNull($this->email()->dueAt(), 'not due while the starting point is owed, though a row still waits');
        self::assertSame('starting point owed', $this->email()->run($this->send(), true));

        $this->watch()->record('automatic', $this->now);
        self::assertSame([['cancelled', 'switched_off']], $this->rows('email_state, cancel_reason'));
        self::assertSame('nothing to send', $this->email()->run($this->send(), true));
        self::assertSame([], $this->sent);
    }

    public function testSwitchingOnSavesTheDebtBeforeTheSwitch(): void
    {
        // What a check would read at every moment of the save: the switch never reads on
        // while the starting point isn't owed yet.
        $seen   = [];
        $inside = false;
        $this->pdo->beforeStatement = function () use (&$seen, &$inside): void {
            if ($inside) {
                return;
            }
            $inside = true;
            $seen[] = [$this->value(OwnListingsWatch::ENABLED), $this->value(OwnListingsWatch::START_DUE)];
            $inside = false;
        };
        $this->watch()->switchTo(true);
        $this->pdo->beforeStatement = null;
        $seen[] = [$this->value(OwnListingsWatch::ENABLED), $this->value(OwnListingsWatch::START_DUE)];

        foreach ($seen as [$on, $owed]) {
            self::assertFalse($on === '1' && ($owed === null || $owed === ''), 'on without the debt: ' . json_encode($seen));
        }
        self::assertSame('1', $seen[count($seen) - 1][0]);
        self::assertTrue($this->watch()->startOwed());
    }

    public function testSavingTheSwitchOnAgainOwesNoNewStartingPoint(): void
    {
        $this->switchedOnAndStarted();
        $this->watch()->switchTo(true);

        self::assertFalse($this->watch()->startOwed(), 'already on');
    }

    public function testASecondSwitchOnDuringTheTurnIsKeptForTheNext(): void
    {
        $this->listing('Moon');
        $this->watch()->switchTo(true);
        $this->pdo->beforeStatement = function (string $sql): void {
            if (str_starts_with($sql, 'UPDATE lstr_own_listing_alerts SET email_state')) {
                $this->pdo->beforeStatement = null;
                $this->setting(OwnListingsWatch::START_DUE, '2 second');
            }
        };

        $this->watch()->record('automatic', $this->now);
        self::assertSame('2 second', $this->value(OwnListingsWatch::START_DUE), 'kept');

        $this->watch()->record('automatic', $this->now);
        self::assertSame('', $this->value(OwnListingsWatch::START_DUE));
    }

    public function testACheckThatStoresAWarningWhileTheSwitchIsSavedEmailsNothing(): void
    {
        $this->listing('Moon');
        // Another feature (the Wishlist Watcher, say) has the feeds read; the warnings are
        // off when the check starts, and the owner switches them on while it's reading.
        // That check gives them no turn; the next one takes the starting point, with what
        // the first one stored in it.
        $this->alsoReading = true;
        $this->duringPageTwo = fn() => $this->watch()->switchTo(true);

        $this->check()->run('automatic', true, 24, new Deadline(60.0, static fn(): float => 0.0));
        self::assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM lstr_network_update_mentions')->fetchColumn(), 'the first check stored the warning');
        self::assertSame(0, $this->alertRows());
        self::assertTrue($this->watch()->startOwed());

        $this->duringPageTwo = null;
        $this->now += self::HOUR;
        $this->check()->run('automatic', true, 24, new Deadline(60.0, static fn(): float => 0.0));
        self::assertSame([['switched_on', 'not_needed']], $this->rows('found_by, email_state'));
        self::assertNull($this->email()->dueAt());
    }

    public function testTheFirstCheckAfterSwitchingOnEmailsNothingItReads(): void
    {
        $this->listing('Moon');
        $this->watch()->switchTo(true);

        $this->check()->run('automatic', true, 24, new Deadline(60.0, static fn(): float => 0.0));

        self::assertSame([['switched_on', 'not_needed']], $this->rows('found_by, email_state'), 'read by that very check, and still part of the starting point');
        self::assertNull($this->email()->dueAt());
    }

    // -----------------------------------------------------------------------
    // Which pairs wait
    // -----------------------------------------------------------------------

    public function testAPairThatDoesntDecideWhenFirstSeenIsNeverEmailed(): void
    {
        $this->listing('Moon');
        $this->switchedOnAndStarted();
        $this->store('<p><strong>Overdue</strong><br />Moon</p>', at: $this->now - 5 * self::DAY);
        $clearance = $this->store('<p><strong>Removed from troubles</strong><br />Moon</p>', at: $this->now - self::DAY);
        $this->watch()->record('automatic', $this->now);
        self::assertSame([['not_needed']], $this->rows('email_state'), 'cleared already when it was seen');

        $this->store('<p>Nothing about Moon.</p>', replacing: $clearance);
        $this->watch()->record('automatic', $this->now);
        self::assertSame('nothing to send', $this->email()->run($this->send(), true), 'deciding now, but already seen');
    }

    public function testCheckNowNeverEmails(): void
    {
        $this->listing('Moon');
        $this->switchedOnAndStarted();
        $this->store('<p><strong>Overdue</strong><br />Moon</p>', at: $this->now - self::HOUR);

        $this->watch()->record('check_now', $this->now);

        self::assertSame([['check_now', 'not_needed']], $this->rows('found_by, email_state'));
    }

    // -----------------------------------------------------------------------
    // Sending
    // -----------------------------------------------------------------------

    public function testWhatsNoLongerTrueIsCancelledBeforeSending(): void
    {
        $moon  = $this->listing('Moon', email: 'a@example.com');
        $sun   = $this->listing('Sun', email: 'b@example.com');
        $star  = $this->listing('Star', email: 'c@example.com');
        $comet = $this->listing('Comet', email: 'd@example.com');
        $this->switchedOnAndStarted();
        $this->store('<p><strong>Overdue</strong><br />Moon<br />Sun<br />Star<br />Comet</p>', at: $this->now - 2 * self::HOUR);
        $this->watch()->record('automatic', $this->now);

        $moonMention = $this->mentionFor($moon);
        $this->watch()->dealtWith($moon, 'tfl', $moonMention);                                          // dealt with
        $this->store('<p><strong>Removed from troubles</strong><br />Sun</p>', at: $this->now - self::HOUR); // cleared
        $this->pdo->quiet("UPDATE owned SET status = 1 WHERE listingid = {$star}");                     // no longer checked
        $this->store('<p><strong>Troubles: dead link</strong><br />Comet</p>', at: $this->now - self::HOUR);  // superseded (not yet noted)

        self::assertSame('nothing to send', $this->email()->run($this->send(), true));
        self::assertSame([], $this->sent);
        $rows = $this->rows('fanlisting_id, email_state, cancel_reason');
        sort($rows);
        self::assertSame(
            [[$moon, 'cancelled', 'dismissed'], [$sun, 'cancelled', 'not_current'], [$star, 'cancelled', 'not_current'], [$comet, 'cancelled', 'not_current']],
            $rows,
        );
    }

    public function testTwoOverlappingVisitsSendOneEmail(): void
    {
        $this->listing('Moon');
        $this->waitingWarning();
        $lock   = (new FeedRunLock($this->db, 'luster_test', FeedRunLock::EMAIL_PREFIX))->lockName();
        $second = null;
        $third  = null;
        $this->whileSending = function () use (&$second, &$third, $lock): void {
            $this->whileSending = null;
            // Another visit on its own connection: the lock is busy for it.
            $this->pdo->lockAnswers[$lock] = 0;
            $second = $this->email()->run($this->send(), true);
            unset($this->pdo->lockAnswers[$lock]);
            // Even past the lock (this one's own connection), the try stamped before
            // sending keeps the group from going again.
            $third = $this->email()->run($this->send(), true);
        };

        self::assertSame('sent 1', $this->email()->run($this->send(), true));
        self::assertSame('still running', $second);
        self::assertSame('nothing to send', $third);
        self::assertCount(1, $this->sent);
    }

    public function testTheLockIsPerInstallAndALostLockStopsBeforeTheNextGroup(): void
    {
        $same  = new FeedRunLock($this->db, 'luster_test', FeedRunLock::EMAIL_PREFIX);
        $other = new FeedRunLock($this->db, 'another_install', FeedRunLock::EMAIL_PREFIX);
        $feeds = new FeedRunLock($this->db, 'luster_test');
        self::assertNotSame($same->lockName(), $other->lockName());
        self::assertNotSame($same->lockName(), $feeds->lockName(), "not the feed run's lock");

        $this->pdo->lockAnswers[$same->lockName()] = 0;
        $this->listing('Moon');
        $this->waitingWarning();
        self::assertSame('still running', $this->email()->run($this->send(), true), 'this install is busy');
        self::assertTrue($other->take(), 'another install on the same server is not');
        unset($this->pdo->lockAnswers[$same->lockName()]);

        $this->listing('Sun', email: 'sun@example.com');
        $this->waitingWarning('Sun');
        $this->whileSending = function (): void {
            $this->whileSending = null;
            $this->pdo->locksHeld = [];
        };
        self::assertSame('sent 1', $this->email()->run($this->send(), true));
        self::assertCount(1, $this->sent, 'the lock went with the first email: the second group waits');
    }

    public function testARequestThatDiesAfterTheStampWaitsItsRetryTime(): void
    {
        $this->listing('Moon');
        $this->waitingWarning();
        $this->failing = ['owner@example.com'];

        self::assertSame('failed 1', $this->email()->run($this->send(), true));
        self::assertSame([['waiting', 1, $this->now]], $this->rows('email_state, email_tries, email_last_try_at'));
        self::assertSame(['Network warnings email failed: RuntimeException'], $this->errors(), 'the class only, never the message');
        self::assertSame($this->now + OwnListingsEmail::RETRY_AFTER, $this->email()->dueAt());

        $this->failing = [];
        $this->now += OwnListingsEmail::RETRY_AFTER - 60;
        self::assertSame('nothing to send', $this->email()->run($this->send(), true), 'not yet');
        $this->now += 60;
        self::assertSame('sent 1', $this->email()->run($this->send(), true));
    }

    public function testRecipientsTakeTurnsAndOneThatKeepsFailingDoesntStopTheOthers(): void
    {
        $this->listing('Moon', email: 'moon@example.com');
        $this->listing('Sun', email: 'sun@example.com');
        $this->switchedOnAndStarted();
        $this->store('<p><strong>Overdue</strong><br />Moon<br />Sun</p>', at: $this->now - self::HOUR);
        $this->watch()->record('automatic', $this->now);
        $this->failing = ['moon@example.com'];

        // A visitor's run: one group, the oldest first.
        self::assertSame('failed 1', $this->email()->run($this->send(), false));
        self::assertSame(1, $this->email()->dueAt(), 'Sun is still ready');
        self::assertSame('sent 1', $this->email()->run($this->send(), false), "Moon's waits its retry time, Sun's goes");
        self::assertSame(['sun@example.com'], array_column($this->sent, 0));
        self::assertSame($this->now + OwnListingsEmail::RETRY_AFTER, $this->email()->dueAt());

        $this->now += OwnListingsEmail::RETRY_AFTER;
        self::assertSame('failed 1', $this->email()->run($this->send(), false), 'tried again after 12 hours');
    }

    public function testTheCheckingLinkSendsEveryReadyGroup(): void
    {
        $this->listing('Moon', email: 'moon@example.com');
        $this->listing('Sun', email: 'sun@example.com');
        $this->listing('Star', email: 'MOON@example.com');
        $this->switchedOnAndStarted();
        $this->store('<p><strong>Overdue</strong><br />Moon<br />Sun<br />Star</p>', at: $this->now - self::HOUR);
        $this->watch()->record('automatic', $this->now);

        self::assertSame('sent 2', $this->email()->run($this->send(), true));
        self::assertSame(['moon@example.com', 'sun@example.com'], array_column($this->sent, 0), 'one email per address, capitals aside');
        self::assertSame('[Test Site] The networks list 2 of your listings', $this->sent[0][1]);
    }

    public function testOnTheCheckingLinkAFailingAddressDoesntStopTheOthers(): void
    {
        $this->listing('Moon', email: 'moon@example.com');
        $this->listing('Sun', email: 'sun@example.com');
        $this->switchedOnAndStarted();
        $this->store('<p><strong>Overdue</strong><br />Moon<br />Sun</p>', at: $this->now - self::HOUR);
        $this->watch()->record('automatic', $this->now);
        $this->failing = ['moon@example.com'];

        self::assertSame('sent 1, failed 1', $this->email()->run($this->send(), true));
        self::assertSame(['sun@example.com'], array_column($this->sent, 0));
    }

    public function testWithNoAddressAtAllTheWarningKeepsWaiting(): void
    {
        $this->listing('Moon', email: '');
        $this->switchedOnAndStarted();
        $this->store('<p><strong>Overdue</strong><br />Moon</p>', at: $this->now - self::HOUR);
        $this->watch()->record('automatic', $this->now);
        $noContact = $this->email(new Config($this->configFile(['owner_email' => ''])));

        self::assertNull($noContact->dueAt());
        self::assertSame('nothing to send', $noContact->run($this->send(), true));
        self::assertSame([['waiting']], $this->rows('email_state'));
        self::assertSame('sent 1', $this->email()->run($this->send(), true), 'once there is a Contact Email');
    }

    public function testAWarningThatMayNotBeYoursSaysSo(): void
    {
        $this->listing('Home');
        $this->switchedOnAndStarted();
        $this->store('<p><strong>Overdue</strong><br />Home</p>', at: $this->now - self::HOUR, categories: ['Songs']);
        $this->store('<p><strong>Closed Movies (open for applications)</strong><br />Home</p>', at: $this->now - 2 * self::HOUR, categories: ['Movies']);
        $this->watch()->record('automatic', $this->now);

        $this->email()->run($this->send(), true);

        self::assertStringContainsString("It may not be yours: it's under Songs, and the same name shows under another category too.", $this->sent[0][2]);
        self::assertStringContainsString('- Home FL: TFL lists it as removed (open for application).', $this->sent[0][2]);
        self::assertSame('[Test Site] A network lists one of your listings', $this->sent[0][1], 'one listing, two warnings');
    }

    public function testNothingWhileOffOrBeforeMigration122(): void
    {
        $this->listing('Moon');
        $this->waitingWarning();
        $this->watch()->switchTo(false);
        self::assertNull($this->email()->dueAt());
        self::assertSame('off', $this->email()->run($this->send(), true));

        $this->watch()->switchTo(true);
        $this->setting(OwnListingsWatch::START_DUE, '');
        $this->pdo->quiet('DROP TABLE lstr_own_listing_not_mine');
        self::assertNull($this->email()->dueAt());
        self::assertSame('off', $this->email()->run($this->send(), true));
    }

    // -----------------------------------------------------------------------
    // Interleavings and failed reads (review round 1)
    // -----------------------------------------------------------------------

    public function testAnOlderTurnLeavesAHalfSavedSwitchOnsStartingPointAlone(): void
    {
        $this->listing('Moon');
        $this->switchedOnAndStarted();
        $this->watch()->switchTo(false);

        // The next switch-on is half saved: its debt is written, the switch isn't yet.
        $this->setting(OwnListingsWatch::START_DUE, '1 half');
        // A turn that began while it was still on gets here now: it must leave the debt.
        $this->watch()->record('automatic', $this->now);
        self::assertSame('1 half', $this->value(OwnListingsWatch::START_DUE));

        // Another feature's check stores a warning while the warnings are still off.
        $this->store('<p><strong>Overdue</strong><br />Moon</p>', at: $this->now - self::HOUR);
        $this->setting(OwnListingsWatch::ENABLED, '1');

        $this->watch()->record('automatic', $this->now);
        self::assertSame([['switched_on', 'not_needed']], $this->rows('found_by, email_state'));
        self::assertSame('nothing to send', $this->email()->run($this->send(), true));
        self::assertSame([], $this->sent);
    }

    public function testARestartBetweenTwoGroupsStopsTheSecond(): void
    {
        $this->listing('Moon', email: 'moon@example.com');
        $this->listing('Sun', email: 'sun@example.com');
        $this->switchedOnAndStarted();
        $this->store('<p><strong>Overdue</strong><br />Moon<br />Sun</p>', at: $this->now - self::HOUR);
        $this->watch()->record('automatic', $this->now);
        // While the first email is going, the owner switches off and on, and a check
        // takes the new starting point (which cancels the rows still waiting).
        $this->whileSending = function (): void {
            $this->whileSending = null;
            $this->watch()->switchTo(false);
            $this->watch()->switchTo(true);
            $this->watch()->record('automatic', $this->now);
        };

        self::assertSame('sent 1', $this->email()->run($this->send(), true));
        self::assertCount(1, $this->sent);
        $rows = $this->rows('email_state, email_tries');
        sort($rows);
        self::assertSame([['cancelled', 0], ['sent', 1]], $rows, 'the second was never claimed, never tried');
    }

    public function testASwitchOnOwedMidRunStopsTheRemainingGroups(): void
    {
        $this->listing('Moon', email: 'moon@example.com');
        $this->listing('Sun', email: 'sun@example.com');
        $this->switchedOnAndStarted();
        $this->store('<p><strong>Overdue</strong><br />Moon<br />Sun</p>', at: $this->now - self::HOUR);
        $this->watch()->record('automatic', $this->now);
        $this->whileSending = function (): void {
            $this->whileSending = null;
            $this->watch()->switchTo(false);
            $this->watch()->switchTo(true);
        };

        self::assertSame('sent 1', $this->email()->run($this->send(), true));
        self::assertCount(1, $this->sent);
    }

    public function testADebtThatCantBeSavedKeepsTheSwitchOff(): void
    {
        $this->pdo->failOn    = '/^\s*INSERT INTO lstr_site_settings/';
        $this->pdo->failTimes = 1;

        try {
            $this->watch()->switchTo(true);
            self::fail('a failed write is thrown');
        } catch (\PDOException) {
        }

        self::assertFalse($this->watch()->isOn(), 'off: on without the debt would email what was already there');
        self::assertFalse($this->watch()->startOwed());
    }

    public function testADebtThatCantBeReadSendsNothing(): void
    {
        $this->listing('Moon');
        $this->waitingWarning();
        $this->setting(OwnListingsWatch::START_DUE, '1 owed');
        // The switch reads fine; the debt's read (the second such read) fails.
        $reads = 0;
        $this->pdo->failWhen = static function (string $sql) use (&$reads): bool {
            return str_contains($sql, 'SELECT setting_value FROM lstr_site_settings WHERE setting_key = :key') && ++$reads === 2;
        };

        try {
            $this->email()->run($this->send(), true);
            self::fail('a failed read of the debt is thrown');
        } catch (\PDOException) {
        }
        $this->pdo->failWhen = null;

        self::assertSame([], $this->sent);
        self::assertNull($this->email()->dueAt(), 'and still owed');
    }

    public function testAFailedReReadOfTheWarningsKeepsTheRowsWaiting(): void
    {
        $this->listing('Moon');
        $this->waitingWarning();
        $this->pdo->failOn    = '/FROM lstr_network_update_mentions m/';
        $this->pdo->failTimes = 1;

        try {
            $this->email()->run($this->send(), true);
            self::fail('thrown');
        } catch (\PDOException) {
        }

        self::assertSame([['waiting']], $this->rows('email_state'), 'not cancelled as "no longer true"');
        self::assertSame('sent 1', $this->email()->run($this->send(), true), 'sent once the reads work');
    }

    /** @return array<string, array{0: string, 1: int, 2: int}> what fails, how many times, which matching statement first */
    public static function failedReadsDuringTheReRead(): array
    {
        return [
            'the switch read after the run checked it' => ['/SELECT setting_value FROM lstr_site_settings WHERE setting_key = :key/', 1, 3],
            'the listings'                             => ['/^\s*SELECT \* FROM owned/', 1, 1],
            'the listings\' networks'                  => ['/approved_by/', 3, 1],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('failedReadsDuringTheReRead')]
    public function testNoFailedReadCancelsAWaitingRow(string $pattern, int $times, int $from): void
    {
        $this->listing('Moon');
        $this->waitingWarning();
        $seen = 0;
        $left = $times;
        $this->pdo->failWhen = static function (string $sql) use ($pattern, $from, &$seen, &$left): bool {
            if (preg_match($pattern, $sql) !== 1 || ++$seen < $from || $left <= 0) {
                return false;
            }
            $left--;
            return true;
        };

        try {
            $this->email()->run($this->send(), true);
        } catch (\PDOException) {
            // A failed read may stop the run; it never decides anything.
        }
        $this->pdo->failWhen = null;

        self::assertSame([['waiting']], $this->rows('email_state'), 'never cancelled on a read that failed');
        self::assertSame([], $this->sent);
        self::assertSame('sent 1', $this->email()->run($this->send(), true));
    }

    public function testDealtWithCancelsTheWaitingEmail(): void
    {
        $moon = $this->listing('Moon');
        $this->waitingWarning();

        $this->watch()->dealtWith($moon, 'tfl', $this->mentionFor($moon));

        self::assertSame([['cancelled', 'dismissed']], $this->rows('email_state, cancel_reason'));
    }

    // -----------------------------------------------------------------------
    // In the scheduled checks
    // -----------------------------------------------------------------------

    public function testTheJobGoesByItsDueTimeAndNeverFromAnAdminPage(): void
    {
        $this->setting('overdue_notify_enabled', '0');
        $this->setting('pending_digest_enabled', '0');
        $this->setting('update_email_notify', '0');
        $due  = null;
        $runs = [];
        $runner = function () use (&$due, &$runs): ScheduledChecks {
            return $this->runner(
                static function () use (&$due): ?int {
                    return $due;
                },
                static function (\Closure $send, bool $every) use (&$runs): string {
                    $runs[] = $every;
                    return 'sent 1';
                },
            );
        };

        self::assertSame([], $runner()->run('task')['ran'], 'nothing to send: no job');
        $runner()->writeNextDue();
        self::assertSame('0', explode(' ', (string) $this->value('scheduled_checks_next_due'))[0]);

        $due = $this->now + 600;
        $runner()->writeNextDue();
        self::assertSame((string) ($this->now + 600), explode(' ', (string) $this->value('scheduled_checks_next_due'))[0], 'its due time is the next one');
        self::assertSame([], $runner()->run('task')['ran'], 'not yet');

        $due = 1;
        self::assertSame([], $runner()->run('admin')['ran'], 'never from an admin page');
        self::assertSame(['own_listings_email' => 'sent 1'], $runner()->run('visitor')['ran']);
        self::assertSame(['own_listings_email' => 'claimed elsewhere'], $runner()->run('link')['ran'], 'one claim a second, like every job');
        $this->now++;
        self::assertSame(['own_listings_email' => 'sent 1'], $runner()->run('link')['ran']);
        self::assertSame([false, true], $runs, 'a visitor sends one group, the link every one');
    }

    public function testAVisitorsOneEmailIsSharedWithTheOtherJobs(): void
    {
        $this->setting('pending_digest_enabled', '0');
        $this->setting('update_email_notify', '0');
        $this->pdo->quiet("INSERT INTO lstr_fanlisting_settings (fanlisting_id, last_updated) VALUES (900, '2000-01-01')");
        $this->pdo->quiet("INSERT INTO owned (listingid, title, url, status) VALUES (900, 'Old', 'https://example.com/old/', 2)");
        $ran    = false;
        // Due now, after the overdue reminder (due since a day after "never").
        $runner = $this->runner(fn(): ?int => $this->now, function () use (&$ran): string {
            $ran = true;
            return 'sent 1';
        });

        $first = $runner->run('visitor');

        self::assertSame(['overdue' => 'sent'], $first['ran'], 'the overdue reminder was due first and used the one email');
        self::assertSame(['own_listings_email'], $first['left']);
        self::assertFalse($ran);
    }

    public function testTheRealJobThroughTheRunner(): void
    {
        $this->setting('overdue_notify_enabled', '0');
        $this->setting('pending_digest_enabled', '0');
        $this->setting('update_email_notify', '0');
        $this->listing('Moon');
        $this->waitingWarning();

        $run = $this->runner(
            fn(): ?int => $this->email()->dueAt(),
            fn(\Closure $send, bool $every): string => $this->email()->run($send, $every),
        )->run('task');

        self::assertSame(['own_listings_email' => 'sent 1'], $run['ran']);
        self::assertCount(1, $this->sent);
        self::assertSame((string) $this->now, $this->value('own_listings_email_claim'));
    }

    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

    private const DDL = <<<'SQL'
        CREATE TABLE owned (
            listingid INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT NOT NULL DEFAULT '', url TEXT NOT NULL DEFAULT '',
            email TEXT NOT NULL DEFAULT '', subject TEXT NOT NULL DEFAULT '', status INTEGER NOT NULL DEFAULT 2,
            imagefile TEXT NULL, opened TEXT NULL, dbtable TEXT NOT NULL DEFAULT '', additional TEXT NOT NULL DEFAULT '',
            catid TEXT NOT NULL DEFAULT '', category_id INTEGER NULL
        );
        CREATE TABLE lstr_listing_lifecycle (
            fanlisting_id INTEGER NOT NULL PRIMARY KEY, lifecycle_status TEXT NOT NULL, archived_at TEXT NULL,
            legacy_upcoming INTEGER NOT NULL DEFAULT 0, legacy_trouble INTEGER NOT NULL DEFAULT 0,
            adopted_to_name TEXT NULL, adopted_to_url TEXT NULL, archive_note TEXT NULL
        );
        CREATE TABLE lstr_categories (
            id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, slug TEXT NOT NULL DEFAULT '',
            source TEXT NOT NULL DEFAULT '', parent_id INTEGER NULL
        );
        CREATE TABLE lstr_listing_categories (fanlisting_id INTEGER NOT NULL, category_id INTEGER NOT NULL);
        CREATE TABLE lstr_fanlisting_settings (
            fanlisting_id INTEGER PRIMARY KEY, image TEXT NULL, last_updated TEXT NULL, approved_by TEXT NULL,
            approval_url TEXT NULL, description TEXT NULL, listing_type TEXT NULL
        );
        CREATE TABLE lstr_error_log (
            id INTEGER PRIMARY KEY AUTOINCREMENT, level TEXT NOT NULL DEFAULT 'error',
            message TEXT NOT NULL, source TEXT NULL, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        );
        CREATE TABLE lstr_activity_log (
            id INTEGER PRIMARY KEY AUTOINCREMENT, admin_user_id INTEGER NULL, action TEXT NOT NULL,
            description TEXT NOT NULL, ip_address TEXT NULL, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        )
        SQL;

    /** Runs when a check asks TFL for page 2 (then the feed answers that there's none). */
    private ?\Closure $duringPageTwo = null;

    /** A second feature, always on, reads the feeds too (so a check runs while the warnings are off). */
    private bool $alsoReading = false;

    private function watch(): OwnListingsWatch
    {
        return new OwnListingsWatch($this->db, $this->config, fn(): int => $this->now);
    }

    private function email(?Config $config = null): OwnListingsEmail
    {
        $config ??= $this->config;

        return new OwnListingsEmail(
            $this->db,
            $config,
            new OwnListingsWatch($this->db, $config, fn(): int => $this->now),
            new FeedRunLock($this->db, 'luster_test', FeedRunLock::EMAIL_PREFIX),
            fn(): int => $this->now,
        );
    }

    /** @return \Closure(string, string, string): void */
    private function send(): \Closure
    {
        return function (string $to, string $subject, string $body): void {
            if ($this->whileSending !== null) {
                ($this->whileSending)();
            }
            if (in_array($to, $this->failing, true)) {
                throw new \RuntimeException('Could not reach ' . $to);
            }
            $this->sent[] = [$to, $subject, $body];
        };
    }

    private function runner(\Closure $due, \Closure $email): ScheduledChecks
    {
        return new ScheduledChecks(
            $this->db,
            $this->config,
            new ListingRepo($this->db, $this->config),
            new PendingItemsDigest($this->db, $this->config, false, false),
            new UpdateChecker(new SiteSettingsRepo($this->db), static fn(string $url): string => '{}'),
            send: $this->send(),
            now: fn(): int => $this->now,
            clock: static fn(): float => 0.0,
            ownEmailDue: $due,
            ownEmail: $email,
        );
    }

    /** The core check with only this feature, the networks faked: TFL's page 1 says Moon is overdue. */
    private function check(): UpdatesCheck
    {
        $fetch = new GuardedFetch(UpdateFeeds::USER_AGENT, function (array $request): array {
            $network = str_contains($request['url'], 'animefanlistings') ? 'tafl' : 'tfl';
            $page    = preg_match('/[?&]paged=(\d+)/', $request['url'], $m) === 1 ? (int) $m[1] : 1;
            if ($page === 2 && $network === 'tfl' && $this->duringPageTwo !== null) {
                ($this->duringPageTwo)();
            }
            if ($page > 1) {
                return ['status' => 404, 'body' => 'Not found', 'headers' => ['HTTP/1.1 404 Not Found']];
            }
            $items = $network === 'tfl'
                ? '<item><title>Movies: Overdue</title><link>https://thefanlistings.org/updates/2026/11/5000/</link>'
                    . '<pubDate>' . gmdate('D, d M Y H:i:s', $this->now - self::HOUR) . ' +0000</pubDate>'
                    . '<category><![CDATA[Movies]]></category>'
                    . '<guid isPermaLink="false">https://thefanlistings.org/updates/?p=5000</guid>'
                    . '<content:encoded><![CDATA[<p><strong>Overdue</strong><br />Moon</p>]]></content:encoded></item>'
                : '';

            return ['status' => 200, 'body' => '<?xml version="1.0" encoding="UTF-8"?><rss version="2.0" xmlns:content="http://purl.org/rss/1.0/modules/content/">'
                . '<channel><title>Updates</title>' . $items . '</channel></rss>', 'headers' => ['HTTP/1.1 200 OK']];
        });
        $updates = new NetworkUpdatesRepo($this->db);

        $listeners = [$this->watch()];
        if ($this->alsoReading) {
            $listeners[] = new class () implements \Luster\Support\NetworkUpdates\UpdatesListener {
                public function references(): array
                {
                    return [];
                }

                public function begin(): ?\Luster\Support\NetworkUpdates\UpdatesTurn
                {
                    return new class () implements \Luster\Support\NetworkUpdates\UpdatesTurn {
                        public function lookBackDays(): int
                        {
                            return 30;
                        }

                        public function afterReading(\Luster\Support\NetworkUpdates\FeedsRun $feeds, string $foundBy, int $now, Deadline $deadline, \Closure $stillHeld): string
                        {
                            return self::DONE;
                        }

                        public function email(\Closure $send, int $now): string
                        {
                            return '';
                        }
                    };
                }
            };
        }

        return new UpdatesCheck($this->db, new FeedRunLock($this->db, 'luster_test'), new UpdateFeeds($updates, $fetch), $updates, $listeners, fn(): int => $this->now, static fn(): float => 0.0);
    }

    /** Switched on, and the starting point taken (on whatever is stored now). */
    private function switchedOnAndStarted(): void
    {
        $this->watch()->switchTo(true);
        $this->watch()->record('automatic', $this->now);
        self::assertFalse($this->watch()->startOwed());
    }

    /** A new overdue post about $subject after switching on, noted by an automatic check: waiting. */
    private function waitingWarning(string $subject = 'Moon'): void
    {
        if (!$this->watch()->isOn()) {
            $this->switchedOnAndStarted();
        }
        $this->store('<p><strong>Overdue</strong><br />' . $subject . '</p>', at: $this->now - self::HOUR);
        $this->watch()->record('automatic', $this->now);
    }

    private function listing(string $subject, string $email = 'owner-listing@example.com'): int
    {
        $email = $email === 'owner-listing@example.com' ? '' : $email;
        $this->db->prepare('INSERT INTO owned (title, subject, url, email, status) VALUES (?, ?, ?, ?, 2)')
            ->execute([$subject . ' FL', $subject, 'https://example.com/' . strtolower(preg_replace('/\W+/', '', $subject) ?: 'x') . '/', $email]);
        $id = (int) $this->pdo->lastInsertId();
        $this->db->prepare('INSERT INTO lstr_fanlisting_settings (fanlisting_id, approved_by) VALUES (?, ?)')->execute([$id, 'tfl']);

        return $id;
    }

    /** @param list<string> $categories */
    private function store(string $html, ?UpdatePost $replacing = null, ?int $at = null, array $categories = ['Movies']): UpdatePost
    {
        $post = $replacing !== null
            ? new UpdatePost('tfl', $replacing->postId, $replacing->title, $replacing->url, $replacing->publishedAt, $replacing->categories, $html)
            : new UpdatePost('tfl', $id = $this->nextPost++, 'Update ' . $id, 'https://thefanlistings.org/updates/?p=' . $id, $at ?? $this->now - self::DAY, $categories, $html);
        $this->updates->storePost($post, UpdatePostReader::read($post), $this->now);

        return $post;
    }

    private function mentionFor(int $listingId): int
    {
        foreach ($this->watch()->warnings() as $w) {
            if ($w->listingId === $listingId) {
                return $w->mentionId;
            }
        }
        self::fail('no warning for listing ' . $listingId);
    }

    /** @return list<list<mixed>> the alert rows' $columns, by id */
    private function rows(string $columns): array
    {
        return array_map(
            static fn(array $r): array => array_map(static fn($v) => is_numeric($v) && !is_string($v) ? (int) $v : (is_string($v) && ctype_digit($v) ? (int) $v : $v), $r),
            $this->pdo->query("SELECT {$columns} FROM " . OwnListingsRepo::ALERTS . ' ORDER BY id')->fetchAll(\PDO::FETCH_NUM),
        );
    }

    private function alertRows(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM ' . OwnListingsRepo::ALERTS)->fetchColumn();
    }

    private function setting(string $key, string $value): void
    {
        $this->pdo->quiet('REPLACE INTO lstr_site_settings (setting_key, setting_value) VALUES (' . $this->pdo->quote($key) . ', ' . $this->pdo->quote($value) . ')');
    }

    private function value(string $key): ?string
    {
        $stmt = $this->pdo->prepare('SELECT setting_value FROM lstr_site_settings WHERE setting_key = ?');
        $stmt->execute([$key]);
        $value = $stmt->fetchColumn();

        return $value === false || $value === null ? null : (string) $value;
    }

    /** @return list<string> */
    private function errors(): array
    {
        return array_map('strval', $this->pdo->query('SELECT message FROM lstr_error_log ORDER BY id')->fetchAll(\PDO::FETCH_COLUMN));
    }

    /** @param array<string, string> $overrides */
    private function configFile(array $overrides): string
    {
        $path = tempnam(sys_get_temp_dir(), 'lstr_ownemail_cfg_');
        file_put_contents($path, '<?php return ' . var_export($overrides + [
            'enth_table_prefix' => '',
            'owner_email'       => 'owner@example.com',
            'site_name'         => 'Test Site',
            'app_url'           => 'https://example.com/luster',
            'db_name'           => 'luster_test',
        ], true) . ';');

        return $path;
    }
}
