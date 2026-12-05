<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Stores the network update posts Luster has read, and every listing they
 mention, kept in step when a network edits a post. Also keeps each network's
 reading state (how far back it got, where it stopped, what went wrong).
*/

declare(strict_types=1);

namespace Luster\Support\NetworkUpdates;

use Luster\Core\Database;
use Luster\Support\SettingClaim;

/**
 * lstr_network_update_posts and lstr_network_update_mentions (Migration 120).
 *
 * Storing a post is one transaction:
 *  - read for the first time: the post and its mentions are inserted;
 *  - read again with the same read_hash: only last_read_at moves;
 *  - read again with a new read_hash (its body, title or categories changed, or the
 *    reading rules did): the post row is updated and its mentions reconciled by
 *    mention_key. A mention in both keeps its row and id (so its matches and their
 *    history stay), with its as-written fields refreshed (subject and link as
 *    written, section, deadline). One that's gone gets withdrawn_at; it's never
 *    deleted here, because something may point at it. One that's new is inserted.
 *    A withdrawn mention that comes back is the same row: withdrawn_at is cleared.
 *
 * A mention's other spellings (subject_spellings, Migration 122: "C#" kept with "C++")
 * are written with it and replaced whenever its post is read again; NULL when it has
 * none. Before Migration 122 has run, the column isn't there and they're left out.
 *
 * Text is cut to its column's width when stored; every key and hash is worked out
 * from the whole value first.
 */
final class NetworkUpdatesRepo
{
    public const RETENTION_DAYS = 180;

    /** lstr_site_settings.setting_value is a TEXT column. */
    public const MAX_SETTING_BYTES = 65535;

    /** Whether subject_spellings is there (Migration 122); null until asked. */
    private ?bool $hasSpellings = null;

    public function __construct(private readonly Database $db) {}

    /**
     * Set by Migration 122 (a time and a random part) until a check has read the stored
     * posts again with subject_spellings there; '' once it has.
     */
    public const READ_AGAIN = 'network_updates_read_again';

    /**
     * For a check of the feeds holding the run lock, before it reads: when Migration 122
     * asked (READ_AGAIN) and the column is there, every stored post is read again
     * (readAllAgain()), then the ask is cleared, unless it changed meanwhile (a newer ask
     * waits for the next check). While the column isn't there it stays asked. A failure
     * is thrown and leaves it asked. True when it did.
     *
     * Holding the run lock is what keeps it: a check that was already reading when the
     * migration ran, and stored posts without spellings, finishes before this runs.
     */
    public function readAgainIfAsked(): bool
    {
        $asked = SettingClaim::read($this->db, self::READ_AGAIN);
        if ($asked['value'] === null || $asked['value'] === '') {
            return false;
        }
        $this->hasSpellings = null;
        if (!$this->hasSpellings()) {
            return false;
        }

        self::readAllAgain($this->db->pdo());
        SettingClaim::take($this->db, self::READ_AGAIN, $asked, '');

        return true;
    }

    /**
     * Makes the next reading treat every stored post as unread, as a new reader version
     * does: every post's read hash is forgotten (so a post read again is reconciled),
     * and each network's saved reading state loses its reader versions (so page 1 is
     * asked for without validators and the refresh starts over within the look-back).
     * Plain SQL on the connection.
     */
    public static function readAllAgain(\PDO $pdo): void
    {
        $pdo->exec("UPDATE lstr_network_update_posts SET read_hash = ''");

        $read  = $pdo->prepare('SELECT setting_value FROM lstr_site_settings WHERE setting_key = ?');
        $write = $pdo->prepare('UPDATE lstr_site_settings SET setting_value = ? WHERE setting_key = ?');
        foreach (array_keys(UpdateFeeds::FEEDS) as $network) {
            $key = self::stateKey($network);
            $read->execute([$key]);
            $state = json_decode((string) $read->fetchColumn(), true);
            $read->closeCursor();
            if (!is_array($state)) {
                continue;
            }
            $state['read_version']       = 0;
            $state['validators_version'] = 0;
            $write->execute([(string) json_encode($state, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), $key]);
        }
    }

    /**
     * A mention's other spellings as stored: [] for NULL, empty or unreadable.
     *
     * @return list<string>
     */
    public static function spellings(?string $stored): array
    {
        if ($stored === null || $stored === '') {
            return [];
        }
        $list = json_decode($stored, true);

        return is_array($list) ? array_values(array_filter($list, 'is_string')) : [];
    }

    /** @return array{id: int, read_hash: string}|null */
    public function storedPost(string $network, int $postId): ?array
    {
        $stmt = $this->db->prepare('SELECT id, read_hash FROM lstr_network_update_posts WHERE network = :network AND post_id = :post');
        $stmt->execute(['network' => $network, 'post' => $postId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        $stmt->closeCursor();

        return $row === false ? null : ['id' => (int) $row['id'], 'read_hash' => (string) $row['read_hash']];
    }

    /** The newest publish time stored for $network, or null when nothing is. */
    public function newestPublished(string $network): ?int
    {
        $stmt = $this->db->prepare('SELECT MAX(published_at) FROM lstr_network_update_posts WHERE network = :network');
        $stmt->execute(['network' => $network]);
        $value = $stmt->fetchColumn();
        $stmt->closeCursor();

        return $value === null || $value === false ? null : (int) $value;
    }

    /** Notes that a post that hasn't changed was seen again. */
    public function touchPost(int $postRef, int $now): StoredPost
    {
        $this->db->prepare('UPDATE lstr_network_update_posts SET last_read_at = :now WHERE id = :id')
            ->execute(['now' => $now, 'id' => $postRef]);

        return new StoredPost($postRef, StoredPost::UNCHANGED);
    }

    public function storePost(UpdatePost $post, PostReading $reading, int $now): StoredPost
    {
        $hash = UpdatePostReader::readHash($post);
        $pdo  = $this->db->pdo();
        $this->hasSpellings();

        $pdo->beginTransaction();
        try {
            $stored = $this->storedPost($post->network, $post->postId);

            if ($stored === null) {
                $result = $this->insertPost($post, $reading, $hash, $now);
            } elseif ($stored['read_hash'] === $hash) {
                $result = $this->touchPost($stored['id'], $now);
            } else {
                $result = $this->reconcile($stored['id'], $post, $reading, $hash, $now);
            }

            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        return $result;
    }

    /**
     * Removes posts published before $before with their mentions, except mentions
     * something points at ($referencing: [table, column] pairs, each used only when
     * the table exists), and the posts those mentions belong to.
     *
     * @param list<array{0: string, 1: string}> $referencing
     * @return int Posts removed.
     */
    public function removeOld(int $before, array $referencing = []): int
    {
        $keep = [];
        foreach ($referencing as [$table, $column]) {
            $table  = $this->db->validatePrefix($table);
            $column = $this->db->validatePrefix($column);
            if ($this->db->tableExists($table)) {
                $keep[] = "id NOT IN (SELECT `{$column}` FROM `{$table}`)";
            }
        }

        $pdo = $this->db->pdo();
        $pdo->beginTransaction();
        try {
            $this->db->prepare(
                'DELETE FROM lstr_network_update_mentions
                  WHERE post_ref IN (SELECT id FROM lstr_network_update_posts WHERE published_at < :before)'
                . ($keep !== [] ? ' AND ' . implode(' AND ', $keep) : '')
            )->execute(['before' => $before]);

            $stmt = $this->db->prepare(
                'DELETE FROM lstr_network_update_posts
                  WHERE published_at < :before
                    AND NOT EXISTS (SELECT 1 FROM lstr_network_update_mentions m WHERE m.post_ref = lstr_network_update_posts.id)'
            );
            $stmt->execute(['before' => $before]);
            $removed = $stmt->rowCount();

            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        return $removed;
    }

    // -----------------------------------------------------------------------
    // Reading state
    // -----------------------------------------------------------------------

    /**
     * A network's saved reading state, or [] when there's none or it can't be read
     * as JSON. Throws when the database can't be read.
     *
     * @return array<string, mixed>
     */
    public function readState(string $network): array
    {
        $value = SettingClaim::read($this->db, self::stateKey($network))['value'];
        if ($value === null || $value === '') {
            return [];
        }

        $state = json_decode($value, true);

        return is_array($state) ? $state : [];
    }

    /**
     * @param array<string, mixed> $state
     * @throws \LengthException when it wouldn't fit lstr_site_settings.setting_value (TEXT, 65,535 bytes),
     *         before anything is written. UpdateFeeds keeps its states far below that.
     */
    public function saveState(string $network, array $state): void
    {
        $json = (string) json_encode($state, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        if (strlen($json) > self::MAX_SETTING_BYTES) {
            throw new \LengthException('The ' . $network . ' reading state is too big to save (' . strlen($json) . ' bytes).');
        }

        $this->saveSetting(self::stateKey($network), $json);
    }

    public function readSetting(string $key): ?string
    {
        return SettingClaim::read($this->db, $key)['value'];
    }

    /** Saves a setting, throwing when it can't (SiteSettingsRepo::set() keeps quiet). */
    public function saveSetting(string $key, string $value): void
    {
        $update = $this->db->prepare('UPDATE lstr_site_settings SET setting_value = :value WHERE setting_key = :key');
        $update->execute(['value' => $value, 'key' => $key]);
        if ($update->rowCount() === 1) {
            return;
        }

        try {
            $this->db->prepare('INSERT INTO lstr_site_settings (setting_key, setting_value) VALUES (:key, :value)')
                ->execute(['key' => $key, 'value' => $value]);
        } catch (\PDOException $e) {
            // The row is there (MySQL counts an UPDATE to the same value as no change).
            if (!SettingClaim::isDuplicateKey($e)) {
                throw $e;
            }
            $update->execute(['value' => $value, 'key' => $key]);
        }
    }

    public static function stateKey(string $network): string
    {
        if (!in_array($network, FeedReader::NETWORKS, true)) {
            throw new \InvalidArgumentException('Unknown network: ' . $network);
        }

        return 'network_updates_' . $network . '_read';
    }

    // -----------------------------------------------------------------------
    // Storing
    // -----------------------------------------------------------------------

    private function insertPost(UpdatePost $post, PostReading $reading, string $hash, int $now): StoredPost
    {
        $this->db->prepare(
            'INSERT INTO lstr_network_update_posts
                (network, post_id, title, url, categories, published_at, first_read_at, last_read_at, read_hash)
             VALUES (:network, :post, :title, :url, :categories, :published, :now, :now2, :hash)'
        )->execute([
            'network'    => $post->network,
            'post'       => $post->postId,
            'title'      => self::cut($post->title, 500),
            'url'        => self::cut($post->url, 500),
            'categories' => (string) json_encode($post->categories, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
            'published'  => $post->publishedAt,
            'now'        => $now,
            'now2'       => $now,
            'hash'       => $hash,
        ]);
        $postRef = (int) $this->db->pdo()->lastInsertId();

        $added      = [];
        $identities = [];
        foreach ($reading->mentions as $mention) {
            $added[]      = $this->insertMention($postRef, $post->network, $mention);
            $identities[] = $mention->identityKey($post->network);
        }

        return new StoredPost($postRef, StoredPost::NEW, $added, [], [], [], array_values(array_unique($identities)));
    }

    private function reconcile(int $postRef, UpdatePost $post, PostReading $reading, string $hash, int $now): StoredPost
    {
        $this->db->prepare(
            'UPDATE lstr_network_update_posts
                SET title = :title, url = :url, categories = :categories, published_at = :published,
                    last_read_at = :now, read_hash = :hash
              WHERE id = :id'
        )->execute([
            'title'      => self::cut($post->title, 500),
            'url'        => self::cut($post->url, 500),
            'categories' => (string) json_encode($post->categories, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
            'published'  => $post->publishedAt,
            'now'        => $now,
            'hash'       => $hash,
            'id'         => $postRef,
        ]);

        $stmt = $this->db->prepare('SELECT id, mention_key, identity_key, withdrawn_at FROM lstr_network_update_mentions WHERE post_ref = :ref');
        $stmt->execute(['ref' => $postRef]);
        $old = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $old[(string) $row['mention_key']] = $row;
        }

        $added = $withdrawn = $returned = $kept = $identities = [];
        $seen  = [];

        $spellings = $this->hasSpellings();
        $refresh   = $this->db->prepare(
            'UPDATE lstr_network_update_mentions
                SET subject = :subject, link_url = :link, section = :section, deadline = :deadline, withdrawn_at = NULL'
            . ($spellings ? ', subject_spellings = :spellings' : '') . '
              WHERE id = :id'
        );

        foreach ($reading->mentions as $mention) {
            $key = $mention->mentionKey();
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;

            if (isset($old[$key])) {
                $id = (int) $old[$key]['id'];
                $refresh->execute([
                    'subject'  => self::cut($mention->subject, 500),
                    'link'     => self::cut($mention->link, 1000),
                    'section'  => self::cut($mention->section, 500),
                    'deadline' => $mention->deadline,
                    'id'       => $id,
                ] + ($spellings ? ['spellings' => self::storedSpellings($mention)] : []));
                if ($old[$key]['withdrawn_at'] !== null) {
                    $returned[]   = $id;
                    $identities[] = (string) $old[$key]['identity_key'];
                } else {
                    $kept[] = $id;
                }
                continue;
            }

            $added[]      = $this->insertMention($postRef, $post->network, $mention);
            $identities[] = $mention->identityKey($post->network);
        }

        $withdraw = $this->db->prepare('UPDATE lstr_network_update_mentions SET withdrawn_at = :now WHERE id = :id');
        foreach ($old as $key => $row) {
            if (!isset($seen[$key]) && $row['withdrawn_at'] === null) {
                $withdraw->execute(['now' => $now, 'id' => (int) $row['id']]);
                $withdrawn[]  = (int) $row['id'];
                $identities[] = (string) $row['identity_key'];
            }
        }

        return new StoredPost($postRef, StoredPost::CHANGED, $added, $withdrawn, $returned, $kept, array_values(array_unique($identities)));
    }

    private function insertMention(int $postRef, string $network, UpdateMention $mention): int
    {
        $subjectNorm = $mention->subjectNorm();
        $linkNorm    = $mention->linkNorm();
        $groupNorm   = $mention->groupNorm();
        $spellings   = $this->hasSpellings();

        $this->db->prepare(
            'INSERT INTO lstr_network_update_mentions
                (post_ref, status, subject, subject_norm, subject_hash, link_url, link_norm, link_hash,
                 group_label, group_norm, section, deadline, mention_key, identity_key'
            . ($spellings ? ', subject_spellings' : '') . ')
             VALUES (:ref, :status, :subject, :subject_norm, :subject_hash, :link, :link_norm, :link_hash,
                 :group_label, :group_norm, :section, :deadline, :mention_key, :identity_key'
            . ($spellings ? ', :spellings' : '') . ')'
        )->execute(($spellings ? ['spellings' => self::storedSpellings($mention)] : []) + [
            'ref'          => $postRef,
            'status'       => $mention->status,
            'subject'      => self::cut($mention->subject, 500),
            'subject_norm' => self::cut($subjectNorm, 500),
            'subject_hash' => hash('sha256', $subjectNorm),
            'link'         => self::cut($mention->link, 1000),
            'link_norm'    => self::cut($linkNorm, 1000),
            'link_hash'    => $linkNorm === '' ? '' : hash('sha256', $linkNorm),
            'group_label'  => self::cut($mention->group, 255),
            'group_norm'   => self::cut($groupNorm, 255),
            'section'      => self::cut($mention->section, 500),
            'deadline'     => $mention->deadline,
            'mention_key'  => $mention->mentionKey(),
            'identity_key' => $mention->identityKey($network),
        ]);

        return (int) $this->db->pdo()->lastInsertId();
    }

    /** The spellings as they're stored: NULL for none, else a JSON list, each cut to the subject's width. */
    private static function storedSpellings(UpdateMention $mention): ?string
    {
        if ($mention->spellings === []) {
            return null;
        }

        return (string) json_encode(
            array_map(static fn(string $s): string => self::cut($s, 500), $mention->spellings),
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE,
        );
    }

    /** Whether Migration 122 has added subject_spellings; asked once, outside any transaction. */
    private function hasSpellings(): bool
    {
        if ($this->hasSpellings === null) {
            try {
                $this->db->pdo()->query('SELECT subject_spellings FROM lstr_network_update_mentions LIMIT 0');
                $this->hasSpellings = true;
            } catch (\PDOException) {
                $this->hasSpellings = false;
            }
        }

        return $this->hasSpellings;
    }

    private static function cut(string $text, int $length): string
    {
        return mb_strlen($text, 'UTF-8') > $length ? mb_substr($text, 0, $length, 'UTF-8') : $text;
    }
}
