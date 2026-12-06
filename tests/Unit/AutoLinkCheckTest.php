<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Core\Config;
use Luster\Core\Database;
use Luster\Core\LinkChecker;
use Luster\Core\NetworkAddressGuard;
use Luster\Support\AutoLinkCheck;
use Luster\Support\AutoLinkCheckState;
use Luster\Tests\Unit\Support\TracingPdo;
use PDO;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException;

/**
 * The automatic link check's runner (L1b of
 * docs/archive/PLAN_auto-link-check-deep-backlinks-2026-11-22.md): slices, the one state
 * setting claimed on every save, a record's results saved with the claim that
 * moves the place past it, letting go after a caught error, and the skip after
 * two cut-offs on the same record.
 *
 * The database is a SQLite file, so a test can open a second connection to it as
 * a second call would. The link and backlink checks are fakes that answer from
 * $linkAnswers / $backlinkAnswers and can run $duringCheck as they start, to make
 * something happen at that exact moment. $now is the Unix clock (holds, the 30
 * days); $clock the one the slice and each affiliate's 60 seconds use.
 *
 * "Cut off" means a call that stopped without getting to clean up, as when the
 * host stops PHP: runAndCutOffDuring() puts the state back exactly as the call
 * had saved it at that moment.
 */
final class AutoLinkCheckTest extends TestCase
{
    private const START = 1_800_000_000;
    private const OWNER = 'https://owner.test/';

    private string $file = '';
    private TracingPdo $pdo;
    private Database $db;

    private int $now = self::START;
    private float $clock = 0.0;

    /** Seconds each link check takes, and each backlink search. */
    private float $linkSeconds = 1.0;
    private float $backlinkSeconds = 1.0;

    /** @var array<string, array{status: string, redirect_url: ?string}> */
    private array $linkAnswers = [];

    /** @var array<string, string> */
    private array $backlinkAnswers = [];

    /** @var list<string> every address the fakes checked, link checks only, in order */
    private array $checked = [];

    /** @var list<float> the deadline each backlink search was given */
    private array $deadlines = [];

    /** @var (\Closure(string): void)|null run with the address as each link check starts */
    private ?\Closure $duringCheck = null;

    /** @var (\Closure(string): void)|null run with the address as each backlink search starts */
    private ?\Closure $duringBacklink = null;

    protected function setUp(): void
    {
        $this->file = (string) tempnam(sys_get_temp_dir(), 'lstr-alc-');
        $this->pdo  = $this->connect();
        foreach (self::tables() as $sql) {
            $this->pdo->quiet($sql);
        }
        $this->db = $this->database($this->pdo);

        $this->set(AutoLinkCheck::ENABLED_KEY, '1');
    }

    protected function tearDown(): void
    {
        LinkChecker::useTransferForTests(null, null);
        NetworkAddressGuard::useResolverForTests(null);

        unset($this->db, $this->pdo);
        gc_collect_cycles();
        if ($this->file !== '' && is_file($this->file)) {
            unlink($this->file);
        }
    }

    // -----------------------------------------------------------------------
    // Runs and slices
    // -----------------------------------------------------------------------

    public function testAShortListFinishesInOneCall(): void
    {
        $a = $this->addAffiliate('https://a.test/');
        $b = $this->addAffiliate('https://b.test/');
        $j = $this->addJoined('https://j.test/');

        $reply = $this->runner()->run();

        self::assertTrue($reply['finished']);
        self::assertSame(2, $reply['affiliates_checked']);
        self::assertSame(1, $reply['joined_checked']);
        self::assertSame(['https://a.test/', 'https://b.test/', 'https://j.test/'], $this->checked);
        self::assertSame('found', $this->affiliate($a)['reciprocal_status']);
        self::assertSame('ok', $this->affiliate($b)['link_status']);
        self::assertSame('ok', $this->joined($j)['link_status']);

        self::assertSame(date('Y-m-d H:i:s', self::START), $this->setting(AutoLinkCheck::LAST_RUN_KEY));
        self::assertSame(['Auto-check completed: 2 affiliates, 1 joined listings checked'], $this->activityLines());
        self::assertFalse($this->state()->isRunning());
    }

    public function testALongListStopsAtTheSliceAndTheNextCallCarriesOnStraightAway(): void
    {
        $ids = [];
        foreach (['1', '2', '3', '4', '5'] as $n) {
            $ids[] = $this->addAffiliate("https://{$n}.test/");
        }
        // 50 seconds a record: records start at 0, 50 and 100; at 150 the slice is over.
        $this->linkSeconds     = 25.0;
        $this->backlinkSeconds = 25.0;

        $first = $this->runner()->run();

        self::assertFalse($first['finished']);
        self::assertSame(3, $first['affiliates_checked']);
        $state = $this->state();
        self::assertTrue($state->isRunning());
        self::assertSame($ids[2], $state->lastId);
        self::assertSame(0, $state->heldUntil, 'a call that stops normally lets go');

        // The same second: not turned away, it carries on from the fourth.
        $this->checked = [];
        $second = $this->runner()->run();

        self::assertTrue($second['finished']);
        self::assertSame(['https://4.test/', 'https://5.test/'], $this->checked);
        self::assertSame(['Auto-check completed: 5 affiliates, 0 joined listings checked'], $this->activityLines());
    }

    public function testTheSliceOnlyLimitsStartingRecordsNotFinishingThem(): void
    {
        $this->addAffiliate('https://slow.test/');
        $this->addAffiliate('https://next.test/');
        $this->clock           = 0.0;
        $this->linkSeconds     = 10.0;
        $this->backlinkSeconds = 115.0; // well past the slice once it ends

        $reply = $this->runner()->run();

        self::assertSame(1, $reply['affiliates_checked'], 'the record under way finished');
        self::assertSame(['https://slow.test/'], $this->checked, 'no new record started after 120 seconds');
    }

    public function testEachAffiliateGetsSixtySecondsFromTheStartOfItsCheck(): void
    {
        $this->addAffiliate('https://a.test/');
        $this->addAffiliate('https://b.test/');
        $this->linkSeconds     = 2.0;
        $this->backlinkSeconds = 3.0;

        $this->runner()->run();

        // The first starts at 0, the second at 5 (2 + 3).
        self::assertSame([60.0, 65.0], $this->deadlines);
    }

    public function testADeadLinkGetsNoBacklinkSearchAndJoinedListingsNeverDo(): void
    {
        $dead = $this->addAffiliate('https://dead.test/');
        $this->addJoined('https://j.test/');
        $this->linkAnswers['https://dead.test/'] = ['status' => 'dead', 'redirect_url' => null];

        $this->runner()->run();

        self::assertSame([], $this->deadlines);
        self::assertSame('dead', $this->affiliate($dead)['link_status']);
        self::assertSame('unchecked', $this->affiliate($dead)['reciprocal_status']);
    }

    public function testPendingAffiliatesAreLeftOut(): void
    {
        $this->addAffiliate('https://pending.test/', pending: true);
        $this->addAffiliate('https://approved.test/');

        $this->runner()->run();

        self::assertSame(['https://approved.test/'], $this->checked);
    }

    public function testAnAffiliateAddedOnceTheRunIsOnJoinedListingsWaitsForTheNextRun(): void
    {
        $this->addAffiliate('https://a.test/');
        $this->addJoined('https://j.test/');
        $this->duringCheck = function (string $url): void {
            if ($url === 'https://j.test/') {
                $this->duringCheck = null;
                $this->addAffiliate('https://late.test/');
            }
        };

        $this->runner()->run();
        self::assertSame(['https://a.test/', 'https://j.test/'], $this->checked);

        $this->checked = [];
        $this->runner()->run(force: true);
        self::assertContains('https://late.test/', $this->checked);
    }

    public function testOutOfTimeSavesTheLinkButKeepsTheOldBacklinkResultAndItsDate(): void
    {
        $id = $this->addAffiliate('https://slow.test/', reciprocal: 'found', reciprocalAt: '2026-01-01 00:00:00');
        $this->backlinkAnswers['https://slow.test/'] = LinkChecker::OUT_OF_TIME;

        $this->runner()->run();

        $row = $this->affiliate($id);
        self::assertSame('ok', $row['link_status']);
        self::assertNotNull($row['link_checked_at']);
        self::assertSame('found', $row['reciprocal_status']);
        self::assertSame('2026-01-01 00:00:00', $row['reciprocal_checked_at']);
    }

    // -----------------------------------------------------------------------
    // Starting, the 30 days, force and the switch
    // -----------------------------------------------------------------------

    public function testNotDueYetSaysWhenTheNextRunIs(): void
    {
        $this->set(AutoLinkCheck::LAST_RUN_KEY, date('Y-m-d H:i:s', self::START - 86400));
        $this->addAffiliate('https://a.test/');

        $reply = $this->runner()->run();

        self::assertSame(
            ['skipped' => true, 'reason' => 'Not due yet', 'next_run' => date('Y-m-d H:i:s', self::START - 86400 + AutoLinkCheck::RUN_EVERY)],
            $reply,
        );
        self::assertSame([], $this->checked);
    }

    public function testDueAgainThirtyDaysAfterTheLastRunFinished(): void
    {
        $this->set(AutoLinkCheck::LAST_RUN_KEY, date('Y-m-d H:i:s', self::START - AutoLinkCheck::RUN_EVERY));
        $this->addAffiliate('https://a.test/');

        self::assertTrue($this->runner()->run()['finished']);
    }

    public function testForceStartsANewRunEvenWhenNotDue(): void
    {
        $this->set(AutoLinkCheck::LAST_RUN_KEY, date('Y-m-d H:i:s', self::START - 60));
        $this->addAffiliate('https://a.test/');

        self::assertTrue($this->runner()->run(force: true)['finished']);
        self::assertSame(['https://a.test/'], $this->checked);
    }

    public function testForceCarriesOnARunPartWayRatherThanRestartingIt(): void
    {
        foreach (['1', '2', '3', '4', '5'] as $n) {
            $this->addAffiliate("https://{$n}.test/");
        }
        $this->linkSeconds     = 25.0;
        $this->backlinkSeconds = 25.0;
        $this->runner()->run();

        $this->checked = [];
        $this->runner()->run(force: true);

        self::assertSame(['https://4.test/', 'https://5.test/'], $this->checked);
    }

    public function testSwitchedOffCallsAreSkippedAndThePlaceIsKept(): void
    {
        foreach (['1', '2', '3', '4', '5'] as $n) {
            $this->addAffiliate("https://{$n}.test/");
        }
        $this->linkSeconds     = 25.0;
        $this->backlinkSeconds = 25.0;
        $this->runner()->run();
        $saved = $this->setting(AutoLinkCheck::STATE_KEY);

        $this->set(AutoLinkCheck::ENABLED_KEY, '0');
        $this->checked = [];
        self::assertSame(['skipped' => true, 'reason' => 'Auto-check is disabled'], $this->runner()->run());
        self::assertSame($saved, $this->setting(AutoLinkCheck::STATE_KEY));
        self::assertSame([], $this->checked);

        $this->set(AutoLinkCheck::ENABLED_KEY, '1');
        $this->runner()->run();
        self::assertSame(['https://4.test/', 'https://5.test/'], $this->checked);
    }

    public function testNoSwitchSavedMeansOff(): void
    {
        $this->remove(AutoLinkCheck::ENABLED_KEY);
        $this->addAffiliate('https://a.test/');

        self::assertSame(['skipped' => true, 'reason' => 'Auto-check is disabled'], $this->runner()->run());
    }

    // -----------------------------------------------------------------------
    // One call at a time
    // -----------------------------------------------------------------------

    public function testASecondCallWhileTheRunIsHeldIsTurnedAway(): void
    {
        $this->addAffiliate('https://a.test/');
        $this->addAffiliate('https://b.test/');
        $second = null;
        $this->duringBacklink = function () use (&$second): void {
            $this->duringBacklink = null;
            $second = $this->runner()->run();
        };

        $first = $this->runner()->run();

        self::assertSame(['skipped' => true, 'reason' => 'Another check is still running'], $second);
        self::assertTrue($first['finished']);
        self::assertSame(2, $first['affiliates_checked']);
    }

    public function testACutOffCallsHoldIsTakenOverOnlyAfterFifteenMinutes(): void
    {
        $this->addAffiliate('https://a.test/');
        $this->addAffiliate('https://b.test/');
        $this->runAndCutOffDuring('https://b.test/');

        $this->now = self::START + 600;
        self::assertSame(['skipped' => true, 'reason' => 'Another check is still running'], $this->runner()->run());

        $this->now     = self::START + AutoLinkCheck::HOLD_SECONDS + 1;
        $this->checked = [];
        $reply = $this->runner()->run();

        self::assertTrue($reply['finished']);
        self::assertSame(['https://b.test/'], $this->checked, 'it tries the record it was cut off on again');
    }

    public function testAStaleCallCannotChangeResultsAfterAnotherTookOver(): void
    {
        $id = $this->addAffiliate('https://a.test/');
        $this->addAffiliate('https://b.test/');
        $this->backlinkAnswers['https://a.test/'] = 'missing';

        // A stalls in a's backlink search for 16 minutes. B takes over, finds the
        // backlink on a, and finishes the run. Then A wakes up with "missing".
        $second = null;
        $this->duringBacklink = function (string $url) use (&$second): void {
            if ($url !== 'https://a.test/') {
                return;
            }
            $this->duringBacklink = null;
            $this->now += AutoLinkCheck::HOLD_SECONDS + 60;
            $this->backlinkAnswers['https://a.test/'] = 'found';
            $second = $this->runner()->run();
            $this->backlinkAnswers['https://a.test/'] = 'missing';
        };

        $first = $this->runner()->run();

        self::assertIsArray($second);
        self::assertTrue($second['finished']);
        self::assertTrue($first['taken_over'] ?? false);
        self::assertSame(0, $first['affiliates_checked']);
        self::assertSame('found', $this->affiliate($id)['reciprocal_status'], 'the stale "missing" never landed');
        self::assertSame(['Auto-check completed: 2 affiliates, 0 joined listings checked'], $this->activityLines());
        self::assertFalse($this->state()->isRunning());
    }

    public function testACallWhoseSayWhichRecordClaimLosesStopsBeforeFetching(): void
    {
        $this->addAffiliate('https://a.test/');
        // The second claim of the call is "say which record". Just before it, another
        // call takes over and saves a state of its own.
        $claims = 0;
        $this->pdo->beforeStatement = function (string $sql) use (&$claims): void {
            if (str_starts_with($sql, 'UPDATE lstr_site_settings SET setting_value = :value WHERE setting_key = :key AND setting_value = :seen')
                && ++$claims === 1
            ) {
                $this->pdo->quiet("UPDATE lstr_site_settings SET setting_value = 'running 99 0 affiliates 0 - 0 0 0 0 0 0' WHERE setting_key = 'auto_link_check_run'");
            }
        };

        $reply = $this->runner()->run();

        self::assertTrue($reply['taken_over'] ?? false);
        self::assertSame([], $this->checked, 'nothing was fetched');
    }

    // -----------------------------------------------------------------------
    // Caught errors
    // -----------------------------------------------------------------------

    public function testAResultSaveThatFailsRollsThePlaceBackAndLetsGo(): void
    {
        $id = $this->addAffiliate('https://a.test/');
        $this->pdo->failOn    = '/^\s*UPDATE lstr_affiliates/';
        $this->pdo->failTimes = 1;

        $reply = $this->runner()->run();

        self::assertNotSame([], $reply['errors']);
        self::assertFalse($reply['finished']);
        self::assertSame('unchecked', $this->affiliate($id)['link_status']);
        $state = $this->state();
        self::assertTrue($state->isRunning());
        self::assertSame(0, $state->lastId, 'the place rolled back with the results');
        self::assertSame(0, $state->heldUntil, 'free at once');
        self::assertFalse($state->inFlight);
        self::assertSame(0, $state->cuts);
    }

    public function testTwoCaughtSaveFailuresInARowNeverSkipTheRecord(): void
    {
        $id = $this->addAffiliate('https://a.test/');
        $this->pdo->failOn    = '/^\s*UPDATE lstr_affiliates/';
        $this->pdo->failTimes = 2;

        $this->runner()->run();
        self::assertSame(0, $this->state()->cuts);
        $second = $this->runner()->run();
        self::assertArrayNotHasKey('skipped', $second, 'the same second, not turned away');
        self::assertSame(0, $this->state()->cuts);
        $third = $this->runner()->run();

        self::assertTrue($third['finished']);
        self::assertSame([], $third['skipped_records']);
        self::assertSame('found', $this->affiliate($id)['reciprocal_status']);
        self::assertSame([], $this->errorLines());
    }

    public function testACleanupAfterAnotherCallTookOverChangesNothing(): void
    {
        $this->addAffiliate('https://a.test/');
        $this->pdo->failOn    = '/^\s*UPDATE lstr_affiliates/';
        $this->pdo->failTimes = 1;
        // Once the save has failed, and just before the clean-up's claim, another
        // call takes over.
        $failed = false;
        $other  = 'running 99 ' . (self::START + 900) . ' affiliates 0 affiliates 1 1 0 0 0 0';
        $this->pdo->beforeStatement = function (string $sql) use (&$failed, $other): void {
            if (str_starts_with(ltrim($sql), 'UPDATE lstr_affiliates')) {
                $failed = true;
            } elseif ($failed && str_starts_with($sql, 'UPDATE lstr_site_settings SET setting_value = :value')) {
                $failed = false;
                $this->pdo->quiet("UPDATE lstr_site_settings SET setting_value = '{$other}' WHERE setting_key = 'auto_link_check_run'");
            }
        };

        $this->runner()->run();

        self::assertSame($other, $this->setting(AutoLinkCheck::STATE_KEY));
    }

    // -----------------------------------------------------------------------
    // Finishing
    // -----------------------------------------------------------------------

    public function testACallArrivingWhileTheRunFinishesNeverStartsANewOne(): void
    {
        $this->addAffiliate('https://a.test/');
        // A second connection, as a second call has, asks just before the
        // Activity Log line, inside the finishing transaction.
        $second     = null;
        $connection = $this->database($this->connect());
        $this->pdo->beforeStatement = function (string $sql) use (&$second, $connection): void {
            if (str_starts_with($sql, 'INSERT INTO lstr_activity_log')) {
                $this->pdo->beforeStatement = null;
                $second = $this->runner($connection)->run();
            }
        };

        $first = $this->runner()->run();

        self::assertTrue($first['finished']);
        self::assertSame(['skipped' => true, 'reason' => 'Another check is still running'], $second);
        self::assertSame(['https://a.test/'], $this->checked, 'the second call checked nothing');

        $third = $this->runner()->run();
        self::assertSame('Not due yet', $third['reason'] ?? null);
        self::assertCount(1, $this->activityLines());
    }

    public function testACallThatLosesTheFinishingClaimRecordsNothing(): void
    {
        $this->addAffiliate('https://a.test/');
        // Claims in this call: the record's "say which", its save, then the finish.
        // Just before the finish, another call takes over and saves its own state,
        // on its own connection (the finishing transaction has begun, so a write on
        // this one would be rolled back with it).
        $claims     = 0;
        $other      = 'running 99 ' . (self::START + 900) . ' affiliates 1 - 0 0 0 1 0 ' . self::START;
        $connection = $this->connect();
        $this->pdo->beforeStatement = function (string $sql) use (&$claims, $other, $connection): void {
            if (str_starts_with($sql, 'UPDATE lstr_site_settings SET setting_value = :value WHERE setting_key = :key AND setting_value = :seen')
                && ++$claims === 3
            ) {
                $connection->quiet("UPDATE lstr_site_settings SET setting_value = '{$other}' WHERE setting_key = 'auto_link_check_run'");
            }
        };

        $reply = $this->runner()->run();

        self::assertFalse($reply['finished']);
        self::assertTrue($reply['taken_over'] ?? false);
        self::assertSame($other, $this->setting(AutoLinkCheck::STATE_KEY));
        self::assertFalse($this->setting(AutoLinkCheck::LAST_RUN_KEY), 'no date from the call that lost');
        self::assertSame([], $this->activityLines());
    }

    public function testAFailureWhileRecordingCompletionLeavesItRunningAndTheNextCallFinishes(): void
    {
        $this->addAffiliate('https://a.test/');
        $this->pdo->failOn    = '/^\s*INSERT INTO lstr_activity_log/';
        $this->pdo->failTimes = 1;

        $first = $this->runner()->run();

        self::assertFalse($first['finished']);
        self::assertNotSame([], $first['errors']);
        self::assertTrue($this->state()->isRunning(), 'the claim to idle rolled back');
        self::assertSame(0, $this->state()->heldUntil);
        self::assertFalse($this->setting(AutoLinkCheck::LAST_RUN_KEY), 'no date without the rest');
        self::assertSame([], $this->activityLines());

        $this->checked = [];
        $second = $this->runner()->run();

        self::assertTrue($second['finished']);
        self::assertSame([], $this->checked, 'nothing was left to check, so it only finished');
        self::assertSame(date('Y-m-d H:i:s', self::START), $this->setting(AutoLinkCheck::LAST_RUN_KEY));
        self::assertSame(['Auto-check completed: 1 affiliates, 0 joined listings checked'], $this->activityLines());
    }

    // -----------------------------------------------------------------------
    // Cut off twice
    // -----------------------------------------------------------------------

    public function testARecordTwoCallsWereCutOffOnIsSkippedAndLogged(): void
    {
        $this->addAffiliate('https://a.test/');
        $stuck = $this->addAffiliate('https://stuck.test/');
        $this->addAffiliate('https://c.test/');

        $this->runAndCutOffDuring('https://stuck.test/');
        $this->afterTheHold();
        $this->runAndCutOffDuring('https://stuck.test/');
        $this->afterTheHold();

        $this->checked = [];
        $reply = $this->runner()->run();

        self::assertTrue($reply['finished']);
        self::assertSame(['affiliate #' . $stuck], $reply['skipped_records']);
        self::assertSame(['https://c.test/'], $this->checked);
        self::assertSame(['Auto link check skipped affiliate #' . $stuck . ': two checks were cut off on it.'], $this->errorLines());
        self::assertSame('unchecked', $this->affiliate($stuck)['link_status'], 'no result for a skipped record');
    }

    public function testARunThatWasLetGoNeverAddsACut(): void
    {
        // Held until 0 means the last call let go, so even a record still marked
        // in flight wasn't cut off: taking over adds nothing to its one cut.
        $stuck = $this->addAffiliate('https://stuck.test/');
        $this->set(AutoLinkCheck::STATE_KEY, "running 5 0 affiliates 0 affiliates {$stuck} 1 1 0 0 " . self::START);

        $reply = $this->runner()->run();

        self::assertSame([], $reply['skipped_records']);
        self::assertSame(['https://stuck.test/'], $this->checked);
    }

    public function testOneCutOffIsNotEnoughToSkip(): void
    {
        $this->addAffiliate('https://stuck.test/');
        $this->runAndCutOffDuring('https://stuck.test/');
        $this->afterTheHold();

        $this->checked = [];
        $reply = $this->runner()->run();

        self::assertSame([], $reply['skipped_records']);
        self::assertSame(['https://stuck.test/'], $this->checked);
    }

    public function testACutThenACaughtFailureThenAnotherCutStillAddsUpToTwo(): void
    {
        $stuck = $this->addAffiliate('https://stuck.test/');

        $this->runAndCutOffDuring('https://stuck.test/');
        $this->afterTheHold();

        // Taken over (one cut), then the save fails and is caught: the cut stays.
        $this->pdo->failOn    = '/^\s*UPDATE lstr_affiliates/';
        $this->pdo->failTimes = 1;
        $this->runner()->run();
        self::assertSame(1, $this->state()->cuts);
        self::assertSame(0, $this->state()->heldUntil);

        $this->runAndCutOffDuring('https://stuck.test/');
        $this->afterTheHold();

        $reply = $this->runner()->run();
        self::assertSame(['affiliate #' . $stuck], $reply['skipped_records']);
    }

    public function testACutOffRecordDeletedBeforeTheNextCallCountsNothingAgainstTheNextOne(): void
    {
        $this->addAffiliate('https://a.test/');
        $stuck = $this->addAffiliate('https://stuck.test/');
        $this->addAffiliate('https://c.test/');

        $this->runAndCutOffDuring('https://stuck.test/');
        $this->afterTheHold();
        $this->runAndCutOffDuring('https://stuck.test/');
        $this->pdo->quiet('DELETE FROM lstr_affiliates WHERE id = ' . $stuck);
        $this->afterTheHold();

        $this->checked = [];
        $reply = $this->runner()->run();

        self::assertSame([], $reply['skipped_records']);
        self::assertSame(['https://c.test/'], $this->checked);
        self::assertSame([], $this->errorLines());
    }

    public function testACutOffAffiliateThatWentPendingCountsNothingAgainstTheNextOne(): void
    {
        $stuck = $this->addAffiliate('https://stuck.test/');
        $this->addAffiliate('https://c.test/');

        $this->runAndCutOffDuring('https://stuck.test/');
        $this->afterTheHold();
        $this->runAndCutOffDuring('https://stuck.test/');
        $this->pdo->quiet('UPDATE lstr_affiliates SET pending = 1 WHERE id = ' . $stuck);
        $this->afterTheHold();

        $this->checked = [];
        $reply = $this->runner()->run();

        self::assertSame([], $reply['skipped_records']);
        self::assertSame(['https://c.test/'], $this->checked);
    }

    public function testAnAffiliateAndAJoinedListingWithTheSameIdDoNotShareCuts(): void
    {
        $this->pdo->quiet("INSERT INTO lstr_affiliates (id, name, url) VALUES (5, 'Five', 'https://stuck.test/')");
        $this->pdo->quiet("INSERT INTO lstr_joined (id, name, url) VALUES (5, 'Joined five', 'https://j5.test/')");

        $this->runAndCutOffDuring('https://stuck.test/');
        $this->afterTheHold();
        $this->runAndCutOffDuring('https://stuck.test/');
        $this->pdo->quiet('DELETE FROM lstr_affiliates WHERE id = 5');
        $this->afterTheHold();

        $this->checked = [];
        $reply = $this->runner()->run();

        self::assertSame([], $reply['skipped_records']);
        self::assertSame(['https://j5.test/'], $this->checked);
        self::assertTrue($reply['finished']);
    }

    public function testAFailedErrorLogInsertRollsTheSkipBackSoItsNeverSkippedSilently(): void
    {
        $stuck = $this->addAffiliate('https://stuck.test/');
        $this->runAndCutOffDuring('https://stuck.test/');
        $this->afterTheHold();
        $this->runAndCutOffDuring('https://stuck.test/');
        $this->afterTheHold();

        $this->pdo->failOn    = '/^\s*INSERT INTO `lstr_error_log`/';
        $this->pdo->failTimes = 1;
        $first = $this->runner()->run();

        self::assertNotSame([], $first['errors']);
        self::assertSame([], $first['skipped_records']);
        $state = $this->state();
        self::assertSame(0, $state->lastId, 'still before the stuck record');
        self::assertSame(2, $state->cuts, 'its cuts are kept');
        self::assertSame(0, $state->heldUntil);

        $second = $this->runner()->run();
        self::assertSame(['affiliate #' . $stuck], $second['skipped_records']);
        self::assertCount(1, $this->errorLines());
    }

    // -----------------------------------------------------------------------
    // The real checks
    // -----------------------------------------------------------------------

    /**
     * With LinkChecker's own checks (and only its DNS lookup and transfer faked):
     * an affiliate whose backlink is on its /links/ page is found, which only the
     * deep search does, and a dead one gets no backlink search at all.
     */
    public function testWithTheRealChecksAffiliatesGetTheDeepSearch(): void
    {
        $deep = $this->addAffiliate('https://fan.test/');
        $dead = $this->addAffiliate('https://down.test/');
        $this->addJoined('https://joined.test/');

        $fetched = [];
        $pages   = [
            'https://fan.test/'       => '<p>Hello</p>',
            'https://fan.test/links/' => '<a href="https://owner.test/">Owner</a>',
            'https://joined.test/'    => '<p>Joined</p>',
        ];
        NetworkAddressGuard::useResolverForTests(static fn (string $host): array => ['93.184.215.14']);
        LinkChecker::useTransferForTests(
            function (string $url, array $ips, int $timeoutMs) use (&$fetched, $pages): array {
                $fetched[] = $url;
                $this->clock += 0.1;
                return isset($pages[$url]) ? [200, $pages[$url], null, false] : [$url === 'https://down.test/' ? 0 : 404, '', null, false];
            },
            fn (): float => $this->clock,
        );

        $runner = new AutoLinkCheck($this->db, self::OWNER, now: fn (): int => $this->now, clock: fn (): float => $this->clock);
        $reply  = $runner->run();

        self::assertTrue($reply['finished']);
        self::assertSame('found', $this->affiliate($deep)['reciprocal_status']);
        self::assertSame('dead', $this->affiliate($dead)['link_status']);
        self::assertSame('unchecked', $this->affiliate($dead)['reciprocal_status']);
        self::assertSame(1, count(array_filter($fetched, static fn (string $u): bool => $u === 'https://down.test/')), 'only the link check');
        self::assertSame('https://joined.test/', end($fetched), 'joined listings come last');
    }

    // -----------------------------------------------------------------------
    // The reply and the state line
    // -----------------------------------------------------------------------

    public function testTheReplySaysWhatThisCallDid(): void
    {
        $this->addAffiliate('https://a.test/');

        $reply = $this->runner()->run();

        self::assertSame(
            ['ok', 'finished', 'affiliates_checked', 'joined_checked', 'skipped_records', 'errors', 'checked_at'],
            array_keys($reply),
        );
        self::assertSame(date('Y-m-d H:i:s', self::START), $reply['checked_at']);
    }

    public function testAStateLineThatCannotBeReadCountsAsIdle(): void
    {
        $this->set(AutoLinkCheck::STATE_KEY, 'something else');
        $this->addAffiliate('https://a.test/');

        self::assertTrue($this->runner()->run()['finished']);
        self::assertSame(AutoLinkCheckState::IDLE, $this->state()->state);
    }

    public function testTheStateLineRoundTrips(): void
    {
        $line = 'running 7 1800000900 joined 12 joined 13 1 1 40 2 1800000000';

        self::assertSame($line, AutoLinkCheckState::parse($line)->toString());
        self::assertSame(AutoLinkCheckState::IDLE, AutoLinkCheckState::parse(null)->state);
    }

    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

    private function runner(?Database $db = null): AutoLinkCheck
    {
        return new AutoLinkCheck(
            $db ?? $this->db,
            self::OWNER,
            checkLink: function (string $url): array {
                $this->checked[] = $url;
                if ($this->duringCheck !== null) {
                    ($this->duringCheck)($url);
                }
                $this->clock += $this->linkSeconds;
                return $this->linkAnswers[$url] ?? ['status' => 'ok', 'redirect_url' => null];
            },
            checkBacklink: function (string $url, string $owner, float $deadline): string {
                $this->deadlines[] = $deadline;
                if ($this->duringBacklink !== null) {
                    ($this->duringBacklink)($url);
                }
                $this->clock += $this->backlinkSeconds;
                return $this->backlinkAnswers[$url] ?? 'found';
            },
            now: fn (): int => $this->now,
            clock: fn (): float => $this->clock,
        );
    }

    /**
     * One call that's cut off as it starts checking $url, the way the host
     * stopping PHP would leave it: the state is put back to exactly what the call
     * had saved at that moment, undoing the clean-up it would never have reached.
     */
    private function runAndCutOffDuring(string $url): void
    {
        $leftBehind = null;
        $this->duringCheck = function (string $checking) use ($url, &$leftBehind): void {
            if ($checking === $url) {
                $this->duringCheck = null;
                $leftBehind = $this->setting(AutoLinkCheck::STATE_KEY);
                throw new RuntimeException('cut off');
            }
        };

        $this->runner()->run();

        self::assertIsString($leftBehind, "the call reached {$url}");
        $this->set(AutoLinkCheck::STATE_KEY, $leftBehind);
        $this->duringCheck = null;
    }

    /** Moves the clock past a cut-off call's hold. */
    private function afterTheHold(): void
    {
        $this->now += AutoLinkCheck::HOLD_SECONDS + 1;
    }

    private function connect(): TracingPdo
    {
        $pdo = new TracingPdo('sqlite:' . $this->file);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $pdo->setAttribute(PDO::ATTR_TIMEOUT, 5);
        $pdo->upsertKey = 'setting_key';

        // No waiting on the disk: a test never needs to survive a crash. A second
        // connection still only ever sees what's been committed.
        $pdo->quiet('PRAGMA synchronous = OFF');
        $pdo->quiet('PRAGMA journal_mode = MEMORY');

        return $pdo;
    }

    private function database(PDO $pdo): Database
    {
        $cfgPath = (string) tempnam(sys_get_temp_dir(), 'lstr-alc-cfg-');
        file_put_contents($cfgPath, '<?php return [];');
        $db = new Database(new Config($cfgPath));
        unlink($cfgPath);
        (new ReflectionProperty(Database::class, 'pdo'))->setValue($db, $pdo);

        return $db;
    }

    private function addAffiliate(string $url, bool $pending = false, string $reciprocal = 'unchecked', ?string $reciprocalAt = null): int
    {
        $stmt = $this->pdo->prepare('INSERT INTO lstr_affiliates (name, url, pending, reciprocal_status, reciprocal_checked_at) VALUES (?, ?, ?, ?, ?)');
        $stmt->execute([$url, $url, $pending ? 1 : 0, $reciprocal, $reciprocalAt]);

        return (int) $this->pdo->lastInsertId();
    }

    private function addJoined(string $url): int
    {
        $this->pdo->prepare('INSERT INTO lstr_joined (name, url) VALUES (?, ?)')->execute([$url, $url]);

        return (int) $this->pdo->lastInsertId();
    }

    /** @return array<string, mixed> */
    private function affiliate(int $id): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM lstr_affiliates WHERE id = ?');
        $stmt->execute([$id]);

        return (array) $stmt->fetch();
    }

    /** @return array<string, mixed> */
    private function joined(int $id): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM lstr_joined WHERE id = ?');
        $stmt->execute([$id]);

        return (array) $stmt->fetch();
    }

    private function state(): AutoLinkCheckState
    {
        $value = $this->setting(AutoLinkCheck::STATE_KEY);

        return AutoLinkCheckState::parse($value === false ? null : $value);
    }

    /** The value, or false when there's no row. */
    private function setting(string $key): string|false
    {
        $stmt = $this->pdo->prepare('SELECT setting_value FROM lstr_site_settings WHERE setting_key = ?');
        $stmt->execute([$key]);
        $value = $stmt->fetchColumn();

        return $value === false ? false : (string) $value;
    }

    private function set(string $key, string $value): void
    {
        $this->remove($key);
        $this->pdo->prepare('INSERT INTO lstr_site_settings (setting_key, setting_value) VALUES (?, ?)')->execute([$key, $value]);
    }

    private function remove(string $key): void
    {
        $this->pdo->prepare('DELETE FROM lstr_site_settings WHERE setting_key = ?')->execute([$key]);
    }

    /** @return list<string> */
    private function activityLines(): array
    {
        return array_map('strval', $this->pdo->query('SELECT description FROM lstr_activity_log ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));
    }

    /** @return list<string> */
    private function errorLines(): array
    {
        return array_map('strval', $this->pdo->query('SELECT message FROM lstr_error_log ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));
    }

    /** @return list<string> */
    private static function tables(): array
    {
        return [
            'CREATE TABLE lstr_site_settings (setting_key TEXT PRIMARY KEY, setting_value TEXT NULL)',
            "CREATE TABLE lstr_affiliates (
                id INTEGER PRIMARY KEY AUTOINCREMENT, fanlisting_id INTEGER NULL,
                name TEXT NOT NULL DEFAULT '', url TEXT NOT NULL DEFAULT '', email TEXT NULL, image TEXT NULL,
                sort_order INTEGER NOT NULL DEFAULT 1, active INTEGER NOT NULL DEFAULT 1,
                status TEXT NOT NULL DEFAULT 'approved',
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                link_status TEXT NOT NULL DEFAULT 'unchecked', link_checked_at TEXT NULL, link_redirect_url TEXT NULL,
                reciprocal_status TEXT NOT NULL DEFAULT 'unchecked', reciprocal_checked_at TEXT NULL,
                pending INTEGER NOT NULL DEFAULT 0, application_message TEXT NULL
            )",
            "CREATE TABLE lstr_joined (
                id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL DEFAULT '', url TEXT NOT NULL DEFAULT '',
                image TEXT NULL, category TEXT NOT NULL DEFAULT '', categories_json TEXT NULL, date_joined TEXT NULL,
                active INTEGER NOT NULL DEFAULT 1, status TEXT NOT NULL DEFAULT 'approved',
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                link_status TEXT NOT NULL DEFAULT 'unchecked', link_checked_at TEXT NULL, link_redirect_url TEXT NULL,
                listed_status TEXT NOT NULL DEFAULT 'unchecked', listed_checked_at TEXT NULL, listed_members_url TEXT NULL,
                description TEXT NULL, comments TEXT NULL
            )",
            'CREATE TABLE lstr_activity_log (
                id INTEGER PRIMARY KEY AUTOINCREMENT, admin_user_id INTEGER NULL, action TEXT NOT NULL,
                description TEXT NOT NULL, ip_address TEXT NULL, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            )',
            "CREATE TABLE lstr_error_log (
                id INTEGER PRIMARY KEY AUTOINCREMENT, level TEXT NOT NULL DEFAULT 'error',
                message TEXT NOT NULL, source TEXT NULL, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            )",
        ];
    }
}
