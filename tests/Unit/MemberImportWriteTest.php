<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Core\Config;
use Luster\Core\Database;
use Luster\Import\ImportLocks;
use Luster\Import\MemberImportWrite;
use Luster\Repositories\FieldRepo;
use Luster\Support\MemberAddressHandover;
use Luster\Support\MemberAddressLock;
use Luster\Support\MemberTableClaims;
use Luster\Tests\Unit\Support\TracingPdo;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * How every importer saves one member: a strict look, then keep, update, or clear the
 * address and add. The clearing is Join's (MemberAddressHandover) and only happens for
 * someone new at the address.
 */
final class MemberImportWriteTest extends TestCase
{
    private TracingPdo $pdo;
    private MemberImportWrite $write;

    protected function setUp(): void
    {
        $this->pdo = TracingPdo::memory();
        $this->pdo->sqliteCreateFunction('NOW', static fn(): string => date('Y-m-d H:i:s'));
        $this->pdo->exec("CREATE TABLE fl_moon (email TEXT NOT NULL PRIMARY KEY, name TEXT NOT NULL DEFAULT '',
            url TEXT NOT NULL DEFAULT '', pending INTEGER NOT NULL DEFAULT 0)");
        $this->pdo->exec("CREATE TABLE lstr_pending_updates (id INTEGER PRIMARY KEY AUTOINCREMENT, fanlisting_id INTEGER NOT NULL,
            member_email TEXT NOT NULL, changes TEXT NOT NULL DEFAULT '', submitted_at TEXT NULL, review_state TEXT NULL)");
        $this->pdo->exec('CREATE TABLE lstr_fan_password_resets (id INTEGER PRIMARY KEY AUTOINCREMENT, fanlisting_id INTEGER NOT NULL,
            email TEXT NOT NULL, token_hash TEXT NOT NULL, expires_at TEXT NOT NULL, created_at TEXT NULL)');
        $this->pdo->exec('CREATE TABLE lstr_collective_update_tokens (id INTEGER PRIMARY KEY AUTOINCREMENT, token_hash TEXT NOT NULL,
            email TEXT NOT NULL, expires_at TEXT NOT NULL, used_at TEXT NULL, created_at TEXT NULL)');

        $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lstr_member_import_write_' . uniqid('', true) . '.php';
        file_put_contents($path, '<?php return ' . var_export(['enth_table_prefix' => ''], true) . ';');
        $config = new Config($path);
        unlink($path);

        $db   = new Database($config);
        $prop = new ReflectionProperty(Database::class, 'pdo');
        $prop->setAccessible(true);
        $prop->setValue($db, $this->pdo);

        $this->write = new MemberImportWrite(new ImportLocks(
            $db,
            new MemberTableClaims($db, 'test'),
            new MemberAddressLock($db, 'test'),
            new MemberAddressHandover($db, $config),
            new FieldRepo($db, $config),
        ));
    }

    /** What's left at addresses: a reset link, a waiting request, a held one, a Collective Update link. */
    private function leaveSomethingAt(string $email, int $listingId = 1): void
    {
        $this->pdo->quiet("INSERT INTO lstr_fan_password_resets (fanlisting_id, email, token_hash, expires_at)
            VALUES ({$listingId}, '{$email}', 'hash', '2999-01-01 00:00:00')");
        $this->pdo->quiet("INSERT INTO lstr_pending_updates (fanlisting_id, member_email, changes)
            VALUES ({$listingId}, '{$email}', '{\"name\":\"Waiting\"}')");
        $this->pdo->quiet("INSERT INTO lstr_pending_updates (fanlisting_id, member_email, changes, review_state)
            VALUES ({$listingId}, '{$email}', '{\"name\":\"Held\"}', 'address_moved')");
        $this->pdo->quiet("INSERT INTO lstr_collective_update_tokens (token_hash, email, expires_at)
            VALUES ('hash', '{$email}', '2999-01-01 00:00:00')");
    }

    /** @return array{resets: int, waiting: int, held: int, tokens: int} */
    private function leftAt(string $email, int $listingId = 1): array
    {
        $count = function (string $sql) use ($email, $listingId): int {
            $st = $this->pdo->prepare($sql);
            $st->execute(str_contains($sql, ':fid') ? ['email' => $email, 'fid' => $listingId] : ['email' => $email]);
            return (int) $st->fetchColumn();
        };

        return [
            'resets'  => $count('SELECT COUNT(*) FROM lstr_fan_password_resets WHERE email = :email AND fanlisting_id = :fid'),
            'waiting' => $count('SELECT COUNT(*) FROM lstr_pending_updates WHERE member_email = :email AND fanlisting_id = :fid AND review_state IS NULL'),
            'held'    => $count('SELECT COUNT(*) FROM lstr_pending_updates WHERE member_email = :email AND fanlisting_id = :fid AND review_state IS NOT NULL'),
            'tokens'  => $count('SELECT COUNT(*) FROM lstr_collective_update_tokens WHERE email = :email'),
        ];
    }

    /** @return array<string, mixed>|null */
    private function member(string $email): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM fl_moon WHERE email = ?');
        $st->execute([$email]);
        $row = $st->fetch();

        return $row === false ? null : $row;
    }

    /** @param array<string, mixed>|null $update */
    private function save(string $email, ?array $update = null, array $insert = []): string
    {
        $insert = $insert !== [] ? $insert : ['email' => $email, 'name' => 'Imported', 'url' => 'https://imported.test', 'pending' => 0];

        return $this->write->save($this->pdo, 'fl_moon', 1, 'fl_moon', $email, $insert, $update);
    }

    private const NOTHING_LEFT = ['resets' => 0, 'waiting' => 0, 'held' => 1, 'tokens' => 0];
    private const ALL_LEFT     = ['resets' => 1, 'waiting' => 1, 'held' => 1, 'tokens' => 1];

    public function testSomeoneNewIsAddedAfterTheirAddressIsCleared(): void
    {
        $this->leaveSomethingAt('new@example.com');
        $this->leaveSomethingAt('new@example.com', 2);
        $this->leaveSomethingAt('other@example.com');
        $this->pdo->statements = [];

        self::assertSame(MemberImportWrite::CREATED, $this->save('new@example.com'));

        self::assertSame('Imported', $this->member('new@example.com')['name'] ?? null);
        self::assertSame(self::NOTHING_LEFT, $this->leftAt('new@example.com'), 'the held request stays');
        // The Collective Update link isn't tied to a listing, so it's gone there too.
        self::assertSame(array_merge(self::ALL_LEFT, ['tokens' => 0]), $this->leftAt('new@example.com', 2));
        self::assertSame(self::ALL_LEFT, $this->leftAt('other@example.com'), "someone else's address is untouched");

        $statements = $this->pdo->statements;
        $lastDelete = max(array_keys(array_filter($statements, static fn(string $sql): bool => str_starts_with(ltrim($sql), 'DELETE'))));
        $insertAt   = array_search($this->pdo->statementsMatching('/INSERT INTO `fl_moon`/')[0], $statements, true);
        self::assertGreaterThan($lastDelete, $insertAt, 'cleared before the member was added');
    }

    public function testTheCleanUpReadsTheRequestTablesColumnsOnceForManyNewMembers(): void
    {
        // Whether review_state exists is a column read (about 10 ms on a slow server),
        // and an import clears thousands of addresses through one ImportLocks.
        $this->pdo->statements = [];

        foreach (['one', 'two', 'three'] as $name) {
            self::assertSame(MemberImportWrite::CREATED, $this->save("{$name}@example.com"));
        }

        self::assertCount(1, $this->pdo->statementsMatching('/PRAGMA table_info\(`lstr_pending_updates`\)/'));
        self::assertCount(3, $this->pdo->statementsMatching('/DELETE FROM lstr_pending_updates/'), 'each address is still cleared');
    }

    public function testSomeoneAlreadyThereIsKeptUnderSkip(): void
    {
        $this->pdo->quiet("INSERT INTO fl_moon (email, name, url) VALUES ('fan@example.com', 'Theirs', 'https://theirs.test')");
        $this->leaveSomethingAt('fan@example.com');
        $this->pdo->statements = [];

        self::assertSame(MemberImportWrite::KEPT, $this->save('fan@example.com'));

        self::assertSame('Theirs', $this->member('fan@example.com')['name'] ?? null);
        self::assertSame(self::ALL_LEFT, $this->leftAt('fan@example.com'), 'nothing cleared for an existing member');
        self::assertSame([], $this->pdo->statementsMatching('/^\s*(INSERT|UPDATE|DELETE)/'));
    }

    public function testSomeoneAlreadyThereIsUpdatedInOnlyThoseColumns(): void
    {
        $this->pdo->quiet("INSERT INTO fl_moon (email, name, url) VALUES ('fan@example.com', 'Theirs', 'https://theirs.test')");
        $this->leaveSomethingAt('fan@example.com');
        $this->pdo->statements = [];

        self::assertSame(MemberImportWrite::UPDATED, $this->save('fan@example.com', ['name' => 'From the import']));

        $row = $this->member('fan@example.com');
        self::assertSame(['From the import', 'https://theirs.test'], [$row['name'] ?? null, $row['url'] ?? null]);
        self::assertSame(self::ALL_LEFT, $this->leftAt('fan@example.com'), 'nothing cleared for an existing member');
        self::assertCount(1, $this->pdo->statementsMatching('/^\s*UPDATE/'));
        self::assertSame([], $this->pdo->statementsMatching('/^\s*(INSERT|DELETE)/'));
    }

    public function testAnEmptyUpdateWritesNothing(): void
    {
        $this->pdo->quiet("INSERT INTO fl_moon (email, name) VALUES ('fan@example.com', 'Theirs')");
        $this->pdo->statements = [];

        self::assertSame(MemberImportWrite::KEPT, $this->save('fan@example.com', []));
        self::assertSame([], $this->pdo->statementsMatching('/^\s*(INSERT|UPDATE|DELETE)/'));
    }

    public function testAReadThatFailsIsNeverTakenAsNotThere(): void
    {
        $this->pdo->quiet("INSERT INTO fl_moon (email, name) VALUES ('fan@example.com', 'Theirs')");
        $this->leaveSomethingAt('fan@example.com');
        $this->pdo->failOn = '/SELECT 1 FROM `fl_moon`/';

        try {
            $this->save('fan@example.com');
            self::fail('A failed read should throw');
        } catch (\PDOException) {
        } finally {
            $this->pdo->failOn = null;
        }

        self::assertSame([], $this->pdo->statementsMatching('/^\s*(INSERT|UPDATE|DELETE)/'));
        self::assertSame(self::ALL_LEFT, $this->leftAt('fan@example.com'));
        self::assertSame('Theirs', $this->member('fan@example.com')['name'] ?? null);
    }

    public function testAClearThatFailsAddsNobody(): void
    {
        $this->leaveSomethingAt('new@example.com');
        $this->pdo->failOn = '/DELETE FROM lstr_fan_password_resets/';

        try {
            $this->save('new@example.com');
            self::fail('A failed clear should throw');
        } catch (\RuntimeException) {
        } finally {
            $this->pdo->failOn = null;
        }

        self::assertNull($this->member('new@example.com'));
        self::assertSame([], $this->pdo->statementsMatching('/INSERT INTO `fl_moon`/'));
    }

    public function testAnAddThatFailsAfterTheClearLeavesTheLinksRevoked(): void
    {
        $this->leaveSomethingAt('new@example.com');
        $this->pdo->failOn = '/INSERT INTO `fl_moon`/';

        try {
            $this->save('new@example.com');
            self::fail('A failed add should throw');
        } catch (\PDOException) {
        } finally {
            $this->pdo->failOn = null;
        }

        self::assertNull($this->member('new@example.com'), 'no member added');
        self::assertSame(self::NOTHING_LEFT, $this->leftAt('new@example.com'), 'what was cleared stays cleared');
    }

    public function testAnOpenTransactionRefusesBeforeAnything(): void
    {
        $this->leaveSomethingAt('new@example.com');
        $this->pdo->beginTransaction();
        $this->pdo->statements = [];

        try {
            $this->save('new@example.com');
            self::fail('An open transaction should refuse');
        } catch (\LogicException) {
        } finally {
            $this->pdo->rollBack();
        }

        self::assertSame([], array_values(array_diff($this->pdo->statements, ['ROLLBACK'])), 'nothing read, cleared or written');
        self::assertSame(self::ALL_LEFT, $this->leftAt('new@example.com'));
    }

    public function testANameThatIsntSafeIsRefusedBeforeAnythingIsCleared(): void
    {
        $this->leaveSomethingAt('new@example.com');

        try {
            $this->save('new@example.com', null, ['email' => 'new@example.com', 'name`; DROP TABLE fl_moon; --' => 'x']);
            self::fail('A bad column name should refuse');
        } catch (\LogicException) {
        }

        self::assertSame(self::ALL_LEFT, $this->leftAt('new@example.com'));
        self::assertNull($this->member('new@example.com'));

        $this->expectException(\LogicException::class);
        $this->write->save($this->pdo, 'fl moon', 1, 'fl_moon', 'new@example.com', ['email' => 'new@example.com'], null);
    }
}
