<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Your own listings at risk: the stored mentions that may be about them, and what W5
 keeps (found, dealt with, emailed, Not mine).
*/

declare(strict_types=1);

namespace Luster\Support\OwnListings;

use Luster\Core\Database;
use Luster\Support\NetworkUpdates\NetworkUpdatesRepo;
use Luster\Support\NetworkUpdates\SubjectName;
use Luster\Support\SettingClaim;

/**
 * lstr_own_listing_alerts and lstr_own_listing_not_mine (Migration 122), and reading
 * candidate mentions from the feed tables (Migration 120).
 *
 * An alert row is a listing, network and deciding mention W5 has shown or emailed,
 * never the listing's state: OwnListingsJudge works that out each time.
 */
final class OwnListingsRepo
{
    public const ALERTS   = 'lstr_own_listing_alerts';
    public const NOT_MINE = 'lstr_own_listing_not_mine';

    /** An alert row's email_state. */
    public const NOT_NEEDED = 'not_needed';
    public const WAITING    = 'waiting';
    public const SENT       = 'sent';
    public const CANCELLED  = 'cancelled';

    private const CHUNK = 400;

    /** The most apostrophes subjectHashes() tries every mix of (2^6 = 64 hashes). */
    private const MIX_LIMIT = 6;

    public function __construct(private readonly Database $db) {}

    /** Whether Migration 122 has made the tables. */
    public function ready(): bool
    {
        return $this->db->tableExists(self::ALERTS) && $this->db->tableExists(self::NOT_MINE);
    }

    /**
     * Each listing's candidate mentions on its network, not withdrawn, published since
     * $since and since it opened: by its address's hash, or by its subject's coarse
     * hash with no link (OwnListingsJudge checks the exact name).
     *
     * @param list<CheckedListing> $listings
     * @return array<int, list<ListingMention>> listing id => its candidates
     */
    public function candidates(array $listings, int $since): array
    {
        $bySubject = [];
        $byLink    = [];
        $squashed  = [];
        foreach ($listings as $listing) {
            foreach (self::subjectHashes($listing->subject) as $hash) {
                $bySubject[$hash] = true;
            }
            $long = self::squashedName($listing->subject);
            if ($long !== null) {
                $squashed[$long] = true;
            }
            $address = SubjectName::address($listing->url);
            if ($address !== '') {
                $byLink[hash('sha256', $address)] = true;
            }
        }

        $rows = [];
        foreach ([
            'm.subject_hash'                   => array_keys($bySubject),
            'm.link_hash'                      => array_keys($byLink),
            // The rare subject with more apostrophes than subjectHashes() mixes: by its
            // stored name with the spaces taken out, which both readings share.
            "REPLACE(m.subject_norm, ' ', '')" => array_keys($squashed),
        ] as $column => $values) {
            foreach (array_chunk($values, self::CHUNK) as $chunk) {
                $marks = implode(', ', array_fill(0, count($chunk), '?'));
                $stmt  = $this->db->prepare(
                    "SELECT m.id, m.post_ref, m.status, m.subject, m.subject_spellings, m.link_url, m.link_norm, m.group_label,
                            m.group_norm, m.section, m.deadline, p.network, p.post_id, p.url, p.title, p.categories,
                            p.published_at
                       FROM lstr_network_update_mentions m
                       JOIN lstr_network_update_posts p ON p.id = m.post_ref
                      WHERE m.withdrawn_at IS NULL AND p.published_at >= ? AND {$column} IN ({$marks})"
                );
                $stmt->execute([$since, ...$chunk]);
                foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                    $rows[(int) $row['id']] = $row;
                }
            }
        }

        $mentions = array_map(static fn(array $row): ListingMention => self::mention($row), array_values($rows));

        $found = [];
        foreach ($listings as $listing) {
            $found[$listing->id] = array_values(array_filter(
                $mentions,
                static fn(ListingMention $m): bool => $m->network === $listing->network
                    && ($listing->openedAt === null || $m->publishedAt >= $listing->openedAt),
            ));
        }

        return $found;
    }

    /**
     * The contexts each listing's owner said aren't theirs.
     *
     * @return array<int, array<string, list<string>>> listing id => network => context keys
     */
    public function notMine(): array
    {
        $found = [];
        foreach ($this->db->pdo()->query('SELECT fanlisting_id, network, context_key FROM ' . self::NOT_MINE)->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $found[(int) $row['fanlisting_id']][(string) $row['network']][] = (string) $row['context_key'];
        }

        return $found;
    }

    /** Not mine, once: a second click (or another tab) finds the row there and leaves it. */
    public function addNotMine(int $listingId, string $network, string $contextKey, string $label, int $now): void
    {
        try {
            $this->db->prepare(
                'INSERT INTO ' . self::NOT_MINE . ' (fanlisting_id, network, context_key, context_label, created_at)
                 VALUES (:id, :network, :ckey, :label, :now)'
            )->execute(['id' => $listingId, 'network' => $network, 'ckey' => $contextKey, 'label' => mb_substr($label, 0, 255, 'UTF-8'), 'now' => $now]);
        } catch (\PDOException $e) {
            if (!SettingClaim::isDuplicateKey($e)) {
                throw $e;
            }
        }
    }

    /**
     * The alert rows for these listings, by listing, network and mention.
     *
     * @return array<string, array{dismissed_at: ?int, email_state: string}> "listing|network|mention" => row
     */
    public function alerts(): array
    {
        $found = [];
        foreach ($this->db->pdo()->query('SELECT fanlisting_id, network, mention_id, dismissed_at, email_state FROM ' . self::ALERTS)->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $found[self::alertKey((int) $row['fanlisting_id'], (string) $row['network'], (int) $row['mention_id'])] = [
                'dismissed_at' => $row['dismissed_at'] === null ? null : (int) $row['dismissed_at'],
                'email_state'  => (string) $row['email_state'],
            ];
        }

        return $found;
    }

    public static function alertKey(int $listingId, string $network, int $mentionId): string
    {
        return $listingId . '|' . $network . '|' . $mentionId;
    }

    /** Notes a warning W5 has found, once (a row already there is left as it is). True when it's new. */
    public function recordFound(OwnWarning $warning, string $foundBy, int $now, string $emailState = self::NOT_NEEDED): bool
    {
        return $this->recordPair($warning->listingId, $warning->network, $warning->mentionId, $warning->kind, $foundBy, $now, $emailState);
    }

    /**
     * Notes a listing and a warning mention about it, once: the first time is the only
     * time its email state is chosen. True when it's new.
     */
    public function recordPair(int $listingId, string $network, int $mentionId, string $kind, string $foundBy, int $now, string $emailState = self::NOT_NEEDED): bool
    {
        try {
            $this->db->prepare(
                'INSERT INTO ' . self::ALERTS . ' (fanlisting_id, network, mention_id, kind, found_at, found_by, email_state)
                 VALUES (:id, :network, :mention, :kind, :now, :by, :state)'
            )->execute([
                'id' => $listingId, 'network' => $network, 'mention' => $mentionId,
                'kind' => $kind, 'now' => $now, 'by' => $foundBy, 'state' => $emailState,
            ]);
        } catch (\PDOException $e) {
            if (SettingClaim::isDuplicateKey($e)) {
                return false;
            }
            throw $e;
        }

        return true;
    }

    /**
     * The rows waiting for an email.
     *
     * @return list<array{id: int, fanlisting_id: int, network: string, mention_id: int, kind: string, found_at: int, dismissed_at: ?int, email_tries: int, email_last_try_at: ?int}>
     */
    public function waiting(): array
    {
        $stmt = $this->db->prepare(
            'SELECT id, fanlisting_id, network, mention_id, kind, found_at, dismissed_at, email_tries, email_last_try_at
               FROM ' . self::ALERTS . ' WHERE email_state = :state ORDER BY id'
        );
        $stmt->execute(['state' => self::WAITING]);

        return array_map(static fn(array $r): array => [
            'id'                => (int) $r['id'],
            'fanlisting_id'     => (int) $r['fanlisting_id'],
            'network'           => (string) $r['network'],
            'mention_id'        => (int) $r['mention_id'],
            'kind'              => (string) $r['kind'],
            'found_at'          => (int) $r['found_at'],
            'dismissed_at'      => $r['dismissed_at'] === null ? null : (int) $r['dismissed_at'],
            'email_tries'       => (int) $r['email_tries'],
            'email_last_try_at' => $r['email_last_try_at'] === null ? null : (int) $r['email_last_try_at'],
        ], $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /**
     * Rows still waiting become cancelled with $reason: these ids, or every waiting row
     * when $ids is null. Rows that left 'waiting' meanwhile are left alone.
     *
     * @param list<int>|null $ids
     */
    public function cancelWaiting(string $reason, ?array $ids = null): void
    {
        if ($ids === null) {
            $this->db->prepare('UPDATE ' . self::ALERTS . ' SET email_state = :cancelled, cancel_reason = :reason WHERE email_state = :waiting')
                ->execute(['cancelled' => self::CANCELLED, 'reason' => $reason, 'waiting' => self::WAITING]);
            return;
        }
        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            $marks = implode(', ', array_fill(0, count($chunk), '?'));
            $this->db->prepare('UPDATE ' . self::ALERTS . " SET email_state = ?, cancel_reason = ? WHERE email_state = ? AND id IN ({$marks})")
                ->execute([self::CANCELLED, $reason, self::WAITING, ...$chunk]);
        }
    }

    /**
     * Before an email is sent: each of these rows still waiting counts one more try, now,
     * and only those are returned (the email lists only them). Done first, so a request
     * that dies while sending leaves them waiting their retry time; a row that stopped
     * waiting meanwhile (cancelled by a switch-on's starting point, dealt with) is left
     * out, row by row.
     *
     * @param list<int> $ids
     * @return list<int> the rows claimed for this try
     */
    public function claimForTry(array $ids, int $now): array
    {
        $stmt = $this->db->prepare('UPDATE ' . self::ALERTS . ' SET email_tries = email_tries + 1, email_last_try_at = :now WHERE id = :id AND email_state = :waiting');
        $claimed = [];
        foreach ($ids as $id) {
            $stmt->execute(['now' => $now, 'id' => $id, 'waiting' => self::WAITING]);
            if ($stmt->rowCount() === 1) {
                $claimed[] = $id;
            }
        }

        return $claimed;
    }

    /**
     * After an email went: these rows are sent, whatever happened to them in between
     * (they were emailed).
     *
     * @param list<int> $ids
     */
    public function markSent(array $ids, int $now): void
    {
        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            $marks = implode(', ', array_fill(0, count($chunk), '?'));
            $this->db->prepare('UPDATE ' . self::ALERTS . " SET email_state = ?, cancel_reason = '', emailed_at = ? WHERE id IN ({$marks})")
                ->execute([self::SENT, $now, ...$chunk]);
        }
    }

    /**
     * "Dealt with it": the row for this warning is marked, made first when there isn't
     * one, and an email still waiting for it is cancelled (the owner has seen it).
     */
    public function dismiss(OwnWarning $warning, int $now): void
    {
        $this->recordFound($warning, 'dashboard', $now);
        $keys = ['id' => $warning->listingId, 'network' => $warning->network, 'mention' => $warning->mentionId];
        $this->db->prepare(
            'UPDATE ' . self::ALERTS . ' SET dismissed_at = :now
              WHERE fanlisting_id = :id AND network = :network AND mention_id = :mention AND dismissed_at IS NULL'
        )->execute(['now' => $now] + $keys);
        $this->db->prepare(
            'UPDATE ' . self::ALERTS . ' SET email_state = :cancelled, cancel_reason = :reason
              WHERE fanlisting_id = :id AND network = :network AND mention_id = :mention AND email_state = :waiting'
        )->execute(['cancelled' => self::CANCELLED, 'reason' => 'dismissed', 'waiting' => self::WAITING] + $keys);
    }

    /**
     * Before the feeds' own clean-up: rows whose mention is gone or older than the
     * retention, or whose listing is gone, so they never keep a mention forever.
     *
     * @param list<int> $listingIds Every owned listing there is now.
     */
    public function cleanUp(int $before, array $listingIds): void
    {
        $this->db->prepare(
            'DELETE FROM ' . self::ALERTS . '
              WHERE mention_id NOT IN (
                    SELECT m.id FROM lstr_network_update_mentions m
                      JOIN lstr_network_update_posts p ON p.id = m.post_ref
                     WHERE p.published_at >= :before)'
        )->execute(['before' => $before]);

        foreach ([self::ALERTS, self::NOT_MINE] as $table) {
            if ($listingIds === []) {
                $this->db->pdo()->exec("DELETE FROM {$table}");
                continue;
            }
            $stmt = $this->db->pdo()->query("SELECT DISTINCT fanlisting_id FROM {$table}");
            $gone = array_values(array_diff(array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN)), $listingIds));
            foreach (array_chunk($gone, self::CHUNK) as $chunk) {
                $marks = implode(', ', array_fill(0, count($chunk), '?'));
                $this->db->prepare("DELETE FROM {$table} WHERE fanlisting_id IN ({$marks})")->execute($chunk);
            }
        }
    }

    /** A listing being deleted: its rows go with it. Nothing before Migration 122. */
    public function deleteForListing(int $listingId): void
    {
        foreach ([self::ALERTS, self::NOT_MINE] as $table) {
            if ($this->db->tableExists($table)) {
                $this->db->prepare("DELETE FROM {$table} WHERE fanlisting_id = :id")->execute(['id' => $listingId]);
            }
        }
    }

    /**
     * Every stored subject_hash a mention whose name SubjectName::exact() reads as this
     * subject can have. exact() reads U+201A and U+201B as an apostrophe, but the stored
     * hash comes from name(), which drops an apostrophe and reads those two as a space:
     * so each apostrophe in the subject may have been either. Up to MIX_LIMIT apostrophes,
     * every mix; with more, all one way and all the other here, and every mix through
     * squashedName().
     *
     * @return list<string>
     */
    public static function subjectHashes(string $subject): array
    {
        $parts = explode("'", SubjectName::exact($subject));
        $gaps  = count($parts) - 1;

        $forms = [SubjectName::name($subject)];
        if ($gaps > self::MIX_LIMIT) {
            $forms[] = SubjectName::normalised(implode(' ', $parts));
        } else {
            for ($mask = 0; $mask < (1 << $gaps); $mask++) {
                $form = $parts[0];
                for ($i = 1; $i <= $gaps; $i++) {
                    $form .= (($mask >> ($i - 1)) & 1) === 1 ? ' ' : "'";
                    $form .= $parts[$i];
                }
                $forms[] = SubjectName::normalised($form);
            }
        }

        $hashes = [];
        foreach ($forms as $form) {
            if ($form !== '') {
                $hashes[hash('sha256', $form)] = true;
            }
        }

        return array_keys($hashes);
    }

    /**
     * For a subject with more than MIX_LIMIT apostrophes: its name() with the spaces taken
     * out, which every mix of readings shares (an apostrophe dropped or read as a space
     * differ only by a space). Null for any other subject.
     */
    public static function squashedName(string $subject): ?string
    {
        $exact = SubjectName::exact($subject);
        if (substr_count($exact, "'") <= self::MIX_LIMIT) {
            return null;
        }
        $squashed = str_replace(' ', '', SubjectName::normalised(str_replace("'", ' ', $exact)));

        return $squashed === '' ? null : $squashed;
    }

    /** @param array<string, mixed> $row */
    private static function mention(array $row): ListingMention
    {
        $categories = json_decode((string) ($row['categories'] ?? ''), true);

        return new ListingMention(
            (int) $row['id'],
            (int) $row['post_ref'],
            (int) $row['post_id'],
            (string) $row['network'],
            (string) $row['status'],
            (string) $row['subject'],
            NetworkUpdatesRepo::spellings($row['subject_spellings'] === null ? null : (string) $row['subject_spellings']),
            (string) $row['link_norm'],
            (string) $row['group_label'],
            (string) $row['group_norm'],
            (string) $row['section'],
            $row['deadline'] === null ? null : (string) $row['deadline'],
            is_array($categories) ? array_values(array_map('strval', array_filter($categories, 'is_string'))) : [],
            (int) $row['published_at'],
            (string) $row['url'],
            (string) $row['title'],
            (string) $row['link_url'],
        );
    }
}
