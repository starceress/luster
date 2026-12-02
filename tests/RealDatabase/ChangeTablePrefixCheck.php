<?php

declare(strict_types=1);

namespace Luster\Tests\RealDatabase;

use Luster\Core\Database;
use Luster\Repositories\ListingRepo;
use Luster\Support\MemberTableClaims;
use Luster\Support\MemberTableRename;
use Luster\Support\MemberTableRenameRefused;
use Luster\Support\MemberTablesBusy;

/**
 * Change Table Prefix on a real server, under the installer's own schema:
 *
 * - ALTER TABLE ... RENAME TO renames the member table, its fans with it, and the
 *   listing records the new name.
 * - The installer's `dbtable` column ignores case (utf8mb4_unicode_ci), so a new name
 *   another listing has in other capitals is refused, and when another connection
 *   changes the row to the same name in other capitals between Luster's read and its
 *   save, the byte-for-byte guard leaves that value alone instead of matching it.
 * - The member-table lock held by a second connection makes the rename busy, with
 *   nothing renamed; once it's let go the rename works.
 */
final class ChangeTablePrefixCheck
{
    public static function run(Report $report, DatabaseServer $server, LusterSite $site): void
    {
        $report->section('Change Table Prefix: renaming under the lock');

        $site->useCurrentCode();
        $site->startWebServer();
        $site->runInstaller();
        $pdo = $site->pdo();

        $moon = self::listing($site, 'Moon', 'rdb_moon');
        $pdo->exec("CREATE TABLE `rdb_moon` (`id` INT UNSIGNED NOT NULL AUTO_INCREMENT, `email` VARCHAR(255) NOT NULL, PRIMARY KEY (`id`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $pdo->exec("INSERT INTO `rdb_moon` (`email`) VALUES ('fan@example.test')");
        // No table for this one, so the refusal below is the registry's on every server
        // (where table names ignore case, an existing RDB_STAR would be refused earlier).
        $star = self::listing($site, 'Star', 'RDB_STAR');

        $report->check(
            "the installer's dbtable column ignores case, so the checks below mean something",
            (int) $site->value("SELECT COUNT(*) FROM owned WHERE dbtable = 'RDB_MOON'") === 1,
        );

        $repo = new ListingRepo($site->luster(), $site->config());

        // 1. A rename.
        $done = $repo->renameMemberTable($moon, 'rdb_moon', 'rdb_moon2');
        $report->check(
            'the member table is renamed with its fans, and the listing records the new name',
            $done->outcome === MemberTableRename::RENAMED
                && self::registry($site, $moon) === 'rdb_moon2'
                && self::tableThere($site, 'rdb_moon2') && !self::tableThere($site, 'rdb_moon')
                && (int) $site->value('SELECT COUNT(*) FROM `rdb_moon2`') === 1,
            $done->outcome . ' ' . implode(' ', $done->lines),
        );

        // 2. Another listing's name in other capitals.
        $refused = self::refusal($repo, $moon, 'rdb_moon2', 'rdb_star');
        $report->check(
            'a name another listing has in other capitals is refused, and nothing is renamed',
            $refused === 'Another listing already uses the name `rdb_star`.'
                && self::registry($site, $moon) === 'rdb_moon2' && self::registry($site, $star) === 'RDB_STAR'
                && self::tableThere($site, 'rdb_moon2') && !self::tableThere($site, 'rdb_star'),
            $refused,
        );

        // 3. Another connection changes only the capitals between the read and the save.
        [$db, $hooked] = self::hookedConnection($server, $site);
        $changed = false;
        $hooked->beforeStatement = static function (string $sql) use ($pdo, $moon, &$changed): void {
            if (!$changed && preg_match('/^UPDATE\s+`?owned`?\s+SET\s+`dbtable`/', $sql) === 1) {
                $changed = true;
                $pdo->prepare("UPDATE owned SET dbtable = 'RDB_MOON2' WHERE listingid = ?")->execute([$moon]);
            }
        };
        $unsure = (new ListingRepo($db, $site->config()))->renameMemberTable($moon, 'rdb_moon2', 'rdb_moon3');
        $hooked->beforeStatement = null;
        $report->check(
            "a row changed to the same name in other capitals by someone else is kept, not overwritten, and reported",
            $changed
                && $unsure->outcome === MemberTableRename::NEEDS_ATTENTION
                && self::registry($site, $moon) === 'RDB_MOON2'
                && self::tableThere($site, 'rdb_moon3'),
            $unsure->outcome . ' ' . implode(' ', $unsure->lines) . ' | registry ' . var_export(self::registry($site, $moon), true),
        );

        // Put the listing back on its table for the lock check.
        $pdo->prepare("UPDATE owned SET dbtable = 'rdb_moon3' WHERE listingid = ?")->execute([$moon]);

        // 4. The lock held by a second connection.
        $other = $server->connect($site->database);
        $lock  = MemberTableClaims::for($site->luster(), $site->config())->lockName();
        $held  = $other->prepare('SELECT GET_LOCK(?, 0)');
        $held->execute([$lock]);
        $report->check('a second connection takes the member-table lock', (int) $held->fetchColumn() === 1);

        $busy = false;
        try {
            $repo->renameMemberTable($moon, 'rdb_moon3', 'rdb_moon4');
        } catch (MemberTablesBusy) {
            $busy = true;
        }
        $report->check(
            'while it holds it the rename is busy, and nothing is renamed',
            $busy && self::registry($site, $moon) === 'rdb_moon3' && self::tableThere($site, 'rdb_moon3') && !self::tableThere($site, 'rdb_moon4'),
        );

        $other->prepare('SELECT RELEASE_LOCK(?)')->execute([$lock]);
        $after = $repo->renameMemberTable($moon, 'rdb_moon3', 'rdb_moon4');
        $report->check(
            'once it lets go, the rename works',
            $after->outcome === MemberTableRename::RENAMED && self::registry($site, $moon) === 'rdb_moon4' && self::tableThere($site, 'rdb_moon4'),
            $after->outcome . ' ' . implode(' ', $after->lines),
        );
    }

    private static function listing(LusterSite $site, string $title, string $table): int
    {
        $site->pdo()->prepare("INSERT INTO owned (title, subject, dbtable, additional) VALUES (?, ?, ?, '')")->execute([$title, $title, $table]);

        return (int) $site->pdo()->lastInsertId();
    }

    private static function registry(LusterSite $site, int $id): mixed
    {
        return $site->value('SELECT dbtable FROM owned WHERE listingid = ?', [$id]);
    }

    /** Exactly this name, capitals included, whatever the server's rule. */
    private static function tableThere(LusterSite $site, string $table): bool
    {
        return (int) $site->value(
            'SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND BINARY TABLE_NAME = ?',
            [$table],
        ) === 1;
    }

    private static function refusal(ListingRepo $repo, int $id, string $expected, string $new): string
    {
        try {
            $outcome = $repo->renameMemberTable($id, $expected, $new);
        } catch (MemberTableRenameRefused $e) {
            return $e->getMessage();
        }

        return 'not refused: ' . $outcome->outcome;
    }

    /** @return array{0: Database, 1: HookedPdo} */
    private static function hookedConnection(DatabaseServer $server, LusterSite $site): array
    {
        /** @var HookedPdo $hooked */
        $hooked = $server->connect($site->database, HookedPdo::class);
        $db     = new Database($site->config());
        $pdo    = new \ReflectionProperty(Database::class, 'pdo');
        $pdo->setAccessible(true);
        $pdo->setValue($db, $hooked);

        return [$db, $hooked];
    }
}
