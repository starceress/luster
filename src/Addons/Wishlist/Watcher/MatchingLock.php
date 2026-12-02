<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 One Wishlist Watcher matching pass at a time, so a pass never writes what it
 judged from a wish that another pass has since matched again.
*/

declare(strict_types=1);

namespace Luster\Addons\Wishlist\Watcher;

use Luster\Core\Database;

/**
 * A MySQL named lock per install, held by every matching pass from reading the wishes
 * to writing the match rows: a check's matching step, the instant match when a wish is
 * saved, and "This is it" / "Not this". A pass that starts while another is matching
 * waits for it (a pass takes about a second), then reads what's there now, so the
 * owner's saved wish is always judged as saved.
 *
 * GET_LOCK() waits up to TIMEOUT_SECONDS; anything but a clear yes throws
 * MatchingBusy before the work starts. It's released in a finally, and the server lets
 * go of it if the connection drops.
 */
final class MatchingLock
{
    public const TIMEOUT_SECONDS = 10;

    /** @param string $installId Keeps two installs on one server apart: GET_LOCK() is server-wide. */
    public function __construct(
        private readonly Database $db,
        private readonly string $installId,
    ) {}

    public function lockName(): string
    {
        return 'lstr_m_' . substr(hash('sha256', $this->installId), 0, 40);
    }

    /**
     * Runs $work holding the lock.
     *
     * @template T
     * @param callable(): T $work
     * @param float|null    $within The most seconds there are to wait (a run's time left);
     *                              under a second asks without waiting. Never more than
     *                              TIMEOUT_SECONDS.
     * @return T
     * @throws MatchingBusy when the lock can't be had; $work hasn't run.
     */
    public function run(callable $work, ?float $within = null): mixed
    {
        $wait = $within === null ? self::TIMEOUT_SECONDS : max(0, min(self::TIMEOUT_SECONDS, (int) floor($within)));

        try {
            $stmt = $this->db->prepare('SELECT GET_LOCK(?, ?)');
            $stmt->execute([$this->lockName(), $wait]);
            $answer = $stmt->fetchColumn();
            $stmt->closeCursor();
        } catch (\PDOException $e) {
            throw new MatchingBusy($e);
        }
        if ($answer === null || $answer === false || (string) $answer !== '1') {
            throw new MatchingBusy();
        }

        try {
            return $work();
        } finally {
            try {
                $release = $this->db->prepare('SELECT RELEASE_LOCK(?)');
                $release->execute([$this->lockName()]);
                $release->closeCursor();
            } catch (\PDOException) {
                // It goes when the connection closes.
            }
        }
    }
}
