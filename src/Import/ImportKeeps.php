<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 What an import keeps once it's done, so the old database stays connected for a
 while: the uploaded SQL file's staging tables, the picture ZIP and BellaBuffs'
 uploaded files. Each import's are named in a keep record with a lock of its own.
*/

declare(strict_types=1);

namespace Luster\Import;

/**
 * The keep records in storage/cache: import_keep_<handle>.json, each with its lock
 * file import_keep_<handle>.lock. The handle is 32 random hex characters, never a
 * run's ID, so a keep works when the run's history row couldn't be written.
 *
 * A record says whose it is (admin, source), the run it belongs to now (or none),
 * when it expires, and exactly which files and staging tables it holds. Never the
 * connection details: they stay in the session.
 *
 * Locks (the template import's pattern):
 * - A run holds its keep exclusively from before its importer starts until the
 *   record says how long it's kept, so nothing removes what it reads and nothing
 *   reads a record half-way through a change (writes replace the file in one step
 *   anyway). It takes it without waiting: a keep in use isn't run with.
 * - Anything else that uses a keep (Compare, the Preview) holds it shared, taken
 *   without waiting, after checking it's the same admin, source and run, it hasn't
 *   expired, and its files and tables are really there.
 * - Anything that removes one (expiry, Forget, a new import) takes it exclusively
 *   without waiting, reads the record again and checks again. When it can't get the
 *   lock it leaves the keep for later. A removal never runs while a save is left
 *   open on its connection: the DROP TABLE would commit it.
 * - The keeps' list has a lock of its own, import_keeps.lock. Making a keep and
 *   changing what a keep holds happen with it held, and so does anything that removes
 *   an upload no keep holds (the 24-hour sweeps, the session's own clean-ups:
 *   withNoneMade()), so a keep can never be made between their look at what's kept and
 *   their removal. It's waited for, a few seconds at most; nothing holding it ever
 *   waits for a keep's own lock.
 *
 * Only names made exactly like the wizard's are ever removed: a record naming
 * anything else is damaged, and is never used.
 */
final class ImportKeeps
{
    /** How long a keep lasts after each import (S5 = A: 2 hours). */
    public const KEEP_SECONDS = 2 * 3600;

    /** Why a keep can't be had: another request holds its lock. */
    public const BUSY = 'busy';

    /** There's no such keep (it was removed, or never made). */
    public const GONE = 'gone';

    /** Its time is up. */
    public const EXPIRED = 'expired';

    /** It's another admin's, or another source's. */
    public const NOT_YOURS = 'not_yours';

    /** It belongs to another run now. */
    public const OTHER_RUN = 'other_run';

    /** Something it names isn't there any more. */
    public const MISSING = 'missing';

    /** forget(): the keep and everything it named are gone now. */
    public const REMOVED = 'removed';

    /** forget(): a save is left open on the connection, so nothing was removed. */
    public const SAVE_OPEN = 'save_open';

    /** How old a leftover file (a lock with no record, a half-written record) must be before it's removed. */
    private const LEFTOVER_SECONDS = 24 * 3600;

    private const ZIP_NAME    = '/^import_zip_[0-9a-f]{16}\.zip$/';
    private const BB_NAME     = '/^import_bb_(?:approved|pending)_[0-9a-f]{16}\.txt$/';
    private const PREFIX_NAME = '/^lstr_tmp_[0-9a-f]{16}_$/';
    private const TABLE_NAME  = '/^[a-zA-Z0-9_]+$/';
    private const HANDLE      = '/^[0-9a-f]{32}$/';

    /** How long the keeps' list lock is waited for, at most, in seconds. */
    public const LIST_WAIT_SECONDS = 10;

    /**
     * @param string           $dir      Where the records and the files they name are (storage/cache)
     * @param \Closure(): int  $now      The time now; tests give their own
     * @param int              $listWait How long the keeps' list lock is waited for (tests give 0)
     */
    public function __construct(
        private readonly string $dir,
        private readonly \Closure $now,
        private readonly int $listWait = self::LIST_WAIT_SECONDS,
    ) {}

    public static function for(): self
    {
        return new self(LUSTER_BASE . '/storage/cache', static fn(): int => time());
    }

    public function now(): int
    {
        return ($this->now)();
    }

    public function dir(): string
    {
        return $this->dir;
    }

    // -------------------------------------------------------------------------
    // Making and using a keep
    // -------------------------------------------------------------------------

    /**
     * A new keep for an import that's about to run, held exclusively. It expires
     * KEEP_SECONDS from now until the run says otherwise. Made with the keeps' list
     * locked, once everything it would hold is checked to be there, so a sweep has either
     * finished (and anything it removed is MISSING) or sees the keep.
     *
     * MISSING: something it would hold is gone (a sweep removed a day-old upload). BUSY:
     * the list stayed locked (a sweep is still working). Null: it can't be kept (names
     * that aren't the wizard's, or its files couldn't be written: noted in the error
     * log), and the import tidies up after itself as it always did.
     *
     * @param array{files: list<string>, prefix: ?string, tables: list<string>} $things
     *        the files (names in this folder) and staging tables it holds
     */
    public function make(int $admin, string $source, string $connection, array $things, \PDO $pdo): ImportKeep|string|null
    {
        if (!self::thingsAreTheWizards($things)) {
            return null;
        }

        $list = $this->listLock();
        if ($list === null) {
            return self::BUSY;
        }
        try {
            if (!$this->thingsThere($things, $pdo)) {
                return self::MISSING;
            }

            $handle = bin2hex(random_bytes(16));
            $lock   = fopen($this->lockPath($handle), 'xb');
            if ($lock === false || !flock($lock, LOCK_EX)) {
                if ($lock !== false) {
                    fclose($lock);
                    $this->removeFile($this->lockPath($handle));
                }
                error_log('[Luster] Import: what this import reads can\'t be kept after it: Luster couldn\'t make its lock file in storage/cache.');
                return null;
            }

            $now    = $this->now();
            $record = [
                'admin'      => $admin,
                'source'     => $source,
                'run'        => null,
                'connection' => $connection,
                'made'       => $now,
                'expires'    => $now + self::KEEP_SECONDS,
                'files'      => array_values($things['files']),
                'prefix'     => $things['prefix'],
                'tables'     => array_values($things['tables']),
            ];

            $keep = new ImportKeep($handle, $lock, $record, true);
            if (!$this->write($handle, $record)) {
                $this->removeRecord($keep);
                error_log('[Luster] Import: what this import reads can\'t be kept after it: Luster couldn\'t write its record in storage/cache.');
                return null;
            }

            return $keep;
        } finally {
            self::unlock($list);
        }
    }

    /**
     * A keep a run has taken (takeForRun()) made to hold what this run reads too, before
     * the run starts: with the keeps' list locked, once everything in $things is checked
     * to be there, the record names what it named and $things (a picture ZIP uploaded
     * since the last run, say). So nothing the run reads is left to a sweep while it
     * runs. keepAfterRun() lets go of what the run no longer reads.
     *
     * True when it holds them now; MISSING when something in $things is gone (or is
     * another upload's tables: a keep holds one upload's, and a session's upload is its
     * keep's); BUSY when the list stayed locked; false when the record couldn't be
     * written (noted in the error log). Only with the keep held exclusively.
     *
     * @param array{files: list<string>, prefix: ?string, tables: list<string>} $things
     */
    public function alsoHold(ImportKeep $keep, array $things, \PDO $pdo): bool|string
    {
        if (!$keep->exclusive || !self::thingsAreTheWizards($things)) {
            return false;
        }
        $record = $keep->record();
        if ($things['prefix'] !== null && $record['prefix'] !== null && $things['prefix'] !== $record['prefix']) {
            return self::MISSING;
        }

        $list = $this->listLock();
        if ($list === null) {
            return self::BUSY;
        }
        try {
            if (!$this->thingsThere($things, $pdo)) {
                return self::MISSING;
            }
            $record['files']  = array_values(array_unique([...$record['files'], ...$things['files']]));
            $record['prefix'] = $record['prefix'] ?? $things['prefix'];
            $record['tables'] = array_values(array_unique([...$record['tables'], ...$things['tables']]));
            if (!$this->write($keep->handle, $record)) {
                error_log('[Luster] Import: what this import reads couldn\'t be added to its keep (Luster couldn\'t write its record in storage/cache).');
                return false;
            }
            $keep->changed($record);
            return true;
        } catch (\Throwable $e) {
            error_log('[Luster] Import: what this import reads couldn\'t be added to its keep: ' . $e::class . ': ' . $e->getMessage());
            return false;
        } finally {
            self::unlock($list);
        }
    }

    /**
     * Runs $work with the keeps' list locked, so no keep is made and none changes what it
     * holds meanwhile, and gives it what's kept then (stillKept()): for anything that
     * removes an upload no keep holds (the 24-hour sweeps, the session's own clean-ups).
     * Without the lock, a run could make its keep between the look and the removal.
     * Null, and $work never runs, when the list stays locked longer than it waits: what
     * it would have removed waits for the next time.
     *
     * @template T
     * @param \Closure(array{files: list<string>, prefixes: list<string>}): T $work
     * @return T|null
     */
    public function withNoneMade(\Closure $work): mixed
    {
        $list = $this->listLock();
        if ($list === null) {
            return null;
        }
        try {
            return $work($this->stillKept());
        } finally {
            self::unlock($list);
        }
    }

    /**
     * A keep for a run to use, held exclusively (taken without waiting), once it's
     * checked: this admin's and this source's, not expired, and everything it names
     * still there. Or why not (BUSY, GONE, EXPIRED, NOT_YOURS, MISSING).
     */
    public function takeForRun(string $handle, int $admin, string $source, \PDO $pdo): ImportKeep|string
    {
        return $this->take($handle, $admin, $source, null, $pdo, true);
    }

    /**
     * A keep for anything else to use (Compare, the Preview), held shared (taken without
     * waiting), once it's checked as takeForRun() does and, when $run is given, that it
     * still belongs to that run. Or why not (OTHER_RUN too).
     */
    public function use(string $handle, int $admin, string $source, ?int $run, \PDO $pdo): ImportKeep|string
    {
        return $this->take($handle, $admin, $source, $run, $pdo, false);
    }

    /**
     * The record as it is now, without any lock, for a page to say what's kept and
     * until when. Null when there's none, or it can't be read or is damaged.
     *
     * @return array<string, mixed>|null
     */
    public function read(string $handle): ?array
    {
        if (preg_match(self::HANDLE, $handle) !== 1) {
            return null;
        }
        $path = $this->recordPath($handle);
        $json = is_file($path) ? file_get_contents($path) : false;
        if ($json === false) {
            return null;
        }
        try {
            $record = json_decode($json, true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        return is_array($record) && self::isRecord($record) ? $record : null;
    }

    /**
     * The run's keep made ready to be kept: it belongs to $run now, holds $things, and
     * expires KEEP_SECONDS from now. Then its lock is let go. With the keeps' list
     * locked, the new record is saved first, and only then is what the old one named and
     * $things doesn't (a picture ZIP replaced since, say) removed. So a record that can't
     * be saved leaves everything as the old one promised (noted in the error log; a new
     * file it doesn't name is left to the 24-hour sweep), and so does a save left open
     * on $pdo, apart from the run and the time. Never throws.
     *
     * @param array{files: list<string>, prefix: ?string, tables: list<string>} $things
     * @return bool whether the record now says so (else it keeps what it said before)
     */
    public function keepAfterRun(ImportKeep $keep, ?int $run, array $things, \PDO $pdo): bool
    {
        $list = null;
        try {
            $old     = $keep->record();
            $record  = $old;
            $replace = self::thingsAreTheWizards($things) && self::noSaveLeftOpen($pdo);
            if ($replace) {
                $list = $this->listLock();
                $replace = $list !== null;
            }
            if ($replace) {
                $record['files']  = array_values($things['files']);
                $record['prefix'] = $things['prefix'];
                $record['tables'] = array_values($things['tables']);
            }
            $record['run']     = $run;
            $record['expires'] = $this->now() + self::KEEP_SECONDS;

            if (!$this->write($keep->handle, $record)) {
                error_log('[Luster] Import: how long this import\'s old database stays connected couldn\'t be noted (Luster couldn\'t write its record in storage/cache), so it keeps what it held before, as long as before.');
                return false;
            }
            $keep->changed($record);
            if ($replace) {
                $this->removeThings(self::thingsNotIn($old, $things), $pdo);
            }
            return true;
        } catch (\Throwable $e) {
            error_log('[Luster] Import: what the import keeps could not be noted: ' . $e::class . ': ' . $e->getMessage());
            return false;
        } finally {
            if ($list !== null) {
                self::unlock($list);
            }
            $keep->release();
        }
    }

    /**
     * Changes a keep this request holds exclusively: the run it belongs to and when it
     * expires (a run handing it on as it starts). Never throws.
     */
    public function handOn(ImportKeep $keep, ?int $run): bool
    {
        if (!$keep->exclusive) {
            return false;
        }
        try {
            $record            = $keep->record();
            $record['run']     = $run;
            $record['expires'] = $this->now() + self::KEEP_SECONDS;
            if (!$this->write($keep->handle, $record)) {
                error_log('[Luster] Import: the old database\'s keep couldn\'t be handed to this import (Luster couldn\'t write its record in storage/cache).');
                return false;
            }
            $keep->changed($record);
            return true;
        } catch (\Throwable $e) {
            error_log('[Luster] Import: what the import keeps could not be noted: ' . $e::class . ': ' . $e->getMessage());
            return false;
        }
    }

    // -------------------------------------------------------------------------
    // Removing
    // -------------------------------------------------------------------------

    /**
     * Removes this admin's keep now (Forget, or a new import), with everything it
     * names, if its lock can be had without waiting. REMOVED, GONE (nothing to remove),
     * NOT_YOURS, BUSY or SAVE_OPEN.
     */
    public function forget(string $handle, int $admin, \PDO $pdo): string
    {
        if (preg_match(self::HANDLE, $handle) !== 1
            || (!is_file($this->recordPath($handle)) && !is_file($this->lockPath($handle)))) {
            return self::GONE;
        }
        if (!self::noSaveLeftOpen($pdo)) {
            return self::SAVE_OPEN;
        }

        $keep = $this->lockForRemoval($handle);
        if ($keep === null) {
            return is_file($this->recordPath($handle)) ? self::BUSY : self::GONE;
        }
        $record = $this->read($handle);
        if ($record === null) {
            // Nothing (or nothing Luster can trust) to remove but the record itself.
            $this->removeRecord($keep);
            return self::GONE;
        }
        if ($record['admin'] !== $admin) {
            $keep->release();
            return self::NOT_YOURS;
        }

        $this->removeThings($record, $pdo);
        $this->removeRecord($keep);
        return self::REMOVED;
    }

    /**
     * Removes every keep whose time is up and nobody's using (its lock had without
     * waiting, then read again: still expired), and the leftovers of keeps that can't
     * be read. Never throws; a save left open on $pdo removes nothing.
     */
    public function removeExpired(\PDO $pdo): void
    {
        try {
            if (!self::noSaveLeftOpen($pdo)) {
                return;
            }
            $now = $this->now();
            foreach ($this->handles() as $handle) {
                $record = $this->read($handle);
                if ($record !== null && $record['expires'] > $now) {
                    continue;
                }
                if ($record === null && !$this->leftOver($handle)) {
                    continue;
                }

                $keep = $this->lockForRemoval($handle);
                if ($keep === null) {
                    continue;
                }
                clearstatcache();
                $record = $this->read($handle);
                if ($record !== null && $record['expires'] > $this->now()) {
                    $keep->release(); // handed on in the meantime
                    continue;
                }
                if ($record !== null) {
                    $this->removeThings($record, $pdo);
                }
                $this->removeRecord($keep);
            }
        } catch (\Throwable $e) {
            error_log('[Luster] Import: kept imports could not be tidied: ' . $e::class . ': ' . $e->getMessage());
        }
    }

    /**
     * Whether removeExpired() has anything to do: a keep past its time, or the leftovers
     * of one that can't be read. Only reads the folder and the records. Never throws.
     */
    public function hasExpired(): bool
    {
        try {
            $now = $this->now();
            foreach ($this->handles() as $handle) {
                $record = $this->read($handle);
                if ($record !== null ? $record['expires'] <= $now : $this->leftOver($handle)) {
                    return true;
                }
            }
        } catch (\Throwable $e) {
            error_log('[Luster] Import: kept imports could not be read: ' . $e::class . ': ' . $e->getMessage());
        }

        return false;
    }

    /**
     * What the keeps that are left hold (after removeExpired()), for the 24-hour sweeps
     * to leave alone: every live keep's, and an expired one's that someone's still
     * using. A keep whose record can't be read can't say, so it protects nothing.
     *
     * @return array{files: list<string>, prefixes: list<string>}
     */
    public function stillKept(): array
    {
        $files    = [];
        $prefixes = [];
        foreach ($this->handles() as $handle) {
            $record = $this->read($handle);
            if ($record === null) {
                continue;
            }
            array_push($files, ...$record['files']);
            if ($record['prefix'] !== null) {
                $prefixes[] = $record['prefix'];
            }
        }

        return ['files' => array_values(array_unique($files)), 'prefixes' => array_values(array_unique($prefixes))];
    }

    // -------------------------------------------------------------------------
    // Inside
    // -------------------------------------------------------------------------

    /** Lets go of a keep's lock (ImportKeep::release()). @param resource $lock */
    public static function unlock(mixed $lock): void
    {
        flock($lock, LOCK_UN);
        fclose($lock);
    }

    private function take(string $handle, int $admin, string $source, ?int $run, \PDO $pdo, bool $exclusive): ImportKeep|string
    {
        if (preg_match(self::HANDLE, $handle) !== 1) {
            return self::GONE;
        }
        $path = $this->lockPath($handle);
        $lock = is_file($path) ? fopen($path, 'rb') : false;
        if ($lock === false) {
            return self::GONE;
        }
        if (!flock($lock, ($exclusive ? LOCK_EX : LOCK_SH) | LOCK_NB)) {
            fclose($lock);
            return self::BUSY;
        }

        $keep   = null;
        $record = $this->read($handle);
        $why    = match (true) {
            $record === null                                              => self::GONE,
            $record['admin'] !== $admin || $record['source'] !== $source => self::NOT_YOURS,
            $record['expires'] <= $this->now()                            => self::EXPIRED,
            $run !== null && $record['run'] !== $run                      => self::OTHER_RUN,
            !$this->thingsThere($record, $pdo)                            => self::MISSING,
            default                                                       => null,
        };
        if ($why !== null) {
            self::unlock($lock);
            return $why;
        }

        return new ImportKeep($handle, $lock, $record, $exclusive);
    }

    /**
     * The keeps' list lock (import_keeps.lock, made the first time and never removed),
     * held exclusively: tried without waiting every 50 ms for up to $listWait seconds.
     * Null when it can't be had in that time, or can't be opened.
     *
     * @return resource|null
     */
    private function listLock(): mixed
    {
        $lock = fopen($this->dir . '/import_keeps.lock', 'cb');
        if ($lock === false) {
            return null;
        }
        $until = microtime(true) + $this->listWait;
        while (!flock($lock, LOCK_EX | LOCK_NB)) {
            if (microtime(true) >= $until) {
                fclose($lock);
                return null;
            }
            usleep(50_000);
        }

        return $lock;
    }

    /**
     * A keep's lock file held exclusively without waiting, for removing it, or null
     * while someone holds it. One without a lock file gets one here, so its removal
     * holds the lock like any other.
     */
    private function lockForRemoval(string $handle): ?ImportKeep
    {
        $path = $this->lockPath($handle);
        $lock = fopen($path, is_file($path) ? 'rb' : 'xb');
        if ($lock === false) {
            return null;
        }
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);
            return null;
        }

        return new ImportKeep($handle, $lock, [], true);
    }

    /**
     * Removes a keep's record, then its lock file once it's let go of (Windows can't
     * remove a file that's open). Only ever with the lock held exclusively.
     */
    private function removeRecord(ImportKeep $keep): void
    {
        $this->removeFile($this->recordPath($keep->handle));
        $this->removeFile($this->recordPath($keep->handle) . '.tmp');
        $keep->release();
        $this->removeFile($this->lockPath($keep->handle));
    }

    /**
     * Removes the files and staging tables a record names. Only ever with its lock held
     * exclusively and no save open on $pdo. Each that can't be removed is noted in the
     * error log and left for the 24-hour sweeps.
     *
     * @param array{files: list<string>, prefix: ?string, tables: list<string>} $things
     */
    private function removeThings(array $things, \PDO $pdo): void
    {
        foreach ($things['files'] as $name) {
            if (self::isFileName($name)) {
                $this->removeFile($this->dir . '/' . $name);
            }
        }
        if ($things['prefix'] === null || preg_match(self::PREFIX_NAME, $things['prefix']) !== 1) {
            return;
        }
        foreach ($things['tables'] as $table) {
            if (preg_match(self::TABLE_NAME, $table) !== 1) {
                continue;
            }
            try {
                $pdo->exec('DROP TABLE IF EXISTS `' . $things['prefix'] . $table . '`');
            } catch (\PDOException $e) {
                error_log('[Luster] Import: a kept table could not be removed: ' . $e->getMessage());
            }
        }
    }

    /** Whether every file and table a record names is there. */
    private function thingsThere(array $record, \PDO $pdo): bool
    {
        foreach ($record['files'] as $name) {
            if (!is_file($this->dir . '/' . $name)) {
                return false;
            }
        }
        if ($record['prefix'] === null) {
            return true;
        }
        foreach ($record['tables'] as $table) {
            try {
                $stmt = $pdo->query('SELECT 1 FROM `' . $record['prefix'] . $table . '` LIMIT 1');
                if ($stmt === false) {
                    return false;
                }
                $stmt->closeCursor();
            } catch (\PDOException) {
                return false;
            }
        }

        return true;
    }

    /**
     * What $record names that $things doesn't.
     *
     * @return array{files: list<string>, prefix: ?string, tables: list<string>}
     */
    private static function thingsNotIn(array $record, array $things): array
    {
        $samePrefix = $record['prefix'] === $things['prefix'];
        return [
            'files'  => array_values(array_diff($record['files'], $things['files'])),
            'prefix' => $record['prefix'],
            'tables' => $samePrefix ? array_values(array_diff($record['tables'], $things['tables'])) : $record['tables'],
        ];
    }

    /** Replaces a record in one step, so a reader never sees half of it. */
    private function write(string $handle, array $record): bool
    {
        $json = json_encode($record, JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            return false;
        }
        $path = $this->recordPath($handle);
        $temp = $path . '.tmp';
        if (file_put_contents($temp, $json) !== strlen($json)) {
            $this->removeFile($temp);
            return false;
        }
        if (!rename($temp, $path)) {
            $this->removeFile($temp);
            return false;
        }

        return true;
    }

    /** Whether a record with no readable record is old enough to be a leftover. */
    private function leftOver(string $handle): bool
    {
        $cutoff = $this->now() - self::LEFTOVER_SECONDS;
        foreach ([$this->recordPath($handle), $this->recordPath($handle) . '.tmp', $this->lockPath($handle)] as $path) {
            $written = is_file($path) ? filemtime($path) : false;
            if ($written !== false && $written > $cutoff) {
                return false;
            }
        }

        return true;
    }

    /** @return list<string> the handles of every keep's files in the folder */
    private function handles(): array
    {
        $names = is_dir($this->dir) ? scandir($this->dir) : false;
        if ($names === false) {
            return [];
        }
        $handles = [];
        foreach ($names as $name) {
            if (preg_match('/^import_keep_([0-9a-f]{32})\.(?:json|json\.tmp|lock)$/', $name, $m) === 1) {
                $handles[$m[1]] = true;
            }
        }

        return array_map('strval', array_keys($handles));
    }

    private function recordPath(string $handle): string
    {
        return $this->dir . '/import_keep_' . $handle . '.json';
    }

    private function lockPath(string $handle): string
    {
        return $this->dir . '/import_keep_' . $handle . '.lock';
    }

    private function removeFile(string $path): void
    {
        if (is_file($path) && !unlink($path)) {
            error_log('[Luster] Import: could not remove ' . basename($path));
        }
    }

    /** Whether a file name is one the wizard makes (a picture ZIP, a BellaBuffs upload). */
    public static function isFileName(string $name): bool
    {
        return preg_match(self::ZIP_NAME, $name) === 1 || preg_match(self::BB_NAME, $name) === 1;
    }

    /** @param array<string, mixed> $things */
    private static function thingsAreTheWizards(array $things): bool
    {
        if (!is_array($things['files'] ?? null) || !is_array($things['tables'] ?? null) || !array_key_exists('prefix', $things)) {
            return false;
        }
        foreach ($things['files'] as $name) {
            if (!is_string($name) || !self::isFileName($name)) {
                return false;
            }
        }
        if ($things['prefix'] === null) {
            return $things['tables'] === [];
        }
        if (!is_string($things['prefix']) || preg_match(self::PREFIX_NAME, $things['prefix']) !== 1) {
            return false;
        }
        foreach ($things['tables'] as $table) {
            if (!is_string($table) || preg_match(self::TABLE_NAME, $table) !== 1) {
                return false;
            }
        }

        return true;
    }

    /** Whether a decoded record is one Luster wrote, every name in it the wizard's. */
    private static function isRecord(array $record): bool
    {
        return is_int($record['admin'] ?? null)
            && is_string($record['source'] ?? null)
            && (($record['run'] ?? null) === null || is_int($record['run']))
            && is_string($record['connection'] ?? null)
            && is_int($record['made'] ?? null)
            && is_int($record['expires'] ?? null)
            && self::thingsAreTheWizards($record);
    }

    /**
     * Whether nothing is left half-saved on $pdo, rolling back first if it can (the
     * import page's rule: a DROP TABLE would commit it).
     */
    private static function noSaveLeftOpen(\PDO $pdo): bool
    {
        if ($pdo->inTransaction()) {
            try {
                $pdo->rollBack();
            } catch (\Throwable) {
            }
        }
        return !$pdo->inTransaction();
    }
}
