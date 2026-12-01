<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 The addresses the Link Checker looks for on an affiliate's page to see whether they
 link back: the Reciprocal URL, and for a listing's affiliate that listing's own
 address too. One rule, shared by the Link Checker page and the automatic check
 (public/cron/link-check.php), so the two never look for different addresses.
*/

declare(strict_types=1);

namespace Luster\Support;

use Luster\Core\Config;
use Luster\Repositories\ListingRepo;

final class ReciprocalUrl
{
    /**
     * The saved Reciprocal URL (Link Checker Settings), or fallback() while none
     * is saved. No trailing slash.
     */
    public static function resolve(Config $config): string
    {
        $saved = self::clean($config->get('reciprocal_url', ''));

        return $saved !== '' ? $saved : self::fallback($config);
    }

    /**
     * What the Reciprocal URL starts as: the Website Public URL (site_url), because
     * that's the address affiliates link to. Luster's own address (app_url, often its
     * /public folder) is only used by an install that has no Website Public URL.
     */
    public static function fallback(Config $config): string
    {
        $siteUrl = self::clean($config->get('site_url', ''));

        return $siteUrl !== '' ? $siteUrl : self::clean($config->get('app_url', ''));
    }

    /**
     * What the Link Checker Settings box saves: blank while it still shows fallback(),
     * so it keeps following the Website Public URL if that changes, otherwise what
     * was typed. Compared as posted, before the controller turns http:// into
     * https://: an http:// Website Public URL (the installer allows one) would
     * otherwise never match, and saving the page unchanged would freeze it.
     */
    public static function toSave(mixed $posted, Config $config): string
    {
        $posted = self::clean($posted);

        return $posted === self::fallback($config) ? '' : $posted;
    }

    /**
     * The other addresses that count as an affiliate's back-link, besides resolve():
     * for an affiliate of one listing, that listing's own Website URL, when it has one.
     * Its affiliates often link to the listing itself, which can be anywhere, not only
     * under the Reciprocal URL (Fanatically looks for the listing's address too). A
     * collective affiliate ($listingId null) has none.
     *
     * @return list<string>
     */
    public static function listingAddresses(?int $listingId, ListingRepo $listings): array
    {
        if ($listingId === null || $listingId <= 0) {
            return [];
        }
        $url = self::clean($listings->getById($listingId)?->url ?? '');

        return $url === '' ? [] : [$url];
    }

    private static function clean(mixed $value): string
    {
        return rtrim(trim(is_string($value) ? $value : ''), '/');
    }
}
