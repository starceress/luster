<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Core\Config;
use Luster\Core\Database;
use Luster\Import\ImportLocks;
use Luster\Repositories\FieldRepo;
use Luster\Support\MemberAddressBusy;
use Luster\Support\MemberAddressHandover;
use Luster\Support\MemberAddressLock;
use Luster\Support\MemberTableClaims;
use Luster\Tests\Unit\Support\TracingPdo;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException;

/**
 * The rule every import step that changes members follows (C11): the run lock is
 * checked after every address-lock attempt, got or not, and when it's gone the work
 * never runs. Against TracingPdo's scripted named locks, including the older-server
 * mode, where asking for a lock first lets go of the one held.
 */
final class ImportLocksTest extends TestCase
{
    private TracingPdo $pdo;
    private Database $db;
    private MemberTableClaims $runLock;
    private MemberAddressLock $addressLock;
    private ImportLocks $locks;

    protected function setUp(): void
    {
        $this->pdo = TracingPdo::memory();

        $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lstr_import_locks_' . uniqid('', true) . '.php';
        file_put_contents($path, '<?php return [];');
        $config = new Config($path);
        unlink($path);

        $this->db = new Database($config);
        $prop     = new ReflectionProperty(Database::class, 'pdo');
        $prop->setAccessible(true);
        $prop->setValue($this->db, $this->pdo);

        $this->runLock     = new MemberTableClaims($this->db, 'test');
        $this->addressLock = new MemberAddressLock($this->db, 'test');
        $this->locks       = new ImportLocks($this->db, $this->runLock, $this->addressLock, new MemberAddressHandover($this->db, $config), new FieldRepo($this->db, $config));
    }

    /**
     * forAddresses() for one address, inside the run lock as the import page holds it.
     *
     * @return array{0: string, 1: mixed, 2: bool} The outcome, what the work gave, whether it ran.
     */
    private function attempt(string $email = 'fan@example.com', ?callable $work = null): array
    {
        $ran = false;
        // A plain closure with &$ran all the way down: an arrow function would hand the
        // inner one a copy, and $ran here would stay false whatever happened.
        [$outcome, $value] = $this->runLock->run(function () use (&$ran, $email, $work): array {
            return $this->locks->forAddresses(
                [[1, $email]],
                static function () use (&$ran, $work): mixed {
                    $ran = true;
                    return $work !== null ? $work() : 'saved';
                },
            );
        });

        return [$outcome, $value, $ran];
    }

    private function addressName(string $email = 'fan@example.com'): string
    {
        return $this->addressLock->nameFor(1, $email);
    }

    public function testTheWorkRunsHoldingTheAddressWithTheRunLockKept(): void
    {
        $during = [];
        [$outcome, $value, $ran] = $this->attempt('fan@example.com', function () use (&$during): string {
            $during = $this->pdo->locksHeld;
            return 'saved';
        });

        self::assertSame([ImportLocks::DONE, 'saved', true], [$outcome, $value, $ran], 'the work ran');
        self::assertContains($this->runLock->lockName(), $during);
        self::assertContains($this->addressName(), $during, 'the address was locked while the work ran');
        self::assertSame([], $this->pdo->locksHeld, 'both let go afterwards');
    }

    public function testTheAddressLockIsTheOneJoinTakes(): void
    {
        // Join locks the trimmed, lowercased address for the listing.
        $during = [];
        $this->attempt(' Fan@Example.COM ', function () use (&$during): string {
            $during = $this->pdo->locksHeld;
            return 'saved';
        });

        self::assertContains($this->addressName('fan@example.com'), $during);
    }

    public function testAnAttemptThatDropsTheRunLockNeverRunsTheWork(): void
    {
        // The address lock is got, but on an older server that let go of the run lock.
        $this->pdo->oneLockAtATime = true;

        [$outcome, $value, $ran] = $this->attempt();

        self::assertSame([ImportLocks::LOST, null], [$outcome, $value]);
        self::assertFalse($ran);
    }

    public function testABusyAddressWithTheRunLockKeptIsBusy(): void
    {
        $this->pdo->lockAnswers[$this->addressName()] = 0;

        $heldAfter = null;
        [$outcome, $value] = $this->runLock->run(function () use (&$heldAfter): array {
            $answer    = $this->locks->forAddresses([[1, 'fan@example.com']], static fn(): string => 'saved');
            $heldAfter = $this->runLock->stillHeld();
            return $answer;
        });

        self::assertSame([ImportLocks::BUSY, null], [$outcome, $value]);
        self::assertTrue($heldAfter, 'a busy answer on a newer server leaves the run lock held');
    }

    public function testABusyAttemptThatDroppedTheRunLockIsLostNotBusy(): void
    {
        // Older MySQL lets go of the run lock as soon as it's asked for the address,
        // and then the address is busy: the attempt that failed is the one that
        // dropped it, with one address.
        $this->pdo->oneLockAtATime = true;
        $this->pdo->lockAnswers[$this->addressName()] = 0;

        [$outcome, $value, $ran] = $this->attempt();

        self::assertSame([ImportLocks::LOST, null], [$outcome, $value]);
        self::assertFalse($ran);
        self::assertSame([], $this->pdo->locksHeld);
    }

    public function testARunLockThatCantBeCheckedIsLost(): void
    {
        // The address lock checks its own lock first; the next check is the run lock's.
        $checks = 0;
        $this->pdo->failWhen = static function (string $sql) use (&$checks): bool {
            return str_contains($sql, 'IS_USED_LOCK(') && ++$checks === 2;
        };

        [$outcome, , $ran] = $this->attempt();
        $this->pdo->failWhen = null;

        self::assertSame(ImportLocks::LOST, $outcome);
        self::assertFalse($ran);
    }

    public function testABusyAddressWhoseRunLockCantBeCheckedIsLost(): void
    {
        $this->pdo->lockAnswers[$this->addressName()] = 0;
        // Busy, so the address lock never checks its own: the first check is the run lock's.
        $this->pdo->failWhen = static fn(string $sql): bool => str_contains($sql, 'IS_USED_LOCK(');

        [$outcome] = $this->attempt();
        $this->pdo->failWhen = null;

        self::assertSame(ImportLocks::LOST, $outcome);
    }

    public function testAnExceptionFromTheWorkComesOutWithTheAddressLetGo(): void
    {
        $heldAfter = null;
        try {
            $this->runLock->run(function () use (&$heldAfter): void {
                try {
                    $this->locks->forAddresses([[1, 'fan@example.com']], static function (): never {
                        throw new RuntimeException('the read failed');
                    });
                } finally {
                    $heldAfter = $this->pdo->locksHeld;
                }
            });
            self::fail('The exception should have come out');
        } catch (RuntimeException $e) {
            self::assertSame('the read failed', $e->getMessage());
        }

        self::assertSame([$this->runLock->lockName()], $heldAfter, 'only the run lock was still held');
    }

    public function testABusyExceptionFromTheWorkIsntTakenForABusyAddress(): void
    {
        // The locks were got and the work started, so this is the work's own failure.
        $heldAfter = null;
        try {
            $this->runLock->run(function () use (&$heldAfter): void {
                try {
                    $this->locks->forAddresses([[1, 'fan@example.com']], static function (): never {
                        throw new MemberAddressBusy('from inside the work');
                    });
                } finally {
                    $heldAfter = $this->pdo->locksHeld;
                }
            });
            self::fail('The exception should have come out, not BUSY');
        } catch (MemberAddressBusy $e) {
            self::assertSame('from inside the work', $e->getMessage());
        }

        self::assertSame([$this->runLock->lockName()], $heldAfter, 'the address was let go');
    }

    public function testWithoutTheRunLockNothingRuns(): void
    {
        // A caller that never took the run lock: every attempt is lost.
        $ran = false;
        [$outcome] = $this->locks->forAddresses([[1, 'fan@example.com']], static function () use (&$ran): void {
            $ran = true;
        });

        self::assertSame(ImportLocks::LOST, $outcome);
        self::assertFalse($ran);
        self::assertFalse($this->locks->runLockHeld());
    }

    public function testTheLocksAreOnlyOnTheirOwnConnection(): void
    {
        self::assertTrue($this->locks->isOn($this->pdo));
        self::assertFalse($this->locks->isOn(TracingPdo::memory()));
    }

    public function testForgetTablesForgetsWhatTheDatabaseRemembered(): void
    {
        self::assertFalse($this->db->tableExists('fl_new'));
        $this->pdo->exec('CREATE TABLE fl_new (email TEXT NOT NULL PRIMARY KEY)');
        self::assertFalse($this->db->tableExists('fl_new'), 'remembered from before');

        $this->locks->forgetTables();

        self::assertTrue($this->db->tableExists('fl_new'));
    }
}
