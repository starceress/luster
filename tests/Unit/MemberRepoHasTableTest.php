<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Core\Config;
use Luster\Core\Database;
use Luster\Repositories\MemberRepo;
use Luster\Support\MemberStorageUnavailable;
use Luster\Tests\Unit\Support\TracingPdo;
use PHPUnit\Framework\TestCase;

/**
 * MemberRepo::hasTable() is the one check for whether a listing's member table is
 * really there. Only "no such table" means false: any other error throws, so a database
 * that's down never looks like a missing table. Answers are kept for the request, and
 * forgotten when a table is created, renamed or dropped.
 */
final class MemberRepoHasTableTest extends TestCase
{
    /** @return array{0: MemberRepo, 1: TracingPdo, 2: Database} */
    private function repo(string $enthTablePrefix = ''): array
    {
        $cfgPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lstr_has_table_' . uniqid('', true) . '.php';
        file_put_contents($cfgPath, '<?php return ' . var_export(['enth_table_prefix' => $enthTablePrefix], true) . ';');
        $config = new Config($cfgPath);
        unlink($cfgPath);

        $pdo = TracingPdo::memory();
        $pdo->quiet('CREATE TABLE fl_moon (email TEXT NOT NULL PRIMARY KEY, name TEXT NOT NULL DEFAULT \'\', pending INTEGER NOT NULL DEFAULT 0)');
        $pdo->quiet('CREATE TABLE fl_sun_members (id INTEGER PRIMARY KEY, email TEXT NOT NULL, approved INTEGER NOT NULL DEFAULT 1)');

        $db   = new Database($config);
        $prop = new \ReflectionProperty(Database::class, 'pdo');
        $prop->setAccessible(true);
        $prop->setValue($db, $pdo);

        return [new MemberRepo($db, $config), $pdo, $db];
    }

    private static function checks(TracingPdo $pdo): int
    {
        return count(array_filter($pdo->statements, static fn(string $sql): bool => str_contains($sql, 'LIMIT 0')));
    }

    public function testATableThatIsThereIsThere(): void
    {
        [$repo] = $this->repo();
        self::assertTrue($repo->hasTable('fl_moon'));
    }

    public function testAMissingTableIsNotThere(): void
    {
        [$repo] = $this->repo();
        self::assertFalse($repo->hasTable('ghost_members'));
    }

    public function testABlankNameIsNoTableAndTheDatabaseIsNotAsked(): void
    {
        [$repo, $pdo] = $this->repo();
        self::assertFalse($repo->hasTable(''));
        self::assertSame([], $pdo->statements);
    }

    public function testAnInvalidNameIsNoTableAndTheDatabaseIsNotAsked(): void
    {
        [$repo, $pdo] = $this->repo();
        self::assertFalse($repo->hasTable('fl moon; DROP TABLE x'));
        self::assertFalse($repo->hasTable('fl-moon'));
        self::assertSame([], $pdo->statements);
    }

    public function testTheEnthLayoutAddsMembersToTheName(): void
    {
        [$repo] = $this->repo('enth_');
        self::assertTrue($repo->hasTable('fl_sun_'));
        self::assertFalse($repo->hasTable('fl_moon_'), 'fl_moon_members is not there, even though fl_moon is');
        self::assertSame('fl_sun_members', $repo->tableNameFor('fl_sun_'));
        self::assertSame('', $repo->tableNameFor(''), 'blank is no table on this layout too');
    }

    public function testEachTableIsAskedAboutOncePerRequest(): void
    {
        [$repo, $pdo, $db] = $this->repo();
        $other = new MemberRepo($db, new Config(self::emptyConfig()));

        for ($i = 0; $i < 5; $i++) {
            $repo->hasTable('fl_moon');
            $repo->hasTable('ghost_members');
            $other->hasTable('fl_moon');
        }

        self::assertSame(2, self::checks($pdo), 'once for each table, shared by every MemberRepo on the connection');
    }

    public function testAbsenceIsForgottenOnceATableIsMade(): void
    {
        [$repo, $pdo, $db] = $this->repo();
        self::assertFalse($repo->hasTable('ghost_members'));

        $pdo->quiet('CREATE TABLE ghost_members (email TEXT NOT NULL PRIMARY KEY)');
        self::assertFalse($repo->hasTable('ghost_members'), 'still remembered until something says it changed');

        $db->forgetTables();
        self::assertTrue($repo->hasTable('ghost_members'));
    }

    public function testAnyOtherErrorThrowsRatherThanAnsweringEitherWay(): void
    {
        [$repo, $pdo] = $this->repo();
        $pdo->failOn = '/LIMIT 0/';

        try {
            $repo->hasTable('fl_moon');
            self::fail('A failed check has to throw');
        } catch (\PDOException $e) {
            self::assertStringContainsString('Simulated failure', $e->getMessage());
        }

        $pdo->failOn = null;
        self::assertTrue($repo->hasTable('fl_moon'), 'a failed check is not kept as an answer');
    }

    public function testRequireTableNamesTheMissingTable(): void
    {
        [$repo] = $this->repo();
        $repo->requireTable('fl_moon');

        try {
            $repo->requireTable('ghost_members');
            self::fail('A missing table has to throw');
        } catch (MemberStorageUnavailable $e) {
            self::assertSame('ghost_members', $e->table);
        }

        try {
            $repo->requireTable('');
            self::fail('A blank one has to throw');
        } catch (MemberStorageUnavailable $e) {
            self::assertSame('', $e->table);
        }
    }

    public function testWhatTheAdminIsTold(): void
    {
        self::assertSame("This listing isn't ready for members yet, because Luster hasn't made the place to store them.", MemberStorageUnavailable::describe(''));
        self::assertSame(
            "This listing's member table, ghost_members, isn't in the database, so its members can't be shown or changed.",
            MemberStorageUnavailable::describe('ghost_members'),
        );
        self::assertSame("This listing isn't ready for members yet, because Luster hasn't made the place to store them. Nothing was changed.", MemberStorageUnavailable::refusal(''));
    }

    private static function emptyConfig(): string
    {
        $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lstr_has_table_empty_' . uniqid('', true) . '.php';
        file_put_contents($path, '<?php return [];');
        register_shutdown_function(static function () use ($path): void {
            if (is_file($path)) {
                unlink($path);
            }
        });
        return $path;
    }
}
