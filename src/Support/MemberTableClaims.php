<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Keeps everything that decides who owns a member table in step. Making a table
 and recording it on a listing are two statements, and between them the table
 exists with no listing claiming it, which is what an import looks for when it
 adopts one. Holding this from the first check through the last write means
 nothing can land in that gap.
*/

declare(strict_types=1);

namespace Luster\Support;

use Luster\Core\Config;
use Luster\Core\Database;

/**
 * One named database lock per install.
 *
 * GET_LOCK() rather than a row or table lock, because a row lock can't cover a table
 * that doesn't exist yet. It belongs to the connection, so it goes if the request dies.
 *
 *  - Setting up a listing holds it from picking a name to recording it.
 *  - Renaming a listing's member table (Change Table Prefix) holds it from its
 *    first check to recording the new name, or to finding out what happened.
 *  - An import holds it for its whole run, because it decides which tables are free
 *    when it plans and only claims them later.
 *  - Anything but a clear yes throws MemberTablesBusy before the work starts.
 */
final class MemberTableClaims
{
    private const TIMEOUT_SECONDS = 5;

    /** @param string $installId Keeps two installs on one server apart: GET_LOCK() is server-wide. */
    public function __construct(
        private readonly Database $db,
        private readonly string $installId,
    ) {}

    public static function for(Database $db, Config $config): self
    {
        return new self($db, (string) $config->get('db_name', ''));
    }

    /**
     * Runs $work with the lock held.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     * @throws MemberTablesBusy if the lock can't be got. $work hasn't run.
     */
    public function run(callable $work): mixed
    {
        $this->acquire();
        try {
            return $work();
        } finally {
            $this->release();
        }
    }

    public function lockName(): string
    {
        return 'lstr_t_' . substr(hash('sha256', $this->installId), 0, 40);
    }

    /**
     * Whether this connection still holds the lock. Older MySQL silently drops a
     * named lock when the same connection takes another one, so work that takes more
     * locks while holding this one (an import taking address locks) checks it again
     * after each attempt.
     *
     * @throws \Throwable when it can't be checked, which must never count as held.
     */
    public function stillHeld(): bool
    {
        $stmt = $this->db->prepare('SELECT IS_USED_LOCK(?) = CONNECTION_ID()');
        $stmt->execute([$this->lockName()]);
        $answer = $stmt->fetchColumn();
        $stmt->closeCursor();

        return $answer !== null && $answer !== false && (int) $answer === 1;
    }

    private function acquire(): void
    {
        try {
            $stmt = $this->db->prepare('SELECT GET_LOCK(?, ?)');
            $stmt->execute([$this->lockName(), self::TIMEOUT_SECONDS]);
            $answer = $stmt->fetchColumn();
            $stmt->closeCursor();
        } catch (\PDOException $e) {
            throw new MemberTablesBusy($e);
        }

        if ((string) $answer !== '1') {
            throw new MemberTablesBusy();
        }
    }

    private function release(): void
    {
        try {
            $stmt = $this->db->prepare('SELECT RELEASE_LOCK(?)');
            $stmt->execute([$this->lockName()]);
            $stmt->closeCursor();
        } catch (\PDOException) {
            // The lock goes when the connection closes, so this changes nothing.
        }
    }
}
