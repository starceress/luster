<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 The lock that tells "still running" from "didn't finish". The request running an
 import holds a file lock, storage/cache/import_run_<token>.lock, from before its
 history row exists until the row is finalized, and the row keeps the token. The
 operating system lets go of a file lock when the process ends, however it ends
 (a fatal error, a timeout, the host killing it), so a page that finds a row still
 marked running can ask the lock which it is.
*/

declare(strict_types=1);

namespace Luster\Import;

final class ImportRunLock
{
    /** check(): the running request still holds it. */
    public const BUSY = 'busy';

    /** check(): nobody holds it; the caller holds it now, for the length of its callback. */
    public const FREE = 'free';

    /** check(): it couldn't tell (no token, no file, the lock didn't answer). */
    public const UNKNOWN = 'unknown';

    /** @param resource $handle */
    private function __construct(
        private readonly string $token,
        private readonly string $path,
        private mixed $handle,
    ) {}

    /**
     * Makes a new lock file named by a random token and holds it. Null when it
     * can't: the import still runs, its row just has no token, and a page can
     * never call it unfinished.
     */
    public static function take(string $dir): ?self
    {
        try {
            if (!is_dir($dir)) {
                return null;
            }
            $token  = bin2hex(random_bytes(16));
            $path   = self::path($dir, $token);
            $handle = fopen($path, 'x');
            if ($handle === false) {
                return null;
            }
            if (!flock($handle, LOCK_EX | LOCK_NB)) {
                fclose($handle);
                return null;
            }
            return new self($token, $path, $handle);
        } catch (\Throwable) {
            return null;
        }
    }

    /** The token the row keeps (lstr_import_runs.lease). */
    public function token(): string
    {
        return $this->token;
    }

    /**
     * Lets go and removes the file. Only the request that took it does this, once
     * its row is finalized (or couldn't be). Safe to call twice.
     */
    public function release(): void
    {
        if ($this->handle === null) {
            return;
        }
        try {
            flock($this->handle, LOCK_UN);
            fclose($this->handle);
        } catch (\Throwable) {
            // The process ending lets go of it anyway.
        }
        $this->handle = null;
        try {
            // On Windows a page still looking at it keeps the file; it's harmless
            // there, since nobody holds it and the row is final.
            if (is_file($this->path)) {
                unlink($this->path);
            }
        } catch (\Throwable) {
        }
    }

    /**
     * Asks the lock of a run whose row says it's still running, without waiting.
     *
     * - The lock would block, and only that: BUSY, the import is still running.
     * - Luster gets it: $whileFree runs while it's held (to read the row again, so a
     *   run that finished a moment ago shows how it ended), and FREE comes back
     *   with what it returned.
     * - Anything else (no token, no file, an error): UNKNOWN, and $whileFree still
     *   runs, without the lock, so a row finalized meanwhile is still found.
     *
     * The lock is only ever tried, never removed: only release() removes the file.
     *
     * @template T
     * @param callable(): T $whileFree
     * @return array{0: string, 1: T|null} the answer, and what $whileFree returned (null for BUSY)
     */
    public static function check(string $dir, string $token, callable $whileFree): array
    {
        if (preg_match('/^[0-9a-f]{32}$/', $token) !== 1) {
            return [self::UNKNOWN, $whileFree()];
        }
        $path = self::path($dir, $token);

        $handle = false;
        try {
            $handle = is_file($path) ? fopen($path, 'r') : false;
        } catch (\Throwable) {
            $handle = false;
        }
        if ($handle === false) {
            return [self::UNKNOWN, $whileFree()];
        }

        try {
            $wouldBlock = 0;
            if (flock($handle, LOCK_EX | LOCK_NB, $wouldBlock)) {
                try {
                    return [self::FREE, $whileFree()];
                } finally {
                    flock($handle, LOCK_UN);
                }
            }
            if ($wouldBlock === 1) {
                return [self::BUSY, null];
            }
            return [self::UNKNOWN, $whileFree()];
        } finally {
            fclose($handle);
        }
    }

    private static function path(string $dir, string $token): string
    {
        return rtrim($dir, '/\\') . '/import_run_' . $token . '.lock';
    }
}
