<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Core\Config;
use Luster\Core\Database;
use Luster\Import\EnthusiastImportSource;
use Luster\Import\ImportLocks;
use Luster\Import\ImportResult;
use Luster\Support\MemberAddressLock;
use Luster\Tests\Unit\Support\EnthusiastImportFixture;
use Luster\Tests\Unit\Support\TracingPdo;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * The Enthusiast members step copies each member holding their address lock, the one
 * Join and Update take: a busy address costs that member only, a run lock lost after
 * any attempt stops the whole import, a failed read costs that member only, and
 * someone new gets Join's clean start (their free address cleared first).
 */
final class EnthusiastMemberLocksTest extends TestCase
{
    use EnthusiastImportFixture;

    /** Listing #9 here is the source's listing 1 (same address); Settings runs after Members. */
    private const LISTING   = 9;
    private const SKIP      = ['import_members' => '1', 'import_settings' => '1'];
    private const OVERWRITE = self::SKIP + ['conflict_strategy' => 'overwrite'];

    /** @return array<string, array{0: array<string,string>}> */
    public static function strategyProvider(): array
    {
        return ['Skip' => [self::SKIP], 'Overwrite' => [self::OVERWRITE]];
    }

    /** @return array{0: TracingPdo, 1: TracingPdo} A source listing with two fans, and the same listing here with none yet. */
    private function site(): array
    {
        $src = $this->sourceDb();
        $tgt = $this->targetDb();
        $this->addSourceListing($src, 1, 'moon', 'http://a.test/moon');
        $this->addFan($src, 'moon', ['email' => 'first@example.test', 'name' => 'First']);
        $this->addFan($src, 'moon', ['email' => 'second@example.test', 'name' => 'Second']);
        $this->addTargetListing($tgt, self::LISTING, 'moon', 'http://a.test/moon');
        return [$src, $tgt];
    }

    /** The address lock's name, as Join and the import page work it out (install id 'fixture'). */
    private function lockName(string $email): string
    {
        $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lstr_enth_locks_' . uniqid('', true) . '.php';
        file_put_contents($path, '<?php return [];');
        $config = new Config($path);
        unlink($path);

        return (new MemberAddressLock(new Database($config), 'fixture'))->nameFor(self::LISTING, $email);
    }

    /** @return list<string> */
    private function members(PDO $tgt): array
    {
        return $tgt->query('SELECT email FROM moon ORDER BY email')->fetchAll(PDO::FETCH_COLUMN);
    }

    /** The error on the "Import stopped" row, or null when the import didn't stop. */
    private static function stoppedWith(ImportResult $result): ?string
    {
        $rows = $result->rows;
        $last = end($rows);
        $stopped = $last !== false && $last['type'] === 'Import stopped';
        // The marker the import page saves as the run's outcome says the same.
        self::assertSame($stopped, $result->stop === \Luster\Import\ImportResult::STOPPED, 'the result is marked stopped');
        return $stopped ? (string) $last['errors'][0] : null;
    }

    /** What's left at an address: a reset link, a waiting request, a held one, a Collective Update link. */
    private function leaveSomethingAt(TracingPdo $tgt, string $email): void
    {
        $id = self::LISTING;
        $tgt->quiet("INSERT INTO lstr_fan_password_resets (fanlisting_id, email, token_hash, expires_at)
            VALUES ({$id}, '{$email}', 'hash', '2999-01-01 00:00:00')");
        $tgt->quiet("INSERT INTO lstr_pending_updates (fanlisting_id, member_email, changes) VALUES ({$id}, '{$email}', '{\"name\":\"Waiting\"}')");
        $tgt->quiet("INSERT INTO lstr_pending_updates (fanlisting_id, member_email, changes, review_state)
            VALUES ({$id}, '{$email}', '{\"name\":\"Held\"}', 'address_moved')");
        $tgt->quiet("INSERT INTO lstr_collective_update_tokens (token_hash, email, expires_at) VALUES ('hash', '{$email}', '2999-01-01 00:00:00')");
    }

    /** @return array{resets: int, waiting: int, held: int, tokens: int} */
    private function leftAt(PDO $tgt, string $email): array
    {
        $count = static function (string $sql) use ($tgt, $email): int {
            $st = $tgt->prepare($sql);
            $st->execute([$email]);
            return (int) $st->fetchColumn();
        };

        return [
            'resets'  => $count('SELECT COUNT(*) FROM lstr_fan_password_resets WHERE email = ?'),
            'waiting' => $count('SELECT COUNT(*) FROM lstr_pending_updates WHERE member_email = ? AND review_state IS NULL'),
            'held'    => $count('SELECT COUNT(*) FROM lstr_pending_updates WHERE member_email = ? AND review_state IS NOT NULL'),
            'tokens'  => $count('SELECT COUNT(*) FROM lstr_collective_update_tokens WHERE email = ?'),
        ];
    }

    private const ALL_LEFT     = ['resets' => 1, 'waiting' => 1, 'held' => 1, 'tokens' => 1];
    private const NOTHING_LEFT = ['resets' => 0, 'waiting' => 0, 'held' => 1, 'tokens' => 0];

    // ------------------------------------------------------------------
    // Busy addresses
    // ------------------------------------------------------------------

    public function testABusyAddressCostsThatMemberOnly(): void
    {
        [$src, $tgt] = $this->site();
        $tgt->lockAnswers[$this->lockName('first@example.test')] = 0;

        $result = $this->runImport($src, $tgt, self::SKIP);
        $row    = $this->row($result, 'Members');

        self::assertSame(['second@example.test'], $this->members($tgt));
        self::assertSame([1, 1], [$row['imported'], $row['skipped']]);
        self::assertSame([['label' => 'first@example.test', 'reason' => ImportLocks::MEMBER_ADDRESS_BUSY]], $row['skipped_items']);
        self::assertNull(self::stoppedWith($result));
        self::assertNotNull($this->row($result, 'Listing settings'), 'the steps after it still ran');

        // Once it's free, Skip adds them, once, and leaves the other one as they are.
        $tgt->lockAnswers = [];
        $again = $this->row($this->runImport($src, $tgt, self::SKIP), 'Members');

        self::assertSame(['first@example.test', 'second@example.test'], $this->members($tgt));
        self::assertSame([1, 1], [$again['imported'], $again['skipped']]);
        self::assertSame([['label' => 'second@example.test', 'reason' => 'Already exists']], $again['skipped_items']);
    }

    // ------------------------------------------------------------------
    // The run lock
    // ------------------------------------------------------------------

    public function testLosingTheRunLockOnABusyAttemptStopsTheWholeImport(): void
    {
        // Older MySQL lets go of the run lock as soon as it's asked for the address,
        // and then the address is busy: one address, and the failed attempt is the
        // one that dropped it.
        [$src, $tgt] = $this->site();
        $tgt->oneLockAtATime = true;
        $tgt->lockAnswers[$this->lockName('first@example.test')] = 0;

        $result = $this->runImport($src, $tgt, self::SKIP);

        self::assertSame(ImportLocks::RUN_LOCK_LOST_MEMBERS, self::stoppedWith($result));
        self::assertSame([], $this->members($tgt), 'nobody added, not even the next member');
        self::assertSame([], $this->row($result, 'Members')['skipped_items'], "it isn't reported as a busy address");
        self::assertNull($this->row($result, 'Listing settings'), 'no step after it ran');
    }

    public function testLosingTheRunLockOnASuccessfulAttemptStopsBeforeTheMemberIsLookedAt(): void
    {
        [$src, $tgt] = $this->site();
        $tgt->oneLockAtATime = true;

        $result = $this->runImport($src, $tgt, self::SKIP);

        self::assertSame(ImportLocks::RUN_LOCK_LOST_MEMBERS, self::stoppedWith($result));
        self::assertSame([], $this->members($tgt));
        self::assertSame([], $tgt->statementsMatching('/WHERE email = \? LIMIT 1/'), 'the work never looked for the member');
        self::assertNull($this->row($result, 'Listing settings'));
    }

    public function testARunLockThatCantBeCheckedStopsTheImport(): void
    {
        [$src, $tgt] = $this->site();
        // The address lock checks its own lock first; the next check is the run lock's.
        $checks = 0;
        $tgt->failWhen = static function (string $sql) use (&$checks): bool {
            return str_contains($sql, 'IS_USED_LOCK(') && ++$checks === 2;
        };

        $result = $this->runImport($src, $tgt, self::SKIP);
        $tgt->failWhen = null;

        self::assertSame(ImportLocks::RUN_LOCK_LOST_MEMBERS, self::stoppedWith($result));
        self::assertSame([], $this->members($tgt));
        self::assertNull($this->row($result, 'Listing settings'));
    }

    // ------------------------------------------------------------------
    // Without the locks
    // ------------------------------------------------------------------

    public function testWithoutTheLocksNobodyIsCopied(): void
    {
        [$src, $tgt] = $this->site();

        $result = (new EnthusiastImportSource())->run($src, $tgt, $this->importOptions(self::SKIP));
        $row    = $this->row($result, 'Members');

        self::assertSame([ImportLocks::MEMBERS_NEED_LOCKS], $row['errors']);
        self::assertSame([0, 0], [$row['imported'], $row['skipped']]);
        self::assertSame([], $this->members($tgt));
        self::assertNull(self::stoppedWith($result), 'only this step refuses');
        self::assertNotNull($this->row($result, 'Listing settings'));
    }

    public function testLocksOnAnotherConnectionAreRefused(): void
    {
        [$src, $tgt] = $this->site();
        $adapter = new EnthusiastImportSource();
        ['run' => $runLock, 'locks' => $locks] = self::importLocksOn(TracingPdo::memory());
        $adapter->useLocks($locks);

        $result = $runLock->run(fn(): ImportResult => $adapter->run($src, $tgt, $this->importOptions(self::SKIP)));

        self::assertSame([ImportLocks::MEMBERS_NEED_LOCKS], $this->row($result, 'Members')['errors']);
        self::assertSame([], $this->members($tgt));
    }

    // ------------------------------------------------------------------
    // Someone new gets Join's clean start
    // ------------------------------------------------------------------

    /**
     * @dataProvider strategyProvider
     * @param array<string,string> $options
     */
    public function testOnlySomeoneNewGetsTheirAddressCleared(array $options): void
    {
        [$src, $tgt] = $this->site();
        $this->runImport($src, $tgt, self::SKIP);
        $this->addFan($src, 'moon', ['email' => 'third@example.test', 'name' => 'Third']);
        $this->leaveSomethingAt($tgt, 'first@example.test');
        $this->leaveSomethingAt($tgt, 'third@example.test');

        $this->runImport($src, $tgt, $options);

        self::assertSame(['first@example.test', 'second@example.test', 'third@example.test'], $this->members($tgt));
        self::assertSame(self::NOTHING_LEFT, $this->leftAt($tgt, 'third@example.test'), 'cleared, except the held request');
        self::assertSame(self::ALL_LEFT, $this->leftAt($tgt, 'first@example.test'), 'someone already there keeps everything');
    }

    // ------------------------------------------------------------------
    // A read that fails
    // ------------------------------------------------------------------

    public function testAFailedLookCostsThatMemberOnly(): void
    {
        [$src, $tgt] = $this->site();
        $this->leaveSomethingAt($tgt, 'first@example.test');
        // The first "is this member here?" read fails once. A failed read never
        // counts as "not there".
        $failed = false;
        $tgt->failWhen = static function (string $sql) use (&$failed): bool {
            if (!$failed && str_contains($sql, 'WHERE email = ? LIMIT 1')) {
                $failed = true;
                return true;
            }
            return false;
        };

        $result = $this->runImport($src, $tgt, self::SKIP);
        $tgt->failWhen = null;
        $row = $this->row($result, 'Members');

        self::assertSame(['second@example.test'], $this->members($tgt));
        self::assertCount(1, $row['errors']);
        self::assertStringStartsWith('Member first@example.test in `moon`: ', $row['errors'][0]);
        self::assertSame(1, $row['imported']);
        self::assertSame(self::ALL_LEFT, $this->leftAt($tgt, 'first@example.test'), 'nothing cleared for them');
        self::assertNull(self::stoppedWith($result));
        self::assertNotNull($this->row($result, 'Listing settings'));
    }
}
