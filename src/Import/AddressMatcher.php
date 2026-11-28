<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Tells whether an address is already in a member table the way the database itself
 compares addresses, counting the ones a Preview pretends to add as it goes.
*/

declare(strict_types=1);

namespace Luster\Import;

use PDO;

/**
 * An import finds a member with `WHERE email = ?`, so it's the database's collation
 * that decides which addresses are the same one. Under utf8mb4_unicode_ci, cafe@ and
 * café@ are one address, and so are 'fan@example.com' and 'fan@example.com ' (a
 * trailing space, under a PAD SPACE collation). A PHP list of lowercased strings can't
 * tell that, and neither can a sort key (WEIGHT_STRING differs for that trailing space).
 * So this asks the database:
 *
 *  - for each member table it's told about, it makes a TEMPORARY TABLE with one
 *    `email` column of exactly that table's email type, character set and collation
 *    (track(): read from INFORMATION_SCHEMA.COLUMNS), or of the type a table the
 *    import will create gets (trackNew());
 *  - has() asks with `=` against the real table and the temporary one, in one query;
 *  - add() puts an address in the temporary one, as if the import had saved it.
 *
 * It works on a connection of its own, never the import's: a temporary table belongs
 * to the connection that made it, so nobody else sees it, and it goes when that
 * connection closes. close() drops them all anyway.
 *
 * One table is one set, however its name is spelled: where the database ignores
 * capitals in table names (SQLite, and MySQL or MariaDB with lower_case_table_names
 * 1 or 2), AliasFans and aliasfans are the same table, and an address added through
 * one is there through the other, as it is for the import.
 *
 * SQLite (the unit tests) keeps its own rule: the temporary column is plain TEXT,
 * compared byte for byte, as SQLite compares a TEXT column without a COLLATE. The
 * importers match lowercased, trimmed addresses, which is the rule their test
 * fixtures' member tables follow.
 */
final class AddressMatcher
{
    /** The longest index Luster puts on a temporary column, in characters: 191 x 4 bytes fits any InnoDB row format. */
    private const INDEX_CHARACTERS = 191;

    /** The same limit for a binary column, in bytes. */
    private const INDEX_BYTES = 767;

    /** Email column types this can copy: character ones (with a length or not), then binary ones. */
    private const CHARACTER_TYPES = ['char', 'varchar', 'tinytext', 'text', 'mediumtext', 'longtext'];
    private const BINARY_TYPES    = ['binary', 'varbinary', 'tinyblob', 'blob', 'mediumblob', 'longblob'];

    /** Types that take a length in brackets. */
    private const SIZED_TYPES = ['char', 'varchar', 'binary', 'varbinary'];

    private readonly bool $sqlite;

    /** Makes the temporary tables' names this matcher's own: two matchers on one connection never share one. */
    private readonly string $tag;

    /**
     * @var array<string, array{temp: string, real: bool, has: \PDOStatement, add: \PDOStatement}>
     *      each member table tracked (by key()) => its temporary table, whether the real
     *      table is there to ask too, and the two statements asked of them
     */
    private array $sets = [];

    /**
     * @var array<string, array{temp: string, has: \PDOStatement, add: \PDOStatement}>
     *      each scoped set (trackScoped()) => its temporary table and statements
     */
    private array $scoped = [];

    /** How many temporary tables this matcher has made, for their names. */
    private int $made = 0;

    /** Whether the database ignores capitals in table names; null until key() first asks. */
    private ?bool $namesIgnoreCase = null;

    /** @param PDO $own A connection of its own to Luster's database (never the import's). */
    public function __construct(private readonly PDO $own)
    {
        $this->sqlite = $own->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
        $this->tag    = bin2hex(random_bytes(4));
    }

    /** Whether $table has its temporary table yet. */
    public function tracks(string $table): bool
    {
        return isset($this->sets[$this->key($table)]);
    }

    /**
     * Starts matching addresses in a member table that's there now: has() asks it and
     * the addresses add()ed since. Its temporary column copies its email column.
     *
     * @throws \LogicException   if $table isn't a name Luster puts in SQL
     * @throws \RuntimeException if its email column can't be read or copied, or the temporary table can't be made
     */
    public function track(string $table): void
    {
        if ($this->tracks($table)) {
            return;
        }
        [$definition, $index] = $this->columnCopy($table, 'email');
        $this->makeSet($table, true, $definition, $index);
    }

    /**
     * Starts a set of pretend rows that each belong to a number (a listing), shaped like
     * $table's $column: hasIn() and addIn() compare an address in that column's own way,
     * among the rows added for that number. The real table is never asked: the caller
     * asks it what it needs (Run's own query may have more to it than the address).
     *
     * @throws \LogicException   if a name isn't one Luster puts in SQL
     * @throws \RuntimeException if the column can't be read or copied, or the temporary table can't be made
     */
    public function trackScoped(string $set, string $table, string $column): void
    {
        self::assertName($set);
        if (isset($this->scoped[$set])) {
            return;
        }
        self::assertName($table);
        self::assertName($column);
        [$definition, $index] = $this->columnCopy($table, $column);
        $this->makeScoped($set, $table, $definition, $index);
    }

    /**
     * trackScoped() for a table the import will create (an add-on it installs): the
     * column gets the type the add-on gives it ($type with a length, as in 'varchar'
     * and 255). SQLite: TEXT, as always.
     *
     * @throws \LogicException   if a name isn't one Luster puts in SQL
     * @throws \RuntimeException if the temporary table can't be made
     */
    public function trackScopedNew(string $set, string $type, int $length, string $charset, string $collation): void
    {
        self::assertName($set);
        if (isset($this->scoped[$set])) {
            return;
        }
        [$definition, $index] = $this->sqlite ? ['TEXT', ''] : self::copyOf(strtolower($type), $length, $charset, $collation, $set);
        $this->makeScoped($set, $set, $definition, $index);
    }

    /** Makes a scoped set's temporary table and prepares its two statements. */
    private function makeScoped(string $set, string $table, string $definition, string $index): void
    {
        $temp = $this->nextName();
        if ($this->sqlite) {
            $this->own->exec("CREATE TEMP TABLE `{$temp}` (`id` INTEGER PRIMARY KEY, `scope` INTEGER NOT NULL, `email` {$definition} NULL)");
            $this->own->exec("CREATE INDEX temp.`{$temp}_email` ON `{$temp}` (`scope`, `email`)");
        } else {
            $this->own->exec(
                "CREATE TEMPORARY TABLE `{$temp}` (`id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, `scope` INT NOT NULL, `email` {$definition} NULL, INDEX `email` (`scope`, `email`{$index}))"
            );
        }
        $has = $this->own->prepare("SELECT 1 FROM `{$temp}` WHERE scope = ? AND email = ? LIMIT 1");
        $add = $this->own->prepare("INSERT INTO `{$temp}` (`scope`, `email`) VALUES (?, ?)");
        if ($has === false || $add === false) {
            throw new ImportFailure("Luster couldn't prepare its address checks for {$table}.");
        }
        $this->scoped[$set] = ['temp' => $temp, 'has' => $has, 'add' => $add];
    }

    /**
     * Whether $email was addIn()ed for $scope in $set, by the copied column's `=`.
     *
     * @throws \LogicException   if $set isn't tracked
     * @throws \RuntimeException if the database doesn't answer
     */
    public function hasIn(string $set, int $scope, string $email): bool
    {
        $rows = $this->scopedSet($set);
        $rows['has']->execute([$scope, $email]);
        $found = $rows['has']->fetchColumn() !== false;
        $rows['has']->closeCursor();
        return $found;
    }

    /**
     * Counts $email as in $set for $scope from now on.
     *
     * @throws \LogicException   if $set isn't tracked
     * @throws \RuntimeException if the database doesn't take it
     */
    public function addIn(string $set, int $scope, string $email): void
    {
        $this->scopedSet($set)['add']->execute([$scope, $email]);
    }

    /**
     * Starts matching addresses in a member table the import will create: it has none
     * yet, so only the addresses add()ed count. Its temporary column gets the type the
     * import will give the real one ($type with a length, as in 'varchar' and 255).
     *
     * @throws \LogicException   if a name isn't one Luster puts in SQL
     * @throws \RuntimeException if the temporary table can't be made
     */
    public function trackNew(string $table, string $type, int $length, string $charset, string $collation): void
    {
        if ($this->tracks($table)) {
            return;
        }
        if ($this->sqlite) {
            $this->makeSet($table, false, 'TEXT', '');
            return;
        }
        [$definition, $index] = self::copyOf(strtolower($type), $length, $charset, $collation, $table);
        $this->makeSet($table, false, $definition, $index);
    }

    /**
     * Whether $email is in $table, or was add()ed for it, by the database's own `=`.
     *
     * @throws \LogicException   if $table isn't tracked
     * @throws \RuntimeException if the database doesn't answer (PDOException is one)
     */
    public function has(string $table, string $email): bool
    {
        $set = $this->set($table);
        $set['has']->execute($set['real'] ? [$email, $email] : [$email]);
        $found = $set['has']->fetchColumn() !== false;
        $set['has']->closeCursor();
        return $found;
    }

    /**
     * Counts $email as in $table from now on, as if the import had saved it there.
     *
     * @throws \LogicException   if $table isn't tracked
     * @throws \RuntimeException if the database doesn't take it (an address too long
     *                           for the column, say, which the import's own save would hit too)
     */
    public function add(string $table, string $email): void
    {
        $set = $this->set($table);
        $set['add']->execute([$email]);
    }

    /** Drops every temporary table. Closing the connection would too; this doesn't wait for that. Never throws. */
    public function close(): void
    {
        // Two lists, never merged: a member table and a scoped set can have the same name.
        foreach ([$this->sets, $this->scoped] as $sets) {
            foreach ($sets as $set) {
                try {
                    $this->own->exec($this->sqlite
                        ? "DROP TABLE IF EXISTS temp.`{$set['temp']}`"
                        : "DROP TEMPORARY TABLE IF EXISTS `{$set['temp']}`");
                } catch (\Throwable) {
                    // Gone with the connection, at the latest.
                }
            }
        }
        $this->sets   = [];
        $this->scoped = [];
    }

    /**
     * The definition and index prefix a temporary column gets to compare like $table's
     * $column: copied from INFORMATION_SCHEMA.COLUMNS on MySQL and MariaDB (copyOf()),
     * plain TEXT on SQLite.
     *
     * @return array{0: string, 1: string}
     * @throws \RuntimeException if the column can't be read or copied
     */
    private function columnCopy(string $table, string $column): array
    {
        if ($this->sqlite) {
            return ['TEXT', ''];
        }
        $st = $this->own->prepare(
            "SELECT DATA_TYPE, CHARACTER_MAXIMUM_LENGTH, CHARACTER_SET_NAME, COLLATION_NAME
               FROM INFORMATION_SCHEMA.COLUMNS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND COLUMN_NAME = :c"
        );
        if ($st === false || !$st->execute(['t' => $table, 'c' => $column])) {
            throw new ImportFailure("Luster couldn't read the {$column} column of {$table}.");
        }
        $found = $st->fetch(PDO::FETCH_ASSOC);
        $st->closeCursor();
        if (!is_array($found)) {
            throw new ImportFailure("{$table} has no {$column} column.");
        }

        return self::copyOf(
            strtolower((string) $found['DATA_TYPE']),
            $found['CHARACTER_MAXIMUM_LENGTH'] === null ? null : (int) $found['CHARACTER_MAXIMUM_LENGTH'],
            $found['CHARACTER_SET_NAME'] === null ? null : (string) $found['CHARACTER_SET_NAME'],
            $found['COLLATION_NAME'] === null ? null : (string) $found['COLLATION_NAME'],
            $table,
        );
    }

    /** A temporary table name nothing else on this connection has. */
    private function nextName(): string
    {
        return 'luster_match_' . $this->tag . '_' . $this->made++;
    }

    /** @return array{temp: string, has: \PDOStatement, add: \PDOStatement} */
    private function scopedSet(string $set): array
    {
        if (!isset($this->scoped[$set])) {
            throw new \LogicException("Addresses in {$set} aren't being matched (trackScoped() it first).");
        }
        return $this->scoped[$set];
    }

    /**
     * Makes $table's temporary table and prepares the two statements asked of it.
     * $real: $table is there now, so has() asks it as well.
     *
     * @param string $index What goes in INDEX (...) after the column: '' or a prefix length like '(191)'
     */
    private function makeSet(string $table, bool $real, string $definition, string $index): void
    {
        $temp = $this->nextName();
        if ($this->sqlite) {
            $this->own->exec("CREATE TEMP TABLE `{$temp}` (`id` INTEGER PRIMARY KEY, `email` {$definition} NULL)");
            $this->own->exec("CREATE INDEX temp.`{$temp}_email` ON `{$temp}` (`email`)");
        } else {
            // A primary key of its own: some hosts require one on every table they make.
            $this->own->exec(
                "CREATE TEMPORARY TABLE `{$temp}` (`id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, `email` {$definition} NULL, INDEX `email` (`email`{$index}))"
            );
        }

        $has = $real
            ? $this->own->prepare("SELECT 1 FROM `{$table}` WHERE email = ? UNION ALL SELECT 1 FROM `{$temp}` WHERE email = ? LIMIT 1")
            : $this->own->prepare("SELECT 1 FROM `{$temp}` WHERE email = ? LIMIT 1");
        $add = $this->own->prepare("INSERT INTO `{$temp}` (`email`) VALUES (?)");
        if ($has === false || $add === false) {
            throw new ImportFailure("Luster couldn't prepare its address checks for {$table}.");
        }
        $this->sets[$this->key($table)] = ['temp' => $temp, 'real' => $real, 'has' => $has, 'add' => $add];
    }

    /** @return array{temp: string, real: bool, has: \PDOStatement, add: \PDOStatement} */
    private function set(string $table): array
    {
        $key = $this->key($table);
        if (!isset($this->sets[$key])) {
            throw new \LogicException("Addresses in {$table} aren't being matched (track() it first).");
        }
        return $this->sets[$key];
    }

    /**
     * How the database tells two table names apart: as they're written, or ignoring
     * capitals where it does (SQLite always; MySQL and MariaDB unless
     * lower_case_table_names is 0), so every spelling of one table is one set.
     *
     * @throws \LogicException   if $table isn't a name Luster puts in SQL
     * @throws \RuntimeException if the database won't say which rule it follows
     */
    private function key(string $table): string
    {
        self::assertName($table);
        if ($this->namesIgnoreCase === null) {
            if ($this->sqlite) {
                $this->namesIgnoreCase = true;
            } else {
                $st   = $this->own->query('SELECT @@lower_case_table_names');
                $rule = $st === false ? false : $st->fetchColumn();
                if ($rule === false) {
                    throw new ImportFailure("Luster couldn't tell whether this database ignores capitals in table names.");
                }
                $this->namesIgnoreCase = (int) $rule !== 0;
            }
        }
        return $this->namesIgnoreCase ? strtolower($table) : $table;
    }

    /**
     * The temporary column's definition for an email column of this type, and its
     * index's prefix length, if it needs one (longer than INDEX_CHARACTERS, or a TEXT
     * or BLOB type, which only take a prefix). An index prefix doesn't change what `=`
     * finds: the database still compares the whole value.
     *
     * @return array{0: string, 1: string}
     * @throws ImportFailure for a type, character set or collation this can't copy
     */
    private static function copyOf(string $type, ?int $length, ?string $charset, ?string $collation, string $table): array
    {
        $character = in_array($type, self::CHARACTER_TYPES, true);
        if (!$character && !in_array($type, self::BINARY_TYPES, true)) {
            throw new ImportFailure("Luster can't compare addresses in {$table}: its email column is a {$type} column.");
        }

        $sized = in_array($type, self::SIZED_TYPES, true);
        if ($sized && ($length === null || $length < 1 || $length > 65535)) {
            throw new ImportFailure("Luster can't compare addresses in {$table}: its email column has no usable length.");
        }
        $definition = strtoupper($type) . ($sized ? "({$length})" : '');

        if ($character) {
            foreach ([$charset, $collation] as $name) {
                if ($name === null || preg_match('/^[a-zA-Z0-9_]+$/', $name) !== 1) {
                    throw new ImportFailure("Luster can't compare addresses in {$table}: it couldn't tell how its email column compares them.");
                }
            }
            $definition .= " CHARACTER SET {$charset} COLLATE {$collation}";
        }

        $limit = $character ? self::INDEX_CHARACTERS : self::INDEX_BYTES;
        $index = $sized && $length <= $limit ? '' : "({$limit})";
        return [$definition, $index];
    }

    /** Table names go into the SQL itself, so only letters, digits and _ pass. */
    private static function assertName(string $name): void
    {
        if (preg_match('/^[a-zA-Z0-9_]+$/', $name) !== 1) {
            throw new \LogicException("'{$name}' isn't a table name Luster can match addresses in.");
        }
    }
}
