<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Translates Fanatically template tokens to their Luster equivalents. The token
 maps come from Fanatically's shipped templates (1.1.9, checked again against
 1.2.3) and the code that fills them, and each Luster token is one its destination
 really fills (TemplateContracts).

 Never executes content. Never performs I/O. Pure transformation only.
*/

declare(strict_types=1);

namespace Luster\Import;

use Luster\Repositories\ListingSettingsRepo;

/**
 * Translates Fanatically template tokens to Luster equivalents.
 *
 * Each display template file has its own token map. A token valid in one source
 * type is not assumed to be valid in another. The source type is resolved from an
 * explicit path-to-type allowlist; the broad ZipTemplateReader category ('display',
 * 'email', 'per-listing') is not sufficient.
 *
 * A page template is got ready first (FanaticallyPageCleanup): the comments
 * Fanatically never showed come out, then the parts Luster can't show and that only
 * ever added something (LEFT_OUT), and both are reported. On a form page, the
 * messages for after the form was sent are taken out and shown (FORM_PAGES). Where
 * Fanatically drew a whole block itself, Luster's own goes in its place: the form
 * for {form}, the codes list for {codes_list} (PAGE_BLOCKS). Emails are left as
 * they are.
 *
 * An entry is importable only when:
 *  - every token in the source is in its type's map (unmappedTokens is empty), and
 *    the destination fills every Luster token the map gives
 *  - containsPhp is false
 *  - unsupportedStructure is false
 *  - targetTemplateKey is not null
 *  - nothing Luster leaves out sits inside an HTML tag, a page's conditions open
 *    and close in order, each block Luster draws itself ({form}, {codes_list}...)
 *    is there at most once and outside any tag, and a form page has no form of
 *    its own, otherwise manualOnlyReason says which
 *  - the destination has what it needs (TemplateContracts::missing() is null),
 *    otherwise manualOnlyReason says what's missing
 *  - translated output is within MAX_TEMPLATE_BYTES
 *
 * Entries failing any condition are preview_only: they may be viewed and downloaded
 * (the download gives the owner's original, comments and all) but must never be
 * written to Luster template storage.
 */
final class FanaticallyTemplateTranslator
{
    /** MySQL TEXT column limit in bytes. Templates exceeding this cannot be imported. */
    public const MAX_TEMPLATE_BYTES = 65_535;

    /**
     * How many of the owner's tokens a reason names, and how long each can be. A
     * reason is kept for every row whose page is made from the same file (every
     * folder under one site-wide affiliate-item.php), so naming all of a file's
     * tokens, or one very long one, could outgrow what Luster can hold.
     */
    private const REASON_TOKENS_SHOWN = 5;
    private const REASON_TOKEN_CHARS  = 64;

    /**
     * Maps a Fanatically source file path to its template type key.
     * Paths are relative to the detected ZIP root (after root-prefix stripping).
     * For per-listing entries, only the basename is significant.
     *
     * @var array<string, string>  normalizedPath → type
     */
    private const PATH_TO_TYPE = [
        'templates/display/stats.php'             => 'stats',
        'templates/display/members.php'           => 'members_row',
        'templates/display/join.php'              => 'join_form',
        'templates/display/update.php'            => 'update_form',
        'templates/display/lostpass.php'          => 'reset_form',
        'templates/display/affiliates.php'        => 'affiliates',
        'templates/display/codes.php'             => 'codes',
        'templates/display/collective-stats.php'  => 'collective_stats',
        'templates/display/owned-listings.php'    => 'owned_listings',
        'templates/display/owned-listings-past.php' => 'owned_listings_past',
        'templates/display/owned-listing-item.php'=> 'owned_listing_item',
        'templates/display/joined.php'            => 'joined_listings',
        'templates/display/affiliate-item.php'    => 'affiliate_item',
        'templates/display/wishlist.php'          => 'wishlist',
        'templates/display/wishlist-item.php'     => 'wishlist_item',
        'templates/display/kim.php'               => 'kim_signup',
        'templates/display/kim-item.php'          => 'kim_item',
        'templates/display/adopt.php'             => 'adopt_form',
        'templates/display/rules.php'             => 'rules',
        'templates/display/delete.php'            => 'delete_form',
        'templates/display/head.php'              => 'head',
        'templates/email/join.txt'                => 'email_join',
        'templates/email/approved.txt'            => 'email_approve',
        'templates/email/lostpassword.txt'        => 'email_reset',
        'templates/email/removal.txt'             => 'email_remove',
        'templates/email/update.txt'              => 'email_update',
        'templates/email/update-approved.txt'     => 'email_update_approved',
        'templates/email/update-pending.txt'      => 'email_update_pending',
        'templates/email/admin-new-member.txt'    => 'email_admin_new_member',
        'templates/email/affiliate-approved.txt'  => 'email_affiliate_approved',
        'templates/email/admin-new-affiliate.txt' => 'email_admin_new_affiliate',
        'templates/email/reset-password.txt'      => 'email_reset_password',
        'templates/email/donor-code-approved.txt' => 'email_code_approved',
        'templates/email/admin-new-code-donation.txt' => 'email_admin_code_donation',
        'templates/email/kim-approved.txt'        => 'email_kim_approved',
        'templates/email/kim-suggestion.txt'      => 'email_kim_suggestion',
        'templates/email/admin-overdue-listings.txt' => 'email_admin_overdue',
        'templates/email/admin-member-update.txt' => 'email_admin_member_update',
    ];

    /**
     * Maps each template type to the Luster template key it targets.
     * null = no Luster equivalent; these are always preview_only.
     *
     * @var array<string, string|null>
     */
    private const TYPE_TO_TARGET_KEY = [
        'stats'              => 'stats_template',
        'members_row'        => null,            // Row template; structurally incompatible
        'join_form'          => 'join_form_template',
        'update_form'        => 'update_form_template',
        'reset_form'         => 'reset_form_template',
        'affiliates'         => 'affiliates_section_template',
        'codes'              => 'codes_template',
        'collective_stats'   => 'collective_stats_template',
        'owned_listings'     => 'owned_template',
        'owned_listings_past' => null,           // Past listings page: no translation rules for it yet
        'owned_listing_item' => null,            // Row template; structurally incompatible
        'joined_listings'    => 'joined_template',
        'affiliate_item'     => 'affiliates_section_template', // half of the affiliates page (composeAffiliates())
        'wishlist'           => 'wishlist_template',
        'wishlist_item'      => null,            // Row template; structurally incompatible
        'kim_signup'         => null,            // KIM templates: collective scope only; no direct per-listing key
        'kim_item'           => null,            // Row template; structurally incompatible
        'adopt_form'         => null,            // Adoption form: collective scope only
        'rules'              => null,            // Rules body managed by RulesAddon, not a template key
        'delete_form'        => null,            // No delete form template in Luster
        'head'               => null,            // CSS/head include; not a Luster template
        'email_join'         => 'email:join',
        'email_approve'      => 'email:approve',
        'email_reset'        => 'email:reset',
        'email_remove'       => 'email:remove',
        'email_update'       => 'email:update',
        'email_update_approved' => null,         // Luster merges approve + approve_pending into one type
        'email_update_pending'  => null,         // No direct equivalent
        'email_admin_new_member'      => 'email:notify_join',
        'email_affiliate_approved'    => null,   // No affiliate-approved email in Luster
        'email_admin_new_affiliate'   => null,
        'email_reset_password'        => null,   // Luster uses reset_form for token-based reset; no "new password" email
        'email_code_approved'         => 'email:code_approved',
        'email_admin_code_donation'   => null,
        'email_kim_approved'          => null,
        'email_kim_suggestion'        => null,
        'email_admin_overdue'         => null,
        'email_admin_member_update'   => null,   // Admin notice of a member's update: Luster has no such email
    ];

    /**
     * Token maps per template type: Fanatically token → Luster token.
     *
     * Every token in a source template must be a key here, or the template isn't
     * importable: a Fanatically token that happens to share a Luster token's name can
     * mean something else (stats {approved_by} is a link with the network's full name in
     * Fanatically, an acronym in Luster), so nothing passes on its name alone. Every
     * value must be one its destination really fills (TemplateContracts), which
     * FanaticallyTemplateTranslatorTest checks. Conditions list both tags.
     *
     * A token is only here when the Luster one means the same thing. One with no exact
     * match is left out, so a template using it stays a manual copy.
     *
     * @var array<string, array<string, string>>
     */
    private const TOKEN_MAPS = [
        'stats' => [
            '{title}'           => '{listing_title}',
            // Fanatically shows the title when the subject is blank, and so does this
            // Luster token, when the page is drawn. {listing_subject} wouldn't do: a
            // subject can still be blank after an import that kept a listing as it
            // was, or on a listing a site-wide template reaches.
            '{subject}'         => '{listing_subject_or_title}',
            '{description}'     => '{listing_description}',
            '{member_count}'    => '{stat_approved}',
            '{pending_count}'   => '{stat_pending}',
            '{countries_count}' => '{stat_countries}',
            '{newest_member}'   => '{stat_newmembers}',
            '{last_updated}'    => '{stat_updated}',
            '{opened_date}'     => '{stat_opened}',
            // Fanatically's {approved_by} is the network's full name as a link;
            // Luster's {approved_by} is an acronym, and {approved_by_link} the link.
            '{approved_by}'     => '{approved_by_link}',
            '{owner_name}'      => '{owner_name}',
            '{collective_name}' => '{site_name}',
            '{collective_url}'  => '{site_url}',
            '{previous_owners}' => '{previous_owners}',
            '{if_description}'      => '{if_listing_description}',
            '{/if_description}'     => '{/if_listing_description}',
            '{if_last_updated}'     => '{if_stat_updated}',
            '{/if_last_updated}'    => '{/if_stat_updated}',
            '{if_opened_date}'      => '{if_stat_opened}',
            '{/if_opened_date}'     => '{/if_stat_opened}',
            '{if_newest_member}'    => '{if_stat_newmembers}',
            '{/if_newest_member}'   => '{/if_stat_newmembers}',
            '{if_approved_by}'      => '{if_approved_by}',
            '{/if_approved_by}'     => '{/if_approved_by}',
            '{if_collective}'       => '{if_site_name}',
            '{/if_collective}'      => '{/if_site_name}',
            '{if_previous_owners}'  => '{if_previous_owners}',
            '{/if_previous_owners}' => '{/if_previous_owners}',
            // Left out (LEFT_OUT): the FFF badge. No exact Luster match: {total_count},
            // {affiliate_count} and {if_affiliates} (the stats page doesn't count them).
        ],

        'collective_stats' => [
            '{owned_count}'          => '{owned_active}',
            '{owned_upcoming}'       => '{owned_upcoming}',
            '{joined_count}'         => '{joined_active}',
            '{member_count}'         => '{members_approved}',
            '{pending_members}'      => '{members_pending}',
            '{affiliate_count}'      => '{affiliates_sitewide}',
            '{total_affiliate_count}'=> '{affiliates_total}',
            '{collective_name}'      => '{site_name}',
            '{collective_url}'       => '{site_url}',
            '{owner_name}'           => '{owner_name}',
            '{newest_owned_url}'     => '{owned_newest_url}',
            '{random_owned_url}'     => '{owned_random_url}',
            '{if_upcoming}'          => '{if_owned_upcoming}',
            '{/if_upcoming}'         => '{/if_owned_upcoming}',
            '{if_affiliates}'        => '{if_affiliates_sitewide}',
            '{/if_affiliates}'       => '{/if_affiliates_sitewide}',
            '{if_total_affiliates}'  => '{if_affiliates_total}',
            '{/if_total_affiliates}' => '{/if_affiliates_total}',
            '{if_pending_members}'   => '{if_pending}',
            '{/if_pending_members}'  => '{/if_pending}',
            '{if_collective}'        => '{if_site_name}',
            '{/if_collective}'       => '{/if_site_name}',
            // No exact Luster match: {newest_owned_name} and {random_owned_name} (Fanatically
            // shows the subject, or the title when the subject is blank; Luster's
            // {owned_*_subject} is blank then, and {owned_*_title} is always the title).
            // Inside their own conditions they're left out with them (LEFT_OUT), like the
            // wishlist count, random and latest joined, the pictures and the FFF badge.
        ],

        'owned_listings' => [
            '{current_count}'        => '{current_owned_count}',
            '{pending_count}'        => '{pending_owned_count}',
            '{upcoming_count}'       => '{upcoming_owned_count}',
            '{closed_count}'         => '{closed_owned_count}',
            '{adopted_out_count}'    => '{adopted_out_owned_count}',
            '{if_current_listings}'  => '{if_current_listings}',
            '{/if_current_listings}' => '{/if_current_listings}',
            '{if_pending_listings}'  => '{if_pending_listings}',
            '{/if_pending_listings}' => '{/if_pending_listings}',
            '{if_upcoming_listings}' => '{if_upcoming_listings}',
            '{/if_upcoming_listings}'=> '{/if_upcoming_listings}',
            '{if_closed_listings}'   => '{if_closed_listings}',
            '{/if_closed_listings}'  => '{/if_closed_listings}',
            '{if_adopted_out_listings}'  => '{if_adopted_out_listings}',
            '{/if_adopted_out_listings}' => '{/if_adopted_out_listings}',
            // No exact Luster match: the list blocks {content}, {current_content},
            // {pending_content}, {upcoming_content} (Luster uses {each_current} loops instead),
            // {count} and {if_listings} (they follow the page's view, not always "current"),
            // {no_listings}, {if_no_listings}, {affiliate_count}, {total_affiliate_count},
            // {if_affiliates}, {if_total_affiliates} (the owned page doesn't fill them),
            // {category_nav}, {category_dropdown} and their conditions.
        ],

        'joined_listings' => [
            '{current_count}'       => '{current_count}',
            '{if_current_listings}' => '{if_current_listings}',
            '{/if_current_listings}'=> '{/if_current_listings}',
            // No exact Luster match: the list blocks {content}, {current_content},
            // {pending_content}, {content_list}, {current_content_list}, {pending_content_list}
            // (Luster uses an {each_current_joined} loop), {pending_count},
            // {if_pending_listings}, {if_listings}, {no_listings}, {if_no_listings},
            // {category_nav}, {category_dropdown} and their conditions.
        ],

        // The form pages' {form}, {if_form}, {if_success} and update's {if_pending} are
        // handled before translating (FORM_PAGES), so they're not here. {subject} has no
        // exact match: the form pages fill the subject as saved, which can be blank.
        'join_form' => [
            '{title}'       => '{listing_title}',
            '{listing_url}' => '{listing_url}',
        ],

        'update_form' => [
            '{title}'       => '{listing_title}',
        ],

        'reset_form' => [
            '{title}'       => '{listing_title}',
        ],

        'affiliates' => [
            '{affiliates_count}' => '{affiliates_count}',
            '{apply_button}'     => '{affiliate_apply_toggle}',
            '{if_affiliates}'    => '{if_affiliates}',
            '{/if_affiliates}'   => '{/if_affiliates}',
            '{if_no_affiliates}' => '{if_no_affiliates}',
            '{/if_no_affiliates}'=> '{/if_no_affiliates}',
            '{apply_form}'       => '{affiliate_apply_form}',
            // {affiliates}, {affiliates_list} and {no_affiliates} become Luster's own
            // blocks, with the item inside the loop (composeAffiliates()).
        ],

        'codes' => [
            // A saved codes template gets the listing's title as {site_name}, and its
            // address and name (CodesTemplateRenderer::pageTokens()).
            '{title}'           => '{site_name}',
            '{listing_url}'     => '{listing_url}',
            // Fanatically's codes page shows the subject, or the title when there's none.
            '{subject}'         => '{listing_subject_or_title}',
            '{donation_button}' => '{codes_submit_toggle}',
            '{donation_form}'   => '{codes_submit_form}',
            // {codes_list} and {no_codes} become Luster's own blocks (PAGE_BLOCKS);
            // {size_nav} and {pagination} are left out (LEFT_OUT).
        ],

        'wishlist' => [
            // Wishlist template: most structure is pre-rendered in Fanatically.
            // Luster's wishlist_template uses {each_wishlist_item} loops.
            // No safe flat-token mapping exists; any Fanatically wishlist with {wishlist_items}
            // or similar block tokens will be unsupportedStructure.
        ],

        'email_join' => [
            '{name}'            => '{fan_name}',
            '{listing_title}'   => '{listing_title}',
            '{password}'        => '{fan_password}',
            '{update_link}'     => '{form_url_update}',
            '{collective_name}' => '{site_name}',
            '{owner_name}'      => '{owner_name}',
        ],

        'email_approve' => [
            '{name}'            => '{fan_name}',
            '{listing_title}'   => '{listing_title}',
            '{update_link}'     => '{form_url_update}',
            '{collective_name}' => '{site_name}',
            '{owner_name}'      => '{owner_name}',
        ],

        // email_reset has no map: it is manual-only (see MANUAL_ONLY_TYPES).

        'email_remove' => [
            '{name}'            => '{fan_name}',
            '{listing_title}'   => '{listing_title}',
            '{collective_name}' => '{site_name}',
            '{owner_name}'      => '{owner_name}',
        ],

        'email_update' => [
            '{name}'            => '{fan_name}',
            '{listing_title}'   => '{listing_title}',
            '{collective_name}' => '{site_name}',
            '{owner_name}'      => '{owner_name}',
        ],

        // admin-new-member.txt. Filed under the type it resolves to, or it never had a map.
        'email_admin_new_member' => [
            '{name}'            => '{fan_name}',
            '{email}'           => '{fan_email}',
            '{url}'             => '{fan_url}',
            '{country}'         => '{fan_country}',
            '{listing_title}'   => '{listing_title}',
            '{collective_name}' => '{site_name}',
            '{owner_name}'      => '{owner_name}',
            // No exact Luster match: {admin_url}, {status_message}.
        ],

        'email_code_approved' => [
            '{name}'            => '{fan_name}',
            '{listing_title}'   => '{listing_title}',
            '{collective_name}' => '{site_name}',
            '{owner_name}'      => '{owner_name}',
        ],

        // Types with no safe mapping (null in TYPE_TO_TARGET_KEY) have no entry here —
        // they hit the null-target branch and become preview_only before token scanning.
    ];

    /**
     * Types that have a Luster counterpart but can never be imported automatically,
     * with the reason shown in the template preview. They stay preview_only and are
     * returned untranslated so the owner copies wording over by hand.
     *
     * email_reset: Fanatically's lost-password email sends the fan a brand-new
     * password ({password}). Luster's reset email sends a one-time {reset_url} link
     * and never has a password to fill in, so an imported copy would say
     * "Your password is:" followed by nothing and leave the fan with no way in.
     *
     * @var array<string, string>
     */
    private const MANUAL_ONLY_TYPES = [
        'email_reset' => 'Fanatically emails a new password here, but Luster emails a one-time reset link instead. '
            . 'Copy any wording you want into Luster\'s password reset email by hand, and keep its {reset_url} link.',
    ];

    /**
     * The parts of a page Luster can't show and that only ever added something to
     * it, so they're left out and named instead of stopping the whole file (Star's
     * S2). Conditions go as whole blocks, contents and all; values only where they
     * stand in the text (FanaticallyPageCleanup::leaveOut()). Anything not listed
     * here and not in the type's map still stops the file, so a typo is never
     * quietly removed. Each one is named in the owner's words for the preview.
     *
     * The newest and random owned lines go with their conditions: the names inside
     * them have no exact Luster match (TOKEN_MAPS).
     *
     * @var array<string, array{conditions: array<string, string>, values: array<string, string>}>
     */
    private const LEFT_OUT = [
        'stats' => [
            'conditions' => ['fff_badge' => 'the FansFansFans badge'],
            'values'     => ['fff_badge' => 'the FansFansFans badge'],
        ],
        'collective_stats' => [
            'conditions' => [
                'fff_collective_badge' => 'the FansFansFans badge',
                'wishlist'             => 'the wishlist count',
                'newest_owned'         => 'the newest fanlisting line',
                'random_owned'         => 'the random fanlisting line',
                'random_joined'        => 'a random joined fanlisting',
                'latest_joined'        => 'the newest joined fanlisting',
            ],
            'values' => [
                'fff_collective_badge' => 'the FansFansFans badge',
                'wishlist_count'       => 'the wishlist count',
                'newest_owned_image'   => "the newest fanlisting's picture",
                'random_owned_image'   => "the random fanlisting's picture",
                'random_joined_name'   => 'a random joined fanlisting',
                'random_joined_url'    => 'a random joined fanlisting',
                'random_joined_image'  => 'a random joined fanlisting',
                'latest_joined_name'   => 'the newest joined fanlisting',
                'latest_joined_url'    => 'the newest joined fanlisting',
                'latest_joined_image'  => 'the newest joined fanlisting',
            ],
        ],
        'codes' => [
            'conditions' => [],
            'values'     => [
                'size_nav'   => 'the menu of code sizes',
                // A saved codes template still gets page links: Luster draws them after it.
                'pagination' => 'the page links (Luster puts its own after the codes)',
            ],
        ],
    ];

    /**
     * The tokens that stand for a whole block of the page, which Fanatically drew
     * and Luster now draws instead (Star's S4), each with what it is, in words.
     * Each may appear once, outside any tag, script or style: a second copy would
     * draw the block twice (two forms, the codes listed twice, two donation forms
     * with one id), and inside a tag it would break the tag. blocksFor() says what
     * goes in place of the ones Luster swaps for a block of its own; the others are
     * in the type's map.
     *
     * @var array<string, array<string, string>>
     */
    private const PAGE_BLOCKS = [
        'join_form'   => ['{form}' => 'its form'],
        'update_form' => ['{form}' => 'its form'],
        'reset_form'  => ['{form}' => 'its form'],
        'codes'       => [
            '{codes_list}'      => 'its codes list',
            '{no_codes}'        => 'its "no codes yet" message',
            '{donation_button}' => 'its donation button',
            '{donation_form}'   => 'its donation form',
        ],
        'affiliates'  => [
            '{affiliates}'      => 'its affiliates',
            '{affiliates_list}' => 'its list of affiliates',
            '{no_affiliates}'   => 'its "no affiliates yet" message',
            '{apply_button}'    => 'its apply button',
            '{apply_form}'      => 'its application form',
        ],
    ];

    /**
     * Fanatically's affiliate-item.php tokens, each to the token Luster's
     * {each_affiliate} loop fills for one affiliate (TemplateContracts::rowTokens()).
     * The item goes inside that loop (composeAffiliates()).
     *
     * @var array<string, string>
     */
    private const AFFILIATE_ITEM_MAP = [
        '{affiliate_name}'  => '{aff_name}',
        '{affiliate_url}'   => '{aff_url}',
        // The whole picture, or nothing without one. Luster's {aff_image} is the same.
        '{affiliate_image}' => '{aff_image}',
        '{if_image}'        => '{if_aff_image}',
        '{/if_image}'       => '{/if_aff_image}',
        '{if_text}'         => '{if_no_aff_image}',
        '{/if_text}'        => '{/if_no_aff_image}',
    ];

    /**
     * The form pages (Star's S4). Fanatically drew the whole form itself as {form},
     * which the owner could never edit, so the owner's design is the HTML around
     * it. That comes over, and Luster's own form goes where {form} was
     * (formBlock()), so every box and button Luster needs is there.
     *
     * Luster only uses a form template while the form is showing, so in
     * Fanatically's terms:
     * - {if_form} is always on: its tags go and what's inside stays;
     * - the blocks for after the form was sent ({if_success}, and update's
     *   {if_pending}) are always off: they're taken out whole and shown on the
     *   preview, since Luster shows its own message then.
     * They're handled in Fanatically's own order (success, pending, form).
     *
     * 'taken_out': condition name => what its words were for, as the preview says
     * it. 'note': said on the preview for every file of that kind.
     *
     * @var array<string, array{taken_out: array<string, string>, note: string|null}>
     */
    private const FORM_PAGES = [
        'join_form' => [
            'taken_out' => ['success' => 'your thank-you message for after someone joins'],
            'note'      => null,
        ],
        'update_form' => [
            'taken_out' => [
                'success' => 'your message for after someone\'s update is saved',
                'pending' => 'your message for an update that\'s waiting for approval',
            ],
            'note'      => 'Luster\'s Update template is only the sign-in step. The page for changing details comes after it '
                . 'and is Luster\'s own, so your design reaches only the sign-in step.',
        ],
        'reset_form' => [
            'taken_out' => ['success' => 'your message for after the email is sent'],
            'note'      => 'Luster\'s Reset template is only the step where someone asks for the email. The page for choosing '
                . 'a new password comes after it and is Luster\'s own, so your design reaches only the first step.',
        ],
    ];

    /**
     * Tokens that indicate an unsupported structure when present in a template body.
     * Keyed by template type.
     *
     * @var array<string, list<string>>
     */
    private const UNSUPPORTED_STRUCTURE_SIGNALS = [
        'affiliates'  => ['{affiliates}', '{affiliates_list}', '{apply_form}'],
        'members_row' => ['{member_name_cell}', '{custom_fields_cells}', '{member_country_cell}'],
        'wishlist'    => ['{wishlist_items}'],
    ];

    // -------------------------------------------------------------------------
    // Public API
    // -------------------------------------------------------------------------

    /**
     * Translates a Fanatically template entry to its Luster equivalent.
     *
     * The source type is resolved from the source path via PATH_TO_TYPE. For
     * per-listing entries, classification is by basename only.
     *
     * @return TranslationResult
     */
    public function translate(string $sourcePath, string $category, string $content): TranslationResult
    {
        // Resolve type from the explicit allowlist.
        $type = $this->resolveType($sourcePath, $category);
        if ($type === null) {
            return new TranslationResult(
                translatedContent:    $content,
                unmappedTokens:       [],
                containsPhp:          $this->detectPhp($content),
                unsupportedStructure: true,
                targetTemplateKey:    null,
                importable:           false,
            );
        }

        // Resolve the Luster target key for this type.
        $targetKey = self::TYPE_TO_TARGET_KEY[$type] ?? null;
        if ($targetKey === null) {
            return new TranslationResult(
                translatedContent:    $content,
                unmappedTokens:       [],
                containsPhp:          $this->detectPhp($content),
                unsupportedStructure: true,
                targetTemplateKey:    null,
                importable:           false,
            );
        }

        // Fanatically's affiliates page is two files, and Luster's is one template. On
        // its own, each half goes with Luster's default for the other.
        if ($type === 'affiliates') {
            return $this->composeAffiliates($content, null);
        }
        if ($type === 'affiliate_item') {
            return $this->composeAffiliates(null, $content);
        }

        $containsPhp = $this->detectPhp($content);

        if (isset(self::MANUAL_ONLY_TYPES[$type])) {
            return new TranslationResult(
                translatedContent:    $content,
                unmappedTokens:       [],
                containsPhp:          $containsPhp,
                unsupportedStructure: false,
                targetTemplateKey:    $targetKey,
                importable:           false,
                manualOnlyReason:     self::MANUAL_ONLY_TYPES[$type],
            );
        }

        // A page first loses what Fanatically never showed (its comments), then what
        // Luster can't show. What's left is what gets checked and translated. Emails
        // are taken as they are.
        $isPage          = !str_starts_with($type, 'email_');
        $working         = $content;
        $commentsRemoved = false;
        $leftOut         = [];
        $inTag           = [];
        $takenOut        = [];
        $notes           = [];
        $blocks          = []; // Fanatically token => the Luster block that goes in its place
        if ($isPage) {
            [$working, $commentsRemoved] = FanaticallyPageCleanup::stripComments($type, $content);
            $containsPhp                 = $this->detectPhp($working);
            if (isset(self::LEFT_OUT[$type])) {
                $cleaned = FanaticallyPageCleanup::leaveOut($working, self::LEFT_OUT[$type]['conditions'], self::LEFT_OUT[$type]['values']);
                $working = $cleaned['content'];
                $leftOut = $cleaned['left_out'];
                $inTag   = $cleaned['in_tag'];
            }
            if (isset(self::FORM_PAGES[$type])) {
                $form    = self::FORM_PAGES[$type];
                $taken   = FanaticallyPageCleanup::takeOut($working, array_keys($form['taken_out']));
                $working = FanaticallyPageCleanup::unwrap($taken['content'], 'form');
                array_push($inTag, ...$taken['in_tag']);
                foreach ($taken['taken'] as $name => $texts) {
                    foreach ($texts as $text) {
                        $takenOut[] = ['label' => $form['taken_out'][$name], 'text' => $text];
                    }
                }
                if ($form['note'] !== null) {
                    $notes[] = $form['note'];
                }
            }
            $blocks = $this->blocksFor($type, $targetKey);
        }

        $unsupported = $this->detectUnsupportedStructure($type, $working);
        $tokenMap    = self::TOKEN_MAPS[$type] ?? [];
        $unmapped    = $this->unmappedTokens($working, $tokenMap, $targetKey, array_keys($blocks));

        if ($containsPhp || $unsupported) {
            return new TranslationResult(
                translatedContent:    $content,
                unmappedTokens:       $unmapped,
                containsPhp:          $containsPhp,
                unsupportedStructure: $unsupported,
                targetTemplateKey:    $targetKey,
                importable:           false,
                commentsRemoved:      $commentsRemoved,
                leftOut:              $leftOut,
                takenOut:             $takenOut,
                notes:                $notes,
            );
        }

        $replacements = $tokenMap + $blocks;

        // Checked on the owner's page, before the translation is built: a block Luster
        // draws itself that's there twice or inside a tag, and a translation too big to
        // save. Built first, either could take far more memory than the file holds:
        // 40,000 {codes_list} make a 480 KB file and a translation of about 28 MB.
        $blockProblem = $isPage ? $this->blockProblem($type, $working) : null;
        $projected    = $this->projectedLength($working, $replacements);
        if ($blockProblem !== null || $projected > self::MAX_TEMPLATE_BYTES) {
            return new TranslationResult(
                translatedContent:    $content,
                unmappedTokens:       $unmapped,
                containsPhp:          false,
                unsupportedStructure: false,
                targetTemplateKey:    $targetKey,
                importable:           false,
                manualOnlyReason:     $blockProblem ?? $this->tooBigReason($projected),
                commentsRemoved:      $commentsRemoved,
                leftOut:              $leftOut,
                takenOut:             $takenOut,
                notes:                $notes,
            );
        }

        // strtr() replaces every token in one pass, so one mapping's result is never
        // mapped again. str_replace() with arrays runs the pairs one after another, so
        // a value that's also a later key would be changed twice. The blocks go in
        // the same pass, so Luster's tokens in them are never read as Fanatically's.
        $translated = $replacements === [] ? $working : strtr($working, $replacements);

        // Every token can be filled, but the page may still be one Luster can't show
        // as it is: a left-out token in a tag, conditions out of order, or a
        // destination missing what it can't work without (a form, a list block, a
        // set-password link).
        $stray = $isPage ? FanaticallyPageCleanup::unbalancedCondition($translated) : null;
        if ($inTag !== []) {
            $reason = $this->inTagReason($inTag);
        } elseif ($stray !== null) {
            $reason = $this->unbalancedReason($stray, $tokenMap);
        } else {
            $reason = TemplateContracts::missing($targetKey, $translated);
        }
        // Can't happen when the projection is right; kept so a mistake in it still
        // never lets an oversized template through.
        $overLimit = strlen($translated) > self::MAX_TEMPLATE_BYTES;
        if ($overLimit) {
            $reason ??= $this->tooBigReason(strlen($translated));
        }
        $importable = $unmapped === [] && $reason === null && !$overLimit;

        return new TranslationResult(
            translatedContent:    $translated,
            unmappedTokens:       $unmapped,
            containsPhp:          false,
            unsupportedStructure: false,
            targetTemplateKey:    $targetKey,
            importable:           $importable,
            manualOnlyReason:     $reason,
            commentsRemoved:      $commentsRemoved,
            leftOut:              $leftOut,
            takenOut:             $takenOut,
            notes:                $notes,
        );
    }

    /**
     * Fanatically's affiliates page as one Luster template: the page
     * (affiliates.php) with the item (affiliate-item.php) inside Luster's
     * {each_affiliate} loop, where the page had {affiliates}. Fanatically drew each
     * half from the listing folder's file, else the site-wide one, else its
     * default; the caller works out which, and names them in $pageName / $itemName
     * for the reasons ("its affiliate-item.php", "the site-wide affiliates.php").
     *
     * A null half is Fanatically's untouched default, or no file at all: Luster's
     * own default for that half goes in (defaultAffiliatesSectionTemplate() for the
     * page, what's inside its loop for the item).
     *
     * Whether the item is used is worked out first (affiliatesUsesItem()). A page
     * showing {affiliates_list} never drew the item, so the item isn't checked at
     * all and can't stop the page; it's only named in a note.
     */
    public function composeAffiliates(?string $page, ?string $item, string $pageName = 'its affiliates.php', string $itemName = 'its affiliate-item.php'): TranslationResult
    {
        $key      = 'affiliates_section_template';
        $original = $page ?? $item ?? '';
        $usesItem = self::affiliatesUsesItem($page);
        $notes    = [];
        $comments = false;

        // The item first: a page is only checked for size knowing what goes inside it.
        $itemText = self::defaultAffiliatesItem();
        if ($usesItem && $item !== null) {
            $done     = $this->translateAffiliateItem($item, $itemName);
            $comments = $done['comments'];
            if ($done['content'] === null) {
                return $this->refusedAffiliates($original, $done['unmapped'], $done['php'], $done['reason'], $comments, $notes);
            }
            $itemText = $done['content'];
        } elseif ($item !== null) {
            $notes[] = ucfirst($itemName) . ' isn\'t used: this affiliates page shows {affiliates_list}, a plain list of links, which never drew the item.';
        }

        if ($page === null) {
            // Luster's own page, with the item in its loop.
            $standard = ListingSettingsRepo::defaultAffiliatesSectionTemplate();
            $default  = self::defaultAffiliatesItem();
            $length   = strlen($standard) - strlen($default) + strlen($itemText);
            if ($length > self::MAX_TEMPLATE_BYTES) {
                return $this->refusedAffiliates($original, [], false, $this->tooBigReason($length), $comments, $notes);
            }
            $at         = (int) strpos($standard, '{each_affiliate}' . $default) + strlen('{each_affiliate}');
            $translated = substr_replace($standard, $itemText, $at, strlen($default));

            return $this->finishedAffiliates($translated, [], TemplateContracts::missing($key, $translated), $comments, $notes);
        }

        [$working, $pageComments] = FanaticallyPageCleanup::stripComments('affiliates', $page);
        $comments = $comments || $pageComments;
        if ($this->detectPhp($working)) {
            return $this->refusedAffiliates($original, [], true, null, $comments, $notes);
        }

        $tokenMap = self::TOKEN_MAPS['affiliates'];
        $unmapped = $this->unmappedTokens($working, $tokenMap, $key, ['{affiliates}', '{affiliates_list}', '{no_affiliates}']);

        // Checked on the owner's page before anything is built, as for every page.
        $problem = $this->blockProblem('affiliates', $working);
        if ($problem !== null) {
            return $this->refusedAffiliates($original, $unmapped, false, $problem, $comments, $notes);
        }
        $replacements = $tokenMap + $this->affiliatesBlocks($working, $itemText);
        $projected    = $this->projectedLength($working, $replacements);
        if ($projected > self::MAX_TEMPLATE_BYTES) {
            return $this->refusedAffiliates($original, $unmapped, false, $this->tooBigReason($projected), $comments, $notes);
        }

        $translated = strtr($working, $replacements);
        $stray      = FanaticallyPageCleanup::unbalancedCondition($translated);
        $reason     = $stray !== null ? $this->unbalancedReason($stray, $tokenMap) : TemplateContracts::missing($key, $translated);

        return $this->finishedAffiliates($translated, $unmapped, $reason, $comments, $notes);
    }

    /**
     * Whether Fanatically drew the item on this affiliates page: only {affiliates}
     * does. {affiliates_list} is a plain list of links that never used it. A null
     * page is Luster's own, whose loop holds the item.
     */
    public static function affiliatesUsesItem(?string $page): bool
    {
        if ($page === null) {
            return true;
        }
        [$working] = FanaticallyPageCleanup::stripComments('affiliates', $page);

        return str_contains($working, '{affiliates}');
    }

    /** Luster's own item: what's inside the loop of its built-in affiliates template. */
    public static function defaultAffiliatesItem(): string
    {
        return self::innerOf(ListingSettingsRepo::defaultAffiliatesSectionTemplate(), '{each_affiliate}', '{/each_affiliate}');
    }

    /**
     * The item tokens and what each becomes, so a test can check every one is a
     * token Luster's loop fills.
     *
     * @return array<string, string>
     */
    public static function affiliateItemMap(): array
    {
        return self::AFFILIATE_ITEM_MAP;
    }

    /**
     * What goes where the page had {affiliates}, {affiliates_list} and
     * {no_affiliates}, for this page. A condition the page already has around the
     * token isn't added again (the same condition inside itself is refused).
     *
     * - {affiliates}: Luster's loop with the item. Fanatically's said "No affiliates
     *   at this time." when there were none, so the sentence goes after the loop,
     *   in {if_no_affiliates}, unless the page only shows it inside {if_affiliates}
     *   (as Fanatically's own page does), or already inside {if_no_affiliates}.
     * - {affiliates_list}: a plain list of links, like Fanatically's, which was
     *   nothing when there were none: so in {if_affiliates}, unless already in one.
     * - {no_affiliates}: the sentence. Fanatically's was always the sentence; the
     *   page's own {if_no_affiliates} says when it shows.
     *
     * @return array<string, string>
     */
    private function affiliatesBlocks(string $working, string $itemText): array
    {
        $sentence = self::innerOf(ListingSettingsRepo::defaultAffiliatesSectionTemplate(), '{if_no_affiliates}', '{/if_no_affiliates}');

        $affiliates = '{each_affiliate}' . $itemText . '{/each_affiliate}';
        if (FanaticallyPageCleanup::insideCondition($working, '{affiliates}', 'no_affiliates')) {
            $affiliates .= $sentence;
        } elseif (!FanaticallyPageCleanup::insideCondition($working, '{affiliates}', 'affiliates')) {
            $affiliates .= '{if_no_affiliates}' . $sentence . '{/if_no_affiliates}';
        }

        $list = '<ul class="fl-affiliates-list">{each_affiliate}<li><a href="{aff_url}" target="_blank" rel="noopener">{aff_name}</a></li>{/each_affiliate}</ul>';
        if (!FanaticallyPageCleanup::insideCondition($working, '{affiliates_list}', 'affiliates')) {
            $list = '{if_affiliates}' . $list . '{/if_affiliates}';
        }

        return ['{affiliates}' => $affiliates, '{affiliates_list}' => $list, '{no_affiliates}' => $sentence];
    }

    /**
     * Fanatically's affiliate-item.php in Luster's terms, ready to go in the loop,
     * or null with why not. Only its HTML comments come out, as Fanatically did.
     *
     * @return array{content: ?string, unmapped: list<string>, php: bool, reason: ?string, comments: bool}
     */
    private function translateAffiliateItem(string $item, string $itemName): array
    {
        [$working, $comments] = FanaticallyPageCleanup::stripComments('affiliate_item', $item);
        $refused = static fn(array $unmapped, bool $php, ?string $reason): array
            => ['content' => null, 'unmapped' => $unmapped, 'php' => $php, 'reason' => $reason, 'comments' => $comments];

        if ($this->detectPhp($working)) {
            return $refused([], true, ucfirst($itemName) . ' has PHP in it, which Luster never runs. Copy this one by hand.');
        }

        preg_match_all('/\{\/?\w[\w-]*\}/', $working, $matches);
        $unmapped = [];
        foreach (array_unique($matches[0]) as $token) {
            if (!isset(self::AFFILIATE_ITEM_MAP[$token]) || !TemplateContracts::acceptsRow('affiliates_section_template', self::AFFILIATE_ITEM_MAP[$token])) {
                $unmapped[] = $token;
            }
        }
        sort($unmapped);
        if ($unmapped !== []) {
            return $refused($unmapped, false, sprintf('%s uses %s, which Luster has no match for. Copy this one by hand.', ucfirst($itemName), self::tokensForReason($unmapped)));
        }

        // The picture is a whole tag: inside another tag, it would break that tag.
        if (FanaticallyPageCleanup::inMarkup($working, '{affiliate_image}')) {
            return $refused([], false, sprintf('%s has {affiliate_image} inside an HTML tag (or a script or style), where Luster can\'t put a picture. Copy this one by hand.', ucfirst($itemName)));
        }
        $projected = $this->projectedLength($working, self::AFFILIATE_ITEM_MAP);
        if ($projected > self::MAX_TEMPLATE_BYTES) {
            return $refused([], false, $this->tooBigReason($projected));
        }

        $translated = strtr($working, self::AFFILIATE_ITEM_MAP);
        $stray      = FanaticallyPageCleanup::unbalancedCondition($translated);
        if ($stray !== null) {
            return $refused([], false, 'In ' . $itemName . ': ' . $this->unbalancedReason($stray, self::AFFILIATE_ITEM_MAP));
        }

        return ['content' => $translated, 'unmapped' => [], 'php' => false, 'reason' => null, 'comments' => $comments];
    }

    /**
     * An affiliates page that can't come over, with the owner's original text.
     *
     * @param list<string> $unmapped
     * @param list<string> $notes
     */
    private function refusedAffiliates(string $original, array $unmapped, bool $php, ?string $reason, bool $comments, array $notes): TranslationResult
    {
        return new TranslationResult(
            translatedContent:    $original,
            unmappedTokens:       $unmapped,
            containsPhp:          $php,
            unsupportedStructure: false,
            targetTemplateKey:    'affiliates_section_template',
            importable:           false,
            manualOnlyReason:     $reason,
            commentsRemoved:      $comments,
            notes:                $notes,
        );
    }

    /**
     * A translated affiliates page, importable when nothing stops it.
     *
     * @param list<string> $unmapped
     * @param list<string> $notes
     */
    private function finishedAffiliates(string $translated, array $unmapped, ?string $reason, bool $comments, array $notes): TranslationResult
    {
        // Can't happen when the size worked out above is right; kept as a backstop.
        $overLimit = strlen($translated) > self::MAX_TEMPLATE_BYTES;
        if ($overLimit) {
            $reason ??= $this->tooBigReason(strlen($translated));
        }

        return new TranslationResult(
            translatedContent:    $translated,
            unmappedTokens:       $unmapped,
            containsPhp:          false,
            unsupportedStructure: false,
            targetTemplateKey:    'affiliates_section_template',
            importable:           $unmapped === [] && $reason === null && !$overLimit,
            manualOnlyReason:     $reason,
            commentsRemoved:      $comments,
            notes:                $notes,
        );
    }

    /** What's between a built-in template's opening and closing tag. */
    private static function innerOf(string $text, string $open, string $close): string
    {
        $part = self::partOf($text, $open, $close);

        return substr($part, strlen($open), strlen($part) - strlen($open) - strlen($close));
    }

    /**
     * Luster's own form, to go where a Fanatically form page had {form}: the
     * destination's built-in template from its fields on. Fanatically's {form} was
     * only the form, and the owner's page brings its own words, so Luster's heading
     * (and on Update and Reset, the sentence under it) stays out.
     *
     * Taken from the built-in templates themselves, so it can't drift from them.
     */
    public static function formBlock(string $targetKey): string
    {
        $standard = match ($targetKey) {
            'join_form_template'   => ListingSettingsRepo::defaultJoinFormTemplate(),
            'update_form_template' => ListingSettingsRepo::defaultUpdateFormTemplate(),
            'reset_form_template'  => ListingSettingsRepo::defaultResetFormTemplate(),
            default                => throw new \InvalidArgumentException('Not a form template: ' . $targetKey),
        };
        $fields = strpos($standard, '<div class="fl-form-fields">');

        // If the built-in template ever loses that line, the whole of it still has
        // every box and button.
        return $fields === false ? $standard : substr($standard, $fields);
    }

    /**
     * Luster's own codes list, to go where Fanatically's {codes_list} was: the
     * {if_codes}...{/if_codes} part of Luster's built-in codes template, so the
     * codes are listed the way Luster lists them, grouped by size. Fanatically's
     * {codes_list} was empty when there were no codes, and so is this.
     */
    public static function codesListBlock(): string
    {
        return self::partOf(ListingSettingsRepo::defaultCodesTemplate(), '{if_codes}', '{/if_codes}');
    }

    /**
     * Luster's own "no codes yet" message, to go where Fanatically's {no_codes}
     * was: the {if_no_codes}...{/if_no_codes} part of Luster's built-in codes
     * template, shown only when there are none, as Fanatically's was.
     */
    public static function noCodesBlock(): string
    {
        return self::partOf(ListingSettingsRepo::defaultCodesTemplate(), '{if_no_codes}', '{/if_no_codes}');
    }

    /**
     * What goes in place of the Fanatically tokens that become a block of Luster's
     * own on this page: the form on a form page; the codes list and its "no codes
     * yet" message on the codes page.
     *
     * @return array<string, string>
     */
    private function blocksFor(string $type, string $targetKey): array
    {
        if (isset(self::FORM_PAGES[$type])) {
            return ['{form}' => self::formBlock($targetKey)];
        }
        if ($type === 'codes') {
            return ['{codes_list}' => self::codesListBlock(), '{no_codes}' => self::noCodesBlock()];
        }

        return [];
    }

    /**
     * One part of a built-in template, from its opening tag to its closing tag.
     * Taken from the built-in template itself, so it can't drift from it.
     */
    private static function partOf(string $text, string $open, string $close): string
    {
        $start = strpos($text, $open);
        $end   = $start === false ? false : strpos($text, $close, $start);
        if ($start === false || $end === false) {
            // Only if the built-in template is ever changed; a test checks it isn't.
            throw new \LogicException('Luster\'s built-in template has no ' . $open . ' part.');
        }

        return substr($text, $start, $end + strlen($close) - $start);
    }

    /**
     * How long the translation would be, worked out from counts without building
     * it. Every key is a {word} with no braces inside, so two copies can never
     * overlap, and counting each key finds exactly what strtr() replaces.
     *
     * @param array<string, string> $replacements
     */
    private function projectedLength(string $working, array $replacements): int
    {
        $length = strlen($working);
        foreach ($replacements as $from => $to) {
            $length += substr_count($working, $from) * (strlen($to) - strlen($from));
        }

        return $length;
    }

    /** Why a page too big to save once translated can't come over. */
    private function tooBigReason(int $bytes): string
    {
        return sprintf(
            'Translated, this page would be %s bytes, more than the %s Luster can keep in one template. Copy it by hand, or make it shorter in Fanatically and upload it again.',
            number_format($bytes),
            number_format(self::MAX_TEMPLATE_BYTES),
        );
    }

    /**
     * Why a page has nowhere sound for one of the blocks Luster draws instead of
     * Fanatically (PAGE_BLOCKS), or null when it has. Checked on the owner's page
     * before anything is swapped. A page with no block at all is refused by
     * TemplateContracts::missing() (a form page has no button, a codes page no list).
     */
    private function blockProblem(string $type, string $working): ?string
    {
        foreach (self::PAGE_BLOCKS[$type] ?? [] as $token => $what) {
            if (substr_count($working, $token) > 1) {
                return sprintf('Your page has %s more than once, and Luster can only put %s in one place. Copy this one by hand.', $token, $what);
            }
            if (FanaticallyPageCleanup::inMarkup($working, $token)) {
                return sprintf('Your page has %s inside an HTML tag (or a script or style), where Luster can\'t put %s. Copy this one by hand.', $token, $what);
            }
        }
        // Luster draws one list of affiliates per page (its first {each_affiliate} loop).
        if ($type === 'affiliates' && str_contains($working, '{affiliates}') && str_contains($working, '{affiliates_list}')) {
            return 'Your page shows both {affiliates} and {affiliates_list}, and Luster can only draw one list of affiliates on a page. '
                . 'Copy this one by hand, keeping one of them.';
        }
        // Luster puts a form page's whole template inside its own <form>. A form of the
        // owner's in it would end Luster's early, leaving the button outside it.
        if (isset(self::FORM_PAGES[$type]) && preg_match('/<\/?form\b/i', $working) === 1) {
            return 'Your page has a form of its own around or beside {form}. Luster puts the whole template inside its form, '
                . 'and a second form would cut Luster\'s short, so its button wouldn\'t send anything. Copy this one by hand.';
        }

        return null;
    }

    /**
     * Why a page with a left-out token inside an HTML tag can't come over.
     *
     * @param list<string> $tokens
     */
    private function inTagReason(array $tokens): string
    {
        return sprintf(
            'Luster can\'t show %s, and here %s inside an HTML tag (or a script or style), so leaving %s out would break the tag. Copy this one by hand.',
            implode(', ', $tokens),
            count($tokens) === 1 ? 'it\'s' : 'they\'re',
            count($tokens) === 1 ? 'it' : 'them',
        );
    }

    /**
     * Why a page whose conditions don't open and close in order can't come over,
     * naming the tag as the owner wrote it.
     *
     * @param array<string, string> $tokenMap
     */
    private function unbalancedReason(string $tag, array $tokenMap): string
    {
        $written = array_search($tag, $tokenMap, true);

        return sprintf(
            'Its %s block doesn\'t open and close in order (it\'s never closed, closed before it\'s opened, or crosses another block), so Luster would show a stray tag on the page. Fix that block and upload again, or copy this one by hand.',
            self::tokenForReason(is_string($written) ? $written : $tag),
        );
    }

    /**
     * The owner's tokens for a reason: the first few, each cut short, then how many
     * more (REASON_TOKENS_SHOWN).
     *
     * @param list<string> $tokens
     */
    private static function tokensForReason(array $tokens): string
    {
        $shown = array_map(self::tokenForReason(...), array_slice($tokens, 0, self::REASON_TOKENS_SHOWN));
        $more  = count($tokens) - count($shown);

        return implode(', ', $shown) . ($more > 0 ? ' and ' . number_format($more) . ' more' : '');
    }

    /** One of the owner's tokens for a reason, cut short when it's very long. */
    private static function tokenForReason(string $token): string
    {
        return mb_strlen($token) > self::REASON_TOKEN_CHARS
            ? mb_substr($token, 0, self::REASON_TOKEN_CHARS - 3) . '...'
            : $token;
    }

    // -------------------------------------------------------------------------
    // Private helpers
    // -------------------------------------------------------------------------

    /**
     * Resolves a source path to a template type string.
     * For per-listing entries, classifies by basename.
     */
    private function resolveType(string $sourcePath, string $category): ?string
    {
        // Direct lookup from the global path map.
        if (isset(self::PATH_TO_TYPE[$sourcePath])) {
            return self::PATH_TO_TYPE[$sourcePath];
        }

        // Per-listing: match by basename against the display/* map.
        if ($category === 'per-listing') {
            $basename = basename($sourcePath);
            $synth    = 'templates/display/' . $basename;
            return self::PATH_TO_TYPE[$synth] ?? null;
        }

        return null;
    }

    /**
     * Returns true when the content contains any PHP opening tag.
     * Checks <?php, <?=, and legacy <? (any character after <? other than xml).
     */
    private function detectPhp(string $content): bool
    {
        // `<?php` and `<?=` are caught by the first pattern.
        // Legacy short-open `<?` not followed by `xml` is caught by the second.
        if (stripos($content, '<?php') !== false) {
            return true;
        }
        if (str_contains($content, '<?=')) {
            return true;
        }
        // Match `<?` not immediately followed by `x` (to exclude `<?xml`).
        if (preg_match('/<\?(?!xml)/i', $content)) {
            return true;
        }
        return false;
    }

    /**
     * Returns true when the content contains a structural token that indicates
     * the template uses pre-rendered HTML blocks incompatible with Luster's system.
     */
    private function detectUnsupportedStructure(string $type, string $content): bool
    {
        $signals = self::UNSUPPORTED_STRUCTURE_SIGNALS[$type] ?? [];
        foreach ($signals as $signal) {
            if (str_contains($content, $signal)) {
                return true;
            }
        }
        return false;
    }

    /**
     * The tokens in a source template that can't be brought over, as written in the
     * source, sorted: any this type's map doesn't have, and any whose Luster token the
     * destination doesn't fill. The second can only be a mistake in the map, so it
     * refuses the template rather than save a token that would show on the page as
     * typed. Only `{word}` and `{/word}` count, so CSS and script braces don't. A
     * token that becomes one of Luster's blocks ({form}) is known.
     *
     * @param array<string, string> $tokenMap
     * @param list<string>          $blockTokens
     * @return list<string>
     */
    private function unmappedTokens(string $content, array $tokenMap, string $targetKey, array $blockTokens = []): array
    {
        preg_match_all('/\{\/?\w[\w-]*\}/', $content, $matches);

        $unmapped = [];
        foreach (array_unique($matches[0]) as $token) {
            if (in_array($token, $blockTokens, true)) {
                continue;
            }
            if (!isset($tokenMap[$token]) || !TemplateContracts::accepts($targetKey, $tokenMap[$token])) {
                $unmapped[] = $token;
            }
        }

        sort($unmapped);
        return $unmapped;
    }

    /**
     * Every token map with the destination it's for, so a test can check each value is
     * one that destination fills.
     *
     * @return array<string, array{target: string|null, map: array<string, string>}>
     */
    public static function tokenMaps(): array
    {
        $maps = [];
        foreach (self::TOKEN_MAPS as $type => $map) {
            $maps[$type] = ['target' => self::TYPE_TO_TARGET_KEY[$type] ?? null, 'map' => $map];
        }
        return $maps;
    }

    /**
     * The Luster template a Fanatically file is for, whether or not this one can be
     * translated: a listing's stock or refused stats.php is still its Stats. Null
     * when Luster has no template for that file.
     */
    public static function targetFor(string $sourcePath): ?string
    {
        $type = self::PATH_TO_TYPE[$sourcePath] ?? null;

        return $type === null ? null : (self::TYPE_TO_TARGET_KEY[$type] ?? null);
    }

    /**
     * Every Luster destination a translation can be aimed at.
     *
     * @return list<string>
     */
    public static function targetKeys(): array
    {
        return array_values(array_unique(array_filter(self::TYPE_TO_TARGET_KEY, static fn(?string $k): bool => $k !== null)));
    }
}
