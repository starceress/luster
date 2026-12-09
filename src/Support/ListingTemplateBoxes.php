<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 What saving a listing's Templates tab stores for each box (ListingController::
 saveTemplates()), so the Check panel checks what Save keeps (SiteChecks::listing()).
*/

declare(strict_types=1);

namespace Luster\Support;

use Luster\Repositories\ListingSettingsRepo;

final class ListingTemplateBoxes
{
    /** Luster's built-in text for one of the tab's boxes, or null for a key that isn't one. */
    public static function builtIn(string $key): ?string
    {
        return match ($key) {
            'stats_template'                => ListingSettingsRepo::defaultStatsTemplate(),
            'members_template'              => ListingSettingsRepo::defaultMembersTemplate(),
            'affiliates_section_template'   => ListingSettingsRepo::defaultAffiliatesSectionTemplate(),
            'newsfeed_template'             => ListingSettingsRepo::defaultNewsfeedTemplate(),
            'codes_submit_form_template'    => ListingSettingsRepo::defaultCodesSubmitFormTemplate(),
            'join_form_template'            => ListingSettingsRepo::defaultJoinFormTemplate(),
            'affiliate_apply_form_template' => ListingSettingsRepo::defaultAffiliateApplyFormTemplate(),
            'contact_form_template'         => ListingSettingsRepo::defaultContactFormTemplate(),
            'codes_template'                => ListingSettingsRepo::defaultCodesTemplate(),
            'update_form_template'          => ListingSettingsRepo::defaultUpdateFormTemplate(),
            'reset_form_template'           => ListingSettingsRepo::defaultResetFormTemplate(),
            'success_template'              => SuccessRenderer::defaultListingTemplate(),
            default                         => null,
        };
    }

    /** The setting that holds the Global template one of the tab's boxes hands on to. */
    public static function globalKey(string $key): string
    {
        return $key === 'success_template' ? ListingSuccessMessage::GLOBAL_KEY : 'listing_default_' . $key;
    }

    /** Whether two texts are the same once line endings and the space around them are left out. */
    public static function sameText(string $a, string $b): bool
    {
        return self::normalised($a) === self::normalised($b);
    }

    /**
     * What Save stores for a box sent as $sent: null, so the listing follows the Global
     * template, then Luster's own, when the box is empty, Luster's built-in text or the
     * Global text; otherwise the text. A box sent back as it was saved keeps exactly that,
     * even the built-in or Global text, so a template the listing holds on purpose is never
     * dropped by saving the tab (a Fanatically import's pin, TemplateRescueScope, holds the
     * standard template, or the Global one it showed before, to keep the listing looking the
     * way it did); Reset to Default ($reset) gives it up.
     */
    public static function stored(string $key, string $sent, ?string $saved, ?string $global, bool $reset): ?string
    {
        $text = self::normalised($sent);
        if ($saved !== null && $text !== '' && $text === self::normalised($saved) && !$reset) {
            return $saved;
        }
        if ($text === '') {
            return null;
        }
        $builtIn = self::builtIn($key);
        if ($builtIn !== null && $text === self::normalised($builtIn)) {
            return null;
        }
        if ($global !== null && $text === self::normalised($global)) {
            return null;
        }
        return $sent;
    }

    private static function normalised(string $text): string
    {
        return trim(str_replace("\r\n", "\n", $text));
    }
}
