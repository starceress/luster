<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 What the Wishlist Watcher page shows: how the reading went, what's open and
 at risk for the owner's wishes now, what's worth a look, and the history.
*/

declare(strict_types=1);

namespace Luster\Addons\Wishlist\Watcher;

use Luster\Core\Database;
use Luster\Support\NetworkUpdates\NetworkUpdatesRepo;
use Luster\Support\NetworkUpdates\UpdateFeeds;
use Luster\Support\NetworkUpdates\UpdateMention;

/**
 * A listing's status now is its newest mention that isn't withdrawn: newest post first
 * (published_at), then the later mention. Listings are told apart by identity_key, so
 * two listings with one name never share a status. A match shows under Open or At risk
 * only while its own mention is that newest one: "Open Nov 5" then "Moved Nov 20" isn't
 * open any more, and an opening taken out of an edited post leaves Open.
 *
 *  - Open / At risk: sure matches (address, name, alias), not dismissed, whose wish
 *    isn't Granted.
 *  - Worth a look: possible matches the same way, open or at risk, at most 5 per wish
 *    with how many more there are.
 *  - History: per wish and listing, every mention of that listing by date, withdrawn
 *    ones included, so "safe again" and "probably adopted" can be seen.
 */
final class WatchPage
{
    public const WORTH_A_LOOK_PER_WISH = 5;

    private const CHUNK = 500;

    public function __construct(
        private readonly Database $db,
        private readonly NetworkUpdatesRepo $updates,
    ) {}

    /**
     * How each network's reading went, from its saved state.
     *
     * @return array<string, array{ok_at: ?int, failed_at: ?int, error: string, cut_off: bool, reached: ?int}>
     */
    public function networks(): array
    {
        $found = [];
        foreach (array_keys(UpdateFeeds::FEEDS) as $network) {
            $state = $this->updates->readState($network);
            $found[$network] = [
                'ok_at'     => self::time($state['ok_at'] ?? null),
                'failed_at' => self::time($state['failed_at'] ?? null),
                'error'     => is_string($state['error'] ?? null) ? $state['error'] : '',
                'cut_off'   => ($state['cut_off'] ?? false) === true,
                'reached'   => self::time($state['lookback_reached'] ?? null),
            ];
        }

        return $found;
    }

    /**
     * Headings Luster didn't recognise, newest first, from both networks.
     *
     * @return list<array{network: string, title: string, url: string, published_at: int, heading: string}>
     */
    public function unrecognised(): array
    {
        $found = [];
        foreach (array_keys(UpdateFeeds::FEEDS) as $network) {
            $state = $this->updates->readState($network);
            foreach (is_array($state['unrecognised'] ?? null) ? $state['unrecognised'] : [] as $entry) {
                if (!is_array($entry)) {
                    continue;
                }
                $found[] = [
                    'network'      => $network,
                    'title'        => (string) ($entry['title'] ?? ''),
                    'url'          => (string) ($entry['url'] ?? ''),
                    'published_at' => (int) ($entry['published_at'] ?? 0),
                    'heading'      => (string) ($entry['heading'] ?? ''),
                ];
            }
        }
        usort($found, static fn(array $a, array $b): int => $b['published_at'] <=> $a['published_at']);

        return $found;
    }

    /** How many wishes are watched: every one that isn't Granted, hidden ones included. */
    public function watching(): int
    {
        $stmt = $this->db->prepare("SELECT COUNT(*) FROM lstr_wishlist WHERE type <> 'granted'");
        $stmt->execute();

        return (int) $stmt->fetchColumn();
    }

    /**
     * The page's lists.
     *
     * @return array{open: list<array<string, mixed>>, at_risk: list<array<string, mixed>>, worth_a_look: list<array{wish_id: int, wish_subject: string, matches: list<array<string, mixed>>, more: int}>, history: list<array{wish_id: int, wish_subject: string, identity_key: string, network: string, subject: string, mentions: list<array<string, mixed>>}>}
     */
    public function lists(): array
    {
        $rows   = $this->matchRows(false);
        $newest = $this->newestByIdentity(array_column($rows, 'identity_key'));

        $open = $atRisk = $worth = [];
        $groups = [];
        foreach ($rows as $row) {
            $groupKey = $row['wish_id'] . '|' . $row['identity_key'];
            $groups[$groupKey] ??= [
                'wish_id'      => $row['wish_id'],
                'wish_subject' => $row['wish_subject'],
                'identity_key' => $row['identity_key'],
                'network'      => $row['network'],
                'subject'      => $row['subject'],
            ];

            if (!self::current($row, $newest) || $row['dismissed'] || $row['wish_granted']) {
                continue;
            }
            if (in_array($row['kind'], WatchMatchRules::SURE, true)) {
                if ($row['status'] === UpdateMention::AVAILABLE) {
                    $open[] = $row;
                } elseif ($row['status'] === UpdateMention::AT_RISK) {
                    $atRisk[] = $row;
                }
            } elseif ($row['kind'] === WatchMatchRules::POSSIBLE && in_array($row['status'], [UpdateMention::AVAILABLE, UpdateMention::AT_RISK], true)) {
                $worth[$row['wish_id']] ??= ['wish_id' => $row['wish_id'], 'wish_subject' => $row['wish_subject'], 'matches' => [], 'more' => 0];
                if (count($worth[$row['wish_id']]['matches']) < self::WORTH_A_LOOK_PER_WISH) {
                    $worth[$row['wish_id']]['matches'][] = $row;
                } else {
                    $worth[$row['wish_id']]['more']++;
                }
            }
        }

        $mentions = $this->mentionsByIdentity(array_column($groups, 'identity_key'));
        $history  = [];
        foreach ($groups as $group) {
            $group['mentions'] = $mentions[$group['identity_key']] ?? [];
            $history[]         = $group;
        }

        return ['open' => $open, 'at_risk' => $atRisk, 'worth_a_look' => array_values($worth), 'history' => $history];
    }

    /** The sidebar badge's number: sure matches, unseen and undismissed, whose listing is open now. */
    public function badgeCount(): int
    {
        $rows   = $this->matchRows(true);
        $newest = $this->newestByIdentity(array_column($rows, 'identity_key'));

        $count = 0;
        foreach ($rows as $row) {
            if (!$row['wish_granted'] && self::current($row, $newest)) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * Match rows with their mention, post and wish, newest post first. For the badge,
     * only the ones that could count: sure, unseen, undismissed, open, not withdrawn.
     *
     * @return list<array<string, mixed>>
     */
    private function matchRows(bool $forBadge): array
    {
        $where = $forBadge
            ? "AND w.seen_at IS NULL AND w.dismissed_at IS NULL AND m.withdrawn_at IS NULL AND m.status = 'available' AND w.kind IN ('address', 'name', 'alias')"
            : '';
        $stmt = $this->db->prepare(
            'SELECT w.id, w.wishlist_id, w.mention_id, w.kind, w.found_at, w.found_by, w.seen_at, w.dismissed_at, w.email_state,
                    m.status, m.subject, m.link_url, m.group_label, m.section, m.deadline, m.identity_key, m.withdrawn_at,
                    p.network, p.title, p.url, p.published_at,
                    l.subject AS wish_subject, l.type AS wish_type
               FROM ' . WishlistWatchRepo::MATCHES . ' w
               JOIN lstr_network_update_mentions m ON m.id = w.mention_id
               JOIN lstr_network_update_posts p ON p.id = m.post_ref
               JOIN lstr_wishlist l ON l.id = w.wishlist_id
              WHERE 1 = 1 ' . $where . '
              ORDER BY p.published_at DESC, m.id DESC, w.id'
        );
        $stmt->execute();

        $rows = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $rows[] = [
                'match_id'     => (int) $row['id'],
                'wish_id'      => (int) $row['wishlist_id'],
                'wish_subject' => (string) $row['wish_subject'],
                'wish_granted' => (string) $row['wish_type'] === 'granted',
                'mention_id'   => (int) $row['mention_id'],
                'kind'         => (string) $row['kind'],
                'found_at'     => (int) $row['found_at'],
                'found_by'     => (string) $row['found_by'],
                'new'          => $row['seen_at'] === null,
                'dismissed'    => $row['dismissed_at'] !== null,
                'email_state'  => (string) $row['email_state'],
                'status'       => (string) $row['status'],
                'subject'      => (string) $row['subject'],
                'link_url'     => (string) $row['link_url'],
                'group_label'  => (string) $row['group_label'],
                'section'      => (string) $row['section'],
                'deadline'     => $row['deadline'] === null ? null : (string) $row['deadline'],
                'identity_key' => (string) $row['identity_key'],
                'withdrawn'    => $row['withdrawn_at'] !== null,
                'network'      => (string) $row['network'],
                'post_title'   => (string) $row['title'],
                'post_url'     => (string) $row['url'],
                'published_at' => (int) $row['published_at'],
            ];
        }

        return $rows;
    }

    /**
     * Each listing's newest mention that isn't withdrawn.
     *
     * @param list<string> $identities
     * @return array<string, int> identity_key => mention id
     */
    private function newestByIdentity(array $identities): array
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
     * Every mention of these listings, withdrawn ones included, newest first.
     *
     * @param list<string> $identities
     * @return array<string, list<array<string, mixed>>>
     */
    private function mentionsByIdentity(array $identities): array
    {
        $found = [];
        foreach (array_chunk(array_values(array_unique($identities)), self::CHUNK) as $chunk) {
            $marks = implode(', ', array_fill(0, count($chunk), '?'));
            $stmt  = $this->db->prepare(
                "SELECT m.id, m.identity_key, m.status, m.subject, m.section, m.deadline, m.withdrawn_at,
                        p.network, p.title, p.url, p.published_at
                   FROM lstr_network_update_mentions m
                   JOIN lstr_network_update_posts p ON p.id = m.post_ref
                  WHERE m.identity_key IN ({$marks})
                  ORDER BY p.published_at DESC, m.id DESC"
            );
            $stmt->execute($chunk);
            foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                $found[(string) $row['identity_key']][] = [
                    'mention_id'   => (int) $row['id'],
                    'status'       => (string) $row['status'],
                    'subject'      => (string) $row['subject'],
                    'section'      => (string) $row['section'],
                    'deadline'     => $row['deadline'] === null ? null : (string) $row['deadline'],
                    'withdrawn'    => $row['withdrawn_at'] !== null,
                    'network'      => (string) $row['network'],
                    'post_title'   => (string) $row['title'],
                    'post_url'     => (string) $row['url'],
                    'published_at' => (int) $row['published_at'],
                ];
            }
        }

        return $found;
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, int>   $newest
     */
    private static function current(array $row, array $newest): bool
    {
        return !$row['withdrawn'] && ($newest[$row['identity_key']] ?? null) === $row['mention_id'];
    }

    private static function time(mixed $value): ?int
    {
        return is_int($value) ? $value : null;
    }
}
