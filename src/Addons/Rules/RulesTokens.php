<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 The listing tokens a Join Rules text can use ({subject}, {listing_title},
 {listing_type}, {listing_url}, {join_url}, {update_url}), worked out once for the
 rules gate and the Rules embed alike, so the two always fill them the same way.
*/

declare(strict_types=1);

namespace Luster\Addons\Rules;

use Luster\Core\Application;
use Luster\Repositories\ListingRepo;
use Luster\Repositories\ListingSettingsRepo;
use Luster\Support\ListingFormUrlResolver;
use Luster\Support\ListingTypeWords;

final class RulesTokens
{
    /**
     * The token values for a listing, unescaped (RulesBodyRenderer escapes them). A
     * listing that can't be read leaves its own tokens blank rather than breaking the
     * page the rules are on. {listing_type} is the word fans read ("fanlisting",
     * "clique"..., "listing" for Other), the same word emails use (ListingTypeWords).
     *
     * @return array{subject: string, listing_title: string, listing_type: string, listing_url: string, join_url: string, update_url: string}
     */
    public static function forListing(Application $app, int $listingId): array
    {
        $db = $app->getDatabase();

        try {
            $listing = (new ListingRepo($db, $app->getConfig()))->getById($listingId);
        } catch (\Throwable) {
            $listing = null;
        }

        $settingsRepo   = new ListingSettingsRepo($db);
        $embedSettings  = $settingsRepo->getResolvedEmbedSettings($listingId);
        $globalDefaults = $settingsRepo->getGlobalFormUrlDefaults();
        $listingUrl     = $listing?->url ?? '';

        $formUrl = static fn(string $key): string => ListingFormUrlResolver::resolve(
            (string) ($embedSettings[$key] ?? ''),
            $listingUrl,
            (string) ($globalDefaults[$key] ?? ''),
        );

        return [
            'subject'       => $listing?->subject ?? '',
            'listing_title' => $listing?->title ?? '',
            'listing_type'  => $listing !== null ? ListingTypeWords::publicWord($settingsRepo->getPublicListingType($listing)) : '',
            'listing_url'   => $listingUrl,
            'join_url'      => $formUrl('form_url_join'),
            'update_url'    => $formUrl('form_url_update'),
        ];
    }
}
