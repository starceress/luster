<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Lets only one run read the network update feeds at a time, even one stuck on
 a slow address lookup that has outlived its turn.
*/

declare(strict_types=1);

namespace Luster\Support\NetworkUpdates;

use Luster\Core\Database;

/**
 * A MySQL named lock, one per install, taken without waiting.
 *
 * The timer claim (SettingClaim) only says whose turn it is; it can't stop a run that
 * started earlier and is still going. This can: the lock belongs to the run's database
 * connection, so it's held for as long as that run lives, stuck or not, and the server
 * lets go of it when the connection closes, a crash included.
 *
 * - take(): GET_LOCK(name, 0). Anything but a clear yes (busy, an error) is false:
 *   another run is working, or there's no lock to be had, and either way this run does
 *   nothing.
 * - stillHeld(): asked before storing each page and before sending. A run whose
 *   connection was dropped while it waited has lost the lock, and must stop without
 *   writing. A failed check counts as not held.
 */
final class FeedRunLock
{
    private bool $held = false;

    /** The own-listings email's lock (OwnListingsEmail): the same kind of lock, its own name. */
    public const EMAIL_PREFIX = 'lstr_e_';

    /**
     * @param string $installId Keeps two installs on one server apart: GET_LOCK() is server-wide.
     * @param string $prefix    Which lock: the feed run's ('lstr_w_') unless another job asks for its own.
     */
    public function __construct(
        private readonly Database $db,
        private readonly string $installId,
        private readonly string $prefix = 'lstr_w_',
    ) {}

    public function lockName(): string
    {
        return $this->prefix . substr(hash('sha256', $this->installId), 0, 40);
    }

    public function take(): bool
    {
        try {
            $stmt = $this->db->prepare('SELECT GET_LOCK(?, 0)');
            $stmt->execute([$this->lockName()]);
            $answer = $stmt->fetchColumn();
            $stmt->closeCursor();
        } catch (\PDOException) {
            return false;
        }

        $this->held = $answer !== null && $answer !== false && (string) $answer === '1';

        return $this->held;
    }

    public function stillHeld(): bool
    {
        if (!$this->held) {
            return false;
        }

        try {
            $stmt = $this->db->prepare('SELECT IS_USED_LOCK(?) = CONNECTION_ID()');
            $stmt->execute([$this->lockName()]);
            $answer = $stmt->fetchColumn();
            $stmt->closeCursor();
        } catch (\PDOException) {
            return false;
        }

        return $answer !== null && $answer !== false && (int) $answer === 1;
    }

    public function release(): void
    {
        if (!$this->held) {
            return;
        }
        $this->held = false;

        try {
            $stmt = $this->db->prepare('SELECT RELEASE_LOCK(?)');
            $stmt->execute([$this->lockName()]);
            $stmt->closeCursor();
        } catch (\PDOException) {
            // The lock goes when the connection closes, so this changes nothing.
        }
    }
}
