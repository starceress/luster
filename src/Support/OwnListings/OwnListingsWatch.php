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
use Luster\Repositories\ListingSettingsRepo;
use Luster\Repositories\SiteSettingsRepo;
use Luster\Support\NetworkUpdates\NetworkUpdatesRepo;
use Luster\Support\NetworkUpdates\UpdatesListener;
use Luster\Support\NetworkUpdates\UpdatesTurn;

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

    public function isOn(): bool
    {
        return $this->settings->get(self::ENABLED) === '1';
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
        $listings = $this->listings();

        $new = 0;
        foreach ($this->judge($listings['checked'], $now) as $warning) {
            if ($this->repo->recordFound($warning, $foundBy, $now)) {
                $new++;
            }
        }

        return $new;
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
     * TFL/TAFL network saved).
     *
     * @return array{checked: list<CheckedListing>, unchecked: list<array{id: int, title: string}>}
     */
    public function listings(): array
    {
        $current = (new ListingRepo($this->db, $this->config))->getFiltered('current');
        $ids     = array_map(static fn(Listing $l): int => $l->id, $current);
        $saved   = $ids === [] ? [] : (new ListingSettingsRepo($this->db))->getRenderSettingsBatch($ids);

        $checked   = [];
        $unchecked = [];
        foreach ($current as $listing) {
            $network = (string) ($saved[$listing->id]['approved_by'] ?? '');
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
        if ($listings === []) {
            return [];
        }

        $candidates = $this->repo->candidates($listings, $now - self::CUT_OFF_DAYS * 86400);
        $notMine    = $this->repo->notMine();

        $found = [];
        foreach ($listings as $listing) {
            array_push($found, ...OwnListingsJudge::warnings(
                $listing,
                $candidates[$listing->id] ?? [],
                $notMine[$listing->id][$listing->network] ?? [],
            ));
        }

        return $found;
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
