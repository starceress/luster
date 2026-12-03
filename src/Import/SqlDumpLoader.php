<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Loads a mysqldump .sql file into temporary tables so import
 adapters can run against the dump data without a live source
 database. Only CREATE TABLE, INSERT and REPLACE INTO statements are executed;
 all other SQL (DROP, ALTER, SET, GRANT, etc.) is silently
 discarded for security. Table names are prefixed to avoid
 collisions, and cleanup() drops them all after the import.
 While it loads, the connection is as loose as mysqldump's own
 header makes it, so an old dump's 0000-00-00 dates aren't refused.
 Rows it can't load are counted (refusedRows()), so the import
 pages can say so instead of losing them without a word.
*/

declare(strict_types=1);

namespace Luster\Import;

/**
 * Loads a mysqldump .sql file into temporary tables so import adapters can run
 * queries against the dump data without a live source database connection.
 *
 * Only CREATE TABLE (column-definition form) and INSERT/REPLACE INTO … VALUES
 * (literal-only) statements are executed; every other SQL statement (DROP, ALTER, SET, GRANT,
 * etc.) is silently discarded for security. Table names are prefixed to avoid
 * collisions with Luster's own tables. cleanup() drops all temp tables created
 * by a previous load() call.
 */
final class SqlDumpLoader
{
    /** Maximum allowed file size in bytes (50 MB). */
    public const MAX_FILE_BYTES = 52_428_800;

    private const ALLOWED_MIME = ['text/plain', 'text/x-sql', 'application/sql', 'application/x-sql'];

    /**
     * The start of a CREATE TABLE: the words before the table's name (group 1), then
     * the name (group 2), with its quotes if it has them. The same pattern finds the
     * table and puts the temp prefix on it (prefixTargetTable()), so the two can't
     * disagree.
     */
    private const CREATE_HEADER = '/^(CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?)[`"]?([a-zA-Z0-9_]+)[`"]?/i';

    /** The start of an INSERT [IGNORE] INTO or REPLACE INTO, the same way. */
    private const INSERT_HEADER = '/^((?:INSERT\s+(?:IGNORE\s+)?|REPLACE\s+)INTO\s+)[`"]?([a-zA-Z0-9_]+)[`"]?/i';

    /** Rows the last load() couldn't put in. See refusedRows(). */
    private int $refusedRows = 0;

    // -----------------------------------------------------------------------
    // Public API
    // -----------------------------------------------------------------------

    /**
     * Validates and loads a .sql dump file into $pdo under $tempPrefix.
     *
     * @return string[] Original (un-prefixed) table names that were successfully created.
     * @throws \RuntimeException on validation failure or fatal parse/exec error.
     */
    public function load(string $filePath, \PDO $pdo, string $tempPrefix): array
    {
        $this->refusedRows = 0;
        $this->validateFile($filePath);

        $content = file_get_contents($filePath);
        if ($content === false) {
            throw new ImportFailure('Could not read the uploaded SQL file.');
        }

        $statements = $this->splitStatements($content);

        $modeToRestore = $this->loosenSqlMode($pdo);
        try {
            $createdTables = $this->runStatements($statements, $pdo, $tempPrefix);
        } finally {
            $this->restoreSqlMode($pdo, $modeToRestore);
        }

        return array_unique($createdTables);
    }

    /**
     * How many rows from the last load() aren't in the loaded tables. The database
     * refuses a whole INSERT over one bad row (a repeated key, a table the file never
     * made, a statement cut short), and that's every row in it. An INSERT that isn't
     * plain values is skipped for safety, and an INSERT IGNORE can drop rows
     * quietly. All of them are counted here. mysqldump writes none of those, so a
     * whole file straight from it gives 0.
     */
    public function refusedRows(): int
    {
        return $this->refusedRows;
    }

    /**
     * @param string[] $statements
     * @return string[] Original names of the tables it made.
     * @throws \RuntimeException on an unsafe or failed CREATE TABLE.
     */
    private function runStatements(array $statements, \PDO $pdo, string $tempPrefix): array
    {
        $createdTables = [];
        // How many rows each table this load made holds so far, so a refused INSERT
        // can be checked for rows that went in anyway (see below).
        $held = [];

        foreach ($statements as $stmt) {
            $stmt = trim($stmt);
            if ($stmt === '') {
                continue;
            }

            if (preg_match(self::CREATE_HEADER, $stmt, $m)) {
                $origName = $m[2];

                // Only allow CREATE TABLE name (...) — the column definition must
                // start with an opening paren. Reject AS SELECT, LIKE, SELECT, and
                // any form that doesn't have a column-definition block.
                if (!preg_match('/^CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?[`"]?[a-zA-Z0-9_]+[`"]?\s*\(/i', $stmt)) {
                    throw new ImportFailure("Rejected unsafe CREATE TABLE for `{$origName}`: only CREATE TABLE name (...) is allowed.");
                }

                $prefixedSql = $this->prefixTargetTable($stmt, self::CREATE_HEADER, $tempPrefix);
                try {
                    $pdo->exec($prefixedSql);
                    $createdTables[] = $origName;
                    // ??=: a repeated CREATE TABLE IF NOT EXISTS keeps its rows.
                    $held[$origName] ??= 0;
                } catch (\PDOException $e) {
                    throw new ImportFailure("Failed to create table `{$origName}`", $e);
                }
                continue;
            }

            // REPLACE INTO is what mysqldump --replace writes for every row. In a table
            // this load just made it adds rows exactly as INSERT does, and it can only
            // ever touch these temp tables.
            if (preg_match(self::INSERT_HEADER, $stmt, $m)) {
                $origName = $m[2];
                // Every way out below without the rows going in adds them here.
                $rows = self::rowsIn($stmt);

                // Only allow INSERT ... VALUES (...) with literal-only tuples.
                // Reject INSERT ... SELECT and any function calls inside VALUES.
                if (!preg_match('/\bVALUES\s*\(/i', $stmt)) {
                    $this->refusedRows += $rows;
                    continue;
                }

                // Strip quoted strings from the VALUES block before safety checks,
                // so legitimate text like 'Star Trek (2009)' or 'KIM (Keep In Mind)'
                // does not trigger false positives. Only unquoted SQL structure is checked.
                // /s: an INSERT with a line break before VALUES has its values checked
                // too. Without it nothing was cut, and "VALUES (" read as a function call,
                // so the whole INSERT was skipped.
                $valuesBlock = (string) preg_replace('/^.*?\bVALUES\s*/is', '', $stmt);
                $stripped    = self::stripQuotedStrings($valuesBlock);

                // Reject subqueries and expressions: SELECT, variables (@), subquery parens
                if (preg_match('/\b(SELECT|CONCAT|IF|CASE|LOAD_FILE|BENCHMARK|SLEEP)\b/i', $stripped)) {
                    $this->refusedRows += $rows;
                    continue;
                }
                // Reject @variables (user-defined or system)
                if (preg_match('/@\w/', $stripped)) {
                    $this->refusedRows += $rows;
                    continue;
                }
                // Reject any function call pattern: word( in unquoted context
                if (preg_match('/[a-zA-Z_]\w*\s*\(/', $stripped)) {
                    $this->refusedRows += $rows;
                    continue;
                }

                $prefixedSql = $this->prefixTargetTable($stmt, self::INSERT_HEADER, $tempPrefix);
                try {
                    $added = $pdo->exec($prefixedSql);
                } catch (\PDOException) {
                    $added = false;
                }
                if ($added === false) {
                    // Refused. A MyISAM table, which old dumps usually make, keeps the
                    // rows before the bad one, so what went in is counted, not guessed.
                    // A table this load didn't make isn't there, so nothing went in.
                    $landed = 0;
                    if (isset($held[$origName])) {
                        $now = self::countRows($pdo, $tempPrefix . $origName);
                        if ($now !== null) {
                            $landed          = max(0, $now - $held[$origName]);
                            $held[$origName] = $now;
                        }
                    }
                    $this->refusedRows += max(0, $rows - $landed);
                } else {
                    if (isset($held[$origName])) {
                        // A REPLACE's count isn't how much the table grew (a row it
                        // replaces counts too, twice on MySQL), so the table is counted
                        // instead. A row the file itself replaced isn't refused: the file
                        // says that's how the table ends up.
                        $held[$origName] = preg_match('/^REPLACE\b/i', $stmt)
                            ? (self::countRows($pdo, $tempPrefix . $origName) ?? $held[$origName] + $added)
                            : $held[$origName] + $added;
                    }
                    if (preg_match('/^INSERT\s+IGNORE\b/i', $stmt)) {
                        // INSERT IGNORE skips a bad row instead of refusing, and only
                        // counts the rows it put in.
                        $this->refusedRows += max(0, $rows - $added);
                    }
                }
                continue;
            }

            // Any other way of adding rows (INSERT DELAYED, INSERT LOW_PRIORITY, REPLACE
            // without INTO) isn't run, and its rows are counted so they aren't lost
            // without a word. mysqldump writes none of these.
            if (preg_match('/^(?:INSERT|REPLACE)\b/i', $stmt)) {
                $this->refusedRows += self::rowsIn($stmt);
            }
            // All other statement types are silently discarded.
        }

        return $createdTables;
    }

    /**
     * Loads with the sql_mode mysqldump's own header sets, NO_AUTO_VALUE_ON_ZERO and
     * nothing else. Dumps from old servers hold 0000-00-00 dates and date columns that
     * default to it. A strict server refuses the column, and refuses a whole INSERT
     * over one of those dates, which in a dump is many rows. The importers turn those
     * dates into "no date" when they copy the rows over.
     *
     * Returns the connection's own mode to put back, or null when nothing was changed.
     */
    private function loosenSqlMode(\PDO $pdo): ?string
    {
        if ($pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) !== 'mysql') {
            return null;
        }

        $mode = $pdo->query('SELECT @@SESSION.sql_mode')->fetchColumn();
        if (!is_string($mode)) {
            return null;
        }

        $pdo->exec("SET SESSION sql_mode = 'NO_AUTO_VALUE_ON_ZERO'");

        return $mode;
    }

    private function restoreSqlMode(\PDO $pdo, ?string $mode): void
    {
        if ($mode === null) {
            return;
        }

        $pdo->prepare('SET SESSION sql_mode = :mode')->execute(['mode' => $mode]);
    }

    /**
     * Drops every temp table created by load(). Non-fatal per table — a failure
     * to drop one table does not prevent the others from being dropped.
     *
     * @param string[] $originalTableNames As returned by load().
     */
    public function cleanup(array $originalTableNames, string $tempPrefix, \PDO $pdo): void
    {
        foreach ($originalTableNames as $name) {
            $fullName = $tempPrefix . $name;
            try {
                $pdo->exec('DROP TABLE IF EXISTS `' . $fullName . '`');
            } catch (\PDOException) {
                // Non-fatal — log elsewhere if needed.
            }
        }
    }

    // -----------------------------------------------------------------------
    // Schema / source inference (static — usable without instantiation)
    // -----------------------------------------------------------------------

    /**
     * Infers the import source slug from a list of original table names.
     * Returns one of: 'enthusiast', 'listing-admin', 'fanupdate', 'codesort', 'unknown'.
     *
     * @param string[] $tables
     */
    public static function inferSource(array $tables): string
    {
        $set = array_flip($tables);

        if (isset($set['owned']) || isset($set['enth_fanlistings'])) {
            return 'enthusiast';
        }
        if (isset($set['main']) && (isset($set['members']) || isset($set['categories']))) {
            return 'listing-admin';
        }
        // Custom LA prefix: look for a table where {table}_members also exists (e.g. trex + trex_members)
        foreach ($tables as $tbl) {
            if (isset($set[$tbl . '_members']) && isset($set[$tbl . '_affiliates'])) {
                return 'listing-admin';
            }
        }
        if (isset($set['blog']) || isset($set['blog_category']) || isset($set['blog_catjoin'])) {
            return 'fanupdate';
        }
        if (isset($set['codes']) || isset($set['codes_codes'])) {
            return 'codesort';
        }

        return 'unknown';
    }

    /**
     * Infers the detailed schema variant string that matches what each adapter's
     * detectSchema() returns, so adapters can skip live detection.
     *
     * Returns one of: 'enthusiast_unprefixed', 'enthusiast_enth',
     *                 'listing_admin_3x', 'fanupdate', 'codesort_bare',
     *                 'codesort_prefixed', 'unknown'.
     *
     * @param string[] $tables
     */
    public static function inferSchemaVariant(array $tables): string
    {
        $set = array_flip($tables);

        if (isset($set['owned'])) {
            return 'enthusiast_unprefixed';
        }
        if (isset($set['enth_fanlistings'])) {
            return 'enthusiast_enth';
        }
        if (isset($set['main'])) {
            return 'listing_admin_3x';
        }
        if (isset($set['blog']) || isset($set['blog_category'])) {
            return 'fanupdate';
        }
        if (isset($set['codes'])) {
            return 'codesort_bare';
        }
        if (isset($set['codes_codes'])) {
            return 'codesort_prefixed';
        }

        return 'unknown';
    }

    // -----------------------------------------------------------------------
    // Validation
    // -----------------------------------------------------------------------

    /**
     * Validates the uploaded SQL file: checks it is readable, within size limits,
     * non-empty, and has an allowed plain-text MIME type.
     *
     * @throws \RuntimeException on any validation failure.
     */
    private function validateFile(string $filePath): void
    {
        if (!is_file($filePath) || !is_readable($filePath)) {
            throw new ImportFailure('Uploaded file is not readable.');
        }

        $size = filesize($filePath);
        if ($size === false || $size > self::MAX_FILE_BYTES) {
            $mb = round(self::MAX_FILE_BYTES / 1_048_576);
            throw new ImportFailure("SQL file exceeds the {$mb} MB size limit.");
        }
        if ($size === 0) {
            throw new ImportFailure('Uploaded SQL file is empty.');
        }

        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $mime  = $finfo->file($filePath);
        if (!in_array($mime, self::ALLOWED_MIME, true)) {
            throw new ImportFailure("Invalid file type ({$mime}). Upload a plain-text .sql file.");
        }
    }

    // -----------------------------------------------------------------------
    // SQL parsing
    // -----------------------------------------------------------------------

    /**
     * Splits a mysqldump file into individual SQL statements.
     * Handles multi-line statements and ignores comment lines.
     *
     * @return string[]
     */
    private function splitStatements(string $sql): array
    {
        $statements = [];
        $buffer     = '';
        $inString   = false;
        $stringChar = '';
        $len        = strlen($sql);

        for ($i = 0; $i < $len; $i++) {
            $ch = $sql[$i];

            // Handle string literals so we don't split on ; inside them.
            if ($inString) {
                $buffer .= $ch;
                if ($ch === '\\') {
                    // Escaped character — consume next char too.
                    if ($i + 1 < $len) {
                        $buffer .= $sql[++$i];
                    }
                } elseif ($ch === $stringChar) {
                    $inString = false;
                }
                continue;
            }

            // Detect string start.
            if ($ch === "'" || $ch === '"' || $ch === '`') {
                $inString   = true;
                $stringChar = $ch;
                $buffer    .= $ch;
                continue;
            }

            // Skip single-line comments (-- and #).
            if ($ch === '-' && isset($sql[$i + 1]) && $sql[$i + 1] === '-') {
                while ($i < $len && $sql[$i] !== "\n") {
                    $i++;
                }
                continue;
            }
            if ($ch === '#') {
                while ($i < $len && $sql[$i] !== "\n") {
                    $i++;
                }
                continue;
            }

            // Skip block comments /* ... */.
            if ($ch === '/' && isset($sql[$i + 1]) && $sql[$i + 1] === '*') {
                $i += 2;
                while ($i < $len - 1) {
                    if ($sql[$i] === '*' && $sql[$i + 1] === '/') {
                        $i += 2;
                        break;
                    }
                    $i++;
                }
                continue;
            }

            // Statement terminator.
            if ($ch === ';') {
                $stmt = trim($buffer);
                if ($stmt !== '') {
                    $statements[] = $stmt;
                }
                $buffer = '';
                continue;
            }

            $buffer .= $ch;
        }

        // Trailing statement without semicolon.
        $stmt = trim($buffer);
        if ($stmt !== '') {
            $statements[] = $stmt;
        }

        return $statements;
    }

    /**
     * How many rows one of this load's tables holds, or null when it can't be read.
     * $table is the dump's name (letters, digits and underscores only, from the
     * INSERT pattern) after the temp prefix.
     */
    private static function countRows(\PDO $pdo, string $table): ?int
    {
        try {
            $stmt = $pdo->query('SELECT COUNT(*) FROM `' . $table . '`');
            return $stmt === false ? null : (int) $stmt->fetchColumn();
        } catch (\PDOException) {
            return null;
        }
    }

    /**
     * How many rows an INSERT holds: one per bracketed group after VALUES, with text
     * in quotes left out first so a bracket in someone's name doesn't count. An
     * INSERT without VALUES counts as one.
     */
    private static function rowsIn(string $stmt): int
    {
        if (!preg_match('/\bVALUES\s*\(/i', $stmt)) {
            return 1;
        }

        $values = self::stripQuotedStrings((string) preg_replace('/^.*?\bVALUES\s*/is', '', $stmt));
        $rows   = 0;
        $depth  = 0;
        $len    = strlen($values);
        for ($i = 0; $i < $len; $i++) {
            if ($values[$i] === '(') {
                if ($depth === 0) {
                    $rows++;
                }
                $depth++;
            } elseif ($values[$i] === ')' && $depth > 0) {
                $depth--;
            }
        }

        return max(1, $rows);
    }

    /**
     * Replaces all single- and double-quoted string literals with empty quotes so
     * safety-check regexes only see unquoted SQL structure (no false positives from
     * data such as 'Star Trek (2009)' or 'KIM (Keep In Mind)').
     */
    private static function stripQuotedStrings(string $sql): string
    {
        $out       = '';
        $len       = strlen($sql);
        $inString  = false;
        $quote     = '';

        for ($i = 0; $i < $len; $i++) {
            $ch = $sql[$i];

            if ($inString) {
                if ($ch === '\\' && $i + 1 < $len) {
                    $i++;
                    continue;
                }
                if ($ch === $quote) {
                    if ($i + 1 < $len && $sql[$i + 1] === $quote) {
                        $i++;
                        continue;
                    }
                    $inString = false;
                    $out .= $quote;
                }
                continue;
            }

            if ($ch === "'" || $ch === '"') {
                $inString = true;
                $quote    = $ch;
                $out     .= $ch;
                continue;
            }

            $out .= $ch;
        }

        return $out;
    }

    /**
     * Puts the temp prefix on the one table a CREATE TABLE or INSERT is about, in the
     * statement's header ($header is the pattern that found it), and leaves the rest
     * of the statement exactly as the file has it.
     *
     * The whole statement used to be searched for the table's name, so a fan's
     * answer that mentioned it (`members`, or "FROM members") came out with the
     * prefix in it, and a column named like its table was renamed. The statements
     * this runs name their table once, at the start, so that's the only place
     * changed now. Nothing in the supported scripts' tables points at another table.
     *
     * @throws ImportFailure if the header can't be found, so the statement is never
     *                       run against an unprefixed table.
     */
    private function prefixTargetTable(string $stmt, string $header, string $tempPrefix): string
    {
        $count    = 0;
        $prefixed = preg_replace_callback(
            $header,
            static fn(array $m): string => $m[1] . '`' . $tempPrefix . $m[2] . '`',
            $stmt,
            1,
            $count,
        );

        if ($prefixed === null || $count !== 1) {
            throw new ImportFailure('Luster could not read a table name in the SQL file.');
        }

        return $prefixed;
    }
}
