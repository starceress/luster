<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Where each template's text comes from when its box is empty: the Global template,
 then Luster's own template or layout. Written from the code that draws each page.
*/

declare(strict_types=1);

namespace Luster\Support\TemplateCheck;

use Luster\Repositories\ListingSettingsRepo;
use Luster\Repositories\SiteSettingsRepo;

/**
 * An empty box isn't a template with everything missing: the page draws something
 * else, and that's what fans get.
 *
 * - A listing's own template hands on to the Global one (ListingTemplateResolver), and
 *   an empty Global template to Luster's own. Join Rules work their own way (ActiveRules).
 * - Luster's own is a template for Statistics (public/embed/stats.php fills the
 *   built-in text like any other), the Owned and Joined family on Collective Templates
 *   (owned.php, joined.php and the latest and random pages use
 *   SiteSettingsRepo::collectiveDefaults()), the grouped KIM list (kim.php), and the
 *   collective Adoption and Update forms (adopt.php, collective-update.php). Every
 *   other page draws its own layout, which has no template to check; the Success
 *   Messages draw Luster's own message for each form (SuccessRenderer::defaultTemplate()).
 *
 * Most pages count a box of nothing but spaces as empty. Some collective pages only
 * count a box with nothing in it at all, and draw spaces as the template (isEmpty()).
 */
final class TemplateSources
{
    /** A listing's own templates: each hands on to the Global one, 'listing_default_' + its key. */
    private const LISTING_KEYS = [
        'members_template', 'stats_template', 'affiliates_section_template', 'codes_template', 'newsfeed_template',
        'success_template', 'join_form_template', 'update_form_template', 'reset_form_template', 'contact_form_template',
        'codes_submit_form_template', 'affiliate_apply_form_template',
    ];

    /** Collective templates whose page uses Luster's own text when the box is empty. */
    private const COLLECTIVE_BUILT_INS = [
        'owned_template', 'past_owned_template', 'latest_listing_template', 'random_listing_template', 'joined_template',
        'latest_joined_listing_template', 'random_joined_listing_template', 'collective_kim_list_grouped_template',
        'collective_adoption_form_template', 'collective_update_form_template',
    ];

    /** Collective templates whose page draws any text but '' as the template, spaces too (a !== '' test). */
    private const EMPTY_ONLY_WHEN_BLANK = [
        'collective_kim_list_overview_template', 'collective_kim_list_subject_template', 'collective_kim_list_grouped_template',
        'collective_contact_form_template', 'collective_affiliate_apply_form_template', 'kim_signup_form_template',
        'kim_update_form_template', 'kim_reset_form_template',
    ];

    /** Collective templates whose page takes Luster's own for '' or '0' and draws spaces as the template (?:). */
    private const EMPTY_WHEN_FALSY = ['collective_adoption_form_template', 'collective_update_form_template'];

    /** What fans get instead of an empty box: */
    public const GLOBAL_TEMPLATE = 'global';      // the Global template (a listing's own box only)
    public const BUILT_IN        = 'built_in';    // Luster's own template text (builtIn())
    public const LAYOUT          = 'layout';      // Luster's own layout, drawn without a template
    public const OWN_MESSAGES    = 'messages';    // Luster's own message for each form (Success Messages)
    public const NOTHING         = 'nothing';     // nothing at all (Join Rules with no text)

    private function __construct() {}

    /** Whether this is a listing's own template (Templates tab), which hands on to a Global one. */
    public static function isListingKey(string $key): bool
    {
        return in_array($key, self::LISTING_KEYS, true);
    }

    /** The Global template a listing's own one hands on to, or null for any other key. */
    public static function globalKey(string $key): ?string
    {
        return self::isListingKey($key) ? 'listing_default_' . $key : null;
    }

    /** Whether this is a Global template (Global Templates page). */
    public static function isGlobalKey(string $key): bool
    {
        return str_starts_with($key, 'listing_default_') && self::isListingKey(substr($key, strlen('listing_default_')));
    }

    /**
     * What fans get when this box and anything it hands on to are empty: BUILT_IN,
     * LAYOUT, OWN_MESSAGES or NOTHING.
     */
    public static function lastResort(string $key): string
    {
        $own = self::isGlobalKey($key) ? substr($key, strlen('listing_default_')) : $key;
        return match (true) {
            $own === 'stats_template', in_array($own, self::COLLECTIVE_BUILT_INS, true) => self::BUILT_IN,
            $own === 'success_template', $own === 'collective_success_template'          => self::OWN_MESSAGES,
            $own === 'rules_body'                                                         => self::NOTHING,
            default                                                                       => self::LAYOUT,
        };
    }

    /** Luster's own template text, when lastResort() is BUILT_IN; else null. */
    public static function builtIn(string $key): ?string
    {
        if (self::lastResort($key) !== self::BUILT_IN) {
            return null;
        }
        $own = self::isGlobalKey($key) ? substr($key, strlen('listing_default_')) : $key;
        return match ($own) {
            'stats_template'                       => ListingSettingsRepo::defaultStatsTemplate(),
            'collective_kim_list_grouped_template' => SiteSettingsRepo::defaultCollectiveKimListGroupedTemplate(),
            'collective_adoption_form_template'    => SiteSettingsRepo::defaultCollectiveAdoptionFormTemplate(),
            'collective_update_form_template'      => SiteSettingsRepo::defaultCollectiveUpdateFormTemplate(),
            default                                => SiteSettingsRepo::collectiveDefaults()[$own],
        };
    }

    /**
     * Whether this box counts as empty, as its page reads it: nothing but spaces on most
     * pages; on some collective ones, nothing at all (or '0', for a page that tests it
     * with ?:), so a box of spaces is drawn as the template.
     */
    public static function isEmpty(string $key, ?string $text): bool
    {
        return match (true) {
            $text === null                                     => true,
            in_array($key, self::EMPTY_ONLY_WHEN_BLANK, true)  => $text === '',
            in_array($key, self::EMPTY_WHEN_FALSY, true)       => $text === '' || $text === '0',
            default                                            => trim($text) === '',
        };
    }
}
