<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Core\Config;
use Luster\Core\Database;
use Luster\Core\PendingItemsDigest;
use Luster\Core\UpdateChecker;
use Luster\Repositories\ListingRepo;
use Luster\Repositories\SiteSettingsRepo;
use Luster\Support\ScheduledChecks;
use Luster\Tests\Unit\Support\TracingPdo;
use PDO;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * The one runner for the owner's own emails (S-0 of the reminder emails plan,
 * docs/archive/PLAN_scheduled-emails-2026-11-13.md): claims that let only one request send
 * an email, the digest's 6-hourly look at an empty queue, the update check and
 * email, oldest due first, the time budget and a visitor's one email per request.
 *
 * Time is injected: $now is the clock the timers use, $clock the one the budget
 * uses. Emails go to $sent, or fail while $mailDown is true.
 */
final class ScheduledChecksTest extends TestCase
{
    private const START = 1_800_000_000;
    private const DAY   = 86400;

    private TracingPdo $pdo;
    private Database $db;
    private Config $config;

    private int $now = self::START;
    private float $clock = 0.0;

    /** @var list<array{to: string, subject: string, body: string}> */
    private array $sent = [];
    private int $attempts = 0;
    private bool $mailDown = false;

    /** What the digest finds waiting. */
    private int $pending = 0;
    private int $gathers = 0;
    private bool $gatherFails = false;

    /** What GitHub answers, and how often it's asked. */
    private string $githubVersion = '99.0.0';
    private int $fetches = 0;

    /** Called during a gather, a stale-listings read or a GitHub fetch, to make it "slow". */
    private ?\Closure $whileWorking = null;

    protected function setUp(): void
    {
        defined('LUSTER_BASE') || define('LUSTER_BASE', dirname(__DIR__, 2));

        $cfgPath = tempnam(sys_get_temp_dir(), 'lstr_sched_');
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
        $this->pdo->quiet('CREATE TABLE lstr_site_settings (setting_key TEXT PRIMARY KEY, setting_value TEXT NULL)');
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
        (new ReflectionProperty(Database::class, 'pdo'))->setValue($this->db, $this->pdo);
    }

    // -----------------------------------------------------------------------
    // Claims
    // -----------------------------------------------------------------------

    public function testTwoRunsOnOneTimerSendOneEmail(): void
    {
        $this->only('overdue');
        $this->overdueListing();

        $first  = $this->runner()->run(ScheduledChecks::TASK);
        $second = $this->runner()->run(ScheduledChecks::TASK);

        self::assertSame(['overdue' => 'sent'], $first['ran']);
        self::assertSame([], $second['ran'], 'the second finds the day already claimed');
        self::assertSame(['[Test Site] Overdue listings'], $this->subjects());
    }

    /** Another request claims the timer between this one's read and its claim. */
    public function testAClaimTakenBetweenTheReadAndTheClaimSendsNothing(): void
    {
        $this->only('overdue');
        $this->overdueListing();
        $this->setting('overdue_notify_last_sent', (string) (self::START - 2 * self::DAY));
        $this->pdo->beforeStatement = function (string $sql): void {
            if (str_contains($sql, 'AND setting_value = :seen')) {
                $this->pdo->beforeStatement = null;
                $this->pdo->quiet("UPDATE lstr_site_settings SET setting_value = '" . (self::START - 5) . "' WHERE setting_key = 'overdue_notify_last_sent'");
            }
        };

        $result = $this->runner()->run(ScheduledChecks::TASK);

        self::assertSame(['overdue' => 'claimed elsewhere'], $result['ran']);
        self::assertSame([], $this->sent);
        self::assertSame((string) (self::START - 5), $this->value('overdue_notify_last_sent'), 'the other request\'s claim stands');
    }

    /** No row yet: both requests INSERT, and the second one's duplicate key means it lost. */
    public function testAMissingTimerIsClaimedByInsertAndADuplicateKeyMeansAnotherRequestWon(): void
    {
        $this->only('overdue');
        $this->overdueListing();
        $this->pdo->beforeStatement = function (string $sql): void {
            if (str_ends_with($sql, 'VALUES (:key, :value)')) {
                $this->pdo->beforeStatement = null;
                $this->pdo->quiet("INSERT INTO lstr_site_settings (setting_key, setting_value) VALUES ('overdue_notify_last_sent', '" . (self::START - 5) . "')");
            }
        };

        $result = $this->runner()->run(ScheduledChecks::TASK);

        self::assertSame(['overdue' => 'claimed elsewhere'], $result['ran']);
        self::assertSame([], $this->sent);
        self::assertSame([], $this->errors(), 'losing a claim isn\'t a failure');
    }

    /**
     * Any other error from the INSERT is a failure, logged, with nothing sent: even
     * another integrity error (23000) that isn't a duplicate key.
     */
    public function testAnyOtherInsertErrorIsAFailureNotALostClaim(): void
    {
        $this->only('overdue');
        $this->overdueListing();
        $this->pdo->failOn        = '/VALUES \(:key, :value\)$/';
        $this->pdo->failTimes     = 1;
        $this->pdo->failErrorInfo = ['23000', 1048, "Column 'setting_value' cannot be null"];

        $result = $this->runner()->run(ScheduledChecks::TASK);

        self::assertSame(['overdue' => 'failed'], $result['ran']);
        self::assertSame([], $this->sent);
        self::assertCount(1, $this->errors());
        self::assertStringStartsWith('Overdue notification failed: Simulated failure', $this->errors()[0]);
    }

    public function testATimerHoldingNullIsClaimedWithIsNullAndNeverInserted(): void
    {
        $this->only('overdue');
        $this->overdueListing();
        $this->pdo->quiet("INSERT INTO lstr_site_settings (setting_key, setting_value) VALUES ('overdue_notify_last_sent', NULL)");
        // Saved already, so the next due time is an UPDATE: the only INSERT there could be is the timer's.
        $this->setting('scheduled_checks_next_due', '1 1');

        $result = $this->runner()->run(ScheduledChecks::TASK);

        self::assertSame(['overdue' => 'sent'], $result['ran']);
        self::assertCount(1, $this->pdo->statementsMatching('/setting_value IS NULL/'));
        self::assertSame([], $this->pdo->statementsMatching('/VALUES \(:key, :value\)$/'), 'a NULL row is never inserted again');
        self::assertSame((string) self::START, $this->value('overdue_notify_last_sent'));
    }

    public function testAFailedReadIsNeverDue(): void
    {
        $this->overdueListing();
        $this->pdo->failOn = '/SELECT setting_key, setting_value FROM lstr_site_settings/';

        $result = $this->runner()->run(ScheduledChecks::TASK);

        self::assertSame(['ran' => [], 'left' => []], $result);
        self::assertSame([], $this->sent);
        self::assertSame(0, $this->gathers);
        self::assertSame(0, $this->fetches);
        self::assertStringStartsWith('Scheduled checks failed: Simulated failure', $this->errors()[0] ?? '');
    }

    // -----------------------------------------------------------------------
    // The digest
    // -----------------------------------------------------------------------

    /**
     * The review's interleaving: B reads the timers, A looks at an empty queue, then B's
     * claim fails. The queue is gathered once, not twice, and not again for 6 hours.
     */
    public function testAnEmptyQueueIsLookedAtOnceWhenTwoRequestsMeet(): void
    {
        $this->only('digest');
        $this->setting('pending_digest_last_checked', (string) (self::START - self::DAY));
        $a = $this->runner();
        $this->pdo->beforeStatement = function (string $sql) use ($a): void {
            if (str_contains($sql, 'AND setting_value = :seen')) {
                $this->pdo->beforeStatement = null;
                self::assertSame(['digest' => 'nothing waiting'], $a->run(ScheduledChecks::TASK)['ran']);
            }
        };

        $b = $this->runner()->run(ScheduledChecks::TASK);

        self::assertSame(['digest' => 'claimed elsewhere'], $b['ran']);
        self::assertSame(1, $this->gathers);

        $this->now += ScheduledChecks::DIGEST_LOOK_EVERY - 1;
        $this->runner()->run(ScheduledChecks::TASK);
        self::assertSame(1, $this->gathers, 'not again within 6 hours');
    }

    public function testAnEmptyQueueLeavesTheWeekAloneAndIsLookedAtAgainIn6Hours(): void
    {
        $this->only('digest');

        $this->runner()->run(ScheduledChecks::TASK);
        self::assertSame(1, $this->gathers);
        self::assertNull($this->value('pending_digest_last_sent'), 'the week only moves when a digest goes out');
        self::assertSame((string) self::START, $this->value('pending_digest_last_checked'));

        $this->now += ScheduledChecks::DIGEST_LOOK_EVERY - 1;
        $this->runner()->run(ScheduledChecks::TASK);
        self::assertSame(1, $this->gathers);

        $this->now += 1;
        $this->runner()->run(ScheduledChecks::TASK);
        self::assertSame(2, $this->gathers);
        self::assertSame([], $this->sent);
    }

    public function testItemsFoundAtALookAreSentAndStartANewWeek(): void
    {
        $this->only('digest');
        $this->runner()->run(ScheduledChecks::TASK);

        $this->pending = 3;
        $this->now    += ScheduledChecks::DIGEST_LOOK_EVERY;
        self::assertSame(['digest' => 'sent'], $this->runner()->run(ScheduledChecks::TASK)['ran']);
        self::assertSame((string) $this->now, $this->value('pending_digest_last_sent'));
        self::assertStringContainsString('Members awaiting approval: 3', $this->sent[0]['body']);

        $this->now += ScheduledChecks::DIGEST_LOOK_EVERY;
        self::assertSame([], $this->runner()->run(ScheduledChecks::TASK)['ran'], 'still the same week');

        $this->now += ScheduledChecks::DIGEST_EVERY - ScheduledChecks::DIGEST_LOOK_EVERY;
        self::assertSame(['digest' => 'sent'], $this->runner()->run(ScheduledChecks::TASK)['ran']);
        self::assertCount(2, $this->sent);
    }

    public function testAFailedGatherOrSendIsTriedAtTheNextLookNotAWeekLater(): void
    {
        $this->only('digest');
        $this->pending     = 2;
        $this->gatherFails = true;

        self::assertSame(['digest' => 'failed'], $this->runner()->run(ScheduledChecks::TASK)['ran']);
        self::assertStringStartsWith('Pending items digest failed: the queue couldn\'t be read', $this->errors()[0]);

        $this->gatherFails = false;
        $this->mailDown    = true;
        $this->now        += ScheduledChecks::DIGEST_LOOK_EVERY;
        self::assertSame(['digest' => 'failed'], $this->runner()->run(ScheduledChecks::TASK)['ran']);
        self::assertNull($this->value('pending_digest_last_sent'));

        $this->mailDown = false;
        $this->now     += ScheduledChecks::DIGEST_LOOK_EVERY;
        self::assertSame(['digest' => 'sent'], $this->runner()->run(ScheduledChecks::TASK)['ran']);
        self::assertSame(2, $this->attempts);
    }

    // -----------------------------------------------------------------------
    // Updates
    // -----------------------------------------------------------------------

    /**
     * An admin page on a never-checked install doesn't ask GitHub, and doesn't use
     * up the scheduled task's own first check.
     */
    public function testAnAdminCheckFirstLeavesTheTasksLiveCheck(): void
    {
        $this->only('update');

        $admin = $this->runner()->run(ScheduledChecks::ADMIN);
        self::assertSame([], $admin['ran']);
        self::assertSame(0, $this->fetches);
        self::assertNull($this->value('update_live_fetch_last_attempt'));

        $task = $this->runner()->run(ScheduledChecks::TASK);
        self::assertSame(['update_fetch' => 'checked', 'update_email' => 'sent'], $task['ran']);
        self::assertSame(1, $this->fetches);
        self::assertSame(['[Test Site] Luster 99.0.0 is available'], $this->subjects());
        self::assertSame('99.0.0', $this->value('update_notified_version'));
    }

    public function testOutsideAdminPagesGitHubIsAskedAtMostOnceADay(): void
    {
        $this->only('update');

        foreach ([ScheduledChecks::TASK, ScheduledChecks::LINK, ScheduledChecks::VISITOR, ScheduledChecks::TASK] as $trigger) {
            $this->runner()->run($trigger);
            $this->now += 3600;
        }
        self::assertSame(1, $this->fetches);

        $this->now = self::START + self::DAY;
        $this->runner()->run(ScheduledChecks::VISITOR);
        self::assertSame(2, $this->fetches);
    }

    /**
     * The review's sequence: B reads "not told yet" and the claim, A claims, sends and
     * marks the version told, then B tries its claim and loses.
     */
    public function testTheUpdateEmailGoesOnceWhenTwoRequestsMeet(): void
    {
        $this->only('update');
        $this->knownVersion('99.0.0');
        $a = $this->runner();
        $this->pdo->beforeStatement = function (string $sql) use ($a): void {
            if (str_ends_with($sql, 'VALUES (:key, :value)')) {
                $this->pdo->beforeStatement = null;
                self::assertSame('sent', $a->run(ScheduledChecks::ADMIN)['ran']['update_email'] ?? null);
            }
        };

        $b = $this->runner()->run(ScheduledChecks::ADMIN);

        self::assertSame(['update_email' => 'claimed elsewhere'], $b['ran']);
        self::assertCount(1, $this->sent);
    }

    /** Even a request that wins a claim reads the told version again, and doesn't send. */
    public function testAClaimWonAfterTheEmailWentSendsNothing(): void
    {
        $this->only('update');
        $this->knownVersion('99.0.0');
        $a = $this->runner();
        $this->pdo->beforeStatement = function (string $sql) use ($a): void {
            if (str_ends_with($sql, 'VALUES (:key, :value)')) {
                $this->pdo->beforeStatement = null;
                $a->run(ScheduledChecks::ADMIN);
                // As if the claim were free again: B's INSERT now goes through.
                $this->pdo->quiet("DELETE FROM lstr_site_settings WHERE setting_key = 'update_notify_claim'");
            }
        };

        $b = $this->runner()->run(ScheduledChecks::ADMIN);

        self::assertSame(['update_email' => 'already sent'], $b['ran']);
        self::assertCount(1, $this->sent);
    }

    public function testAFailedUpdateEmailIsTriedAgainADayLater(): void
    {
        $this->only('update');
        $this->knownVersion('99.0.0');
        $this->mailDown = true;

        self::assertSame(['update_email' => 'failed'], $this->runner()->run(ScheduledChecks::ADMIN)['ran']);
        self::assertSame('99.0.0 ' . self::START, $this->value('update_notify_claim'));
        self::assertNull($this->value('update_notified_version'));

        $this->now += ScheduledChecks::UPDATE_RETRY_AFTER - 1;
        self::assertSame([], $this->runner()->run(ScheduledChecks::ADMIN)['ran']);

        $this->mailDown = false;
        $this->now     += 1;
        self::assertSame(['update_email' => 'sent'], $this->runner()->run(ScheduledChecks::ADMIN)['ran']);
        self::assertSame(2, $this->attempts);
        self::assertSame('99.0.0', $this->value('update_notified_version'));
    }

    /**
     * A try that didn't go holds a newer version for the rest of the day too: the
     * mail server that failed one is down for the next. A sent one doesn't.
     */
    public function testAFailedTryHoldsANewerVersionButASentOneDoesNot(): void
    {
        $this->only('update');
        $this->knownVersion('99.0.0');
        $this->mailDown = true;
        $this->runner()->run(ScheduledChecks::ADMIN);

        $this->mailDown = false;
        $this->knownVersion('100.0.0');
        self::assertSame([], $this->runner()->run(ScheduledChecks::ADMIN)['ran']);

        $this->now += ScheduledChecks::UPDATE_RETRY_AFTER;
        self::assertSame(['update_email' => 'sent'], $this->runner()->run(ScheduledChecks::ADMIN)['ran']);

        $this->knownVersion('101.0.0');
        self::assertSame(['update_email' => 'sent'], $this->runner()->run(ScheduledChecks::ADMIN)['ran'], 'not held after a sent one');
        self::assertSame(['[Test Site] Luster 100.0.0 is available', '[Test Site] Luster 101.0.0 is available'], $this->subjects());
    }

    /**
     * The review's sequence: A starts while 99.0.0 is the latest and already told, and
     * gathers a digest. Meanwhile B finds 100.0.0 and tells the owner. A used to decide
     * with the 99.0.0 it read first: it told 99.0.0 again and put the told version back,
     * so the next request told 100.0.0 a second time.
     */
    public function testAnOlderReleaseReadEarlierInTheRunIsNeverToldAgain(): void
    {
        $this->setting('overdue_notify_enabled', '0');
        $this->setting('pending_digest_enabled', '1');
        $this->setting('update_email_notify', '1');
        $this->setting('update_live_fetch_last_attempt', (string) self::START);
        $this->knownVersion('99.0.0');
        $this->setting('update_notified_version', '99.0.0');
        $this->setting('update_notify_claim', '99.0.0 ' . (self::START - 10 * self::DAY));
        $this->pending = 1;
        $this->whileWorking = function (string $what): void {
            if ($what === 'gather' && $this->whileWorking !== null) {
                $this->whileWorking = null;
                $this->knownVersion('100.0.0'); // as B's GitHub check saves it
                self::assertSame('sent', $this->runner()->run(ScheduledChecks::TASK)['ran']['update_email'] ?? null, 'B tells 100.0.0');
            }
        };

        $a = $this->runner()->run(ScheduledChecks::TASK);

        self::assertSame(['digest' => 'sent'], $a['ran']);
        self::assertSame('100.0.0', $this->value('update_notified_version'), 'never put back');
        $this->now += 3600;
        self::assertSame([], $this->runner()->run(ScheduledChecks::TASK)['ran']);
        self::assertSame(['[Test Site] Luster 100.0.0 is available', '[Test Site] Pending items digest'], $this->subjects());
    }

    /**
     * Another request saves a newer release between this one's read and its claim. This
     * one holds the claim, so it moves the claim on to the newer version and tells that
     * one, and the claim says so: a version after it isn't held back.
     */
    public function testANewerReleaseFoundJustBeforeTheClaimIsTheOneTold(): void
    {
        $this->only('update');
        $this->knownVersion('99.0.0');
        $this->pdo->beforeStatement = function (string $sql): void {
            if (str_ends_with($sql, 'VALUES (:key, :value)')) {
                $this->pdo->beforeStatement = null;
                $this->knownVersion('100.0.0');
            }
        };

        self::assertSame(['update_email' => 'sent'], $this->runner()->run(ScheduledChecks::ADMIN)['ran']);
        self::assertSame(['[Test Site] Luster 100.0.0 is available'], $this->subjects());
        self::assertSame('100.0.0', $this->value('update_notified_version'));
        self::assertSame('100.0.0 ' . self::START, $this->value('update_notify_claim'));

        $this->knownVersion('101.0.0');
        self::assertSame(['update_email' => 'sent'], $this->runner()->run(ScheduledChecks::ADMIN)['ran'], 'not held');
    }

    /**
     * The rule stays "a version other than the one told", not "a newer one": when the
     * told version is withdrawn and the latest goes back to an older one that's still
     * newer than what's installed, the owner hears about that one.
     */
    public function testALatestVersionOlderThanTheToldOneIsStillTold(): void
    {
        $this->only('update');
        $this->knownVersion('100.0.0');
        $this->runner()->run(ScheduledChecks::ADMIN);

        $this->knownVersion('99.0.0');
        self::assertSame(['update_email' => 'sent'], $this->runner()->run(ScheduledChecks::ADMIN)['ran']);
        self::assertSame(['[Test Site] Luster 100.0.0 is available', '[Test Site] Luster 99.0.0 is available'], $this->subjects());
        self::assertSame('99.0.0', $this->value('update_notified_version'));
    }

    // -----------------------------------------------------------------------
    // Order, budget, one email per visitor request
    // -----------------------------------------------------------------------

    public function testTheOldestDueJobGoesFirst(): void
    {
        $this->overdueListing();
        $this->pending = 1;
        $this->setting('update_email_notify', '0');
        $this->setting('overdue_notify_last_sent', (string) (self::START - self::DAY - 10));       // due 10 s ago
        $this->setting('pending_digest_last_sent', (string) (self::START - 2 * ScheduledChecks::DIGEST_EVERY)); // due a week ago

        $result = $this->runner()->run(ScheduledChecks::VISITOR);

        self::assertSame(['digest' => 'sent'], $result['ran']);
        self::assertSame(['overdue'], $result['left'], 'one email per visitor request: the other waits');
    }

    /**
     * A quiet site, visited every 25 hours for 30 days, with listings that stay
     * overdue, something always waiting and a new version out. Every check gets its
     * turn: the digest and the update email go out, and the overdue reminders keep
     * coming. (Before oldest-first, overdue went every time and nothing else did.)
     */
    public function testAQuietSiteVisitedEvery25HoursGetsEveryEmail(): void
    {
        $this->overdueListing();
        $this->pending = 4;

        for ($visit = 0; $visit < 30; $visit++) {
            $this->runner()->run(ScheduledChecks::VISITOR, 10.0);
            $this->now += 25 * 3600;
        }

        $counts = array_count_values($this->subjects());
        self::assertSame(1, $counts['[Test Site] Luster 99.0.0 is available'] ?? 0);
        self::assertGreaterThanOrEqual(4, $counts['[Test Site] Pending items digest'] ?? 0);
        self::assertGreaterThanOrEqual(20, $counts['[Test Site] Overdue listings'] ?? 0);
        self::assertCount(30, $this->sent, 'one email on every visit');
    }

    /** The budget is only looked at before a job: a job over it isn't started, or claimed. */
    public function testJobsNotStartedWithinTheBudgetStayDueAndUnclaimed(): void
    {
        $this->overdueListing();
        $this->pending = 1;
        $this->setting('update_email_notify', '0');
        // The overdue listings take 11 seconds to find.
        $this->pdo->beforeStatement = function (string $sql): void {
            if (str_contains($sql, 'LEFT JOIN lstr_fanlisting_settings')) {
                $this->clock += 11.0;
            }
        };

        $result = $this->runner()->run(ScheduledChecks::LINK, 10.0);

        self::assertSame(['overdue' => 'sent'], $result['ran'], 'the slow job still sends its reminder');
        self::assertSame(['digest'], $result['left']);
        self::assertNull($this->value('pending_digest_last_checked'), 'never claimed');
        self::assertSame(0, $this->gathers);
    }

    public function testASlowDigestStillSendsAndTheNextJobWaits(): void
    {
        $this->overdueListing();
        $this->pending = 1;
        $this->setting('update_email_notify', '0');
        $this->setting('overdue_notify_last_sent', (string) (self::START - self::DAY)); // due now: the digest is older
        $this->whileWorking = function (string $what): void {
            if ($what === 'gather') {
                $this->clock += 11.0;
            }
        };

        $result = $this->runner()->run(ScheduledChecks::LINK, 10.0);

        self::assertSame(['digest' => 'sent'], $result['ran']);
        self::assertSame(['overdue'], $result['left']);
    }

    public function testASlowGitHubCheckLeavesTheUpdateEmailForLater(): void
    {
        $this->only('update');
        $this->whileWorking = function (string $what): void {
            if ($what === 'github') {
                $this->clock += 11.0;
            }
        };

        $result = $this->runner()->run(ScheduledChecks::VISITOR, 10.0);

        self::assertSame(['update_fetch' => 'checked'], $result['ran']);
        self::assertSame(['update_email'], $result['left']);
        self::assertNull($this->value('update_notify_claim'));
    }

    /** A visitor's request tries one email, a failed one included; non-email jobs still run. */
    public function testAVisitorsRequestTriesOneEmailEvenWhenItFails(): void
    {
        $this->overdueListing();
        $this->pending  = 1;
        $this->mailDown = true;

        $first = $this->runner()->run(ScheduledChecks::VISITOR, 10.0);

        self::assertSame(1, $this->attempts);
        self::assertSame(['overdue' => 'failed', 'update_fetch' => 'checked'], $first['ran']);
        self::assertSame(['update_email', 'digest'], $first['left'], 'oldest first: a new version is due "since forever"');

        $second = $this->runner()->run(ScheduledChecks::VISITOR, 10.0);
        self::assertSame(2, $this->attempts);
        self::assertCount(1, $second['ran']);
    }

    public function testAnEmptyDigestDoesNotUseUpTheVisitorsEmail(): void
    {
        $this->overdueListing();
        $this->setting('update_email_notify', '0');
        $this->setting('overdue_notify_last_sent', (string) (self::START - self::DAY)); // the digest is older

        $result = $this->runner()->run(ScheduledChecks::VISITOR, 10.0);

        self::assertSame(['digest' => 'nothing waiting', 'overdue' => 'sent'], $result['ran']);
        self::assertSame([], $result['left']);
    }

    // -----------------------------------------------------------------------
    // Bookkeeping
    // -----------------------------------------------------------------------

    public function testARunThatDidSomethingRecordsWhenAndWhatStartedIt(): void
    {
        $this->only('overdue');

        $this->runner()->run(ScheduledChecks::TASK);
        self::assertSame((string) self::START, $this->value('scheduled_checks_last_run'));
        self::assertSame('task', $this->value('scheduled_checks_last_trigger'));

        $this->now += 3600;
        $before = count($this->pdo->statements);
        $this->runner()->run(ScheduledChecks::ADMIN);
        $writes = array_filter(array_slice($this->pdo->statements, $before), static fn(string $sql): bool => preg_match('/^\s*(INSERT|UPDATE|DELETE)/', $sql) === 1);
        self::assertSame([], $writes, 'an admin page with nothing due writes nothing');
        self::assertSame('task', $this->value('scheduled_checks_last_trigger'));
    }

    public function testNextDueIsTheEarliestSwitchedOnCheck(): void
    {
        $this->only('overdue');
        $this->runner()->run(ScheduledChecks::TASK);
        self::assertSame([self::START + self::DAY, 1], $this->nextDue());

        // Switching the digest on (as the Notifications save does) makes it due now.
        $this->setting('pending_digest_enabled', '1');
        $this->runner()->writeNextDue();
        self::assertSame([ScheduledChecks::DIGEST_EVERY, 2], $this->nextDue(), 'never sent: due since a week after "the beginning"');

        $this->setting('pending_digest_enabled', '0');
        $this->setting('overdue_notify_enabled', '0');
        $this->runner()->writeNextDue();
        self::assertSame([0, 3], $this->nextDue(), 'nothing switched on');
    }

    /**
     * The review's sequence: A finishes an overdue check, and before it saves when the
     * next check is due, B switches the digest on and saves that it's due now. A used
     * to put tomorrow over that; it works the time out again instead.
     */
    public function testANextDueSavedMeanwhileIsNotOverwrittenWithAnOlderPlan(): void
    {
        $this->only('overdue');
        $this->overdueListing();
        $this->setting('scheduled_checks_next_due', '1 1');
        $this->pdo->beforeStatement = function (string $sql): void {
            if ($this->sent !== [] && str_contains($sql, 'AND setting_value = :seen')) {
                $this->pdo->beforeStatement = null;
                $this->setting('pending_digest_enabled', '1');
                $this->runner()->writeNextDue();
                self::assertSame([ScheduledChecks::DIGEST_EVERY, 2], $this->nextDue(), 'B saved "due now"');
            }
        };

        self::assertSame(['overdue' => 'sent'], $this->runner()->run(ScheduledChecks::TASK)['ran']);
        self::assertSame(ScheduledChecks::DIGEST_EVERY, $this->nextDue()[0]);
        self::assertSame([], $this->errors());
    }

    /**
     * The review's second sequence: as above, but switching the digest on works out to
     * the very time already saved. The overdue check and the digest are both due now,
     * and B saves before A has claimed or after, it doesn't matter: "now" either way.
     * B used to leave the row as it was, and A's save (read before the switch: digest
     * off, overdue sent) then put tomorrow over it. B's save changes the row now, even
     * with the same time, so A's save fails and A works it out again.
     */
    public function testASwitchThatWorksOutToTheSavedTimeStillStopsAnOlderPlan(): void
    {
        $this->only('overdue');
        $this->overdueListing();
        $this->setting('overdue_notify_last_sent', (string) (self::START - self::DAY));      // due now
        $this->setting('pending_digest_last_sent', (string) (self::START - ScheduledChecks::DIGEST_EVERY)); // due now too, once on
        $this->runner()->writeNextDue();
        self::assertSame([self::START, 1], $this->nextDue());

        $this->pdo->beforeStatement = function (string $sql): void {
            if ($this->sent !== [] && str_contains($sql, 'AND setting_value = :seen')) {
                $this->pdo->beforeStatement = null;
                $this->setting('pending_digest_enabled', '1');
                $this->runner()->writeNextDue();
                self::assertSame([self::START, 2], $this->nextDue(), 'B saves the same time, and the count moves on');
            }
        };

        self::assertSame(['overdue' => 'sent'], $this->runner()->run(ScheduledChecks::TASK)['ran']);
        self::assertSame(self::START, $this->nextDue()[0], 'the digest is still due now, not tomorrow');
        self::assertSame([], $this->errors());

        $this->pending = 1;
        self::assertSame(['digest' => 'sent'], $this->runner()->run(ScheduledChecks::TASK)['ran']);
    }

    /**
     * A run that started a job saves the next due time even when it comes out the same:
     * the job may have changed what it depends on (here the digest's look moved on; a
     * new version found would be another), and the save makes any request still holding
     * the settings from before fail its own.
     */
    public function testARunThatStartedAJobSavesEvenWhenTheTimeIsTheSame(): void
    {
        $this->only('digest');
        $this->setting('overdue_notify_enabled', '1');
        $this->setting('overdue_notify_last_sent', (string) (self::START + ScheduledChecks::DIGEST_LOOK_EVERY - self::DAY)); // due in 6 hours
        $this->setting('scheduled_checks_next_due', (self::START + ScheduledChecks::DIGEST_LOOK_EVERY) . ' 4');

        self::assertSame(['digest' => 'nothing waiting'], $this->runner()->run(ScheduledChecks::TASK)['ran']);
        self::assertSame([self::START + ScheduledChecks::DIGEST_LOOK_EVERY, 5], $this->nextDue());

        // Nothing due: the time is the same, and nothing's written.
        $this->runner()->run(ScheduledChecks::ADMIN);
        self::assertSame([self::START + ScheduledChecks::DIGEST_LOOK_EVERY, 5], $this->nextDue());
    }

    /** With nobody in between, the save goes through first time. */
    public function testNextDueIsSavedOverTheValueItWasWorkedOutFrom(): void
    {
        $this->only('overdue');
        $this->setting('scheduled_checks_next_due', '1 1');

        $this->runner()->run(ScheduledChecks::TASK);

        self::assertSame((self::START + self::DAY) . ' 2', $this->value('scheduled_checks_next_due'));
        self::assertCount(1, $this->pdo->statementsMatching('/AND setting_value = :seen/'), 'the overdue claim was an INSERT: this is the save, once');
    }

    /** A value it can't read (or one from before the count) is saved over, starting the count again. */
    public function testAnUnreadableNextDueIsSavedOver(): void
    {
        $this->only('overdue');
        $this->setting('overdue_notify_last_sent', (string) self::START);
        $this->setting('scheduled_checks_next_due', (string) (self::START + self::DAY));

        $this->runner()->run(ScheduledChecks::ADMIN);

        self::assertSame([self::START + self::DAY, 1], $this->nextDue());
    }

    public function testTheActivityLogNamesTheAdminOnlyForAnAdminPage(): void
    {
        $this->only('overdue');
        $this->overdueListing();
        $_SERVER['REMOTE_ADDR'] = '203.0.113.9';

        $this->runner()->run(ScheduledChecks::ADMIN, null, 7);
        $this->now += self::DAY;
        $this->runner()->run(ScheduledChecks::TASK);
        unset($_SERVER['REMOTE_ADDR']);

        $rows = $this->pdo->query('SELECT admin_user_id, ip_address FROM lstr_activity_log ORDER BY id')->fetchAll();
        self::assertSame([['admin_user_id' => 7, 'ip_address' => '203.0.113.9'], ['admin_user_id' => null, 'ip_address' => null]], $rows);
    }

    public function testAnUnknownTriggerIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->runner()->run('cron');
    }

    // -----------------------------------------------------------------------

    private function runner(): ScheduledChecks
    {
        $settings = new SiteSettingsRepo($this->db);
        $fetcher  = function (string $url): string {
            $this->fetches++;
            $this->working('github');
            return (string) json_encode(['tag_name' => 'v' . $this->githubVersion, 'html_url' => 'https://example.com/release', 'name' => 'Luster ' . $this->githubVersion]);
        };

        return new ScheduledChecks(
            $this->db,
            $this->config,
            new ListingRepo($this->db, $this->config),
            new PendingItemsDigest($this->db, $this->config, false, false),
            new UpdateChecker($settings, $fetcher),
            send: function (string $to, string $subject, string $body): void {
                $this->attempts++;
                if ($this->mailDown) {
                    throw new \RuntimeException('Email send failed: the mail server is down');
                }
                $this->sent[] = ['to' => $to, 'subject' => $subject, 'body' => $body];
            },
            gather: function (): array {
                $this->gathers++;
                $this->working('gather');
                if ($this->gatherFails) {
                    throw new \RuntimeException('the queue couldn\'t be read');
                }
                return [
                    'members'     => ['total' => $this->pending, 'by_listing' => $this->pending > 0 ? [['subject' => 'Moon', 'count' => $this->pending]] : []],
                    'affiliates'  => ['total' => 0],
                    'codes'       => ['total' => 0],
                    'updates'     => ['total' => 0],
                    'kim'         => null,
                    'adoption'    => null,
                    'grand_total' => $this->pending,
                ];
            },
            now: fn(): int => $this->now,
            clock: fn(): float => $this->clock,
        );
    }

    /** For the runner's stand-ins: something slow happens here. */
    private function working(string $what): void
    {
        if ($this->whileWorking !== null) {
            ($this->whileWorking)($what);
        }
    }

    /** Switches every check off but one: 'overdue', 'digest' or 'update'. */
    private function only(string $check): void
    {
        $this->setting('overdue_notify_enabled', $check === 'overdue' ? '1' : '0');
        $this->setting('pending_digest_enabled', $check === 'digest' ? '1' : '0');
        $this->setting('update_email_notify', $check === 'update' ? '1' : '0');
    }

    private function overdueListing(): void
    {
        $this->pdo->quiet("INSERT INTO owned (listingid, title, url, status) VALUES (1, 'Moon', 'https://example.com/moon/', 2)");
        $this->pdo->quiet("INSERT INTO lstr_fanlisting_settings (fanlisting_id, last_updated) VALUES (1, '2000-01-01')");
    }

    /** As if GitHub had been asked just now, and said $version. */
    private function knownVersion(string $version): void
    {
        $this->setting('update_latest_version', $version);
        $this->setting('update_checked_at', (string) time());
        $this->setting('update_check_failed', '0');
    }

    private function setting(string $key, string $value): void
    {
        $stmt = $this->pdo->prepare('REPLACE INTO lstr_site_settings (setting_key, setting_value) VALUES (?, ?)');
        $stmt->execute([$key, $value]);
        array_pop($this->pdo->statements);
    }

    private function value(string $key): ?string
    {
        $stmt = $this->pdo->prepare('SELECT setting_value FROM lstr_site_settings WHERE setting_key = ?');
        $stmt->execute([$key]);
        array_pop($this->pdo->statements);
        $value = $stmt->fetchColumn();

        return $value === false ? null : $value;
    }

    /**
     * scheduled_checks_next_due as [time, count].
     *
     * @return array{0: int, 1: int}
     */
    private function nextDue(): array
    {
        $value = (string) $this->value('scheduled_checks_next_due');
        self::assertMatchesRegularExpression('/^\d+ \d+$/', $value, 'saved as "<time> <count>"');
        [$time, $count] = explode(' ', $value);

        return [(int) $time, (int) $count];
    }

    /** @return list<string> */
    private function subjects(): array
    {
        return array_column($this->sent, 'subject');
    }

    /** @return list<string> Error Log messages, oldest first. */
    private function errors(): array
    {
        $stmt = $this->pdo->prepare('SELECT message FROM lstr_error_log ORDER BY id');
        $stmt->execute();
        array_pop($this->pdo->statements);

        return $stmt->fetchAll(PDO::FETCH_COLUMN);
    }
}
