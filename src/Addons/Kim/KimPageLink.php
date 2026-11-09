<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Works out the address of one of the site owner's KIM pages (sign up, update,
 reset, list), for the KIM embeds and the KIM controllers. Pure functions with
 no DB calls.
*/

declare(strict_types=1);

namespace Luster\Addons\Kim;

use Luster\Support\CollectiveFormUrlResolver;
use Luster\Support\ReturnPageAddress;

/**
 * One rule for every KIM page address the owner has saved, so the links on a
 * page and the links in its emails agree:
 *   - a full http/https address is used as it is
 *   - a path starting with "/" counts from the domain, so "/gaia/kim-update.php"
 *     is right whether or not the Website Public URL has a folder
 *   - anything else goes under the Website Public URL, folder included
 *
 * With nothing saved, a link on a page is the usual filename on its own. The
 * browser reads a bare filename as "next to the page I'm on", so a collective
 * in a subfolder works without the owner filling anything in, even when the
 * Website Public URL is the homepage above that folder.
 *
 * Only for values the owner saved: a full address is allowed here. Anything
 * built from the request goes through ReturnPageAddress instead.
 */
final class KimPageLink
{
    /**
     * A link for a KIM page to show.
     *
     * @param string|null $saved       What's saved in Collective Settings (KIM Page URLs).
     * @param string      $siteUrl     The Website Public URL.
     * @param string|null $defaultPage The usual filename, or null to show no link when nothing's saved.
     */
    public static function to(?string $saved, string $siteUrl, ?string $defaultPage = null): ?string
    {
        if (trim((string) $saved) === '') {
            return $defaultPage;
        }

        return self::address((string) $saved, $siteUrl);
    }

    /**
     * The full address of a KIM page, for emails and redirects.
     *
     * @param string $page    What's saved, or the usual filename.
     * @param string $siteUrl The Website Public URL.
     */
    public static function address(string $page, string $siteUrl): string
    {
        $page = trim($page);

        if (str_starts_with($page, '/')) {
            $origin = ReturnPageAddress::originOf($siteUrl);
            if ($origin !== null) {
                return $origin . '/' . ltrim($page, '/');
            }
        }

        return CollectiveFormUrlResolver::resolve($page, $siteUrl, '');
    }
}
