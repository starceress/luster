<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 The links under a listing's Join, Update and Password Reset forms ("Already a
 member?", "Forgot your password?", "Back to Update"): where each one goes, and
 which of them show. They live in each form's template, so an owner can reword,
 move, restyle or delete them. Pure functions, no reads.
*/

declare(strict_types=1);

namespace Luster\Support;

/**
 * The KIM forms have the same links, worked out by Addons\Kim\KimFormLinks.
 */
final class ListingFormLinks
{
    /**
     * Where one of a listing's form pages is, for a link to it.
     *
     * A host page's own address wins ($luster_update_url and the like, passed here
     * when the page set one), and a blank one leaves the link out. Otherwise the
     * listing's own Host Page URL, else the Global one (which is the built-in file
     * name when nothing's saved), resolved against the listing's address.
     */
    public static function url(?string $hostPageUrl, string $listingPage, string $globalPage, string $listingUrl): string
    {
        if ($hostPageUrl !== null) {
            return $hostPageUrl;
        }
        if (trim($listingPage) === '' && trim($globalPage) === '') {
            return '';
        }

        return ListingFormUrlResolver::resolve($listingPage, $listingUrl, $globalPage);
    }

    /**
     * What decides which links show under the Join form. Pass '' for a page there's
     * no link to.
     *
     * @return array<string, bool>
     */
    public static function joinConditions(string $updateUrl, string $resetUrl): array
    {
        return [
            'any_link'          => $updateUrl !== '' || $resetUrl !== '',
            'update_url'        => $updateUrl !== '',
            'lost_password_url' => $resetUrl !== '',
        ];
    }

    /**
     * What decides whether the "Forgot your password?" link shows under the Update form.
     *
     * @return array<string, bool>
     */
    public static function updateConditions(string $resetUrl): array
    {
        return ['lost_password_url' => $resetUrl !== ''];
    }

    /**
     * What decides whether the "Back to Update" link shows under the Password Reset form.
     *
     * @return array<string, bool>
     */
    public static function resetConditions(string $updateUrl): array
    {
        return ['update_url' => $updateUrl !== ''];
    }
}
