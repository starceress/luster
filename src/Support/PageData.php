<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 The listing and site values a host page prints with its own PHP: the
 $luster_listing_* and $luster_site_* variables that public/embed/page-data.php
 sets for a page's header, and that public/embed/stats.php sets too. Both
 build them here, so the two always come out the same.
*/

declare(strict_types=1);

namespace Luster\Support;

use Luster\Core\Application;
use Luster\Core\Config;
use Luster\Models\Listing;
use Luster\Repositories\ListingLifecycleRepo;
use Luster\Repositories\ListingRepo;
use Luster\Repositories\ListingSettingsRepo;

/**
 * Two jobs, kept apart:
 *
 * - readListing(): the reads page-data.php makes, each one throwing when its query
 *   fails, so a failure is never mistaken for "no description" or "not closed".
 *   stats.php keeps its own, more forgiving reads.
 * - The builders (listingValues(), siteValues()): no reads at all. They turn what
 *   they're given into the variables' values, escaped for the page, the same way
 *   the stats tokens show them.
 */
final class PageData
{
    /**
     * The listing, its description, picture, lifecycle status and type key, or
     * null when there's no listing with that ID. Any status counts: upcoming,
     * inactive, closed and adopted-out listings are found too. The type is the one
     * read that doesn't throw: a failed read gives the registry's type, then
     * 'listing' (ListingSettingsRepo::getPublicListingType()).
     *
     * @return array{listing: Listing, description: string, image: string, lifecycle: ?string, type: string}|null
     */
    public static function readListing(Application $app, int $listingId): ?array
    {
        $db      = $app->getDatabase();
        $listing = (new ListingRepo($db, $app->getConfig()))->getById($listingId);
        if ($listing === null) {
            return null;
        }

        $settings  = new ListingSettingsRepo($db);
        $lifecycle = (new ListingLifecycleRepo($db))->getByListingIdStrict($listingId);

        return [
            'listing'     => $listing,
            'description' => $settings->getDescriptionStrict($listingId),
            'image'       => (string) $settings->getImage($listingId),
            'lifecycle'   => $lifecycle['lifecycle_status'] ?? null,
            'type'        => $settings->getPublicListingType($listing),
        ];
    }

    /**
     * The listing variables, escaped, by their variable names (without the $):
     * luster_listing_title, luster_page_title, luster_listing_subject,
     * luster_listing_subject_or_title, luster_listing_url, luster_listing_description,
     * luster_description, luster_meta_description, luster_stat_opened,
     * luster_listing_image_url, luster_listing_status.
     *
     * @param string      $description The saved description, or ''.
     * @param string      $image       The saved picture's file name, or ''.
     * @param string|null $lifecycle   'closed' or 'adopted_out' when the listing is archived.
     * @param string      $dateFormat  The page's $luster_date_format, or '' for the default.
     * @param string      $type        The listing's type key (ListingTypeWords): with no
     *                                 description, the meta description says "A fanlisting
     *                                 for ...", "A clique for ..." and so on.
     * @return array<string, string>
     */
    public static function listingValues(Listing $listing, string $description, string $image, ?string $lifecycle, string $dateFormat, string $type): array
    {
        $title       = self::e($listing->title);
        $description = self::e($description);

        // "Unknown" without a date, as {stat_opened} shows it. Escaped, because
        // DateFormatter hands back a date it can't read as it was.
        $opened = $listing->joined !== null
            ? ($dateFormat !== '' ? DateFormatter::formatWith($listing->joined, $dateFormat) : DateFormatter::format($listing->joined))
            : 'Unknown';

        return [
            'luster_listing_title'            => $title,
            'luster_page_title'               => $title,
            'luster_listing_subject'          => self::e($listing->subject),
            'luster_listing_subject_or_title' => self::e($listing->subjectOrTitle()),
            'luster_listing_url'              => self::e($listing->url),
            'luster_listing_description'      => $description,
            'luster_description'              => $description,
            'luster_meta_description'         => $description !== '' ? $description : self::e('A ' . ListingTypeWords::publicWord($type) . ' for ' . $listing->subject),
            'luster_stat_opened'              => self::e($opened),
            // The picture's address the way the embeds use it, as {listing_image_url} is.
            'luster_listing_image_url'        => $image !== '' ? self::e('?luster_img=listings/' . $image) : '',
            'luster_listing_status'           => self::e(self::status($listing, $lifecycle)),
        ];
    }

    /**
     * The site variables, escaped: Settings > General's Website Name, Website Public
     * URL and Display Name, as {site_name}, {site_url} and {owner_name} show them.
     *
     * @return array{luster_site_name: string, luster_site_url: string, luster_owner_name: string}
     */
    public static function siteValues(Config $config): array
    {
        return [
            'luster_site_name'  => self::e((string) $config->get('site_name', '')),
            'luster_site_url'   => self::e((string) $config->get('site_url', '')),
            'luster_owner_name' => self::e((string) $config->get('owner_name', '')),
        ];
    }

    /**
     * The status word: Fanatically's words, which are Luster's too (ListingRowRenderer
     * and the Fanatically head bridge use them): current, upcoming, pending (inactive),
     * closed, adopted_out.
     */
    public static function status(Listing $listing, ?string $lifecycle): string
    {
        return match (true) {
            $lifecycle !== null && $lifecycle !== '' => $lifecycle,
            $listing->trouble                        => 'pending',
            $listing->upcoming                       => 'upcoming',
            default                                  => 'current',
        };
    }

    private static function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
