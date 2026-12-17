<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 The files behind Clean Up Countries: the list of what a preview would change, the
 second list Apply compares it with, and the lock that says one is in use.
*/

declare(strict_types=1);

namespace Luster\Support;

/**
 * One change list at a time per preview, in storage/cache (which no browser can open),
 * under a random handle (docs/PLAN_country-cleanup-2026-12-16.md):
 *
 * - country_cleanup_<handle>.csv        the list, which is also what the owner downloads
 * - country_cleanup_<handle>.check.csv  Apply's second list, while it compares the two
 * - country_cleanup_<handle>.lock       its lock: a file of its own, as ImportKeeps has,
 *                                       because Windows can't read a file that's locked
 *
 * Whoever uses a list holds its lock from before anything is checked until the last read:
 * shared for a download, exclusive for the preview that writes it and for Apply. The
 * files hold members' addresses, so removeExpired() takes away any left behind. It only
 * ever acts on a list whose lock it holds, so one in use is never taken, however old.
 */
final class CountryCleanupFiles
{
    /** How long a preview can be downloaded and applied. */
    public const LIFETIME = 3600;

    public const BUSY = 'busy';
    public const GONE = 'gone';

    private const HANDLE = '/^[0-9a-f]{32}$/';
    private const NAME   = '/^country_cleanup_([0-9a-f]{32})(?:\.check\.csv|\.csv|\.lock)$/';

    /**
     * @param (\Closure(): int)|null    $clock      Unix time; time() when null.
     * @param (\Closure(string): void)|null $beforeLock Tests only: called with a handle between
     *                                              choosing it for removal and taking its lock.
     */
    public function __construct(
        private readonly string $dir,
        private readonly ?\Closure $clock = null,
        private readonly ?\Closure $beforeLock = null,
    ) {}

    public function now(): int
    {
        return $this->clock !== null ? ($this->clock)() : time();
    }

    public function list(string $handle): string
    {
        return $this->path($handle, '.csv');
    }

    public function check(string $handle): string
    {
        return $this->path($handle, '.check.csv');
    }

    /**
     * A new handle with its lock held exclusively, for the preview to write its list under.
     *
     * @return array{0: string, 1: resource}
     * @throws \RuntimeException when the folder can't be written to
     */
    public function create(): array
    {
        $handle = bin2hex(random_bytes(16));
        $lock   = ExpectedFailure::run(fn (): mixed => fopen($this->path($handle, '.lock'), 'xb'));
        if ($lock === false) {
            throw new \RuntimeException('the lock file could not be made in storage/cache');
        }
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);
            throw new \RuntimeException('the new lock file could not be locked');
        }

        return [$handle, $lock];
    }

    /**
     * A list's lock, taken without waiting: BUSY while someone else has it, GONE when the
     * list isn't there any more (looked at again once the lock is held, because a removal
     * could have finished in between).
     *
     * @return resource|string
     */
    public function hold(string $handle, bool $exclusive): mixed
    {
        if (preg_match(self::HANDLE, $handle) !== 1) {
            return self::GONE;
        }
        $path = $this->path($handle, '.lock');
        $lock = ExpectedFailure::run(static fn (): mixed => fopen($path, 'rb'));
        if ($lock === false) {
            return self::GONE;
        }
        if (!flock($lock, ($exclusive ? LOCK_EX : LOCK_SH) | LOCK_NB)) {
            fclose($lock);
            return self::BUSY;
        }
        clearstatcache();
        if (!is_file($path) || !is_file($this->list($handle))) {
            self::release($lock);
            return self::GONE;
        }

        return $lock;
    }

    /** @param resource|null $lock */
    public static function release(mixed $lock): void
    {
        if (is_resource($lock)) {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * Removes a list whose lock is held exclusively: its files, then the lock file once
     * it's let go of (Windows can't remove a file that's open).
     *
     * @param resource $lock
     */
    public function remove(string $handle, mixed $lock): void
    {
        $this->delete($this->list($handle));
        $this->delete($this->check($handle));
        self::release($lock);
        $this->delete($this->path($handle, '.lock'));
    }

    /** Removes a list nobody is using. One in use is left for removeExpired(). */
    public function discard(string $handle): void
    {
        $lock = $this->hold($handle, true);
        if (is_resource($lock)) {
            $this->remove($handle, $lock);
        }
    }

    /**
     * Removes every list over an hour old that nobody is using, and what an interrupted
     * request left of one. Only names this class makes are ever looked at. A list's age is
     * its newest CSV's; the lock file's own age counts only when it's all that's left, so a
     * lock made here for a list that lost its own can't make the list look new. Never throws.
     */
    public function removeExpired(): void
    {
        try {
            foreach ($this->handles() as $handle) {
                if (!$this->expired($handle)) {
                    continue;
                }
                if ($this->beforeLock !== null) {
                    ($this->beforeLock)($handle);
                }
                $path = $this->path($handle, '.lock');
                $lock = ExpectedFailure::run(static fn (): mixed => fopen($path, is_file($path) ? 'rb' : 'xb'));
                if ($lock === false) {
                    continue;
                }
                if (!flock($lock, LOCK_EX | LOCK_NB)) {
                    fclose($lock);
                    continue;
                }
                if (!$this->expired($handle)) {
                    self::release($lock);
                    continue;
                }
                $this->remove($handle, $lock);
            }
        } catch (\Throwable $e) {
            error_log('[Luster] Clean Up Countries: old lists could not be tidied: ' . $e::class . ': ' . $e->getMessage());
        }
    }

    private function expired(string $handle): bool
    {
        clearstatcache();
        $times = [];
        foreach ([$this->list($handle), $this->check($handle)] as $path) {
            $at = is_file($path) ? filemtime($path) : false;
            if ($at !== false) {
                $times[] = $at;
            }
        }
        if ($times === []) {
            $lock = $this->path($handle, '.lock');
            $at   = is_file($lock) ? filemtime($lock) : false;
            if ($at === false) {
                return false;
            }
            $times[] = $at;
        }

        return max($times) < $this->now() - self::LIFETIME;
    }

    /** @return list<string> */
    private function handles(): array
    {
        $names   = is_dir($this->dir) ? scandir($this->dir) : false;
        $handles = [];
        foreach ($names === false ? [] : $names as $name) {
            if (preg_match(self::NAME, $name, $m) === 1) {
                $handles[$m[1]] = true;
            }
        }

        return array_map('strval', array_keys($handles));
    }

    private function path(string $handle, string $suffix): string
    {
        if (preg_match(self::HANDLE, $handle) !== 1) {
            throw new \InvalidArgumentException('Not a country cleanup handle.');
        }

        return $this->dir . '/country_cleanup_' . $handle . $suffix;
    }

    private function delete(string $path): void
    {
        if (is_file($path) && !ExpectedFailure::run(static fn (): bool => unlink($path))) {
            error_log('[Luster] Clean Up Countries: could not remove ' . basename($path));
        }
    }
}
