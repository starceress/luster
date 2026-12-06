<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 What each Luster template really fills in, for templates an importer writes. A
 translated template may only be saved when every token left in it is one its
 destination fills, and when it has the parts that destination can't work without.
*/

declare(strict_types=1);

namespace Luster\Import;

use Luster\Repositories\EmailTemplateRepo;
use Luster\Support\OwnerNotice;

/**
 * The tokens each import destination fills, and what it needs to work.
 *
 * Page templates are listed by hand, from the code that draws them (public/embed/*.php
 * and the renderers they call). The real-database check (TemplateContractsCheck) saves
 * a template holding every token listed here into each destination, draws the real
 * embed (the Success Message through ListingSuccessMessage, which every listing form
 * calls), and fails if any of them is still in the page, so a list can't claim a token
 * its page doesn't fill.
 *
 * Email templates are taken from the builder their emails use, so they can't drift.
 *
 * Only what an importer can write is listed, not everything a destination supports:
 * this is a gate for imports, not a token reference.
 */
final class TemplateContracts
{
    /**
     * Page templates: values ({name}), conditions ({if_name}...{/if_name}), and what the
     * template needs to work. 'needs' are tokens it must all have; 'needs_one_of' are
     * loops of which it must have at least one, because the page only fills the rest
     * (and only shows the template at all) when it has one.
     *
     * @var array<string, array{values: list<string>, conditions: list<string>, needs: list<string>, needs_one_of: list<string>, why: string}>
     */
    private const PAGES = [
        // public/embed/affiliates.php and codes.php draw the collective page with the
        // same code as a listing's, so the two collective templates fill the same.
        'affiliates_section_template'            => self::AFFILIATES_PAGE,
        'collective_affiliates_section_template' => self::AFFILIATES_PAGE,
        'codes_template'                         => self::CODES_PAGE,
        'collective_codes_template'              => self::CODES_PAGE,

        // public/embed/stats.php ({previous_owners} through PreviousOwnersRenderer)
        'stats_template' => [
            'values'       => ['listing_title', 'listing_subject', 'listing_subject_or_title', 'listing_url',
                               'listing_description', 'stat_opened', 'stat_updated', 'stat_approved', 'stat_pending',
                               'stat_total', 'stat_countries', 'stat_affiliates', 'stat_newmembers', 'approved_by_link',
                               'site_name', 'site_url', 'owner_name', 'previous_owners'],
            'conditions'   => ['approved_by', 'listing_description', 'stat_updated', 'stat_opened', 'stat_newmembers',
                               'stat_affiliates', 'site_name', 'previous_owners'],
            'needs'        => [],
            'needs_one_of' => [],
            'why'          => '',
        ],
        // public/embed/collective-stats.php
        'collective_stats_template' => [
            'values'       => ['site_name', 'site_url', 'owner_name', 'owned_active', 'owned_upcoming', 'joined_active',
                               'members_approved', 'members_pending', 'affiliates_sitewide', 'affiliates_total',
                               'owned_newest_subject', 'owned_newest_url', 'owned_random_subject', 'owned_random_url'],
            'conditions'   => ['owned_upcoming', 'pending', 'affiliates_sitewide', 'affiliates_total', 'site_name'],
            'needs'        => [],
            'needs_one_of' => [],
            'why'          => '',
        ],
        // public/embed/owned.php, through ListingRowRenderer's sectioned mode: the Past
        // view's own template, and the one every other view uses.
        'owned_template'      => self::OWNED_PAGE,
        'past_owned_template' => self::OWNED_PAGE,
        // public/embed/joined.php, through JoinedListingRowRenderer's section mode
        'joined_template' => [
            'values'       => ['current_count', 'total_count'],
            'conditions'   => ['current_listings', 'no_current_listings'],
            'needs'        => [],
            'needs_one_of' => ['each_current_joined'],
            'why'          => "Luster lists your joined fanlistings with its own list block, and this template doesn't have one, "
                . "because Fanatically builds that list itself. Copy your design around Luster's list by hand.",
        ],
        // public/embed/wishlist.php: a section for each kind of entry, and whether
        // the page has any at all
        'wishlist_template' => [
            'values'       => ['site_name'],
            'conditions'   => ['has_top', 'has_wanted', 'has_granted', 'has_items', 'no_items'],
            'needs'        => [],
            'needs_one_of' => ['each_wishlist_item', 'each_wishlist_item_top', 'each_wishlist_item_wanted', 'each_wishlist_item_granted'],
            'why'          => "Luster lists your wishlist with its own list blocks, and this template doesn't have one, "
                . "because Fanatically builds that list itself. Copy your design around Luster's list by hand.",
        ],
        // public/embed/kim.php's grouped view (Addons\Kim\KimGroupedList::render()):
        // the page's own tokens. Each listing's are in its {each_kim_listing} block, where
        // the member loop is (ROWS).
        'collective_kim_list_grouped_template' => [
            'values'       => ['site_name', 'pagination', 'kim_nav', 'kim_list_url', 'kim_join_url', 'kim_update_url',
                               'kim_reset_url', 'kim_overview_url', 'kim_signup_url', 'lost_password_url'],
            'conditions'   => ['has_kim_members', 'no_kim_members', 'kim_list_url', 'kim_join_url', 'kim_update_url',
                               'kim_reset_url', 'kim_overview_url', 'kim_signup_url', 'lost_password_url'],
            'needs'        => [],
            'needs_one_of' => ['each_kim_listing'],
            'why'          => "Luster lists your KIM sign-ups with its own list block, and this template doesn't have one, "
                . "because Fanatically builds that list itself. Copy your design around Luster's list by hand.",
        ],
        // public/embed/kim.php's subject view: one listing's sign-ups
        'collective_kim_list_subject_template' => [
            'values'       => ['site_name', 'listing_title', 'listing_subject', 'listing_subject_or_title', 'listing_url',
                               'pagination', 'kim_nav', 'kim_list_url', 'kim_join_url', 'kim_update_url', 'kim_reset_url',
                               'kim_overview_url', 'kim_signup_url', 'lost_password_url'],
            'conditions'   => ['has_kim_members', 'no_kim_members', 'listing_subject', 'listing_title', 'kim_list_url',
                               'kim_join_url', 'kim_update_url', 'kim_reset_url', 'kim_overview_url', 'kim_signup_url',
                               'lost_password_url'],
            'needs'        => [],
            'needs_one_of' => ['each_kim_member'],
            'why'          => "Luster lists your KIM sign-ups with its own list block, and this template doesn't have one, "
                . "because Fanatically builds that list itself. Copy your design around Luster's list by hand.",
        ],
        // public/embed/join.php. The form pages also list the tokens of Luster's own
        // form, which a translation puts where Fanatically's {form} was
        // (FanaticallyTemplateTranslator::formBlock()).
        'join_form_template' => [
            'values'       => ['listing_title', 'listing_url', 'field_name', 'field_email', 'field_url', 'field_country',
                               'additional_fields', 'field_password', 'field_password_confirm', 'captcha_block',
                               'clear_button', 'update_url', 'lost_password_url'],
            'conditions'   => ['any_link', 'update_url', 'lost_password_url'],
            'needs'        => ['submit_button'],
            'needs_one_of' => [],
            'why'          => "This page has no {form}, so there's nowhere for Luster to put its form. Saved as it is, your "
                . "Join page would have no form. Copy your design around Luster's form by hand.",
        ],
        // public/embed/update.php (the sign-in step)
        'update_form_template' => [
            'values'       => ['listing_title', 'field_signin_email', 'field_signin_password', 'lost_password_url', 'clear_button'],
            'conditions'   => ['lost_password_url'],
            'needs'        => ['submit_button'],
            'needs_one_of' => [],
            'why'          => "This page has no {form}, so there's nowhere for Luster to put its form. Saved as it is, your "
                . "Update page would have no form. Copy your design around Luster's form by hand.",
        ],
        // public/embed/reset.php (the request step)
        'reset_form_template' => [
            'values'       => ['listing_title', 'field_email', 'clear_button', 'update_url'],
            'conditions'   => ['update_url'],
            'needs'        => ['submit_button'],
            'needs_one_of' => [],
            'why'          => "This page has no {form}, so there's nowhere for Luster to put its form. Saved as it is, your "
                . "Reset page would have no form. Copy your design around Luster's form by hand.",
        ],
        // A listing's Success Message, shown by every listing form once it's sent
        // (Support\ListingSuccessMessage, the one place they all draw it). Only the
        // moments the Fanatically import writes (FanaticallyTemplateTranslator::
        // composeSuccess()); {fan_name} and {action} are filled too, but nothing maps to
        // them. No embed shows it without a real form sent, so the real-database check
        // draws it through ListingSuccessMessage.
        'success_template' => [
            'values'       => ['listing_title', 'listing_url'],
            'conditions'   => ['joined_pending', 'updated', 'updated_pending', 'removed', 'reset_sent'],
            'needs'        => [],
            'needs_one_of' => [],
            'why'          => '',
        ],
    ];

    /**
     * What a page template's row loop fills for each row, for the templates an
     * importer builds from Fanatically's item files (the item goes inside the loop).
     * The real-database check draws each of these inside the loop.
     *
     * @var array<string, array{loop: string, inside?: string, values: list<string>, conditions: list<string>}>
     */
    private const ROWS = [
        'affiliates_section_template'            => self::AFFILIATE_ROW,
        'collective_affiliates_section_template' => self::AFFILIATE_ROW,
        // The same rows in every owned loop; the check draws the one its view lists.
        'owned_template'      => ['loop' => 'each_current'] + self::OWNED_ROW_VALUES,
        'past_owned_template' => ['loop' => 'each_past'] + self::OWNED_ROW_VALUES,
        // JoinedListingRowRenderer::render()
        'joined_template' => [
            'loop'       => 'each_current_joined',
            'values'     => ['listing_subject', 'listing_url', 'listing_category', 'listing_type', 'listing_image_url',
                             'date_joined', 'listing_status'],
            'conditions' => ['listing_image', 'no_listing_image'],
        ],
        // public/embed/wishlist.php's row: the same in every wishlist loop; the check
        // draws the one with every entry in it.
        'wishlist_template' => [
            'loop'       => 'each_wishlist_item',
            'values'     => ['item_subject', 'item_url', 'item_type', 'item_category', 'item_description', 'item_image_url'],
            'conditions' => ['item_url', 'no_item_url', 'item_category', 'item_description', 'item_image',
                             'type_top', 'type_wanted', 'type_granted'],
        ],
        // KimGroupedList::render(): each sign-up, inside its listing's block, so the
        // listing's own values are filled in its rows too.
        'collective_kim_list_grouped_template' => [
            'loop'       => 'each_kim_member',
            'inside'     => 'each_kim_listing',
            'values'     => ['member_name', 'member_url', 'listing_title', 'listing_subject', 'listing_subject_or_title',
                             'listing_url', 'listing_kim_count', 'listing_kim_more_url'],
            'conditions' => ['member_url', 'no_member_url', 'listing_kim_more', 'listing_subject', 'listing_title'],
        ],
        // kim.php's subject view: each sign-up, with the listing's conditions run
        // before the loop and its values filled after.
        'collective_kim_list_subject_template' => [
            'loop'       => 'each_kim_member',
            'values'     => ['member_name', 'member_url', 'listing_title', 'listing_subject', 'listing_subject_or_title', 'listing_url'],
            'conditions' => ['member_url', 'no_member_url', 'listing_subject', 'listing_title'],
        ],
    ];

    /**
     * public/embed/owned.php: a sectioned template (ListingRowRenderer::renderTemplate())
     * gets every status's count, condition and loop, whichever view it's drawn for.
     */
    private const OWNED_PAGE = [
        'values'       => ['current_owned_count', 'upcoming_owned_count', 'pending_owned_count',
                           'closed_owned_count', 'adopted_out_owned_count', 'total_count'],
        'conditions'   => ['current_listings', 'upcoming_listings', 'pending_listings',
                           'closed_listings', 'adopted_out_listings'],
        'needs'        => [],
        'needs_one_of' => ['each_current', 'each_upcoming', 'each_pending', 'each_closed', 'each_adopted_out', 'each_past'],
        'why'          => "Luster lists your owned fanlistings with its own list blocks, and this template doesn't have one, "
            . "because Fanatically builds that list itself. Copy your design around Luster's list by hand.",
    ];

    /** ListingRowRenderer::render(): what an owned listing's row can show, for the owned item. */
    private const OWNED_ROW_VALUES = [
        'values'     => ['listing_title', 'listing_url', 'listing_subject_or_title', 'listing_category', 'listing_image_url',
                         'member_count', 'member_pending_count', 'country_count', 'date_opened'],
        'conditions' => ['listing_image', 'listing_url', 'no_listing_url', 'pending', 'countries', 'listing_category', 'date_opened'],
    ];

    /** public/embed/affiliates.php, a listing's page or the collective one. */
    private const AFFILIATES_PAGE = [
        'values'       => ['affiliates_count', 'affiliate_apply_toggle', 'affiliate_apply_form'],
        'conditions'   => ['affiliates', 'no_affiliates'],
        'needs'        => [],
        'needs_one_of' => ['each_affiliate'],
        'why'          => "Luster lists your affiliates with its own list block, and this template doesn't have one, "
            . "because Fanatically builds that list itself. Copy your design around Luster's list by hand.",
    ];

    /**
     * public/embed/codes.php, a listing's page or the collective one: a saved template
     * gets its page tokens (CodesTemplateRenderer::pageTokens(); on the collective page
     * the website's name and no address), the donation pieces and its loops.
     * {pagination} only reaches the built-in page; page links follow a saved one.
     */
    private const CODES_PAGE = [
        'values'       => ['site_name', 'listing_title', 'listing_url', 'listing_subject_or_title',
                           'codes_submit_toggle', 'codes_submit_form'],
        'conditions'   => ['codes', 'no_codes'],
        'needs'        => [],
        'needs_one_of' => ['each_code', 'each_size_group'],
        'why'          => "Luster lists your codes with its own list block, and this template doesn't have one, "
            . "because Fanatically builds that list itself. Copy your design around Luster's list by hand.",
    ];

    /** AffiliateRowRenderer::render(), for a listing's affiliates or the collective's. */
    private const AFFILIATE_ROW = [
        'loop'       => 'each_affiliate',
        'values'     => ['aff_name', 'aff_url', 'aff_image_url', 'aff_image'],
        'conditions' => ['aff_image', 'no_aff_image'],
    ];

    /**
     * Member emails, all filled by EmailTemplateRepo::buildTokens(), and the owner's
     * notices about members and code donations, which are too. A code donation for
     * the collective fills the listing's tokens with the site's.
     */
    private const MEMBER_EMAILS = ['join', 'approve', 'update', 'remove', 'reset', 'notify_join', 'notify_update', 'notify_code', 'code_approved'];

    /** Affiliate emails, filled by EmailTemplateRepo::buildAffiliateTokens(). */
    private const AFFILIATE_EMAILS = ['affiliate_applied', 'affiliate_approved'];

    /** KIM emails, filled by EmailTemplateRepo::buildKimTokens(). */
    private const KIM_EMAILS = ['kim_approved', 'kim_applied'];

    /**
     * Emails that send a set-password link, which ApprovalEmails only makes when the
     * email has {reset_url}. Without it, a fan who didn't choose a password at join
     * would never get one. The Fanatically import adds Luster's own sentence with the
     * link to an approval email that has none (Star's S3), so for that import this is
     * only a safety net.
     */
    private const LINK_EMAILS = [
        'approve'      => "Fanatically's approval email has no set-password link ({reset_url}). Luster's approval email "
            . "sends one, so a fan who didn't choose a password when joining can get in. Copy your wording into "
            . "Luster's approval email by hand, and keep its {reset_url} link.",
        'kim_approved' => "Fanatically's KIM approval email has no set-password link ({reset_url}). Luster's sends one, so "
            . "the person can get in to update their entry. Copy your wording into Luster's KIM approval email by "
            . "hand, and keep its {reset_url} link.",
    ];

    /** Whether there's a contract for this destination at all. */
    public static function has(string $key): bool
    {
        return self::tokens($key) !== null;
    }

    /** Whether a token, as it's written in a template ({x}, {if_x} or {/if_x}), is one this destination fills. */
    public static function accepts(string $key, string $token): bool
    {
        return in_array($token, self::tokens($key) ?? [], true);
    }

    /**
     * The row loop of a destination that has one, and every token it fills for each
     * row, as written in a template. Null for a destination without one.
     *
     * @return array{loop: string, inside: ?string, tokens: list<string>}|null
     */
    public static function rowTokens(string $key): ?array
    {
        $row = self::ROWS[$key] ?? null;
        if ($row === null) {
            return null;
        }
        $tokens = array_map(static fn(string $v): string => '{' . $v . '}', $row['values']);
        foreach ($row['conditions'] as $condition) {
            $tokens[] = '{if_' . $condition . '}';
            $tokens[] = '{/if_' . $condition . '}';
        }

        return ['loop' => $row['loop'], 'inside' => $row['inside'] ?? null, 'tokens' => $tokens];
    }

    /** Whether a token, as it's written in a template, is one this destination's row loop fills. */
    public static function acceptsRow(string $key, string $token): bool
    {
        return in_array($token, self::rowTokens($key)['tokens'] ?? [], true);
    }

    /**
     * Every token this destination fills, as written in a template: each value, and
     * both tags of each condition. Null for a destination with no contract.
     *
     * @return list<string>|null
     */
    public static function tokens(string $key): ?array
    {
        if (isset(self::PAGES[$key])) {
            $tokens = array_map(static fn(string $v): string => '{' . $v . '}', self::PAGES[$key]['values']);
            foreach (self::PAGES[$key]['conditions'] as $condition) {
                $tokens[] = '{if_' . $condition . '}';
                $tokens[] = '{/if_' . $condition . '}';
            }
            return $tokens;
        }

        $type = self::emailType($key);
        $tokens = match (true) {
            $type === null                                => null,
            in_array($type, self::MEMBER_EMAILS, true)    => array_keys(EmailTemplateRepo::buildTokens('', '', '')),
            in_array($type, self::AFFILIATE_EMAILS, true) => array_keys(EmailTemplateRepo::buildAffiliateTokens('', '', '')),
            in_array($type, self::KIM_EMAILS, true)       => array_keys(EmailTemplateRepo::buildKimTokens()),
            default                                       => null,
        };
        // The owner's notices that link to where their thing is waiting add it when
        // they're sent (OwnerNotice::send()).
        if ($tokens !== null && in_array($type, OwnerNotice::ADMIN_LINK_TYPES, true)) {
            $tokens[] = '{admin_url}';
        }

        return $tokens;
    }

    /**
     * Why a translated template can't be saved to this destination even though every
     * token in it is filled: it's missing something the destination needs. Null when
     * nothing is missing.
     */
    public static function missing(string $key, string $content): ?string
    {
        if (isset(self::PAGES[$key])) {
            $page = self::PAGES[$key];
            foreach ($page['needs'] as $needed) {
                if (!str_contains($content, '{' . $needed . '}')) {
                    return $page['why'];
                }
            }
            if ($page['needs_one_of'] === []) {
                return null;
            }
            foreach ($page['needs_one_of'] as $loop) {
                if (str_contains($content, '{' . $loop . '}') && str_contains($content, '{/' . $loop . '}')) {
                    return null;
                }
            }
            return $page['why'];
        }

        $type = self::emailType($key);
        if ($type !== null && isset(self::LINK_EMAILS[$type]) && !str_contains($content, '{reset_url}')) {
            return self::LINK_EMAILS[$type];
        }

        return null;
    }

    /**
     * The page templates listed here, with what each needs, for the real-database check.
     *
     * @return array<string, array{needs: list<string>, needs_one_of: list<string>}>
     */
    public static function pages(): array
    {
        $pages = [];
        foreach (self::PAGES as $key => $page) {
            $pages[$key] = ['needs' => $page['needs'], 'needs_one_of' => $page['needs_one_of']];
        }
        return $pages;
    }

    private static function emailType(string $key): ?string
    {
        return str_starts_with($key, 'email:') ? substr($key, 6) : null;
    }
}
