<?php

declare(strict_types=1);

namespace Luster\Tests\Unit\Support;

use PDO;

/**
 * MySQL's named locks (GET_LOCK, RELEASE_LOCK, IS_USED_LOCK, CONNECTION_ID) on a SQLite
 * connection, scriptable, for testing code that takes them.
 *
 * Their state is three public properties the test reads and sets:
 *  - lockAnswers: lock name => what GET_LOCK answers for it, 0 a timeout, null an
 *    error. Any other name gets the lock.
 *  - oneLockAtATime: behave like MySQL before 5.7.5, where asking for a lock first lets
 *    go of the one the connection holds, whatever the answer then is. So a busy answer
 *    in this mode has still dropped the lock that was held.
 *  - locksHeld: the names held right now.
 *  - beforeGetLock: called with the name at the start of every GET_LOCK, before
 *    anything above is looked at, so a test can change the script for one attempt
 *    (say, the second time an import asks for one address).
 *
 * TracingPdo keeps the three on itself (tests set $pdo->lockAnswers and so on); any
 * other SQLite connection gets a SqliteNamedLocks of its own from on().
 */
final class SqliteNamedLocks
{
    /** @var array<string, int|null> */
    public array $lockAnswers = [];

    public bool $oneLockAtATime = false;

    /** @var list<string> */
    public array $locksHeld = [];

    /** @var (\Closure(string): void)|null */
    public ?\Closure $beforeGetLock = null;

    /** Gives $pdo the lock functions, with their state in the object returned. */
    public static function on(PDO $pdo): self
    {
        $locks = new self();
        self::register($pdo, $locks);

        return $locks;
    }

    /**
     * Gives $pdo the lock functions, keeping their state on $state.
     *
     * @param TracingPdo|self $state Where lockAnswers, oneLockAtATime, locksHeld and beforeGetLock live.
     */
    public static function register(PDO $pdo, TracingPdo|self $state): void
    {
        $pdo->sqliteCreateFunction('GET_LOCK', static function (string $name, mixed $timeout) use ($state): ?int {
            if ($state->beforeGetLock !== null) {
                ($state->beforeGetLock)($name);
            }
            // Older MySQL lets go of the lock it holds before it even tries for this one.
            if ($state->oneLockAtATime) {
                $state->locksHeld = [];
            }
            if (array_key_exists($name, $state->lockAnswers)) {
                return $state->lockAnswers[$name];
            }
            $state->locksHeld[] = $name;
            return 1;
        });
        $pdo->sqliteCreateFunction('RELEASE_LOCK', static function (string $name) use ($state): ?int {
            $at = array_search($name, $state->locksHeld, true);
            if ($at === false) {
                return null;
            }
            unset($state->locksHeld[$at]);
            $state->locksHeld = array_values($state->locksHeld);
            return 1;
        });
        $pdo->sqliteCreateFunction('IS_USED_LOCK', static fn(string $name): ?int => in_array($name, $state->locksHeld, true) ? 1 : null);
        $pdo->sqliteCreateFunction('CONNECTION_ID', static fn(): int => 1);
    }
}
