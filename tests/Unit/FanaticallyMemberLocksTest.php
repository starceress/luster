<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Import\FanaticallyImportSource;
use Luster\Import\ImportLocks;
use Luster\Import\ImportResult;
use Luster\Support\MemberAddressLock;
use Luster\Tests\Unit\Support\FanaticallyImportFixture;
use Luster\Tests\Unit\Support\TracingPdo;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * The Fanatically members step saves each member holding their address lock, the one
 * Join and Update take: a busy address costs that member only, a run lock lost after
 * any attempt stops the whole import, a failed read costs that member only, and
 * someone new gets Join's clean start (their free address cleared first).
 */
final class FanaticallyMemberLocksTest extends TestCase
{
    use FanaticallyImportFixture;

    private const SKIP      = ['import_listings' => '1', 'import_members' => '1', 'import_affiliates' => '1'];
    private const OVERWRITE = self::SKIP + ['conflict_strategy' => 'overwrite'];

    /** @return array<string, array{0: array<string,string>}> */
    public static function strategyProvider(): array
    {
        return ['Skip' => [self::SKIP], 'Overwrite' => [self::OVERWRITE]];
    }

    /** One listing with two members, and an affiliate for a step that runs after members. */
    private function source(): PDO
    {
        $src = $this->makeSource();
        $this->addSourceListing($src, 1, 'Moon FL', 'https://fans.test/moon');
        $this->addSourceMember($src, 1, 'first@example.com');
        $this->addSourceMember($src, 1, 'second@example.com');
        $src->exec("INSERT INTO affiliates (subject, url, listing_ids) VALUES ('Friend', 'https://friend.test', '[1]')");
        return $src;
    }

    private function target(): TracingPdo
    {
        $tgt = $this->makeTracingPdo();
        $this->makeOwnedTarget($tgt);
        return $tgt;
    }

    private function lockName(PDO $tgt, string $email): string
    {
        return (new MemberAddressLock($this->database($tgt), 'fixture'))->nameFor(1, $email);
    }

    private function memberTable(PDO $tgt): string
    {
        return (string) $tgt->query('SELECT dbtable FROM owned WHERE listingid = 1')->fetchColumn();
    }

    /** @return list<string> */
    private function members(PDO $tgt): array
    {
        return $tgt->query('SELECT email FROM `' . $this->memberTable($tgt) . '` ORDER BY email')->fetchAll(PDO::FETCH_COLUMN);
    }

    private function affiliates(PDO $tgt): int
    {
        return (int) $tgt->query('SELECT COUNT(*) FROM lstr_affiliates')->fetchColumn();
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
        $tgt->quiet("INSERT INTO lstr_fan_password_resets (fanlisting_id, email, token_hash, expires_at)
            VALUES (1, '{$email}', 'hash', '2999-01-01 00:00:00')");
        $tgt->quiet("INSERT INTO lstr_pending_updates (fanlisting_id, member_email, changes) VALUES (1, '{$email}', '{\"name\":\"Waiting\"}')");
        $tgt->quiet("INSERT INTO lstr_pending_updates (fanlisting_id, member_email, changes, review_state)
            VALUES (1, '{$email}', '{\"name\":\"Held\"}', 'address_moved')");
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
        $src = $this->source();
        $tgt = $this->target();
        $tgt->lockAnswers[$this->lockName($tgt, 'first@example.com')] = 0;

        $result = $this->runImport($src, $tgt, $this->options(self::SKIP));
        $row    = $this->resultRow($result, 'Members');

        self::assertSame(['second@example.com'], $this->members($tgt));
        self::assertSame([1, 0, 0, 1], [$row['created'], $row['updated'], $row['unchanged'], $row['not_imported']]);
        self::assertSame([['label' => 'first@example.com', 'reason' => ImportLocks::MEMBER_ADDRESS_BUSY]], $row['skipped_items']);
        self::assertNull(self::stoppedWith($result));
        self::assertSame(1, $this->affiliates($tgt), 'the steps after it still ran');

        // Once it's free, Skip adds them, once, and leaves the other one as they are.
        $tgt->lockAnswers = [];
        $again = $this->resultRow($this->runImport($src, $tgt, $this->options(self::SKIP)), 'Members');

        self::assertSame(['first@example.com', 'second@example.com'], $this->members($tgt));
        self::assertSame([1, 1], [$again['created'], $again['unchanged']]);
    }

    // ------------------------------------------------------------------
    // The run lock
    // ------------------------------------------------------------------

    public function testLosingTheRunLockOnABusyAttemptStopsTheWholeImport(): void
    {
        // Older MySQL lets go of the run lock as soon as it's asked for the address,
        // and then the address is busy: one address, and the failed attempt is the
        // one that dropped it.
        $src = $this->source();
        $tgt = $this->target();
        $tgt->oneLockAtATime = true;
        $tgt->lockAnswers[$this->lockName($tgt, 'first@example.com')] = 0;

        $result = $this->runImport($src, $tgt, $this->options(self::SKIP));

        self::assertSame(ImportLocks::RUN_LOCK_LOST_MEMBERS, self::stoppedWith($result));
        self::assertSame([], $this->members($tgt), 'nobody added, not even the next member');
        self::assertSame([], $this->resultRow($result, 'Members')['skipped_items'], "it isn't reported as a busy address");
        self::assertSame(0, $this->affiliates($tgt), 'no step after it ran');
        self::assertSame(1, $this->resultRow($result, 'Owned Listings')['imported'], 'what came before stays');
    }

    public function testLosingTheRunLockOnASuccessfulAttemptStopsBeforeTheMemberIsLookedAt(): void
    {
        $src = $this->source();
        $tgt = $this->target();
        $tgt->oneLockAtATime = true;

        $result = $this->runImport($src, $tgt, $this->options(self::SKIP));

        self::assertSame(ImportLocks::RUN_LOCK_LOST_MEMBERS, self::stoppedWith($result));
        self::assertSame([], $this->members($tgt));
        self::assertSame([], $tgt->statementsMatching('/WHERE email = \? LIMIT 1/'), 'the work never looked for the member');
        self::assertSame(0, $this->affiliates($tgt));
    }

    public function testARunLockThatCantBeCheckedStopsTheImport(): void
    {
        $src = $this->source();
        $tgt = $this->target();
        // The address lock checks its own lock first; the next check is the run lock's.
        $checks = 0;
        $tgt->failWhen = static function (string $sql) use (&$checks): bool {
            return str_contains($sql, 'IS_USED_LOCK(') && ++$checks === 2;
        };

        $result = $this->runImport($src, $tgt, $this->options(self::SKIP));
        $tgt->failWhen = null;

        self::assertSame(ImportLocks::RUN_LOCK_LOST_MEMBERS, self::stoppedWith($result));
        self::assertSame([], $this->members($tgt));
        self::assertSame(0, $this->affiliates($tgt));
    }

    // ------------------------------------------------------------------
    // Without the locks
    // ------------------------------------------------------------------

    public function testWithoutTheLocksNobodyIsAdded(): void
    {
        $src = $this->source();
        $tgt = $this->target();

        $result = (new FanaticallyImportSource())->run($src, $tgt, $this->options(self::SKIP));
        $row    = $this->resultRow($result, 'Members');

        self::assertSame([ImportLocks::MEMBERS_NEED_LOCKS], $row['errors']);
        self::assertSame([0, 0, 0, 0], [$row['created'], $row['updated'], $row['unchanged'], $row['not_imported']]);
        self::assertSame([], $this->members($tgt));
        self::assertNull(self::stoppedWith($result), 'only this step refuses');
        self::assertSame(1, $this->resultRow($result, 'Owned Listings')['imported']);
    }

    public function testLocksOnAnotherConnectionAreRefused(): void
    {
        $src     = $this->source();
        $tgt     = $this->target();
        $other   = $this->makeTracingPdo();
        $adapter = new FanaticallyImportSource();
        ['run' => $runLock, 'locks' => $locks] = self::importLocksOn($other);
        $adapter->useLocks($locks);

        $result = $runLock->run(fn(): ImportResult => $adapter->run($src, $tgt, $this->options(self::SKIP)));

        self::assertSame([ImportLocks::MEMBERS_NEED_LOCKS], $this->resultRow($result, 'Members')['errors']);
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
        $src = $this->source();
        $tgt = $this->target();
        $this->runImport($src, $tgt, $this->options(self::SKIP));
        $this->addSourceMember($src, 1, 'third@example.com');
        $this->leaveSomethingAt($tgt, 'first@example.com');
        $this->leaveSomethingAt($tgt, 'third@example.com');

        $row = $this->resultRow($this->runImport($src, $tgt, $this->options($options)), 'Members');

        self::assertSame(['first@example.com', 'second@example.com', 'third@example.com'], $this->members($tgt));
        self::assertSame(1, $row['created']);
        self::assertSame(self::NOTHING_LEFT, $this->leftAt($tgt, 'third@example.com'), 'cleared, except the held request');
        self::assertSame(self::ALL_LEFT, $this->leftAt($tgt, 'first@example.com'), 'someone already there keeps everything');
    }

    // ------------------------------------------------------------------
    // A read that fails
    // ------------------------------------------------------------------

    public function testAFailedLookCostsThatMemberOnly(): void
    {
        $src = $this->source();
        $tgt = $this->target();
        $this->leaveSomethingAt($tgt, 'first@example.com');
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

        $result = $this->runImport($src, $tgt, $this->options(self::SKIP));
        $tgt->failWhen = null;
        $row = $this->resultRow($result, 'Members');

        self::assertSame(['second@example.com'], $this->members($tgt));
        self::assertCount(1, $row['errors']);
        self::assertStringStartsWith("Member 'first@example.com': ", $row['errors'][0]);
        self::assertSame([1, 1], [$row['created'], $row['not_imported']]);
        self::assertSame(self::ALL_LEFT, $this->leftAt($tgt, 'first@example.com'), 'nothing cleared for them');
        self::assertNull(self::stoppedWith($result));
        self::assertSame(1, $this->affiliates($tgt));
    }
}
