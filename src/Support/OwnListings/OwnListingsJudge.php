<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Works out what the networks' posts say about one of the owner's listings: which
 mentions are about it, in which category, and which post decides.
*/

declare(strict_types=1);

namespace Luster\Support\OwnListings;

use Luster\Support\NetworkUpdates\SubjectName;
use Luster\Support\NetworkUpdates\UpdateMention;

/**
 * The own-listings plan (docs/PLAN_own-listings-at-risk-2026-12-03.md, 2.1 and 2.2).
 * Nothing here reads or writes the database: it gets the listing, its candidate
 * mentions (on its network, not withdrawn, inside the cut-off and after it opened) and
 * the contexts the owner said aren't theirs.
 *
 * Which mentions: one linking the listing's own address (always the listing's,
 * whatever subject it prints), or one with no link whose subject or other spelling is
 * the listing's subject by SubjectName::exact(). One with any other link (another
 * address, or a relative link that can't be one) isn't.
 *
 * Contexts: one printed name can be two fanlistings ("Home" under Songs and under
 * Movies). A name-only mention's own context is its post's categories (catch-alls left
 * out) and its group line. A mention without a group, when its categories have grouped
 * mentions of the subject, and one whose post has no category left, are vague: their
 * candidates are the contexts they could be about (Not mine ones included). A vague
 * warning counts in every kept candidate; a vague ending (cleared, current) only when
 * it has one candidate.
 *
 * Each kept context is decided on its own: the newest post (published_at, then post
 * number) decides; within it available beats at_risk beats cleared / current; the
 * lowest id of the winning kind represents it. `taken` decides only when it links the
 * listing's address ("current"). Address-linked mentions count in every kept context,
 * or make one of their own when none is kept.
 *
 * Certain: decided by an address-linked mention; otherwise not when the deciding
 * mention is vague with two or more candidates, else when one context is kept.
 */
final class OwnListingsJudge
{
    private const RANK = [UpdateMention::AVAILABLE => 3, UpdateMention::AT_RISK => 2, UpdateMention::CLEARED => 1, UpdateMention::TAKEN => 1];

    /**
     * The listing's warnings, newest first, one per deciding mention.
     *
     * @param list<ListingMention> $mentions Candidates (the repository picked them by hash; this checks them).
     * @param list<string>         $notMine  Context keys the owner said aren't theirs, for this listing and network.
     * @return list<OwnWarning>
     */
    public static function warnings(CheckedListing $listing, array $mentions, array $notMine = []): array
    {
        [$linked, $named] = self::about($listing, $mentions);
        if ($linked === [] && $named === []) {
            return [];
        }

        [$own, $candidates, $contexts] = self::contexts($named);
        $ignored = array_flip($notMine);
        $kept    = array_diff_key($contexts, $ignored);

        /** @var array<string, list<array{0: ListingMention, 1: bool}>> $sets context => [mention, vague with 2+ candidates] */
        $sets = [];
        foreach ($named as $id => $m) {
            if (isset($ignored[$own[$id]])) {
                continue;
            }
            if (!isset($candidates[$id])) {
                if (isset($kept[$own[$id]])) {
                    $sets[$own[$id]][] = [$m, false];
                }
                continue;
            }
            $warning = $m->status === UpdateMention::AT_RISK || $m->status === UpdateMention::AVAILABLE;
            if (!$warning && count($candidates[$id]) !== 1) {
                continue;
            }
            foreach ($candidates[$id] as $key) {
                if (isset($kept[$key])) {
                    $sets[$key][] = [$m, count($candidates[$id]) >= 2];
                }
            }
        }
        if ($kept === [] && $linked !== []) {
            $kept = ['' => true];
        }
        foreach (array_keys($kept) as $key) {
            foreach ($linked as $m) {
                $sets[$key][] = [$m, false];
            }
        }

        $found = [];
        foreach ($sets as $set) {
            $decided = self::decide($set, $linked);
            if ($decided === null) {
                continue;
            }
            [$m, $vagueMany] = $decided;
            if (isset($found[$m->id])) {
                continue;
            }
            $isLinked  = isset($linked[$m->id]);
            $found[$m->id] = new OwnWarning(
                $listing->id,
                $listing->network,
                $m->id,
                $m->status === UpdateMention::AVAILABLE ? OwnWarning::REMOVED : OwnWarning::AT_RISK,
                $isLinked || (!$vagueMany && count($kept) <= 1),
                $isLinked ? '' : $own[$m->id],
                $isLinked ? '' : self::label($m),
                $m->section,
                $m->deadline,
                $m->postUrl,
                $m->postTitle,
                $m->publishedAt,
                $listing->title,
            );
        }

        $warnings = array_values($found);
        usort($warnings, static fn(OwnWarning $a, OwnWarning $b): int => [$b->publishedAt, $b->mentionId] <=> [$a->publishedAt, $a->mentionId]);

        return $warnings;
    }

    /**
     * The warning mentions (at risk, or open for application) about this listing,
     * deciding or not, outside the categories the owner said aren't theirs: what a
     * switch-on's starting point, and each check, notes once (2.6).
     *
     * @param list<ListingMention> $mentions
     * @param list<string>         $notMine
     * @return list<ListingMention>
     */
    public static function matching(CheckedListing $listing, array $mentions, array $notMine = []): array
    {
        [$linked, $named] = self::about($listing, $mentions);
        $ignored = array_flip($notMine);

        $found = [];
        foreach ([...array_values($linked), ...array_values($named)] as $m) {
            if ($m->status !== UpdateMention::AT_RISK && $m->status !== UpdateMention::AVAILABLE) {
                continue;
            }
            if (!isset($linked[$m->id]) && isset($ignored[self::contextKey($m)])) {
                continue;
            }
            $found[] = $m;
        }

        return $found;
    }

    /** The key a mention's own category context is stored under (Not mine). */
    public static function contextKey(ListingMention $m): string
    {
        return hash('sha256', (string) json_encode([SubjectName::contextCategories($m->categories), $m->groupNorm], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
    }

    /** A mention's category context in words: its post's categories (catch-alls out), then its group line. */
    public static function label(ListingMention $m): string
    {
        $catchAll   = array_map(static fn(string $c): string => SubjectName::name($c), SubjectName::CATCH_ALL_CATEGORIES);
        $categories = [];
        foreach ($m->categories as $category) {
            $category = trim((string) $category);
            if ($category !== '' && !in_array(SubjectName::name($category), $catchAll, true)) {
                $categories[$category] = true;
            }
        }
        $words = implode(', ', array_keys($categories));
        $group = trim($m->groupLabel);
        if ($group !== '') {
            $words = $words === '' ? $group : $words . ': ' . $group;
        }

        return $words === '' ? 'no category' : $words;
    }

    /**
     * The mentions about this listing: linked to its address, or name-only by exact().
     *
     * @param list<ListingMention> $mentions
     * @return array{0: array<int, ListingMention>, 1: array<int, ListingMention>} [linked, named], by id
     */
    private static function about(CheckedListing $listing, array $mentions): array
    {
        $address = SubjectName::address($listing->url);
        $exact   = SubjectName::exact($listing->subject);

        $linked = [];
        $named  = [];
        foreach ($mentions as $m) {
            if ($m->network !== $listing->network) {
                continue;
            }
            // Any link at all, a relative one ("/another-home/") included, names a
            // particular fanlisting: the listing's own address, or someone else's.
            if ($m->linkNorm !== '' || trim($m->linkUrl) !== '') {
                if ($address !== '' && $m->linkNorm === $address) {
                    $linked[$m->id] = $m;
                }
                continue;
            }
            if ($exact !== '' && self::spelledAs($m, $exact)) {
                $named[$m->id] = $m;
            }
        }

        return [$linked, $named];
    }

    private static function spelledAs(ListingMention $m, string $exact): bool
    {
        foreach ([$m->subject, ...$m->spellings] as $spelling) {
            if (SubjectName::exact($spelling) === $exact) {
                return true;
            }
        }

        return false;
    }

    /**
     * Each name-only mention's own context key, the vague ones' candidates, and every
     * named (not vague) context.
     *
     * @param array<int, ListingMention> $named
     * @return array{0: array<int, string>, 1: array<int, list<string>>, 2: array<string, true>}
     */
    private static function contexts(array $named): array
    {
        $own     = [];
        $cats    = [];
        $grouped = []; // categories key => [context key => true], for grouped mentions
        foreach ($named as $id => $m) {
            $own[$id]  = self::contextKey($m);
            $cats[$id] = (string) json_encode(SubjectName::contextCategories($m->categories), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
            if ($m->groupNorm !== '') {
                $grouped[$cats[$id]][$own[$id]] = true;
            }
        }

        $none       = (string) json_encode([]);
        $contexts   = [];
        $candidates = [];
        // Mentions with categories first: their contexts are what an uncategorised one could be about.
        foreach ($named as $id => $m) {
            if ($cats[$id] === $none) {
                continue;
            }
            if ($m->groupNorm === '' && isset($grouped[$cats[$id]])) {
                $candidates[$id] = array_keys($grouped[$cats[$id]]);
            } else {
                $contexts[$own[$id]] = true;
            }
        }
        $withCategories = $contexts;
        foreach ($named as $id => $m) {
            if ($cats[$id] !== $none) {
                continue;
            }
            if ($withCategories !== []) {
                $candidates[$id] = array_keys($withCategories);
            } elseif ($m->groupNorm === '' && isset($grouped[$none])) {
                $candidates[$id] = array_keys($grouped[$none]);
            } else {
                $contexts[$own[$id]] = true;
            }
        }

        return [$own, $candidates, $contexts];
    }

    /**
     * The deciding mention of one context's set, when it's a warning.
     *
     * @param list<array{0: ListingMention, 1: bool}> $set
     * @param array<int, ListingMention>              $linked
     * @return array{0: ListingMention, 1: bool}|null
     */
    private static function decide(array $set, array $linked): ?array
    {
        $deciding = array_values(array_filter(
            $set,
            static fn(array $e): bool => $e[0]->status !== UpdateMention::TAKEN || isset($linked[$e[0]->id]),
        ));
        if ($deciding === []) {
            return null;
        }

        $newest = null;
        foreach ($deciding as $e) {
            if ($newest === null || [$e[0]->publishedAt, $e[0]->postId] > [$newest->publishedAt, $newest->postId]) {
                $newest = $e[0];
            }
        }

        $best = null;
        foreach ($deciding as $e) {
            if ($e[0]->postRef !== $newest->postRef) {
                continue;
            }
            $rank = self::RANK[$e[0]->status] ?? 0;
            if ($best === null || $rank > self::RANK[$best[0]->status] || ($rank === self::RANK[$best[0]->status] && $e[0]->id < $best[0]->id)) {
                $best = $e;
            }
        }

        return $best !== null && ($best[0]->status === UpdateMention::AT_RISK || $best[0]->status === UpdateMention::AVAILABLE) ? $best : null;
    }
}
