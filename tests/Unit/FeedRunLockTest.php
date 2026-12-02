<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Core\Database;
use Luster\Support\NetworkUpdates\FeedRunLock;
use Luster\Tests\Unit\Support\SqliteDatabase;
use Luster\Tests\Unit\Support\SqliteNamedLocks;
use PHPUnit\Framework\TestCase;

/**
 * The run lock: one run reads the feeds at a time, taken without waiting. The
 * real-database check takes it from two connections on MySQL and MariaDB.
 */
final class FeedRunLockTest extends TestCase
{
    private Database $db;
    private SqliteNamedLocks $locks;

    protected function setUp(): void
    {
        parent::setUp();
        $this->db    = SqliteDatabase::make('CREATE TABLE t (id INTEGER)');
        $this->locks = SqliteNamedLocks::on($this->db->pdo());
    }

    public function testAFreeLockIsTakenHeldAndLetGo(): void
    {
        $lock = new FeedRunLock($this->db, 'install-1');

        self::assertTrue($lock->take());
        self::assertTrue($lock->stillHeld());
        self::assertSame([$lock->lockName()], $this->locks->locksHeld);

        $lock->release();
        self::assertSame([], $this->locks->locksHeld);
        self::assertFalse($lock->stillHeld());
    }

    public function testALockAnotherRunHoldsIsNotTaken(): void
    {
        $lock = new FeedRunLock($this->db, 'install-1');
        $this->locks->lockAnswers[$lock->lockName()] = 0;

        self::assertFalse($lock->take());
        self::assertFalse($lock->stillHeld());
    }

    public function testAnErrorIsNeverTakenForTheLock(): void
    {
        $lock = new FeedRunLock($this->db, 'install-1');
        $this->locks->lockAnswers[$lock->lockName()] = null;

        self::assertFalse($lock->take(), 'GET_LOCK answering NULL is an error');

        $broken = SqliteDatabase::make('CREATE TABLE t (id INTEGER)');
        $broken->pdo()->sqliteCreateFunction('GET_LOCK', static function (): int {
            throw new \PDOException('server gone');
        });
        self::assertFalse((new FeedRunLock($broken, 'install-1'))->take());
    }

    public function testALockLostPartwayIsNoLongerHeld(): void
    {
        $lock = new FeedRunLock($this->db, 'install-1');
        self::assertTrue($lock->take());

        // The server dropped this run's connection; another run took the lock since.
        $this->locks->locksHeld = [];

        self::assertFalse($lock->stillHeld());
    }

    public function testAFailedCheckCountsAsNotHeld(): void
    {
        $lock = new FeedRunLock($this->db, 'install-1');
        self::assertTrue($lock->take());

        $this->db->pdo()->sqliteCreateFunction('IS_USED_LOCK', static function (): int {
            throw new \PDOException('server gone');
        });

        self::assertFalse($lock->stillHeld());
    }

    public function testTwoInstallsOnOneServerHaveTwoLocks(): void
    {
        $one = new FeedRunLock($this->db, 'install-1');
        $two = new FeedRunLock($this->db, 'install-2');

        self::assertNotSame($one->lockName(), $two->lockName());
        self::assertStringStartsWith('lstr_w_', $one->lockName());
        self::assertLessThanOrEqual(64, strlen($one->lockName()), "MySQL's limit for a lock name");
    }
}
