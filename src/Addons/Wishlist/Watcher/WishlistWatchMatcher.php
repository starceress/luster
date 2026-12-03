<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Matches the owner's Wishlist against what the networks' update posts say,
 from what's stored, so a wish saved today is matched straight away against
 every post read within the look-back.
*/

declare(strict_types=1);

namespace Luster\Addons\Wishlist\Watcher;

use Luster\Core\Database;
use Luster\Support\NetworkUpdates\SubjectName;

/**
 * One matching pass over stored mentions (WatchMatchRules says how sure each
 * pair is).
 *
 * Which wishes: every Wishlist row that isn't Granted, hidden ones included, or only
 * the ones asked for. Which mentions: those not withdrawn, in posts published within
 * the look-back. Whether a post is about people is read from its stored categories
 * now, so a change to SubjectName::PEOPLE_CATEGORIES applies to posts already stored.
 *
 * Then the match rows of those wishes and those mentions are brought in line:
 *  - a new pair is inserted (seen straight away when the owner's own save found it);
 *  - a pair that no longer matches (the wish's subject, URL or names were edited, or
 *    the post's category changed) is deleted, unless it was seen or emailed: then it
 *    stays as history with the kind NO_LONGER (so the page shows it under History
 *    only), and a waiting email is cancelled ('wish_changed'). If it matches again
 *    later, it gets its kind back;
 *  - a pair whose kind changed is updated, and a waiting email for one that's now
 *    only possible is cancelled ('weaker_match'); one an automatic check has just made
 *    sure goes back to 'undecided' (WishlistWatchRepo::updateKind()).
 * A new sure match an automatic check found is written 'undecided' (insertMatch()), and
 * WatchDelivery decides whether it waits for an email.
 * Rows for mentions outside that set (withdrawn, or older than the look-back) are
 * history and are left alone.
 */
final class WishlistWatchMatcher
{
    public const FOUND_BY = ['check_now', 'automatic', 'wish_saved'];

    public function __construct(
        private readonly Database $db,
        private readonly WishlistWatchRepo $repo,
    ) {}

    /**
     * Safe to run while another pass runs (a check, and a wish being saved): a pair the
     * other pass inserted first is left as it inserted it, and a row that became seen or
     * emailed after it was read is kept as history rather than deleted.
     *
     * @param list<int>|null $wishIds      Only these wishes; null for the whole Wishlist.
     * @param list<int>      $alsoMentions Mentions judged too, however old (the one the owner just
     *                                     answered "This is it" or "Not this" about).
     */
    public function match(int $now, int $lookbackDays, string $foundBy, ?array $wishIds = null, array $alsoMentions = []): MatchOutcome
    {
        if (!in_array($foundBy, self::FOUND_BY, true)) {
            throw new \InvalidArgumentException('Unknown way of finding: ' . $foundBy);
        }

        $wishes = $this->wishes($wishIds);
        if ($wishes === []) {
            return new MatchOutcome();
        }

        $mentions = $this->mentions($now - $lookbackDays * 86400, $alsoMentions);
        $index    = self::index($mentions);
        $names    = $this->repo->namesFor(array_keys($wishes));
        $existing = $this->repo->matchesFor(array_keys($wishes));

        $inserted = $removed = $changed = $kept = [];
        $sureNew  = 0;

        foreach ($wishes as $wishId => $wish) {
            $profile  = WatchMatchRules::profile($wish['subject']);
            $aliases  = array_map([WatchMatchRules::class, 'profile'], $names[$wishId]['alias'] ?? []);
            $notThis  = array_map([SubjectName::class, 'name'], $names[$wishId]['not_this'] ?? []);
            $address  = SubjectName::address($wish['url']);
            $addrHash = $address === '' ? '' : hash('sha256', $address);
            $rows     = $existing[$wishId] ?? [];

            // Only the mentions that can match at all are judged (see candidates()).
            $found = [];
            foreach (self::candidates($index, $profile, $aliases, $addrHash) as $mentionId) {
                $mention = $mentions[$mentionId];
                $kind    = WatchMatchRules::kind($profile, $aliases, $addrHash, $notThis, $mention['status'], $mention['profile'], $mention['link_hash'], $mention['people']);
                if ($kind !== null) {
                    $found[$mentionId] = $kind;
                }
            }

            // Every evaluated mention: a match found, or a row that no longer matches.
            $judged = $found;
            foreach ($rows as $mentionId => $row) {
                if (isset($mentions[$mentionId]) && !isset($judged[$mentionId])) {
                    $judged[$mentionId] = null;
                }
            }

            foreach ($judged as $mentionId => $kind) {
                $row = $rows[$mentionId] ?? null;

                if ($kind !== null && $row === null) {
                    $id = $this->repo->insertMatch($wishId, $mentionId, $kind, $now, $foundBy, $foundBy === 'wish_saved');
                    if ($id !== null) {
                        $inserted[] = $id;
                        if (in_array($kind, WatchMatchRules::SURE, true)) {
                            $sureNew++;
                        }
                    }
                    continue;
                }
                if ($row === null) {
                    continue;
                }

                if ($kind === null) {
                    if ($row['kind'] === WatchMatchRules::NO_LONGER) {
                        continue;
                    }
                    if ($row['seen_at'] === null && $row['emailed_at'] === null && $this->repo->deleteUnlessKept($row['id'])) {
                        $removed[] = $row['id'];
                    } else {
                        $this->repo->updateKind($row['id'], WatchMatchRules::NO_LONGER);
                        $this->repo->cancelWaiting($row['id'], 'wish_changed');
                        $kept[] = $row['id'];
                    }
                    continue;
                }

                if ($kind !== $row['kind']) {
                    // Not sure before, sure now, in an automatic check: news like a new match.
                    $reopen = $foundBy === 'automatic'
                        && in_array($kind, WatchMatchRules::SURE, true)
                        && !in_array($row['kind'], WatchMatchRules::SURE, true);
                    $this->repo->updateKind($row['id'], $kind, $reopen);
                    if ($kind === WatchMatchRules::POSSIBLE) {
                        $this->repo->cancelWaiting($row['id'], 'weaker_match');
                    }
                    $changed[] = $row['id'];
                }
            }
        }

        return new MatchOutcome($inserted, $removed, $changed, $kept, $sureNew);
    }

    /**
     * Lookups over the mentions, so a wish is only judged against the ones that can
     * match it (comparing every wish with every mention takes too long for a visitor's
     * run once there are hundreds of wishes and thousands of mentions).
     *
     * @param array<int, array{status: string, profile: array<string, mixed>, link_hash: string, people: bool}> $mentions
     * @return array{link: array<string, list<int>>, word: array<string, list<int>>, key: array<string, list<int>>}
     */
    private static function index(array $mentions): array
    {
        $index = ['link' => [], 'word' => [], 'key' => []];

        foreach ($mentions as $id => $mention) {
            $p = $mention['profile'];
            if ($mention['link_hash'] !== '') {
                $index['link'][$mention['link_hash']][] = $id;
            }
            foreach ($p['word_set'] as $word) {
                $index['word'][$word][] = $id;
            }
        }

        // Each mention's rarest word of its name, and of its name without brackets: a
        // wish that contains every word of either form contains that form's rarest one.
        // Both forms, so nothing rests on one being part of the other.
        foreach ($mentions as $id => $mention) {
            $p    = $mention['profile'];
            $keys = [];
            foreach ([$p['word_set'], $p['unbracketed_set']] as $words) {
                $key = null;
                foreach ($words as $word) {
                    if ($key === null || count($index['word'][$word] ?? []) < count($index['word'][$key] ?? [])) {
                        $key = $word;
                    }
                }
                if ($key !== null) {
                    $keys[$key] = true;
                }
            }
            foreach (array_keys($keys) as $key) {
                $index['key'][(string) $key][] = $id;
            }
        }

        return $index;
    }

    /**
     * Every mention that WatchMatchRules::kind() could give a kind for this wish, and
     * usually little else, so the result is the same as judging every mention
     * (WishlistWatchMatcherTest checks that against judging every pair):
     *  - address: the same link hash;
     *  - everything else needs either all of the words of the name (or alias), or of the
     *    name without brackets, in the mention (the same name, the "Surname, Given" swap,
     *    another word order, a bracket dropped from the wish, the wish inside the mention),
     *    or all of the mention's words, in either form, in the name or the name without
     *    brackets (a bracket dropped from the mention, the mention inside the wish). The
     *    first are the mentions holding every word of either form; the second, the
     *    mentions whose rarest word of either form (see index()) is one of the name's.
     *    Every form is searched, so this doesn't depend on the bracket-free words being
     *    a part of the name's own words.
     *
     * @param array{link: array<string, list<int>>, word: array<string, list<int>>, key: array<string, list<int>>} $index
     * @param array<string, mixed>       $wish
     * @param list<array<string, mixed>> $aliases
     * @return list<int>
     */
    private static function candidates(array $index, array $wish, array $aliases, string $addressHash): array
    {
        $found = [];
        $add   = static function (array $ids) use (&$found): void {
            foreach ($ids as $id) {
                $found[$id] = true;
            }
        };

        if ($addressHash !== '') {
            $add($index['link'][$addressHash] ?? []);
        }

        foreach ([$wish, ...$aliases] as $name) {
            if ($name['norm'] === '') {
                continue;
            }

            // Mentions holding every word of the name, or of the name without brackets.
            foreach ([$name['word_set'], $name['unbracketed_set']] as $words) {
                if ($words === []) {
                    continue;
                }
                usort($words, static fn(string $a, string $b): int => count($index['word'][$a] ?? []) <=> count($index['word'][$b] ?? []));
                $holding = null;
                foreach ($words as $word) {
                    $ids     = array_flip($index['word'][$word] ?? []);
                    $holding = $holding === null ? $ids : array_intersect_key($holding, $ids);
                    if ($holding === []) {
                        break;
                    }
                }
                $add(array_keys($holding ?? []));
            }

            // Mentions whose words, in either form, could all be in the name.
            foreach (array_unique([...$name['word_set'], ...$name['unbracketed_set']]) as $word) {
                $add($index['key'][(string) $word] ?? []);
            }
        }

        $ids = array_keys($found);
        sort($ids);

        return $ids;
    }

    /**
     * @param list<int>|null $only
     * @return array<int, array{subject: string, url: string}>
     */
    private function wishes(?array $only): array
    {
        if ($only === []) {
            return [];
        }

        $sql    = "SELECT id, subject, url FROM lstr_wishlist WHERE type <> 'granted'";
        $params = [];
        if ($only !== null) {
            $only   = array_values(array_unique(array_map('intval', $only)));
            $sql   .= ' AND id IN (' . implode(', ', array_fill(0, count($only), '?')) . ')';
            $params = $only;
        }

        $stmt = $this->db->prepare($sql . ' ORDER BY id');
        $stmt->execute($params);

        $wishes = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $wishes[(int) $row['id']] = ['subject' => (string) $row['subject'], 'url' => (string) $row['url']];
        }

        return $wishes;
    }

    /**
     * @return array<int, array{status: string, profile: array{norm: string, swapped: ?string, unbracketed: string, sorted: string, words: int, letters: int}, link_hash: string, people: bool}>
     */
    private function mentions(int $since, array $also = []): array
    {
        $also   = array_values(array_unique(array_map('intval', $also)));
        $extra  = $also === [] ? '' : ' OR m.id IN (' . implode(', ', array_fill(0, count($also), '?')) . ')';
        $stmt   = $this->db->prepare(
            'SELECT m.id, m.status, m.subject, m.link_hash, p.categories
               FROM lstr_network_update_mentions m
               JOIN lstr_network_update_posts p ON p.id = m.post_ref
              WHERE m.withdrawn_at IS NULL AND (p.published_at >= ?' . $extra . ')
              ORDER BY m.id'
        );
        $stmt->execute([$since, ...$also]);

        $mentions = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $categories = json_decode((string) ($row['categories'] ?? ''), true);
            $mentions[(int) $row['id']] = [
                'status'    => (string) $row['status'],
                'profile'   => WatchMatchRules::profile((string) $row['subject']),
                'link_hash' => (string) $row['link_hash'],
                'people'    => SubjectName::isAboutPeople(is_array($categories) ? array_map('strval', $categories) : []),
            ];
        }

        return $mentions;
    }
}
