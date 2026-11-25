<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 The listings the KIM list's grouped view shows, in one place, so the embed and
 the compatibility bridge (which reads ?kim_id= only for one of them) agree.
*/

declare(strict_types=1);

namespace Luster\Addons\Kim;

use Luster\Models\Listing;
use Luster\Repositories\ListingLifecycleRepo;
use Luster\Repositories\ListingRepo;

/**
 * The listings in the KIM list's grouped view ($luster_kim_group_by_subject):
 *  - only listings with at least one approved sign-up;
 *  - Closed and Adopted Out listings stay in. Archiving sets the trouble flag,
 *    so those go by their lifecycle row instead;
 *  - plain Pending listings (trouble, no lifecycle row) stay out.
 * In the order Luster lists them (by subject), each with its approved count from
 * the one counts query the overview uses (KimMemberRepo::getApprovedCountsAll()).
 */
final class KimGroups
{
    public function __construct(
        private readonly ListingRepo $listings,
        private readonly ListingLifecycleRepo $lifecycle,
        private readonly KimMemberRepo $members,
    ) {}

    /** @return list<array{listing: Listing, count: int}> */
    public function all(): array
    {
        $counts      = $this->members->getApprovedCountsAll();
        $withSignups = array_values(array_filter(
            $this->listings->getAll(),
            static fn(Listing $listing): bool => ($counts[$listing->id] ?? 0) > 0,
        ));
        $archived = $this->lifecycle->getMapForListings(array_map(static fn(Listing $listing): int => $listing->id, $withSignups));

        $groups = [];
        foreach ($withSignups as $listing) {
            if ($listing->trouble && !isset($archived[$listing->id])) {
                continue;
            }
            $groups[] = ['listing' => $listing, 'count' => $counts[$listing->id]];
        }

        return $groups;
    }

    /** Whether the grouped view shows this listing. */
    public function shows(int $listingId): bool
    {
        foreach ($this->all() as $group) {
            if ($group['listing']->id === $listingId) {
                return true;
            }
        }

        return false;
    }
}
