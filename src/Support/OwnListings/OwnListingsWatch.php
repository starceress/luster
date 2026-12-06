<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Your own listings at risk: warns the owner when TFL or TAFL lists one of their
 listings as overdue, troubled or removed, from the update posts Luster reads.
*/

declare(strict_types=1);

namespace Luster\Support\OwnListings;

use Luster\Core\Config;
use Luster\Core\Database;
use Luster\Models\Listing;
use Luster\Repositories\ListingRepo;
use Luster\Repositories\SiteSettingsRepo;
use Luster\Support\NetworkUpdates\NetworkUpdatesRepo;
use Luster\Support\NetworkUpdates\UpdateMention;
use Luster\Support\NetworkUpdates\UpdatesListener;
use Luster\Support\NetworkUpdates\UpdatesTurn;
use Luster\Support\SettingClaim;

/**
 * The own-listings plan (docs/PLAN_own-listings-at-risk-2026-12-03.md), unit W5b: one
 * of the features the core feed check (UpdatesCheck) reads the TFL/TAFL posts for.
 *
 * Off unless `own_listings_enabled` is exactly '1' (it makes outside requests). It
 * needs Migration 122's tables; until they're there it gets no turn and shows nothing.
 *
 * What it shows is worked out every time (OwnListingsJudge), never stored: the rows
 * it keeps (OwnListingsRepo) only say what it found and when, what the owner dealt
 * with, and which categories they said aren't theirs.
 */
final class OwnListingsWatch implements UpdatesListener
{
    public const ENABLED        = 'own_listings_enabled';
    public const NOTE_DISMISSED = 'own_listings_note_dismissed';

    /** Saved at switch-on until a check has taken the starting point; '' after. */
    public const START_DUE = 'own_listings_start_due';

    /** How far back a check reads for this feature, in days. */
    public const LOOK_BACK_DAYS = 30;

    /** How long a warning can last: the feed rows' own retention. */
    public const CUT_OFF_DAYS = NetworkUpdatesRepo::RETENTION_DAYS;

    /** @var \Closure(): int */
    private readonly \Closure $now;

    private readonly OwnListingsRepo $repo;

    private readonly SiteSettingsRepo $settings;

    /** @param (\Closure(): int)|null $now Unix time (tests move it). */
    public function __construct(
        private readonly Database $db,
        private readonly Config $config,
        ?\Closure $now = null,
    ) {
        $this->now      = $now ?? static fn(): int => time();
        $this->repo     = new OwnListingsRepo($db);
        $this->settings = new SiteSettingsRepo($db);
    }

    public static function for(Database $db, Config $config): self
    {
        return new self($db, $config);
    }

    // -----------------------------------------------------------------------
    // The switch
    // -----------------------------------------------------------------------

    /** The switch, for showing things: a failed read is off. */
    public function isOn(): bool
    {
        return $this->settings->get(self::ENABLED) === '1';
    }

    /** The switch, for deciding anything about email: a failed read throws. */
    public function isOnStrict(): bool
    {
        return $this->settings->getStrict(self::ENABLED) === '1';
    }

    /** Whether Migration 122 has run. */
    public function ready(): bool
    {
        return $this->repo->ready();
    }

    /** The one-time Dashboard note: while it's off and the note hasn't been put away. */
    public function showNote(): bool
    {
        return !$this->isOn() && $this->settings->get(self::NOTE_DISMISSED) !== '1';
    }

    public function dismissNote(): void
    {
        $this->settings->set(self::NOTE_DISMISSED, '1');
    }

    // -----------------------------------------------------------------------
    // Its turn in a check of the feeds
    // -----------------------------------------------------------------------

    /** @return list<array{0: string, 1: string}> */
    public function references(): array
    {
        return [[OwnListingsRepo::ALERTS, 'mention_id']];
    }

    public function begin(): ?UpdatesTurn
    {
        return $this->isOn() && $this->ready() ? new OwnListingsTurn($this) : null;
    }

    /**
     * After a check read the feeds: rows that would keep old mentions go first, then
     * every warning there is now is noted as found (once).
     *
     * @param string $foundBy 'automatic' or 'check_now'
     * @return int How many were new.
     */
    public function record(string $foundBy, int $now): int
    {
        $this->repo->cleanUp($now - self::CUT_OFF_DAYS * 86400, $this->allListingIds());
        $listings = $this->listings()['checked'];
        $this->takeStartingPointIfOwed($listings, $now);

        // Every warning mention about a listing is noted the first time it's seen, and
        // only then is its email state chosen: waiting when an automatic check finds it
        // deciding a warning right now, else not needed (Check Now: the owner is looking).
        [$warnings, $pairs] = $this->judgeAll($listings, $now);
        $deciding = [];
        foreach ($warnings as $w) {
            $deciding[OwnListingsRepo::alertKey($w->listingId, $w->network, $w->mentionId)] = true;
        }

        $new = 0;
        foreach ($pairs as [$listing, $mention]) {
            $key   = OwnListingsRepo::alertKey($listing->id, $listing->network, $mention->id);
            $state = $foundBy === 'automatic' && isset($deciding[$key]) ? OwnListingsRepo::WAITING : OwnListingsRepo::NOT_NEEDED;
            if ($this->repo->recordPair($listing->id, $listing->network, $mention->id, self::kindOf($mention), $foundBy, $now, $state)) {
                $new++;
            }
        }

        return $new;
    }

    /**
     * The switch, as Settings saves it. Switching on (from off) first saves a starting
     * point as owed (START_DUE: the time and a random part, so two switch-ons are never
     * one value), then the switch: a check that sees it on always sees the debt too.
     * Both are written strictly: a failed write throws, and when the debt can't be saved
     * the switch stays off.
     */
    public function switchTo(bool $on): void
    {
        if ($on && !$this->isOnStrict()) {
            $this->settings->setStrict(self::START_DUE, time() . ' ' . bin2hex(random_bytes(8)));
        }
        $this->settings->setStrict(self::ENABLED, $on ? '1' : '0');
    }

    /**
     * Whether switching on has a starting point still to be taken (no email goes until it
     * is). A failed read throws: "can't tell" is never "nothing owed".
     */
    public function startOwed(): bool
    {
        return (string) $this->settings->getStrict(self::START_DUE) !== '';
    }

    /**
     * The starting point after switching on, taken in a check's turn, under the feed run
     * lock every feed write holds (2.6): rows left waiting from an earlier on period are
     * cancelled, every warning pair stored now is noted as not needing an email, and the
     * debt is cleared with a claim on the value read, so a switch-on saved meanwhile is
     * kept for the next turn. Only while the switch reads on: a turn that began before a
     * switch-off and reaches here while the next switch-on is half saved (debt written,
     * switch not yet) leaves the debt for a turn after the switch-on. True when it took one.
     *
     * @param list<CheckedListing> $listings
     */
    private function takeStartingPointIfOwed(array $listings, int $now): bool
    {
        $owed = SettingClaim::read($this->db, self::START_DUE);
        if ($owed['value'] === null || $owed['value'] === '' || !$this->isOnStrict()) {
            return false;
        }

        $this->repo->cancelWaiting('switched_off');
        [, $pairs] = $this->judgeAll($listings, $now);
        foreach ($pairs as [$listing, $mention]) {
            $this->repo->recordPair($listing->id, $listing->network, $mention->id, self::kindOf($mention), 'switched_on', $now, OwnListingsRepo::NOT_NEEDED);
        }
        SettingClaim::take($this->db, self::START_DUE, $owed, '');

        return true;
    }

    private static function kindOf(ListingMention $mention): string
    {
        return $mention->status === UpdateMention::AVAILABLE ? OwnWarning::REMOVED : OwnWarning::AT_RISK;
    }

    // -----------------------------------------------------------------------
    // What the owner sees and does
    // -----------------------------------------------------------------------

    /**
     * Every warning there is now, newest first, without the ones dealt with. Empty
     * while it's off or before Migration 122.
     *
     * @return list<OwnWarning>
     */
    public function warnings(): array
    {
        if (!$this->isOn() || !$this->ready()) {
            return [];
        }

        return $this->currentWarnings();
    }

    /**
     * Every warning there is now, newest first, without the ones dealt with, whatever the
     * switch says. Every read is strict: a failure throws, never an empty list, so the
     * email job never takes "couldn't read" for "no longer true".
     *
     * @return list<OwnWarning>
     */
    public function currentWarnings(): array
    {
        $now       = ($this->now)();
        $alerts    = $this->repo->alerts();
        $listings  = $this->listings()['checked'];
        $warnings  = array_values(array_filter(
            $this->judge($listings, $now),
            static fn(OwnWarning $w): bool => ($alerts[OwnListingsRepo::alertKey($w->listingId, $w->network, $w->mentionId)]['dismissed_at'] ?? null) === null,
        ));
        usort($warnings, static fn(OwnWarning $a, OwnWarning $b): int => [$b->publishedAt, $b->mentionId] <=> [$a->publishedAt, $a->mentionId]);

        return $warnings;
    }

    /**
     * The checked listings by id, and the current ones that can't be checked (no
     * TFL/TAFL network saved). Read strictly: a failure throws (a listing missing from a
     * failed read would look "no longer checked" and lose its email).
     *
     * @return array{checked: list<CheckedListing>, unchecked: list<array{id: int, title: string}>}
     */
    public function listings(): array
    {
        $current  = (new ListingRepo($this->db, $this->config))->getFiltered('current', strict: true);
        $networks = $this->networksOf(array_map(static fn(Listing $l): int => $l->id, $current));

        $checked   = [];
        $unchecked = [];
        foreach ($current as $listing) {
            $network = $networks[$listing->id] ?? '';
            if ($network !== 'tfl' && $network !== 'tafl') {
                $unchecked[] = ['id' => $listing->id, 'title' => $listing->title];
                continue;
            }
            $checked[] = new CheckedListing(
                $listing->id,
                $listing->title,
                $listing->subject,
                $listing->url,
                $network,
                self::openedAt($listing->opened),
                $listing->email,
            );
        }

        return ['checked' => $checked, 'unchecked' => $unchecked];
    }

    /** "Dealt with it" on one warning, if it's still there. */
    public function dealtWith(int $listingId, string $network, int $mentionId): bool
    {
        $warning = $this->find($listingId, $network, $mentionId);
        if ($warning === null) {
            return false;
        }
        $this->repo->dismiss($warning, ($this->now)());

        return true;
    }

    /**
     * Not mine on a warning that may not be yours: its category context is ignored for
     * that listing from then on. Only a warning that's there now and uncertain can be.
     */
    public function notMine(int $listingId, string $network, int $mentionId): bool
    {
        $warning = $this->find($listingId, $network, $mentionId);
        if ($warning === null || $warning->certain || $warning->contextKey === '') {
            return false;
        }
        $this->repo->addNotMine($listingId, $network, $warning->contextKey, $warning->contextLabel, ($this->now)());

        return true;
    }

    // -----------------------------------------------------------------------

    private function find(int $listingId, string $network, int $mentionId): ?OwnWarning
    {
        foreach ($this->warnings() as $warning) {
            if ($warning->listingId === $listingId && $warning->network === $network && $warning->mentionId === $mentionId) {
                return $warning;
            }
        }

        return null;
    }

    /**
     * @param list<CheckedListing> $listings
     * @return list<OwnWarning>
     */
    private function judge(array $listings, int $now): array
    {
        return $this->judgeAll($listings, $now)[0];
    }

    /**
     * The listings' warnings, and every warning mention about each of them (deciding or
     * not), from one read of the candidates.
     *
     * @param list<CheckedListing> $listings
     * @return array{0: list<OwnWarning>, 1: list<array{0: CheckedListing, 1: ListingMention}>}
     */
    private function judgeAll(array $listings, int $now): array
    {
        if ($listings === []) {
            return [[], []];
        }

        $candidates = $this->repo->candidates($listings, $now - self::CUT_OFF_DAYS * 86400);
        $notMine    = $this->repo->notMine();

        $warnings = [];
        $pairs    = [];
        foreach ($listings as $listing) {
            $mine = $notMine[$listing->id][$listing->network] ?? [];
            array_push($warnings, ...OwnListingsJudge::warnings($listing, $candidates[$listing->id] ?? [], $mine));
            foreach (OwnListingsJudge::matching($listing, $candidates[$listing->id] ?? [], $mine) as $mention) {
                $pairs[] = [$listing, $mention];
            }
        }

        return [$warnings, $pairs];
    }

    /**
     * Every owned listing there is, for the clean-up. A failed read throws (the check
     * then fails and cleans nothing up): read as "no listings", it would delete every
     * row the owner made.
     *
     * @return list<int>
     */
    private function allListingIds(): array
    {
        return (new ListingRepo($this->db, $this->config))->allIds();
    }

    /**
     * Each listing's approving network as saved (approved_by), read strictly.
     *
     * @param list<int> $ids
     * @return array<int, string>
     */
    private function networksOf(array $ids): array
    {
        $found = [];
        foreach (array_chunk($ids, 400) as $chunk) {
            $marks = implode(', ', array_fill(0, count($chunk), '?'));
            $stmt  = $this->db->prepare("SELECT fanlisting_id, approved_by FROM lstr_fanlisting_settings WHERE fanlisting_id IN ({$marks})");
            $stmt->execute($chunk);
            foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                $found[(int) $row['fanlisting_id']] = (string) ($row['approved_by'] ?? '');
            }
        }

        return $found;
    }

    /** The start of the day it opened, or null for a blank or zero date. */
    private static function openedAt(?string $opened): ?int
    {
        if ($opened === null || preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $opened, $m) !== 1 || (int) $m[1] === 0) {
            return null;
        }
        $at = strtotime($m[1] . '-' . $m[2] . '-' . $m[3] . ' 00:00:00');

        return $at === false ? null : $at;
    }
}
