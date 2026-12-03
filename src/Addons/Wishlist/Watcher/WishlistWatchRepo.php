<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 The Wishlist Watcher's own rows: which wishes match which network update
 mentions, and the names an owner says a wish also goes by (or never does).
*/

declare(strict_types=1);

namespace Luster\Addons\Wishlist\Watcher;

use Luster\Core\Database;
use Luster\Support\NetworkUpdates\SubjectName;
use Luster\Support\SettingClaim;

/**
 * lstr_wishlist_watch_matches and lstr_wishlist_watch_names (Migration 120 /
 * WishlistAddon::install()).
 *
 * A match's delivery state (email_state) starts as 'undecided' for a sure match an
 * automatic check found, and 'not_needed' for everything else; WatchDelivery decides an
 * undecided one after the pass (or after a later one, when that pass failed). Cancelling
 * sets 'cancelled' with a reason, and only ever touches a match that's waiting.
 */
final class WishlistWatchRepo
{
    public const MATCHES = 'lstr_wishlist_watch_matches';
    public const NAMES   = 'lstr_wishlist_watch_names';

    public const ALIAS    = 'alias';
    public const NOT_THIS = 'not_this';

    /** Chunk size for IN (...) lists. */
    private const CHUNK = 500;

    public function __construct(private readonly Database $db) {}

    /**
     * The matches of these wishes, by wish, then by mention.
     *
     * @param list<int> $wishIds
     * @return array<int, array<int, array{id: int, kind: string, seen_at: ?int, emailed_at: ?int, email_state: string}>>
     */
    public function matchesFor(array $wishIds): array
    {
        $found = [];
        foreach (array_chunk(array_values(array_unique($wishIds)), self::CHUNK) as $chunk) {
            $marks = implode(', ', array_fill(0, count($chunk), '?'));
            $stmt  = $this->db->prepare(
                'SELECT id, wishlist_id, mention_id, kind, seen_at, emailed_at, email_state
                   FROM ' . self::MATCHES . " WHERE wishlist_id IN ({$marks})"
            );
            $stmt->execute($chunk);
            foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                $found[(int) $row['wishlist_id']][(int) $row['mention_id']] = [
                    'id'          => (int) $row['id'],
                    'kind'        => (string) $row['kind'],
                    'seen_at'     => $row['seen_at'] === null ? null : (int) $row['seen_at'],
                    'emailed_at'  => $row['emailed_at'] === null ? null : (int) $row['emailed_at'],
                    'email_state' => (string) $row['email_state'],
                ];
            }
        }

        return $found;
    }

    /**
     * A new match row, or null when the pair is already there: another matching pass
     * (a check, or a wish being saved) got there first, and its row stands. A sure match
     * an automatic check found is written 'undecided' in the same statement, so whether
     * it waits for an email is never lost to a failure between the insert and deciding.
     */
    public function insertMatch(int $wishId, int $mentionId, string $kind, int $now, string $foundBy, bool $seen): ?int
    {
        try {
            $this->db->prepare(
                'INSERT INTO ' . self::MATCHES . ' (wishlist_id, mention_id, kind, found_at, found_by, seen_at, email_state, cancel_reason)
                 VALUES (:wish, :mention, :kind, :now, :by, :seen, :state, \'\')'
            )->execute([
                'state'   => $foundBy === 'automatic' && in_array($kind, WatchMatchRules::SURE, true) ? 'undecided' : 'not_needed',
                'wish'    => $wishId,
                'mention' => $mentionId,
                'kind'    => $kind,
                'now'     => $now,
                'by'      => $foundBy,
                'seen'    => $seen ? $now : null,
            ]);
        } catch (\PDOException $e) {
            if (SettingClaim::isDuplicateKey($e)) {
                return null;
            }
            throw $e;
        }

        return (int) $this->db->pdo()->lastInsertId();
    }

    /**
     * Deletes a match that no longer matches, only while it's still neither seen nor
     * emailed (it may have become one since it was read). Whether it was deleted.
     */
    public function deleteUnlessKept(int $matchId): bool
    {
        $stmt = $this->db->prepare(
            'DELETE FROM ' . self::MATCHES . ' WHERE id = :id AND seen_at IS NULL AND emailed_at IS NULL'
        );
        $stmt->execute(['id' => $matchId]);

        return $stmt->rowCount() === 1;
    }

    /**
     * A match's new kind. With $reopen (an automatic check has just made it sure), it
     * also goes back to 'undecided' for WatchDelivery, like a new match, in the same
     * statement, so a failure can never leave it sure with nothing to decide it: unless
     * it has been seen, dismissed or emailed, or was found while the owner was looking.
     */
    public function updateKind(int $matchId, string $kind, bool $reopen = false): void
    {
        $state = $reopen
            ? ", email_state = CASE WHEN email_state = 'not_needed' AND found_by = 'automatic'
                    AND seen_at IS NULL AND dismissed_at IS NULL AND emailed_at IS NULL
                  THEN 'undecided' ELSE email_state END"
            : '';
        $this->db->prepare('UPDATE ' . self::MATCHES . " SET kind = :kind{$state} WHERE id = :id")
            ->execute(['kind' => $kind, 'id' => $matchId]);
    }

    /** A waiting email for this match won't be sent, for $reason. Anything not waiting is left as it is. */
    public function cancelWaiting(int $matchId, string $reason): void
    {
        $this->db->prepare(
            'UPDATE ' . self::MATCHES . " SET email_state = 'cancelled', cancel_reason = :reason
              WHERE id = :id AND email_state = 'waiting'"
        )->execute(['reason' => $reason, 'id' => $matchId]);
    }

    /**
     * Each listing's newest mention that isn't withdrawn: its status now (newest post
     * first, then the later mention). The Watcher page and the emails both go by it.
     *
     * @param list<string> $identities
     * @return array<string, int> identity_key => mention id
     */
    public function newestMentions(array $identities): array
    {
        $newest = [];
        $best   = [];
        foreach (array_chunk(array_values(array_unique($identities)), self::CHUNK) as $chunk) {
            $marks = implode(', ', array_fill(0, count($chunk), '?'));
            $stmt  = $this->db->prepare(
                "SELECT m.id, m.identity_key, p.published_at
                   FROM lstr_network_update_mentions m
                   JOIN lstr_network_update_posts p ON p.id = m.post_ref
                  WHERE m.withdrawn_at IS NULL AND m.identity_key IN ({$marks})"
            );
            $stmt->execute($chunk);
            foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                $key  = (string) $row['identity_key'];
                $rank = [(int) $row['published_at'], (int) $row['id']];
                if (!isset($best[$key]) || $rank > $best[$key]) {
                    $best[$key]   = $rank;
                    $newest[$key] = (int) $row['id'];
                }
            }
        }

        return $newest;
    }

    /**
     * Saves a name the owner gave a wish: ALIAS ("This is it", or the "Also known as"
     * box) or NOT_THIS. The same name twice is kept once.
     */
    public function addName(int $wishId, string $name, string $kind, int $now): void
    {
        if ($kind !== self::ALIAS && $kind !== self::NOT_THIS) {
            throw new \InvalidArgumentException('Unknown name kind: ' . $kind);
        }
        // Cut to the column first, so the hash is of the name that's actually stored.
        $name = trim($name);
        if (mb_strlen($name, 'UTF-8') > 255) {
            $name = rtrim(mb_substr($name, 0, 255, 'UTF-8'));
        }
        $norm = SubjectName::name($name);
        if ($norm === '') {
            return;
        }

        try {
            $this->db->prepare(
                'INSERT INTO ' . self::NAMES . ' (wishlist_id, name, name_hash, kind, created_at)
                 VALUES (:wish, :name, :hash, :kind, :now)'
            )->execute([
                'wish' => $wishId,
                'name' => $name,
                'hash' => hash('sha256', $norm),
                'kind' => $kind,
                'now'  => $now,
            ]);
        } catch (\PDOException $e) {
            if (!SettingClaim::isDuplicateKey($e)) {
                throw $e;
            }
        }
    }

    /**
     * Replaces a wish's aliases with $names (the "Also known as" box), leaving its
     * "Not this" names alone.
     *
     * @param list<string> $names
     */
    public function replaceAliases(int $wishId, array $names, int $now): void
    {
        $this->db->prepare('DELETE FROM ' . self::NAMES . ' WHERE wishlist_id = :wish AND kind = :kind')
            ->execute(['wish' => $wishId, 'kind' => self::ALIAS]);
        foreach ($names as $name) {
            $this->addName($wishId, $name, self::ALIAS, $now);
        }
    }

    /**
     * Each wish's names as written, by kind.
     *
     * @param list<int> $wishIds
     * @return array<int, array{alias: list<string>, not_this: list<string>}>
     */
    public function namesFor(array $wishIds): array
    {
        $found = [];
        foreach (array_chunk(array_values(array_unique($wishIds)), self::CHUNK) as $chunk) {
            $marks = implode(', ', array_fill(0, count($chunk), '?'));
            $stmt  = $this->db->prepare(
                'SELECT wishlist_id, name, kind FROM ' . self::NAMES . " WHERE wishlist_id IN ({$marks}) ORDER BY id"
            );
            $stmt->execute($chunk);
            foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                $wish = (int) $row['wishlist_id'];
                $found[$wish] ??= ['alias' => [], 'not_this' => []];
                $found[$wish][(string) $row['kind'] === self::ALIAS ? 'alias' : 'not_this'][] = (string) $row['name'];
            }
        }

        return $found;
    }

    /** Removes a wish's matches and names; nothing when the tables aren't there yet. */
    public function deleteForWish(int $wishId): void
    {
        foreach ([self::MATCHES, self::NAMES] as $table) {
            if ($this->db->tableExists($table)) {
                $this->db->prepare("DELETE FROM {$table} WHERE wishlist_id = :wish")->execute(['wish' => $wishId]);
            }
        }
    }
}
