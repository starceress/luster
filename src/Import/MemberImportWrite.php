<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 How every importer saves one member: look, then keep, update or add, the way Join
 and Add Member do. Run it inside ImportLocks::forAddresses(), holding that member's
 address lock.
*/

declare(strict_types=1);

namespace Luster\Import;

use PDO;

/**
 * Each importer still builds its own rows, counts and words, so what each one writes
 * doesn't change. This only decides between them, the same way for all of them:
 *
 *  - Is the member there? Read strictly: a read that fails throws. It never counts as
 *    "not there", which is how a database hiccup used to become a second row.
 *  - There, and no update given (Skip): KEPT, nothing written, nothing cleared.
 *  - There, with an update: one UPDATE of exactly those columns. UPDATED.
 *  - Not there: the address is cleared first (ImportLocks::clearAddress(): an unused
 *    reset link, a request that isn't held, the Collective Update link), then one
 *    INSERT. CREATED.
 *
 * If the INSERT fails after the clearing, the member isn't added, and what was cleared
 * stays cleared. That's on purpose: it was someone else's, and the worst it costs is
 * asking for a new link.
 *
 * It refuses to start while the connection has a transaction open. The clearing must
 * never be inside one: on a MyISAM member table the member write would survive a
 * rollback, and the links the rollback brought back would then work on the new member.
 */
final class MemberImportWrite
{
    public const CREATED = 'created';
    public const UPDATED = 'updated';
    public const KEPT    = 'kept';

    public function __construct(private readonly ImportLocks $locks) {}

    /**
     * @param string                    $table     The member table, as the importer writes it.
     * @param string                    $dbprefix  The listing's own dbprefix/dbtable, for the clearing's table check.
     * @param string                    $email     Trimmed and lowercased, as the importer matches it.
     * @param array<string, mixed>      $insert    Column => value for a new member, email included.
     * @param array<string, mixed>|null $update    Column => value for a member already there; null keeps them as
     *                                             they are (Skip). An empty list writes nothing and answers KEPT.
     * @return string CREATED, UPDATED or KEPT.
     * @throws \LogicException   if a transaction is open, or a table or column name isn't safe. Nothing was read or written.
     * @throws \RuntimeException if a read or write fails (PDOException is one). The member wasn't added or updated.
     */
    public function save(PDO $target, string $table, int $listingId, string $dbprefix, string $email, array $insert, ?array $update): string
    {
        if ($target->inTransaction()) {
            throw new \LogicException("A member can't be imported while a transaction is open.");
        }
        self::assertName($table);

        $st = $target->prepare("SELECT 1 FROM `{$table}` WHERE email = ? LIMIT 1");
        $st->execute([$email]);
        $here = $st->fetchColumn() !== false;
        $st->closeCursor();

        if ($here) {
            if ($update === null || $update === []) {
                return self::KEPT;
            }

            $set = [];
            foreach (array_keys($update) as $column) {
                self::assertName((string) $column);
                $set[] = "`{$column}` = ?";
            }
            $target->prepare("UPDATE `{$table}` SET " . implode(', ', $set) . ' WHERE email = ?')
                   ->execute([...array_values($update), $email]);

            return self::UPDATED;
        }

        $columns = [];
        foreach (array_keys($insert) as $column) {
            self::assertName((string) $column);
            $columns[] = "`{$column}`";
        }

        $this->locks->clearAddress($listingId, $dbprefix, $email);
        $target->prepare("INSERT INTO `{$table}` (" . implode(', ', $columns) . ') VALUES (' . implode(', ', array_fill(0, count($columns), '?')) . ')')
               ->execute(array_values($insert));

        return self::CREATED;
    }

    /** Table and column names go into the SQL itself, so only letters, digits and _ pass. */
    private static function assertName(string $name): void
    {
        if (preg_match('/^[a-zA-Z0-9_]+$/', $name) !== 1) {
            throw new \LogicException("'{$name}' isn't a table or column name an import can write.");
        }
    }
}
