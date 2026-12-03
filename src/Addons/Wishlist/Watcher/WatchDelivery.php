<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Which Wishlist Watcher matches wait for the owner's email, and which don't any
 more: one set of rules, used after every matching pass and right before an
 email goes out.
*/

declare(strict_types=1);

namespace Luster\Addons\Wishlist\Watcher;

use Luster\Core\Database;
use Luster\Support\NetworkUpdates\UpdateMention;

/**
 * A match's email_state: 'undecided' (a sure match an automatic check found, until the
 * pass after it decides), 'not_needed' (never emailed), 'waiting', 'sent' or
 * 'cancelled' with a cancel_reason. Only an undecided match can start waiting (Check
 * Now and saving a wish mean the owner is looking already).
 *
 * reasonAgainst() is the whole rule: null means the match may wait. Otherwise the
 * first of these that applies:
 *
 *   seen / dismissed  the owner has looked at it, or put it away
 *   wish_changed      its wish is Granted or gone, or the pair no longer matches
 *   weaker_match      it's only a possible match now
 *   withdrawn         the network took its mention out of the post
 *   superseded        its listing has a newer status (WishlistWatchRepo::newestMentions())
 *   switched_off      that kind of news (openings, at risk) is off, or isn't news at all
 *   repeat            the same wish was already emailed this listing's same status,
 *                     with no other status for the listing since
 *
 * A cancelled match only waits again when its reason was about other mentions
 * (withdrawn, superseded) and it was never emailed: an opening taken out of a post
 * and put back, or one whose "Moved" the network took out again. Seen, dismissed,
 * switched off and repeat stay as they are.
 */
final class WatchDelivery
{
    /** The reasons a cancelled email can come back from. */
    public const COMES_BACK = ['withdrawn', 'superseded'];

    private const CHUNK = 500;

    private const MATCH_COLUMNS = 'w.id, w.wishlist_id, w.mention_id, w.kind, w.found_by, w.seen_at, w.dismissed_at,
        w.email_state, w.cancel_reason, w.emailed_at, m.status, m.identity_key, m.withdrawn_at, p.published_at,
        l.id AS wish_exists, l.type AS wish_type';

    public function __construct(
        private readonly Database $db,
        private readonly WishlistWatchRepo $repo,
    ) {}

    /**
     * Brings delivery in line after a matching pass (run inside the same MatchingLock):
     *
     *  1. every 'undecided' match (a sure match an automatic check found; see
     *     WishlistWatchRepo::insertMatch()) waits when nothing is against it, and is
     *     'not_needed' otherwise. A pass that failed before deciding leaves them
     *     undecided, so the next pass, whichever it is, decides them;
     *  2. every waiting match is judged again, and cancelled with the reason;
     *  3. a match cancelled only because of other mentions (COMES_BACK) waits again once
     *     nothing is against it, and takes the newer reason when the rule now gives
     *     another one: one that's put back while that kind of news is off is switched
     *     off from then on, never waiting again when it's switched back on.
     *
     * @param array{email_open: bool, email_risk: bool} $settings
     */
    public function afterMatching(array $settings): void
    {
        $back = self::comesBackList();
        $rows = $this->rows("w.email_state IN ('undecided', 'waiting')
            OR (w.email_state = 'cancelled' AND w.cancel_reason IN ({$back}) AND w.emailed_at IS NULL)", []);
        if ($rows === []) {
            return;
        }

        $context = $this->context($rows);
        foreach ($rows as $row) {
            $reason = $this->reasonAgainst($row, $settings, $context);
            if ($row['email_state'] === 'undecided') {
                $reason === null
                    ? $this->startWaiting($row['id'], "email_state = 'undecided'")
                    : $this->notNeeded($row['id']);
            } elseif ($row['email_state'] === 'waiting') {
                if ($reason !== null) {
                    $this->repo->cancelWaiting($row['id'], $reason);
                }
            } elseif ($reason === null) {
                $this->startWaiting($row['id'], "email_state = 'cancelled' AND cancel_reason IN ({$back})");
            } elseif ($reason !== $row['cancel_reason']) {
                $this->recancel($row['id'], $row['cancel_reason'], $reason);
            }
        }
    }

    /**
     * The reason this match may not wait for an email, or null when it may.
     *
     * @param array<string, mixed> $row one of rows()'s
     * @param array{email_open: bool, email_risk: bool} $settings
     * @param array{newest: array<string, int>, sent: array<int, list<array{identity: string, status: string, rank: array{0: int, 1: int}}>>, statuses: array<string, list<array{status: string, rank: array{0: int, 1: int}}>>} $context
     */
    public function reasonAgainst(array $row, array $settings, array $context): ?string
    {
        if ($row['seen_at'] !== null) {
            return 'seen';
        }
        if ($row['dismissed_at'] !== null) {
            return 'dismissed';
        }
        if (!$row['wish_exists'] || $row['wish_type'] === 'granted' || $row['kind'] === WatchMatchRules::NO_LONGER) {
            return 'wish_changed';
        }
        if (!in_array($row['kind'], WatchMatchRules::SURE, true)) {
            return 'weaker_match';
        }
        if ($row['withdrawn_at'] !== null) {
            return 'withdrawn';
        }
        if (($context['newest'][$row['identity_key']] ?? null) !== $row['mention_id']) {
            return 'superseded';
        }
        $on = match ($row['status']) {
            UpdateMention::AVAILABLE => $settings['email_open'],
            UpdateMention::AT_RISK   => $settings['email_risk'],
            default                  => false,
        };
        if (!$on) {
            return 'switched_off';
        }
        foreach ($context['sent'][$row['wishlist_id']] ?? [] as $sent) {
            if ($sent['identity'] !== $row['identity_key'] || $sent['status'] !== $row['status']) {
                continue;
            }
            $since = false;
            foreach ($context['statuses'][$row['identity_key']] ?? [] as $later) {
                if ($later['status'] !== $sent['status'] && $later['rank'] > $sent['rank']) {
                    $since = true;
                    break;
                }
            }
            if (!$since) {
                return 'repeat';
            }
        }

        return null;
    }

    /**
     * What the rule needs to know beyond each row: each listing's newest status, the
     * emails already sent for these wishes, and every status each listing has had.
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array{newest: array<string, int>, sent: array<int, list<array{identity: string, status: string, rank: array{0: int, 1: int}}>>, statuses: array<string, list<array{status: string, rank: array{0: int, 1: int}}>>}
     */
    public function context(array $rows): array
    {
        $identities = array_values(array_unique(array_column($rows, 'identity_key')));
        $wishIds    = array_values(array_unique(array_column($rows, 'wishlist_id')));

        $sent = [];
        foreach (array_chunk($wishIds, self::CHUNK) as $chunk) {
            $marks = implode(', ', array_fill(0, count($chunk), '?'));
            $stmt  = $this->db->prepare(
                "SELECT w.wishlist_id, m.id, m.identity_key, m.status, p.published_at
                   FROM " . WishlistWatchRepo::MATCHES . " w
                   JOIN lstr_network_update_mentions m ON m.id = w.mention_id
                   JOIN lstr_network_update_posts p ON p.id = m.post_ref
                  WHERE w.email_state = 'sent' AND w.wishlist_id IN ({$marks})"
            );
            $stmt->execute($chunk);
            foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                $sent[(int) $row['wishlist_id']][] = [
                    'identity' => (string) $row['identity_key'],
                    'status'   => (string) $row['status'],
                    'rank'     => [(int) $row['published_at'], (int) $row['id']],
                ];
            }
        }

        $statuses = [];
        foreach (array_chunk($identities, self::CHUNK) as $chunk) {
            $marks = implode(', ', array_fill(0, count($chunk), '?'));
            $stmt  = $this->db->prepare(
                "SELECT m.id, m.identity_key, m.status, p.published_at
                   FROM lstr_network_update_mentions m
                   JOIN lstr_network_update_posts p ON p.id = m.post_ref
                  WHERE m.withdrawn_at IS NULL AND m.identity_key IN ({$marks})"
            );
            $stmt->execute($chunk);
            foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                $statuses[(string) $row['identity_key']][] = [
                    'status' => (string) $row['status'],
                    'rank'   => [(int) $row['published_at'], (int) $row['id']],
                ];
            }
        }

        return ['newest' => $this->repo->newestMentions($identities), 'sent' => $sent, 'statuses' => $statuses];
    }

    /**
     * Match rows with what the rule reads, by id.
     *
     * @param list<int|string> $params
     * @return array<int, array<string, mixed>>
     */
    public function rows(string $where, array $params): array
    {
        $stmt = $this->db->prepare(
            'SELECT ' . self::MATCH_COLUMNS . '
               FROM ' . WishlistWatchRepo::MATCHES . ' w
               JOIN lstr_network_update_mentions m ON m.id = w.mention_id
               JOIN lstr_network_update_posts p ON p.id = m.post_ref
               LEFT JOIN lstr_wishlist l ON l.id = w.wishlist_id
              WHERE ' . $where
        );
        $stmt->execute($params);

        $rows = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $id        = (int) $row['id'];
            $rows[$id] = [
                'id'            => $id,
                'wishlist_id'   => (int) $row['wishlist_id'],
                'mention_id'    => (int) $row['mention_id'],
                'kind'          => (string) $row['kind'],
                'found_by'      => (string) $row['found_by'],
                'seen_at'       => $row['seen_at'] === null ? null : (int) $row['seen_at'],
                'dismissed_at'  => $row['dismissed_at'] === null ? null : (int) $row['dismissed_at'],
                'email_state'   => (string) $row['email_state'],
                'cancel_reason' => (string) $row['cancel_reason'],
                'emailed_at'    => $row['emailed_at'] === null ? null : (int) $row['emailed_at'],
                'status'        => (string) $row['status'],
                'identity_key'  => (string) $row['identity_key'],
                'withdrawn_at'  => $row['withdrawn_at'] === null ? null : (int) $row['withdrawn_at'],
                'published_at'  => (int) $row['published_at'],
                'wish_exists'   => $row['wish_exists'] !== null,
                'wish_type'     => (string) ($row['wish_type'] ?? ''),
            ];
        }

        return $rows;
    }

    /** An undecided match that may not wait: no email for it, ever (it's never judged again). */
    private function notNeeded(int $matchId): void
    {
        $this->db->prepare(
            'UPDATE ' . WishlistWatchRepo::MATCHES . " SET email_state = 'not_needed' WHERE id = :id AND email_state = 'undecided'"
        )->execute(['id' => $matchId]);
    }

    /** A cancelled match's reason moved on, from the reason it was read with. */
    private function recancel(int $matchId, string $was, string $reason): void
    {
        $this->db->prepare(
            'UPDATE ' . WishlistWatchRepo::MATCHES . " SET cancel_reason = :reason
              WHERE id = :id AND email_state = 'cancelled' AND cancel_reason = :was"
        )->execute(['reason' => $reason, 'id' => $matchId, 'was' => $was]);
    }

    /** COMES_BACK as an SQL list (fixed words, never input). */
    private static function comesBackList(): string
    {
        return "'" . implode("', '", self::COMES_BACK) . "'";
    }

    /**
     * Waiting, from the state it was read in: a match the owner has seen or dismissed
     * since, or that was emailed, is left alone (markSeen() doesn't take MatchingLock).
     */
    private function startWaiting(int $matchId, string $from): void
    {
        $this->db->prepare(
            'UPDATE ' . WishlistWatchRepo::MATCHES . " SET email_state = 'waiting', cancel_reason = ''
              WHERE id = :id AND {$from} AND seen_at IS NULL AND dismissed_at IS NULL AND emailed_at IS NULL"
        )->execute(['id' => $matchId]);
    }
}
