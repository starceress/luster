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

use Luster\Core\TemplateEngine;
use Luster\Repositories\EmailTemplateRepo;
use Luster\Repositories\ListingSettingsRepo;
use Luster\Repositories\SiteSettingsRepo;
use Luster\Support\SuccessRenderer;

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
 * for {form}, the codes list for {codes_list} (PAGE_BLOCKS). Emails keep their
 * comments and line breaks, as Fanatically sent them; an owner's notice loses only
 * what Luster can't fill (EMAIL_LEFT_OUT), and an approval email with no
 * set-password link gets Luster's sentence with one (LINK_EMAILS).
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
        'owned_listings_past' => 'past_owned_template',
        'owned_listing_item' => 'owned_template', // the rows of both owned pages (composeOwned())
        'joined_listings'    => 'joined_template',
        'affiliate_item'     => 'affiliates_section_template', // half of the affiliates page (composeAffiliates())
        'wishlist'           => 'wishlist_template',
        'wishlist_item'      => 'wishlist_template', // half of the wishlist page (composeWishlist())
        'kim_signup'         => null,            // KIM templates: collective scope only; no direct per-listing key
        'kim_item'           => null,            // Row template; structurally incompatible
        'adopt_form'         => null,            // Adoption form: collective scope only
        'rules'              => null,            // Rules body managed by RulesAddon, not a template key
        'delete_form'        => null,            // No delete form template in Luster
        'head'               => null,            // CSS/head include; not a Luster template
        // Fanatically's emails, from its send code. Luster's update email goes out when
        // you approve a held update, so both of Fanatically's update emails are offered
        // for it and the owner picks one (Star's S9). The three with nowhere to go say
        // why (NO_LUSTER_EMAIL).
        'email_join'                => 'email:join',
        'email_approve'             => 'email:approve',
        'email_reset'               => 'email:reset',
        'email_remove'              => 'email:remove',
        'email_update'              => 'email:update',
        'email_update_approved'     => 'email:update',
        'email_update_pending'      => null,
        'email_admin_new_member'    => 'email:notify_join',
        'email_admin_member_update' => 'email:notify_update',
        'email_affiliate_approved'  => 'email:affiliate_approved',
        'email_admin_new_affiliate' => 'email:affiliate_applied',
        'email_reset_password'      => null,
        'email_code_approved'       => 'email:code_approved',
        'email_admin_code_donation' => 'email:notify_code',
        'email_kim_approved'        => 'email:kim_approved',
        'email_kim_suggestion'      => 'email:kim_applied',
        'email_admin_overdue'       => null,
    ];

    /**
     * Fanatically's emails with no Luster email to go to, each with why, for the
     * preview.
     *
     * @var array<string, string>
     */
    private const NO_LUSTER_EMAIL = [
        'email_update_pending' => 'Fanatically sent this when a fan\'s update was waiting for you to approve. Luster doesn\'t email '
            . 'the fan then, so there\'s nowhere for it to go. Its words could go in Luster\'s Update Confirmation, which goes out '
            . 'when you approve the update.',
        'email_reset_password' => 'This is the email Fanatically sent you to reset your own admin password. Luster\'s admin '
            . 'password reset isn\'t an email you can change, so there\'s nowhere for it to go.',
        'email_admin_overdue'  => 'Luster\'s reminder about fanlistings that are overdue for an update isn\'t an email you can '
            . 'change, so there\'s nowhere for this one to go.',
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
            // Fanatically's total is approved + pending, and its affiliate count is the
            // listing's own approved affiliates: the same as Luster's.
            '{total_count}'         => '{stat_total}',
            '{affiliate_count}'     => '{stat_affiliates}',
            '{if_affiliates}'       => '{if_stat_affiliates}',
            '{/if_affiliates}'      => '{/if_stat_affiliates}',
            // Left out (LEFT_OUT): the FFF badge.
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

        // Fanatically fills the same tokens on both owned pages. The list blocks
        // ({content}, {current_content}, ...) become Luster's loops with the item in
        // them (composeOwned()), {if_listings} is unwrapped, and what Luster can't
        // show is left out (LEFT_OUT).
        'owned_listings'      => self::OWNED_PAGE_MAP,
        'owned_listings_past' => self::OWNED_PAGE_MAP,

        // The list blocks ({content}, {content_list}, ...) and {no_listings} become
        // Luster's own blocks (composeJoined()); the pending section and the category
        // menus are left out (LEFT_OUT). {if_listings} was always the current
        // section's, and Luster always draws the template, so it has an empty state.
        'joined_listings' => [
            '{current_count}'        => '{current_count}',
            '{if_current_listings}'  => '{if_current_listings}',
            '{/if_current_listings}' => '{/if_current_listings}',
            '{if_listings}'          => '{if_current_listings}',
            '{/if_listings}'         => '{/if_current_listings}',
            '{if_no_listings}'       => '{if_no_current_listings}',
            '{/if_no_listings}'      => '{/if_no_current_listings}',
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

        // {content} becomes Luster's three kinds of entry with the item in each, and
        // {no_items} its "no entries" sentence (composeWishlist()). Luster always
        // draws a saved wishlist template, so both conditions mean what they did.
        'wishlist' => [
            '{if_items}'     => '{if_has_items}',
            '{/if_items}'    => '{/if_has_items}',
            '{if_no_items}'  => '{if_no_items}',
            '{/if_no_items}' => '{/if_no_items}',
        ],

        // The emails. Each map is what that email's send code gives it, plus what
        // Fanatically's own copy of the file uses; a token the send never filled went
        // out as typed, so it stops the file. {listing_title} isn't the same in every
        // email: the approvals got the subject, or the title when there's none, so
        // there it's {listing_subject_or_title}. {update_link} was the fanlisting's
        // address, which Luster's {update_url} falls back to when there's no Update
        // page saved.
        'email_join' => [
            '{name}'            => '{fan_name}',
            '{listing_title}'   => '{listing_title}',
            '{listing_url}'     => '{listing_url}',
            '{password}'        => '{fan_password}',
            '{update_link}'     => '{update_url}',
            '{collective_name}' => '{site_name}',
            '{owner_name}'      => '{owner_name}',
        ],

        // {reset_url} isn't Fanatically's, but an approval keeps one the owner already
        // wrote in, and Luster adds its own otherwise (withSetPasswordLink()).
        'email_approve' => [
            '{name}'            => '{fan_name}',
            '{listing_title}'   => '{listing_subject_or_title}',
            '{update_link}'     => '{update_url}',
            '{collective_name}' => '{site_name}',
            '{owner_name}'      => '{owner_name}',
            '{reset_url}'       => '{reset_url}',
        ],

        // email_reset has no map: it is manual-only (see MANUAL_ONLY_TYPES).

        'email_remove' => [
            '{name}'            => '{fan_name}',
            '{listing_title}'   => '{listing_title}',
            '{collective_name}' => '{site_name}',
            '{owner_name}'      => '{owner_name}',
        ],

        // update.txt: an update saved straight away.
        'email_update' => [
            '{name}'            => '{fan_name}',
            '{listing_title}'   => '{listing_title}',
            '{collective_name}' => '{site_name}',
            '{owner_name}'      => '{owner_name}',
        ],

        // update-approved.txt: an update you approved.
        'email_update_approved' => [
            '{name}'            => '{fan_name}',
            '{listing_title}'   => '{listing_subject_or_title}',
            '{update_link}'     => '{update_url}',
            '{collective_name}' => '{site_name}',
            '{owner_name}'      => '{owner_name}',
        ],

        // admin-new-member.txt. {status_message} is fixed words (EMAIL_WORDS).
        'email_admin_new_member' => [
            '{name}'            => '{fan_name}',
            '{email}'           => '{fan_email}',
            '{url}'             => '{fan_url}',
            '{country}'         => '{fan_country}',
            '{listing_title}'   => '{listing_title}',
            '{admin_url}'       => '{admin_url}',
        ],

        'email_admin_member_update' => [
            '{name}'            => '{fan_name}',
            '{email}'           => '{fan_email}',
            '{listing_title}'   => '{listing_title}',
            '{admin_url}'       => '{admin_url}',
        ],

        // Sent for a listing and the collective alike. On the collective's,
        // {listing_title} was the site's name in Fanatically too.
        'email_admin_new_affiliate' => [
            '{subject}'         => '{aff_name}',
            '{url}'             => '{aff_url}',
            '{email}'           => '{aff_email}',
            '{listing_title}'   => '{listing_title}',
            '{admin_url}'       => '{admin_url}',
        ],

        'email_affiliate_approved' => [
            '{subject}'         => '{aff_name}',
            '{url}'             => '{aff_url}',
            '{collective_name}' => '{site_name}',
            '{owner_name}'      => '{owner_name}',
        ],

        // {donor_url} was never filled (Fanatically's own copy uses it anyway); Luster
        // fills it. {size_label} is left out (EMAIL_LEFT_OUT).
        'email_admin_code_donation' => [
            '{donor_name}'      => '{fan_name}',
            '{donor_email}'     => '{fan_email}',
            '{donor_url}'       => '{fan_url}',
            '{listing_title}'   => '{listing_title}',
            '{admin_url}'       => '{admin_url}',
        ],

        'email_code_approved' => [
            '{donor_name}'      => '{fan_name}',
            '{listing_title}'   => '{listing_subject_or_title}',
            '{collective_name}' => '{site_name}',
            '{owner_name}'      => '{owner_name}',
        ],

        // Fanatically's KIM sign-up notice to the owner. {subject} and {url} are its
        // older names for the fanlisting and the website. {notes} is left out
        // (EMAIL_LEFT_OUT).
        'email_kim_suggestion' => [
            '{sender_name}'     => '{kim_name}',
            '{sender_email}'    => '{kim_email}',
            '{sender_url}'      => '{kim_url}',
            '{url}'             => '{kim_url}',
            '{listing_title}'   => '{listing_subject_or_title}',
            '{subject}'         => '{listing_subject_or_title}',
            '{collective_name}' => '{site_name}',
            '{admin_url}'       => '{admin_url}',
        ],

        // As email_approve, {reset_url} is kept, or Luster adds its own.
        'email_kim_approved' => [
            '{name}'            => '{kim_name}',
            '{listing_title}'   => '{listing_subject_or_title}',
            '{collective_name}' => '{site_name}',
            '{owner_name}'      => '{owner_name}',
            '{reset_url}'       => '{reset_url}',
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
     * Email tokens that become fixed words. Fanatically's {status_message} said
     * whether a new member was approved straight away or waiting, and every join
     * waits for approval in Luster, so it's always Fanatically's own words for that.
     *
     * @var array<string, array<string, string>>
     */
    private const EMAIL_WORDS = [
        'email_admin_new_member' => [
            '{status_message}' => "Pending approval \u{2014} awaiting review in the admin.",
        ],
    ];

    /**
     * What Luster can't fill in an owner's notice, taken out with its words around it
     * kept, and named on the preview (C25). Only in notices to the owner: an email to
     * a fan never loses anything quietly, so an unknown token still stops it.
     *
     * @var array<string, array<string, string>>
     */
    private const EMAIL_LEFT_OUT = [
        'email_admin_code_donation' => ['{size_label}' => 'the code\'s size'],
        'email_kim_suggestion'      => ['{notes}' => 'the sign-up\'s notes (Luster\'s KIM sign-up form doesn\'t ask for any)'],
    ];

    /**
     * What the preview says about an email, each only when the file has the token
     * given (null: always).
     *
     * @var array<string, list<array{0: string|null, 1: string}>>
     */
    private const EMAIL_NOTES = [
        'email_update' => [
            [null, 'Fanatically sent this when a fan\'s update was saved straight away. Luster doesn\'t email the fan then: its '
                . 'Update Confirmation goes out when you approve an update that was waiting for you.'],
        ],
        'email_update_approved' => [
            [null, 'Fanatically sent this when you approved a fan\'s update, the same time Luster sends its Update Confirmation.'],
        ],
        'email_admin_new_member' => [
            ['{status_message}', 'Every new member waits for your approval in Luster, so {status_message} becomes the words '
                . "Fanatically used for that: \"Pending approval \u{2014} awaiting review in the admin.\""],
        ],
        'email_admin_code_donation' => [
            ['{donor_url}', 'Fanatically never filled in {donor_url}, so it went out as typed. Luster fills it with the donor\'s website.'],
        ],
        'email_code_approved' => [
            [null, 'Fanatically never sent this for codes donated to the collective, so it only becomes the email for '
                . 'fanlistings\' codes. The collective\'s keeps its own words.'],
        ],
    ];

    /**
     * The approval emails, which Luster sends with a link for setting a password
     * (ApprovalEmails). Fanatically's had none, so Luster's own sentence with the
     * link goes in where there isn't one (Star's S3, withSetPasswordLink()).
     */
    private const LINK_EMAILS = ['email_approve', 'email_kim_approved'];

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
        'owned_listings'      => self::OWNED_PAGE_LEFT_OUT,
        'owned_listings_past' => self::OWNED_PAGE_LEFT_OUT,
        // Luster's last-updated date also counts the newest member, so it isn't
        // Fanatically's.
        'owned_listing_item' => [
            'conditions' => [
                'last_updated' => 'the last-updated date',
                'affiliates'   => "each fanlisting's affiliate count",
                'screenshot'   => 'the screenshot',
            ],
            'values' => [
                'last_updated'    => 'the last-updated date',
                'affiliate_count' => "each fanlisting's affiliate count",
                'screenshot'      => 'the screenshot',
                'screenshot_url'  => 'the screenshot',
            ],
        ],
        // Luster's Pending view lists the pending joined fanlistings, with this same
        // template, through a link in its own category menu.
        'joined_listings' => [
            'conditions' => [
                'pending_listings'  => 'the pending section (Luster lists them in its own Pending view, with this template)',
                'category_nav'      => 'the category menu (Luster draws its own above the list)',
                'category_dropdown' => 'the category menu (Luster draws its own above the list)',
                'category_list'     => 'the category menu (Luster draws its own above the list)',
            ],
            'values' => [
                'pending_content'      => 'the pending section (Luster lists them in its own Pending view, with this template)',
                'pending_content_list' => 'the pending section (Luster lists them in its own Pending view, with this template)',
                'pending_count'        => 'the pending section (Luster lists them in its own Pending view, with this template)',
                'category_nav'         => 'the category menu (Luster draws its own above the list)',
                'category_dropdown'    => 'the category menu (Luster draws its own above the list)',
                'category_list'        => 'the category menu (Luster draws its own above the list)',
            ],
        ],
    ];

    /**
     * What Luster can't show on Fanatically's owned pages: its empty message (Luster
     * shows its own, and never draws the template with no listings), the menus
     * (Luster draws its own category menu above the list) and the affiliate counts.
     *
     * @var array{conditions: array<string, string>, values: array<string, string>}
     */
    private const OWNED_PAGE_LEFT_OUT = [
        'conditions' => [
            'no_listings'       => 'the "no fanlistings" message (Luster shows its own when there are none)',
            'category_nav'      => 'the category menu (Luster draws its own above the list)',
            'category_dropdown' => 'the category menu (Luster draws its own above the list)',
            'category_list'     => 'the category menu (Luster draws its own above the list)',
            'status_nav'        => 'the Closed / Adopted Out menu',
            'affiliates'        => 'the affiliate counts',
            'total_affiliates'  => 'the affiliate counts',
        ],
        'values' => [
            'no_listings'           => 'the "no fanlistings" message (Luster shows its own when there are none)',
            'category_nav'          => 'the category menu (Luster draws its own above the list)',
            'category_dropdown'     => 'the category menu (Luster draws its own above the list)',
            'category_list'         => 'the category menu (Luster draws its own above the list)',
            'status_nav'            => 'the Closed / Adopted Out menu',
            'affiliate_count'       => 'the affiliate counts',
            'total_affiliate_count' => 'the affiliate counts',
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
        'owned_listings'      => self::OWNED_PAGE_BLOCKS,
        'owned_listings_past' => self::OWNED_PAGE_BLOCKS,
        'joined_listings'     => [
            '{content}'              => 'its joined fanlistings',
            '{current_content}'      => 'its joined fanlistings',
            '{content_list}'         => 'its list of joined fanlistings',
            '{current_content_list}' => 'its list of joined fanlistings',
            '{no_listings}'          => 'its "no joined fanlistings" message',
        ],
        'wishlist'            => [
            '{content}'  => 'its wishlist',
            '{no_items}' => 'its "no wishlist entries" message',
        ],
        'kim_signup'          => [
            '{content}'  => 'its KIM list',
            '{no_items}' => 'its "nobody on the list yet" message',
        ],
    ];

    /** @var array<string, string> */
    private const OWNED_PAGE_BLOCKS = [
        '{content}'             => 'its fanlistings',
        '{current_content}'     => 'its current fanlistings',
        '{pending_content}'     => 'its pending fanlistings',
        '{upcoming_content}'    => 'its upcoming fanlistings',
        '{closed_content}'      => 'its closed fanlistings',
        '{adopted_out_content}' => 'its adopted-out fanlistings',
    ];

    /**
     * The tokens Fanatically fills on both owned pages that Luster's owned
     * templates fill the same (ListingRowRenderer::renderTemplate()). Each count is
     * the view's, as Luster draws a template for one view at a time.
     *
     * @var array<string, string>
     */
    private const OWNED_PAGE_MAP = [
        '{count}'                    => '{total_count}',
        '{current_count}'            => '{current_owned_count}',
        '{pending_count}'            => '{pending_owned_count}',
        '{upcoming_count}'           => '{upcoming_owned_count}',
        '{closed_count}'             => '{closed_owned_count}',
        '{adopted_out_count}'        => '{adopted_out_owned_count}',
        '{if_current_listings}'      => '{if_current_listings}',
        '{/if_current_listings}'     => '{/if_current_listings}',
        '{if_pending_listings}'      => '{if_pending_listings}',
        '{/if_pending_listings}'     => '{/if_pending_listings}',
        '{if_upcoming_listings}'     => '{if_upcoming_listings}',
        '{/if_upcoming_listings}'    => '{/if_upcoming_listings}',
        '{if_closed_listings}'       => '{if_closed_listings}',
        '{/if_closed_listings}'      => '{/if_closed_listings}',
        '{if_adopted_out_listings}'  => '{if_adopted_out_listings}',
        '{/if_adopted_out_listings}' => '{/if_adopted_out_listings}',
    ];

    /**
     * Fanatically's two owned pages, which one item file draws the rows of, and the
     * Luster template each becomes: the Past view's, and the one Luster's other
     * views use (All Listings shows every status). 'statuses': the loops {content}
     * stands for. 'loop': the one loop of Luster's built-in template, which holds
     * every status at once and is split into these for an owner's item.
     *
     * @var array<string, array{type: string, key: string, statuses: list<string>, loop: string}>
     */
    private const OWNED_PAGES = [
        'owned' => [
            'type'     => 'owned_listings',
            'key'      => 'owned_template',
            'statuses' => ['current', 'pending', 'upcoming', 'closed', 'adopted_out'],
            'loop'     => 'listing',
        ],
        'past' => [
            'type'     => 'owned_listings_past',
            'key'      => 'past_owned_template',
            'statuses' => ['closed', 'adopted_out'],
            'loop'     => 'past',
        ],
    ];

    /** The block for each status's own section, on either page. @var array<string, string> */
    private const OWNED_SECTION_BLOCKS = [
        '{current_content}'     => 'current',
        '{pending_content}'     => 'pending',
        '{upcoming_content}'    => 'upcoming',
        '{closed_content}'      => 'closed',
        '{adopted_out_content}' => 'adopted_out',
    ];

    /** Fanatically's {status_label} for each status. @var array<string, string> */
    private const OWNED_STATUS_LABELS = [
        'current'     => 'Current',
        'pending'     => 'Pending',
        'upcoming'    => 'Upcoming',
        'closed'      => 'Closed',
        'adopted_out' => 'Adopted Out',
    ];

    /**
     * Fanatically's owned-listing-item.php tokens, each to the token Luster's owned
     * loops fill for one listing (TemplateContracts::rowTokens()). What's the same
     * for every row of a loop isn't here: OWNED_ITEM_FIXED is worked out per loop.
     * {listing_image} is a whole picture (OWNED_IMAGE).
     *
     * @var array<string, string>
     */
    private const OWNED_ITEM_MAP = [
        '{listing_title}'    => '{listing_title}',
        // Fanatically shows the title when there's no subject.
        '{listing_subject}'  => '{listing_subject_or_title}',
        '{listing_url}'      => '{listing_url}',
        '{member_count}'     => '{member_count}',
        '{pending_count}'    => '{member_pending_count}',
        '{countries_count}'  => '{country_count}',
        '{categories}'       => '{listing_category}',
        '{opened_date}'      => '{date_opened}',
        '{if_image}'         => '{if_listing_image}',
        '{/if_image}'        => '{/if_listing_image}',
        '{if_url}'           => '{if_listing_url}',
        '{/if_url}'          => '{/if_listing_url}',
        '{if_no_url}'        => '{if_no_listing_url}',
        '{/if_no_url}'       => '{/if_no_listing_url}',
        '{if_pending}'       => '{if_pending}',
        '{/if_pending}'      => '{/if_pending}',
        '{if_countries}'     => '{if_countries}',
        '{/if_countries}'    => '{/if_countries}',
        '{if_categories}'    => '{if_listing_category}',
        '{/if_categories}'   => '{/if_listing_category}',
        '{if_opened_date}'   => '{if_date_opened}',
        '{/if_opened_date}'  => '{/if_date_opened}',
    ];

    /**
     * What's the same for every row of one of Luster's owned loops, so each loop's
     * copy of the item has it worked out (ownedItemFor()): the section the row is
     * in ({if_current}: Fanatically's current section), its status, and the label.
     */
    private const OWNED_ITEM_FIXED = [
        'conditions' => ['current', 'not_current', 'closed', 'adopted_out', 'upcoming'],
        'values'     => ['{status}', '{status_label}'],
    ];

    /** Fanatically's whole picture tag for {listing_image}, with Luster's address in it. */
    private const OWNED_IMAGE = '<img src="{listing_image_url}" alt="{listing_subject_or_title}" style="max-width:300px; height:auto; display:block;">';

    /**
     * Luster's words when its joined page has nothing to list (templates/default/
     * joined.php), for where Fanatically's {no_listings} was.
     */
    private const JOINED_EMPTY = '<p class="fl-empty">No listings to display.</p>';

    /** One row of Fanatically's {content_list}, a plain text link, in Luster's tokens. */
    private const JOINED_LIST_ROW = '<li><a href="{listing_url}" target="_blank" rel="noopener">{listing_subject}</a></li>';

    /**
     * Fanatically's three kinds of wishlist entry, in its order, each with its
     * {type_label}. Luster's built-in wishlist has a section for each, in the same
     * order ({each_wishlist_item_top}, ...).
     *
     * @var array<string, string>
     */
    private const WISHLIST_TYPES = [
        'top'     => 'Top Priority',
        'wanted'  => 'Wanted',
        'granted' => 'Granted',
    ];

    /**
     * Fanatically's wishlist-item.php tokens, each to the token Luster's wishlist
     * loops fill for one entry (TemplateContracts::rowTokens()). What's the same for
     * every entry of a section ({type}, {type_label}, {if_granted}) is worked out
     * per section (wishlistItemFor()). {image} is a whole picture (WISHLIST_IMAGE).
     *
     * @var array<string, string>
     */
    private const WISHLIST_ITEM_MAP = [
        '{subject}'          => '{item_subject}',
        '{url}'              => '{item_url}',
        '{category}'         => '{item_category}',
        '{description}'      => '{item_description}',
        '{if_url}'           => '{if_item_url}',
        '{/if_url}'          => '{/if_item_url}',
        '{if_no_url}'        => '{if_no_item_url}',
        '{/if_no_url}'       => '{/if_no_item_url}',
        '{if_image}'         => '{if_item_image}',
        '{/if_image}'        => '{/if_item_image}',
        '{if_category}'      => '{if_item_category}',
        '{/if_category}'     => '{/if_item_category}',
        '{if_description}'   => '{if_item_description}',
        '{/if_description}'  => '{/if_item_description}',
    ];

    /** Fanatically's whole picture tag for {image}, with Luster's address in it. */
    private const WISHLIST_IMAGE = '<img src="{item_image_url}" alt="{item_subject}">';

    /**
     * Luster's words when its wishlist has nothing to show (templates/default/
     * wishlist.php), for where Fanatically's {no_items} was.
     */
    private const WISHLIST_EMPTY = '<p class="fl-empty">No wishlist entries yet.</p>';

    /**
     * Fanatically's KIM page (kim.php, show-fanatically-kim.php:197-215). {content}
     * becomes Luster's list (composeKim()) and {no_items} Fanatically's own sentence;
     * its two conditions become Luster's has/no sign-ups.
     *
     * @var array<string, string>
     */
    private const KIM_PAGE_MAP = [
        '{if_items}'     => '{if_has_kim_members}',
        '{/if_items}'    => '{/if_has_kim_members}',
        '{if_no_items}'  => '{if_no_kim_members}',
        '{/if_no_items}' => '{/if_no_kim_members}',
    ];

    /** Fanatically's words for an empty KIM list (show-fanatically-kim.php:209), for its {no_items}. */
    private const KIM_EMPTY = '<p>No items in the keep-in-mind list yet.</p>';

    /**
     * Fanatically's kim-item.php tokens (show-fanatically-kim.php:171-191) and what
     * each becomes. {name} is drawn by kimName() (one link around the plain name);
     * {notes} and {if_notes} have no Luster match and are left out. {if_fanlisting}
     * and {if_subject} become whether the listing has a title and a subject, as in
     * Fanatically, since a Luster listing can have either one blank.
     *
     * @var array<string, string>
     */
    private const KIM_ITEM_MAP = [
        '{url}'             => '{member_url}',
        '{fanlisting}'      => '{listing_title}',
        '{subject}'         => '{listing_subject}',
        '{if_url}'          => '{if_member_url}',
        '{/if_url}'         => '{/if_member_url}',
        '{if_no_url}'       => '{if_no_member_url}',
        '{/if_no_url}'      => '{/if_no_member_url}',
        '{if_fanlisting}'   => '{if_listing_title}',
        '{/if_fanlisting}'  => '{/if_listing_title}',
        '{if_subject}'      => '{if_listing_subject}',
        '{/if_subject}'     => '{/if_listing_subject}',
    ];

    /** Fanatically's default kim.php, without its comment, for an owner who only changed the item. */
    private const KIM_PAGE_DEFAULT = "<div class=\"fan-kim-page\">\n\n  {if_items}\n  {content}\n  {/if_items}\n\n"
        . "  {if_no_items}\n  {no_items}\n  {/if_no_items}\n\n</div>\n";

    /** Fanatically's default kim-item.php in Luster's terms (its notes left out), for an owner who only changed the page. */
    private const KIM_ITEM_DEFAULT = "<div class=\"fan-kim-item\">\n  <span class=\"fan-kim-name\">\n"
        . "    {if_member_url}<a href=\"{member_url}\" target=\"_blank\" rel=\"noopener\">{member_name}</a>{/if_member_url}\n"
        . "    {if_no_member_url}{member_name}{/if_no_member_url}\n  </span>\n</div>\n";

    /** Fanatically's heading above each listing's sign-ups (show-fanatically-kim.php:169). */
    private const KIM_HEADING_GROUPED = '<h3 class="fan-kim-heading">{listing_subject_or_title}</h3>';

    /** The same heading for the one listing of the subject view: its subject, or its title when it has none. */
    private const KIM_HEADING_SUBJECT = '<h3 class="fan-kim-heading">{listing_subject_or_title}</h3>';

    /** The "See all" line the grouped conversion writes in after each listing's sign-ups (KimGroupedList::seeAllLine()). */
    private const KIM_MORE = '{if_listing_kim_more}<p class="fl-kim-more"><a href="{listing_kim_more_url}">See all {listing_kim_count}</a></p>{/if_listing_kim_more}';

    /** {name} when the sign-up's URL may or may not be there: a link around the plain name, or the plain name. */
    private const KIM_NAME = '{if_member_url}<a href="{member_url}" target="_blank" rel="noopener">{member_name}</a>{/if_member_url}'
        . '{if_no_member_url}{member_name}{/if_no_member_url}';

    /** {name} inside {if_url}: the URL is there, so the link. */
    private const KIM_NAME_LINK = '<a href="{member_url}" target="_blank" rel="noopener">{member_name}</a>';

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
     * The Fanatically pages that had a thank-you message of the owner's, which comes
     * over as Luster's Success Message (composeSuccess()): file name => type. In the
     * order a place's message is carried: the first of these a level has, readable,
     * carries it (ImportController).
     *
     * @var array<string, string>
     */
    public const SUCCESS_FILES = [
        'join.php'     => 'join_form',
        'update.php'   => 'update_form',
        'lostpass.php' => 'reset_form',
        'delete.php'   => 'delete_form',
    ];

    /**
     * How Fanatically drew each of those pages after it was sent, for each moment of
     * Luster's Success Message it covers (show-fanatically-*.php): the conditions in
     * Fanatically's own order, each on or off; which of them holds the owner's words
     * for that moment ('own'); and whether {form} drew Fanatically's own sentence
     * there ('sentence'). Only Update did: its {form} always holds Fanatically's
     * "updated" or "awaiting approval" sentence, and its {if_success} and {if_pending}
     * were extra words beside it (Star's S1 keeps Luster's sentence where it was).
     * Join, Lost Password and Delete drew an empty {form} once sent.
     *
     * Keyed by Luster's moment (SuccessRenderer::LISTING_ACTIONS).
     *
     * @var array<string, array<string, array{own: string, conditions: array<string, bool>, sentence: bool}>>
     */
    private const SUCCESS_MOMENTS = [
        'join_form' => [
            'joined-pending' => ['own' => 'success', 'conditions' => ['success' => true, 'form' => false], 'sentence' => false],
        ],
        'update_form' => [
            'updated'         => ['own' => 'success', 'conditions' => ['success' => true, 'pending' => false, 'form' => true], 'sentence' => true],
            'updated-pending' => ['own' => 'pending', 'conditions' => ['success' => false, 'pending' => true, 'form' => true], 'sentence' => true],
        ],
        'reset_form' => [
            'reset-sent' => ['own' => 'success', 'conditions' => ['success' => true, 'form' => false], 'sentence' => false],
        ],
        'delete_form' => [
            'removed' => ['own' => 'success', 'conditions' => ['success' => true, 'form' => false], 'sentence' => false],
        ],
    ];

    /**
     * The tokens each of those pages filled, as Luster's Success Message fills them.
     * {listing_url} only on Join, the one page Fanatically filled it on (elsewhere it
     * showed as typed, so it can't come over). {subject} has no match: a Success
     * Message doesn't fill it. No conditions: any left after drawing the moment is
     * one Fanatically didn't have there, so the message can't come over.
     *
     * @var array<string, array<string, string>>
     */
    private const SUCCESS_TOKEN_MAPS = [
        'join_form'   => ['{title}' => '{listing_title}', '{listing_url}' => '{listing_url}'],
        'update_form' => ['{title}' => '{listing_title}'],
        'reset_form'  => ['{title}' => '{listing_title}'],
        'delete_form' => ['{title}' => '{listing_title}'],
    ];

    /**
     * Fanatically's own thank-you block in each page it ships, spaces evened out
     * (sameWords()). A message that's only this isn't the owner's words, so Luster
     * keeps its own sentence there, as it does for an untouched default file. The
     * Fanatically download test checks these against the real files. Update ships
     * none.
     *
     * @var array<string, string>
     */
    private const FANATICALLY_DEFAULT_MESSAGES = [
        'join_form'   => '<div class="fan-success"><p>Thank you for joining <strong>{title}</strong>!</p></div>',
        'reset_form'  => '<div class="fan-success"><p>If that email address is registered with <strong>{title}</strong>, a new password has been sent to it.</p></div>',
        'delete_form' => '<div class="fan-success"><p>You have been removed from <strong>{title}</strong>. A confirmation email has been sent to your address.</p></div>',
    ];

    /** What marks the owner's words while a moment is drawn. A file holding a NUL can't come over. */
    private const SUCCESS_OPEN  = "\0open\0";
    private const SUCCESS_CLOSE = "\0close\0";

    /**
     * Tokens that indicate an unsupported structure when present in a template body.
     * Keyed by template type.
     *
     * @var array<string, list<string>>
     */
    private const UNSUPPORTED_STRUCTURE_SIGNALS = [
        'affiliates'  => ['{affiliates}', '{affiliates_list}', '{apply_form}'],
        'members_row' => ['{member_name_cell}', '{custom_fields_cells}', '{member_country_cell}'],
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
                unsupportedStructure: !isset(self::NO_LUSTER_EMAIL[$type]),
                targetTemplateKey:    null,
                importable:           false,
                manualOnlyReason:     self::NO_LUSTER_EMAIL[$type] ?? null,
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
        // The owned pages too: a page with Luster's default rows, or the item inside
        // Luster's own owned page.
        if ($type === 'owned_listings') {
            return $this->composeOwned('owned', $content, null);
        }
        if ($type === 'owned_listings_past') {
            return $this->composeOwned('past', $content, null);
        }
        if ($type === 'owned_listing_item') {
            return $this->composeOwned('owned', null, $content);
        }
        // The joined page (one file) and the wishlist (a page and an item) as well.
        if ($type === 'joined_listings') {
            return $this->composeJoined($content);
        }
        if ($type === 'wishlist') {
            return $this->composeWishlist($content, null);
        }
        if ($type === 'wishlist_item') {
            return $this->composeWishlist(null, $content);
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
        } else {
            // An email's fixed words, and what an owner's notice can't fill, which goes
            // with nothing in its place. Both in the one pass with the map.
            $blocks = self::EMAIL_WORDS[$type] ?? [];
            foreach (self::EMAIL_LEFT_OUT[$type] ?? [] as $token => $what) {
                if (str_contains($working, $token)) {
                    $blocks[$token] = '';
                    $leftOut[]      = $what;
                }
            }
            foreach (self::EMAIL_NOTES[$type] ?? [] as [$token, $note]) {
                if ($token === null || str_contains($working, $token)) {
                    $notes[] = $note;
                }
            }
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
        // An approval email with no set-password link gets Luster's (Star's S3), so its
        // size is counted too. The map keeps an owner's own {reset_url} as it is, so
        // the source says whether the translation will have one.
        $addLink      = in_array($type, self::LINK_EMAILS, true) && !str_contains($working, '{reset_url}');
        $blockProblem = $isPage ? $this->blockProblem($type, $working) : null;
        $projected    = $this->projectedLength($working, $replacements)
            + ($addLink ? strlen(self::setPasswordLinkAt($working)[1]) : 0);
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

        $added = [];
        if ($addLink) {
            [$at, $insert] = self::setPasswordLinkAt($translated);
            $translated    = substr_replace($translated, $insert, $at, 0);
            $added[]       = EmailTemplateRepo::KIM_SIGNUP_PASSWORD_SENTENCE;
        }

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
            added:                $added,
        );
    }

    /**
     * Where Luster's set-password sentence goes in an approval email, and the text
     * that goes in there: as its own paragraph before the last one (Fanatically's
     * ends with its sign-off, "Thank you for joining!" and the owner's name), or at
     * the end of an email that's one paragraph. Paragraphs are split on blank lines,
     * and the email's own line endings are used.
     *
     * Translating never adds or removes a line or a paragraph, so it's the same for
     * the owner's file as for its translation, and the size check uses that.
     *
     * @return array{0: int, 1: string} the offset, and what goes in at it
     */
    private static function setPasswordLinkAt(string $text): array
    {
        $sentence = EmailTemplateRepo::KIM_SIGNUP_PASSWORD_SENTENCE;
        $eol      = str_contains($text, "\r\n") ? "\r\n" : "\n";
        $body     = rtrim($text, "\r\n");
        if (trim($body) === '') {
            return [0, $sentence];
        }

        preg_match_all('/\r?\n[ \t]*\r?\n(?:[ \t]*\r?\n)*/', $body, $breaks, PREG_OFFSET_CAPTURE);
        if ($breaks[0] === []) {
            return [strlen($body), $eol . $eol . $sentence];
        }
        [$break, $offset] = end($breaks[0]);

        return [$offset + strlen($break), $sentence . $eol . $eol];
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
     * One of Fanatically's owned pages ($view: 'owned' or 'past', OWNED_PAGES) as a
     * Luster template: the page with the item (owned-listing-item.php) in one of
     * Luster's loops for each status it lists. Fanatically drew each half from its
     * collective version, else the site-wide file, else its default; the caller
     * works out which, and names them for the reasons.
     *
     * A null half is Luster's own: its built-in owned (or past) template, whose one
     * loop holds every status and so is split into a loop per status; its row for
     * the item.
     *
     * Each loop gets its own copy of the item, with what's the same for all its rows
     * worked out (ownedItemFor()): Fanatically's {if_current} meant its current
     * section, and every row in a loop has that loop's status. Every copy counts
     * towards the size, which is worked out before the page is built.
     */
    public function composeOwned(string $view, ?string $page, ?string $item, string $pageName = 'its owned-listings.php', string $itemName = 'its owned-listing-item.php'): TranslationResult
    {
        $spec     = self::OWNED_PAGES[$view];
        $key      = $spec['key'];
        $original = $page ?? $item ?? '';
        $comments = false;
        $leftOut  = [];
        $notes    = ['Fanatically grouped your fanlistings under category headings, unless you turned them off. Luster lists them without, with its own category menu above the list.'];

        $default = (string) SiteSettingsRepo::collectiveDefaults()[$key];
        $open    = '{each_' . $spec['loop'] . '}';
        $close   = '{/each_' . $spec['loop'] . '}';
        $row     = self::innerOf($default, $open, $close);
        if ($item !== null) {
            $done     = $this->translateOwnedItem($item, $itemName);
            $comments = $done['comments'];
            $leftOut  = $done['left_out'];
            if ($done['content'] === null) {
                return $this->composedResult($key, $original, false, $done['unmapped'], $done['php'], $done['reason'], $comments, $leftOut, $notes);
            }
            $row = $done['content'];
        }

        // A copy of the item for each status (each no longer than the item checked
        // above, plus a few letters per {status}).
        $copies = [];
        foreach (array_keys(self::OWNED_STATUS_LABELS) as $status) {
            $copies[$status] = self::ownedItemFor($row, $status);
        }

        if ($page === null) {
            // Luster's own page, its one loop split into a loop per status.
            $loop      = self::partOf($default, $open, $close);
            $loops     = self::ownedLoops($copies, $spec['statuses']);
            $projected = strlen($default) - strlen($loop) + strlen($loops);
            if ($projected > self::MAX_TEMPLATE_BYTES) {
                return $this->composedResult($key, $original, false, [], false, $this->tooBigReason($projected), $comments, $leftOut, $notes);
            }
            $translated = substr_replace($default, $loops, (int) strpos($default, $loop), strlen($loop));
            $reason     = TemplateContracts::missing($key, $translated);

            return $this->composedResult($key, $translated, $reason === null, [], false, $reason, $comments, $leftOut, $notes);
        }

        [$working, $pageComments] = FanaticallyPageCleanup::stripComments($spec['type'], $page);
        $comments = $comments || $pageComments;
        if ($this->detectPhp($working)) {
            return $this->composedResult($key, $original, false, [], true, null, $comments, $leftOut, $notes);
        }
        // {if_listings} is always on where Luster uses the template: Luster only
        // draws it when the view has listings.
        $working = FanaticallyPageCleanup::unwrap($working, 'listings');
        $cleaned = FanaticallyPageCleanup::leaveOut($working, self::LEFT_OUT[$spec['type']]['conditions'], self::LEFT_OUT[$spec['type']]['values']);
        $working = $cleaned['content'];
        $leftOut = array_values(array_unique(array_merge($cleaned['left_out'], $leftOut)));

        $tokenMap = self::TOKEN_MAPS[$spec['type']];
        $unmapped = $this->unmappedTokens($working, $tokenMap, $key, array_keys(self::OWNED_PAGE_BLOCKS));
        // Checked on the owner's page before anything is built.
        $problem = $this->blockProblem($spec['type'], $working) ?? ($cleaned['in_tag'] !== [] ? $this->inTagReason($cleaned['in_tag']) : null);
        if ($problem !== null) {
            return $this->composedResult($key, $original, false, $unmapped, false, $problem, $comments, $leftOut, $notes);
        }
        $blocks = ['{content}' => self::ownedLoops($copies, $spec['statuses'])];
        foreach (self::OWNED_SECTION_BLOCKS as $token => $status) {
            $blocks[$token] = self::ownedLoops($copies, [$status]);
        }
        $replacements = $tokenMap + $blocks;
        $projected    = $this->projectedLength($working, $replacements);
        if ($projected > self::MAX_TEMPLATE_BYTES) {
            return $this->composedResult($key, $original, false, $unmapped, false, $this->tooBigReason($projected), $comments, $leftOut, $notes);
        }

        $translated = strtr($working, $replacements);
        $stray      = FanaticallyPageCleanup::unbalancedCondition($translated);
        $reason     = $stray !== null ? $this->unbalancedReason($stray, $tokenMap) : TemplateContracts::missing($key, $translated);

        // What the page has no place for, where Luster would list it with this template.
        $missing = array_values(array_filter($spec['statuses'], static fn(string $s): bool => !str_contains($translated, '{each_' . $s . '}')));
        if ($missing !== [] && $reason === null) {
            $names   = array_map(static fn(string $s): string => strtolower(str_replace(' ', '-', self::OWNED_STATUS_LABELS[$s])), $missing);
            $list    = count($names) > 1 ? implode(', ', array_slice($names, 0, -1)) . ' or ' . end($names) : $names[0];
            $notes[] = $view === 'past'
                ? sprintf('Your past page has no place for %s fanlistings, so Luster\'s Past view won\'t show them.', $list)
                : sprintf('Your page has no place for %s fanlistings. Luster uses this template for each view of your owned fanlistings, All Listings included, so they won\'t show in those views.', $list);
        }
        if ($view === 'owned' && preg_match('/\{if_(pending|upcoming)_listings\}/', $working) === 1) {
            $notes[] = 'Luster\'s Pending and Upcoming views have a heading of their own, so a heading of yours inside {if_pending_listings} or {if_upcoming_listings} shows under it.';
        }

        return $this->composedResult($key, $translated, $unmapped === [] && $reason === null, $unmapped, false, $reason, $comments, $leftOut, $notes);
    }

    /**
     * The owned item tokens and what each becomes, so a test can check every one is
     * a token Luster's owned loops fill.
     *
     * @return array<string, string>
     */
    public static function ownedItemMap(): array
    {
        return self::OWNED_ITEM_MAP;
    }

    /**
     * Fanatically's owned-listing-item.php in Luster's terms, ready to copy into each
     * loop: mapped, each picture Fanatically's own tag with Luster's address (its
     * condition added only where the owner's {if_image} isn't already around it),
     * and what Luster can't show left out. What's fixed per loop (OWNED_ITEM_FIXED)
     * is still as Fanatically wrote it, for ownedItemFor(). Null content, with why,
     * when it can't come over. Only its HTML comments come out, as Fanatically did.
     *
     * @return array{content: ?string, unmapped: list<string>, php: bool, reason: ?string, comments: bool, left_out: list<string>}
     */
    private function translateOwnedItem(string $item, string $itemName): array
    {
        [$working, $comments] = FanaticallyPageCleanup::stripComments('owned_listing_item', $item);
        $refused = static fn(array $unmapped, bool $php, ?string $reason, array $leftOut = []): array
            => ['content' => null, 'unmapped' => $unmapped, 'php' => $php, 'reason' => $reason, 'comments' => $comments, 'left_out' => $leftOut];

        if ($this->detectPhp($working)) {
            return $refused([], true, ucfirst($itemName) . ' has PHP in it, which Luster never runs. Copy this one by hand.');
        }
        $cleaned = FanaticallyPageCleanup::leaveOut($working, self::LEFT_OUT['owned_listing_item']['conditions'], self::LEFT_OUT['owned_listing_item']['values']);
        $working = $cleaned['content'];
        $leftOut = $cleaned['left_out'];
        if ($cleaned['in_tag'] !== []) {
            return $refused([], false, 'In ' . $itemName . ': ' . $this->inTagReason($cleaned['in_tag']), $leftOut);
        }

        // Every token must be one Luster's loops fill, one worked out per loop, or
        // the picture.
        $fixed = ['{listing_image}' => true];
        foreach (self::OWNED_ITEM_FIXED['conditions'] as $name) {
            $fixed['{if_' . $name . '}'] = $fixed['{/if_' . $name . '}'] = true;
        }
        foreach (self::OWNED_ITEM_FIXED['values'] as $token) {
            $fixed[$token] = true;
        }
        preg_match_all('/\{\/?\w[\w-]*\}/', $working, $matches);
        $unmapped = [];
        foreach (array_unique($matches[0]) as $token) {
            if (!isset($fixed[$token]) && (!isset(self::OWNED_ITEM_MAP[$token]) || !TemplateContracts::acceptsRow('owned_template', self::OWNED_ITEM_MAP[$token]))) {
                $unmapped[] = $token;
            }
        }
        sort($unmapped);
        if ($unmapped !== []) {
            return $refused($unmapped, false, sprintf('%s uses %s, which Luster has no match for. Copy this one by hand.', ucfirst($itemName), self::tokensForReason($unmapped)), $leftOut);
        }
        // The picture is a whole tag: inside another tag, it would break that tag.
        if (FanaticallyPageCleanup::inMarkup($working, '{listing_image}')) {
            return $refused([], false, sprintf('%s has {listing_image} inside an HTML tag (or a script or style), where Luster can\'t put a picture. Copy this one by hand.', ucfirst($itemName)), $leftOut);
        }

        // The size first, from counts: the map, then the pictures. {listing_image} isn't
        // in the map, so the two add up. A picture outside the owner's {if_image} (by
        // then {if_listing_image}) gets that condition around it.
        $outside   = '{if_listing_image}' . self::OWNED_IMAGE . '{/if_listing_image}';
        $pictures  = FanaticallyPageCleanup::replaceGuarded($working, '{listing_image}', 'image', self::OWNED_IMAGE, $outside, false);
        $projected = $this->projectedLength($working, self::OWNED_ITEM_MAP) + $pictures['length'] - strlen($working);
        if ($projected > self::MAX_TEMPLATE_BYTES) {
            return $refused([], false, $this->tooBigReason($projected), $leftOut);
        }

        $mapped     = strtr($working, self::OWNED_ITEM_MAP);
        $translated = FanaticallyPageCleanup::replaceGuarded($mapped, '{listing_image}', 'listing_image', self::OWNED_IMAGE, $outside)['content'];
        $stray      = FanaticallyPageCleanup::unbalancedCondition($translated);
        if ($stray !== null) {
            return $refused([], false, 'In ' . $itemName . ': ' . $this->unbalancedReason($stray, self::OWNED_ITEM_MAP), $leftOut);
        }

        return ['content' => $translated, 'unmapped' => [], 'php' => false, 'reason' => null, 'comments' => $comments, 'left_out' => $leftOut];
    }

    /**
     * The item's copy for one of Luster's owned loops: every row in it has this
     * status, and only the current loop is Fanatically's current section.
     */
    private static function ownedItemFor(string $item, string $status): string
    {
        $copy = TemplateEngine::conditionals($item, [
            'current'     => $status === 'current',
            'not_current' => $status !== 'current',
            'closed'      => $status === 'closed',
            'adopted_out' => $status === 'adopted_out',
            'upcoming'    => $status === 'upcoming',
        ]);

        return strtr($copy, ['{status}' => $status, '{status_label}' => self::OWNED_STATUS_LABELS[$status]]);
    }

    /**
     * Luster's loop for each of these statuses, each with its copy of the item.
     *
     * @param array<string, string> $copies status => the item's copy
     * @param list<string>          $statuses
     */
    private static function ownedLoops(array $copies, array $statuses): string
    {
        $loops = '';
        foreach ($statuses as $status) {
            $loops .= '{each_' . $status . '}' . $copies[$status] . '{/each_' . $status . '}';
        }

        return $loops;
    }

    /**
     * One of Fanatically's collective list pages, joined from its halves: the owned
     * and past pages (composeOwned()), the joined page (composeJoined(), no item) and
     * the wishlist (composeWishlist()). For the import, which works out the halves.
     */
    public function composeList(string $view, ?string $page, ?string $item, string $pageName, string $itemName): TranslationResult
    {
        return match ($view) {
            'joined'                     => $this->composeJoined((string) $page, $pageName),
            'wishlist'                   => $this->composeWishlist($page, $item, $pageName, $itemName),
            'kim_grouped', 'kim_subject' => $this->composeKim($view, $page, $item, $pageName, $itemName),
            default                      => $this->composeOwned($view, $page, $item, $pageName, $itemName),
        };
    }

    /**
     * Fanatically's KIM page (kim.php, around the list) and its row (kim-item.php, one
     * sign-up) as Luster's KIM Grouped View ('kim_grouped': every listing's sign-ups
     * under its name, as Fanatically's page showed them) or KIM Subject View
     * ('kim_subject': one listing's). Luster draws both from the same two files, so
     * the owner picks each on its own.
     *
     *  - The row: KIM_ITEM_MAP, and {name}, which was already a link in Fanatically,
     *    becomes one link around the plain name, never a link inside a link
     *    (kimName()). {notes} and {if_notes} are left out: Luster's KIM has no notes.
     *  - The page: {content} becomes the list, with Fanatically's heading markup over
     *    each listing's sign-ups; {no_items} Fanatically's sentence; {if_items} and
     *    {if_no_items} Luster's has/no sign-ups.
     *  - Fanatically showed every sign-up at once. Luster shows 25 listings a page with
     *    up to 50 sign-ups each in the grouped view, and 25 sign-ups a page for one
     *    listing, so the page links ({pagination}) and each listing's "See all" line
     *    are written in, where the owner can see and move them. The embed adds its own
     *    for a template that loses them later (KimGroupedList, kim-list.php).
     *
     * A null half is Fanatically's own default.
     */
    public function composeKim(string $view, ?string $page, ?string $item, string $pageName = 'its kim.php', string $itemName = 'its kim-item.php'): TranslationResult
    {
        $grouped  = $view === 'kim_grouped';
        $key      = $grouped ? 'collective_kim_list_grouped_template' : 'collective_kim_list_subject_template';
        $original = $page ?? $item ?? '';
        $notes    = [$grouped
            ? 'Luster shows 25 fanlistings a page here, each with up to 50 sign-ups, where Fanatically showed them all at once. '
                . 'The page links ({pagination}) and each fanlisting\'s "See all" line were added for that: move them in the editor if you like.'
            : 'Luster shows 25 sign-ups a page here, where Fanatically showed them all at once. '
                . 'The page links ({pagination}) were added after the list: move them in the editor if you like.'];

        $comments = false;
        $leftOut  = [];
        $row      = self::KIM_ITEM_DEFAULT;
        if ($item !== null) {
            $done     = $this->translateKimItem($item, $itemName, $key);
            $comments = $done['comments'];
            if ($done['content'] === null) {
                return $this->composedResult($key, $original, false, $done['unmapped'], $done['php'], $done['reason'], $comments, [], $notes);
            }
            $row     = $done['content'];
            $leftOut = $done['left_out'];
        }

        $content = $grouped
            ? "{each_kim_listing}\n" . self::KIM_HEADING_GROUPED . "\n{each_kim_member}" . $row . "{/each_kim_member}\n" . self::KIM_MORE . "\n{/each_kim_listing}"
            : self::KIM_HEADING_SUBJECT . "\n{each_kim_member}" . $row . "{/each_kim_member}\n{pagination}";

        $working = self::KIM_PAGE_DEFAULT;
        if ($page !== null) {
            [$working, $pageComments] = FanaticallyPageCleanup::stripComments('kim_signup', $page);
            $comments = $comments || $pageComments;
            if ($this->detectPhp($working)) {
                return $this->composedResult($key, $original, false, [], true, null, $comments, [], $notes);
            }
        }
        $unmapped = $this->unmappedTokens($working, self::KIM_PAGE_MAP, $key, array_keys(self::PAGE_BLOCKS['kim_signup']));
        $problem  = $this->blockProblem('kim_signup', $working);
        if ($problem !== null) {
            return $this->composedResult($key, $original, false, $unmapped, false, $problem, $comments, [], $notes);
        }

        // The grouped view's page links go after the whole page, the subject view's are in its list.
        $after        = $grouped ? "\n{pagination}" : '';
        $replacements = self::KIM_PAGE_MAP + ['{content}' => $content, '{no_items}' => self::KIM_EMPTY];
        $projected    = $this->projectedLength($working, $replacements) + strlen($after);
        if ($projected > self::MAX_TEMPLATE_BYTES) {
            return $this->composedResult($key, $original, false, $unmapped, false, $this->tooBigReason($projected), $comments, [], $notes);
        }

        $translated = strtr($working, $replacements) . $after;
        $stray      = FanaticallyPageCleanup::unbalancedCondition($translated);
        $reason     = $stray !== null ? $this->unbalancedReason($stray, self::KIM_PAGE_MAP + self::KIM_ITEM_MAP) : TemplateContracts::missing($key, $translated);

        return $this->composedResult($key, $translated, $unmapped === [] && $reason === null, $unmapped, false, $reason, $comments, $leftOut, $notes);
    }

    /**
     * Fanatically's kim-item.php in Luster's terms, ready to go inside the member loop.
     * Null content, with why, when it can't come over. Only its HTML comments come
     * out, as Fanatically did.
     *
     * @return array{content: ?string, unmapped: list<string>, php: bool, reason: ?string, comments: bool, left_out: list<string>}
     */
    private function translateKimItem(string $item, string $itemName, string $key): array
    {
        [$working, $comments] = FanaticallyPageCleanup::stripComments('kim_item', $item);
        $refused = static fn(array $unmapped, bool $php, ?string $reason): array
            => ['content' => null, 'unmapped' => $unmapped, 'php' => $php, 'reason' => $reason, 'comments' => $comments, 'left_out' => []];

        if ($this->detectPhp($working)) {
            return $refused([], true, ucfirst($itemName) . ' has PHP in it, which Luster never runs. Copy this one by hand.');
        }

        $notes   = FanaticallyPageCleanup::leaveOut($working, ['notes' => 'the sign-up\'s notes'], ['notes' => 'the sign-up\'s notes']);
        if ($notes['in_tag'] !== []) {
            return $refused([], false, 'In ' . $itemName . ': ' . $this->inTagReason($notes['in_tag']));
        }
        $working = $notes['content'];

        // Every token left must be one Luster's member loop fills, or {name}.
        preg_match_all('/\{\/?\w[\w-]*\}/', $working, $matches);
        $unmapped = [];
        foreach (array_unique($matches[0]) as $token) {
            if ($token !== '{name}' && (!isset(self::KIM_ITEM_MAP[$token]) || !TemplateContracts::acceptsRow($key, self::KIM_ITEM_MAP[$token]))) {
                $unmapped[] = $token;
            }
        }
        sort($unmapped);
        if ($unmapped !== []) {
            return $refused($unmapped, false, sprintf('%s uses %s, which Luster has no match for. Copy this one by hand.', ucfirst($itemName), self::tokensForReason($unmapped)));
        }

        // The size first, from counts, with every {name} at its longest.
        $projected = $this->projectedLength($working, self::KIM_ITEM_MAP + ['{name}' => self::KIM_NAME]);
        if ($projected > self::MAX_TEMPLATE_BYTES) {
            return $refused([], false, $this->tooBigReason($projected));
        }

        $named = $this->kimName(strtr($working, self::KIM_ITEM_MAP));
        if ($named === null) {
            return $refused([], false, sprintf('%s has {name} inside a script or style, where Luster can\'t put a name. Copy this one by hand.', ucfirst($itemName)));
        }
        $stray = FanaticallyPageCleanup::unbalancedCondition($named);
        if ($stray !== null) {
            return $refused([], false, 'In ' . $itemName . ': ' . $this->unbalancedReason($stray, self::KIM_ITEM_MAP));
        }

        return ['content' => $named, 'unmapped' => [], 'php' => false, 'reason' => null, 'comments' => $comments, 'left_out' => $notes['left_out']];
    }

    /**
     * Fanatically's {name} in a mapped kim-item.php. Fanatically drew it as a link
     * whenever the sign-up had a URL, so each copy becomes what keeps one link around
     * the plain name:
     *  - inside a link of the owner's (<a ...>{name}</a>), or inside an HTML tag, the
     *    plain name, since a link there would be a link inside a link, or break the tag;
     *  - inside {if_url} (by then {if_member_url}), the link;
     *  - inside {if_no_url}, the plain name;
     *  - anywhere else, the link when there's a URL and the plain name when there isn't.
     * Null when a copy is inside a script or style, where neither fits.
     */
    private function kimName(string $content): ?string
    {
        $plain   = static fn(array $m): string => str_replace('{name}', '{member_name}', $m[0]);
        $content = (string) preg_replace_callback('/<a\b[^>]*>.*?<\/a\s*>/is', $plain, $content);
        $content = (string) preg_replace_callback('/<[^>]*>/', $plain, $content);
        if (FanaticallyPageCleanup::inMarkup($content, '{name}')) {
            return null;
        }

        $content = FanaticallyPageCleanup::replaceGuarded($content, '{name}', 'member_url', self::KIM_NAME_LINK, '{name}')['content'];

        return FanaticallyPageCleanup::replaceGuarded($content, '{name}', 'no_member_url', '{member_name}', self::KIM_NAME)['content'];
    }

    /**
     * Fanatically's joined page (joined.php) as Luster's Joined template. It's one
     * file, and Fanatically drew the list itself, so its list blocks become Luster's
     * own (Star's S4), each with Luster's one joined loop ({each_current_joined}):
     * {content} is Luster's built-in joined list, {content_list} a plain list of
     * text links like Fanatically's, and {no_listings} Luster's words (joinedBlocks()).
     *
     * Luster draws a template with that loop even when there's nothing to list, so
     * {if_no_listings} becomes its {if_no_current_listings}. The pending section and
     * the category menus are left out: Luster draws its own menu, with a link to its
     * Pending view, which lists the pending ones with this same template.
     */
    public function composeJoined(string $page, string $pageName = 'its joined.php'): TranslationResult
    {
        $type  = 'joined_listings';
        $key   = 'joined_template';
        $notes = ['Fanatically grouped your joined fanlistings under category headings. Luster lists them without, in category order, with its own category menu above the list.'];

        [$working, $comments] = FanaticallyPageCleanup::stripComments($type, $page);
        if ($this->detectPhp($working)) {
            return $this->composedResult($key, $page, false, [], true, null, $comments, [], $notes);
        }
        $cleaned  = FanaticallyPageCleanup::leaveOut($working, self::LEFT_OUT[$type]['conditions'], self::LEFT_OUT[$type]['values']);
        $working  = $cleaned['content'];
        $leftOut  = $cleaned['left_out'];
        $tokenMap = self::TOKEN_MAPS[$type];
        $unmapped = $this->unmappedTokens($working, $tokenMap, $key, array_keys(self::PAGE_BLOCKS[$type]));
        // Checked on the owner's page before anything is built.
        $problem = $this->blockProblem($type, $working) ?? ($cleaned['in_tag'] !== [] ? $this->inTagReason($cleaned['in_tag']) : null);
        if ($problem !== null) {
            return $this->composedResult($key, $page, false, $unmapped, false, $problem, $comments, $leftOut, $notes);
        }

        $replacements = $tokenMap + $this->joinedBlocks($working);
        $projected    = $this->projectedLength($working, $replacements);
        if ($projected > self::MAX_TEMPLATE_BYTES) {
            return $this->composedResult($key, $page, false, $unmapped, false, $this->tooBigReason($projected), $comments, $leftOut, $notes);
        }

        $translated = strtr($working, $replacements);
        $stray      = FanaticallyPageCleanup::unbalancedCondition($translated);
        $reason     = $stray !== null ? $this->unbalancedReason($stray, $tokenMap) : TemplateContracts::missing($key, $translated);

        return $this->composedResult($key, $translated, $unmapped === [] && $reason === null, $unmapped, false, $reason, $comments, $leftOut, $notes);
    }

    /**
     * What goes where the joined page had its list blocks. {content} is Luster's
     * built-in joined template, its loop the one a sectioned template uses; taken
     * from the built-in itself, so it can't drift from it. {content_list} is
     * Fanatically's plain list of links.
     *
     * Fanatically's lists were nothing when there were no listings, so each goes in
     * {if_current_listings}, unless the page already has it inside that condition
     * or {if_listings} (which becomes it): the same condition inside itself is
     * refused. Each block may appear only once (PAGE_BLOCKS), so its first copy is
     * its only one.
     *
     * @return array<string, string>
     */
    private function joinedBlocks(string $working): array
    {
        $builtIn = (string) SiteSettingsRepo::collectiveDefaults()['joined_template'];
        $list    = str_replace(['{each_joined}', '{/each_joined}'], ['{each_current_joined}', '{/each_current_joined}'], $builtIn);
        $links   = '<ul>{each_current_joined}' . self::JOINED_LIST_ROW . '{/each_current_joined}</ul>';

        $blocks = [];
        foreach (['{content}' => $list, '{current_content}' => $list, '{content_list}' => $links, '{current_content_list}' => $links] as $token => $block) {
            $guarded = FanaticallyPageCleanup::insideCondition($working, $token, 'current_listings')
                || FanaticallyPageCleanup::insideCondition($working, $token, 'listings');
            $blocks[$token] = $guarded ? $block : '{if_current_listings}' . $block . '{/if_current_listings}';
        }
        $blocks['{no_listings}'] = self::JOINED_EMPTY;

        return $blocks;
    }

    /**
     * Fanatically's wishlist (wishlist.php around wishlist-item.php) as Luster's
     * Wishlist template. {content} becomes Luster's built-in wishlist (Star's S4): a
     * section for each kind of entry, with the item in each section's loop and
     * what's the same for every entry of it worked out in that copy
     * (wishlistItemFor()). {no_items} becomes Luster's words, and {if_items} its
     * {if_has_items}: Luster always draws a saved wishlist template, as Fanatically
     * always drew its page.
     *
     * A null half is Luster's own: its built-in wishlist for the page, its row for
     * the item. Every copy counts towards the size, worked out before the page is
     * built.
     */
    public function composeWishlist(?string $page, ?string $item, string $pageName = 'its wishlist.php', string $itemName = 'its wishlist-item.php'): TranslationResult
    {
        $key      = 'wishlist_template';
        $original = $page ?? $item ?? '';
        $comments = false;
        $notes    = [
            'Luster shows 25 wishlist entries a page, with page links after them, where Fanatically showed them all at once. The embed\'s $luster_per_page sets how many.',
            'The headings of the three kinds of entry are Luster\'s own: Top Wanted, Wanted and Granted.',
            'If Luster\'s Wishlist add-on isn\'t turned on, this is saved for when it is.',
        ];

        // Luster's built-in wishlist, with the owner's item in each section's loop
        // (each copy no longer than the item checked, plus a letter per {type}). The
        // owner's page brings its own heading and {no_items}, so {content} is the
        // sections only; Luster's heading and empty message go on Luster's own page.
        $default  = SiteSettingsRepo::defaultWishlistTemplate();
        $start    = strpos($default, '{if_has_top}');
        $opening  = $start === false ? '' : substr($default, 0, $start);
        $sections = $start === false ? $default : substr($default, $start);
        if ($item !== null) {
            $done     = $this->translateWishlistItem($item, $itemName);
            $comments = $done['comments'];
            if ($done['content'] === null) {
                return $this->composedResult($key, $original, false, $done['unmapped'], $done['php'], $done['reason'], $comments, [], $notes);
            }
            foreach (array_keys(self::WISHLIST_TYPES) as $type) {
                $open     = '{each_wishlist_item_' . $type . '}';
                $close    = '{/each_wishlist_item_' . $type . '}';
                $loop     = self::partOf($sections, $open, $close);
                $sections = substr_replace($sections, $open . self::wishlistItemFor($done['content'], $type) . $close, (int) strpos($sections, $loop), strlen($loop));
            }
        }

        if ($page === null) {
            $sections = $opening . $sections;
            if (strlen($sections) > self::MAX_TEMPLATE_BYTES) {
                return $this->composedResult($key, $original, false, [], false, $this->tooBigReason(strlen($sections)), $comments, [], $notes);
            }
            $reason = TemplateContracts::missing($key, $sections);

            return $this->composedResult($key, $sections, $reason === null, [], false, $reason, $comments, [], $notes);
        }

        [$working, $pageComments] = FanaticallyPageCleanup::stripComments('wishlist', $page);
        $comments = $comments || $pageComments;
        if ($this->detectPhp($working)) {
            return $this->composedResult($key, $original, false, [], true, null, $comments, [], $notes);
        }
        $tokenMap = self::TOKEN_MAPS['wishlist'];
        $unmapped = $this->unmappedTokens($working, $tokenMap, $key, array_keys(self::PAGE_BLOCKS['wishlist']));
        // Checked on the owner's page before anything is built.
        $problem = $this->blockProblem('wishlist', $working);
        if ($problem !== null) {
            return $this->composedResult($key, $original, false, $unmapped, false, $problem, $comments, [], $notes);
        }
        $replacements = $tokenMap + ['{content}' => $sections, '{no_items}' => self::WISHLIST_EMPTY];
        $projected    = $this->projectedLength($working, $replacements);
        if ($projected > self::MAX_TEMPLATE_BYTES) {
            return $this->composedResult($key, $original, false, $unmapped, false, $this->tooBigReason($projected), $comments, [], $notes);
        }

        $translated = strtr($working, $replacements);
        $stray      = FanaticallyPageCleanup::unbalancedCondition($translated);
        $reason     = $stray !== null ? $this->unbalancedReason($stray, $tokenMap) : TemplateContracts::missing($key, $translated);

        return $this->composedResult($key, $translated, $unmapped === [] && $reason === null, $unmapped, false, $reason, $comments, [], $notes);
    }

    /**
     * The wishlist item tokens and what each becomes, so a test can check every one
     * is a token Luster's wishlist loops fill.
     *
     * @return array<string, string>
     */
    public static function wishlistItemMap(): array
    {
        return self::WISHLIST_ITEM_MAP;
    }

    /**
     * Fanatically's wishlist-item.php in Luster's terms, ready to copy into each
     * section's loop: mapped, and each picture Fanatically's own tag with Luster's
     * address (its condition added only where the owner's {if_image} isn't already
     * around it). {type}, {type_label} and {if_granted} are still as Fanatically
     * wrote them, for wishlistItemFor(). Null content, with why, when it can't come
     * over. Only its HTML comments come out, as Fanatically did.
     *
     * @return array{content: ?string, unmapped: list<string>, php: bool, reason: ?string, comments: bool}
     */
    private function translateWishlistItem(string $item, string $itemName): array
    {
        [$working, $comments] = FanaticallyPageCleanup::stripComments('wishlist_item', $item);
        $refused = static fn(array $unmapped, bool $php, ?string $reason): array
            => ['content' => null, 'unmapped' => $unmapped, 'php' => $php, 'reason' => $reason, 'comments' => $comments];

        if ($this->detectPhp($working)) {
            return $refused([], true, ucfirst($itemName) . ' has PHP in it, which Luster never runs. Copy this one by hand.');
        }

        // Every token must be one Luster's loops fill, one worked out per section, or
        // the picture.
        $fixed = ['{image}' => true, '{type}' => true, '{type_label}' => true, '{if_granted}' => true, '{/if_granted}' => true];
        preg_match_all('/\{\/?\w[\w-]*\}/', $working, $matches);
        $unmapped = [];
        foreach (array_unique($matches[0]) as $token) {
            if (!isset($fixed[$token]) && (!isset(self::WISHLIST_ITEM_MAP[$token]) || !TemplateContracts::acceptsRow('wishlist_template', self::WISHLIST_ITEM_MAP[$token]))) {
                $unmapped[] = $token;
            }
        }
        sort($unmapped);
        if ($unmapped !== []) {
            return $refused($unmapped, false, sprintf('%s uses %s, which Luster has no match for. Copy this one by hand.', ucfirst($itemName), self::tokensForReason($unmapped)));
        }
        // The picture is a whole tag: inside another tag, it would break that tag.
        if (FanaticallyPageCleanup::inMarkup($working, '{image}')) {
            return $refused([], false, sprintf('%s has {image} inside an HTML tag (or a script or style), where Luster can\'t put a picture. Copy this one by hand.', ucfirst($itemName)));
        }

        // The size first, from counts: the map, then the pictures. {image} isn't in
        // the map, so the two add up. A picture outside the owner's {if_image} (by
        // then {if_item_image}) gets that condition around it.
        $outside   = '{if_item_image}' . self::WISHLIST_IMAGE . '{/if_item_image}';
        $pictures  = FanaticallyPageCleanup::replaceGuarded($working, '{image}', 'image', self::WISHLIST_IMAGE, $outside, false);
        $projected = $this->projectedLength($working, self::WISHLIST_ITEM_MAP) + $pictures['length'] - strlen($working);
        if ($projected > self::MAX_TEMPLATE_BYTES) {
            return $refused([], false, $this->tooBigReason($projected));
        }

        $mapped     = strtr($working, self::WISHLIST_ITEM_MAP);
        $translated = FanaticallyPageCleanup::replaceGuarded($mapped, '{image}', 'item_image', self::WISHLIST_IMAGE, $outside)['content'];
        $stray      = FanaticallyPageCleanup::unbalancedCondition($translated);
        if ($stray !== null) {
            return $refused([], false, 'In ' . $itemName . ': ' . $this->unbalancedReason($stray, self::WISHLIST_ITEM_MAP));
        }

        return ['content' => $translated, 'unmapped' => [], 'php' => false, 'reason' => null, 'comments' => $comments];
    }

    /**
     * The item's copy for one section of Luster's wishlist: every entry in it is
     * this kind, with Fanatically's label for it.
     */
    private static function wishlistItemFor(string $item, string $type): string
    {
        $copy = TemplateEngine::conditionals($item, ['granted' => $type === 'granted']);

        return strtr($copy, ['{type}' => $type, '{type_label}' => self::WISHLIST_TYPES[$type]]);
    }

    /**
     * A composed page's result: the translation when it comes over, else the
     * owner's original text with why not.
     *
     * @param list<string> $unmapped
     * @param list<string> $leftOut
     * @param list<string> $notes
     */
    private function composedResult(string $key, string $content, bool $importable, array $unmapped, bool $php, ?string $reason, bool $comments, array $leftOut, array $notes): TranslationResult
    {
        // Can't happen when the size worked out above is right; kept as a backstop.
        if ($importable && strlen($content) > self::MAX_TEMPLATE_BYTES) {
            $importable = false;
            $reason   ??= $this->tooBigReason(strlen($content));
        }

        return new TranslationResult(
            translatedContent:    $content,
            unmappedTokens:       $unmapped,
            containsPhp:          $php,
            unsupportedStructure: false,
            targetTemplateKey:    $key,
            importable:           $importable,
            manualOnlyReason:     $reason,
            commentsRemoved:      $comments,
            leftOut:              $leftOut,
            notes:                $notes,
        );
    }

    // -------------------------------------------------------------------------
    // The Success Message
    // -------------------------------------------------------------------------

    /**
     * One place's Success Message, made from the thank-you messages in the pages
     * Fanatically used there (SUCCESS_FILES). For a fanlisting folder that's each page
     * from the folder when it has one, else the site-wide one, as Fanatically looked
     * them up; the caller works that out. Each is given as its text, as Fanatically's
     * untouched default ('default'), or as one that couldn't be read ('unreadable').
     *
     * Each moment the owner wrote words for becomes a part ({if_joined_pending}...),
     * in the order of Luster's default message, so a moment they didn't write keeps
     * Luster's sentence (SuccessRenderer's blank-moment fallback). Null when there
     * are no words of the owner's at all: nothing to bring.
     *
     * One page that can't come over (unreadable, or a message Luster can't show the
     * way Fanatically did) means none of it comes over (Star's S3): the rest alone
     * would show Luster's sentence where Fanatically showed the owner's words. Then
     * translatedContent is empty, since there's no one file it was made from.
     *
     * @param list<array{type: string, name: string, state: string, content?: string}> $files
     *        one per page kind; name is the file as the owner knows it (moon/join.php)
     */
    public function composeSuccess(array $files): ?TranslationResult
    {
        $moments = [];
        $notes   = [];
        $seen    = [];
        foreach ($files as $file) {
            $type = $file['type'];
            if (!isset(self::SUCCESS_MOMENTS[$type]) || isset($seen[$type])) {
                throw new \InvalidArgumentException('Expected one page of each kind with a thank-you message, got ' . $type);
            }
            $seen[$type] = true;
            if ($file['state'] === 'default') {
                continue;
            }
            if ($file['state'] !== 'text') {
                return $this->refusedSuccess(sprintf('%s couldn\'t be read, so Luster can\'t tell what its thank-you message said.', $file['name']), [], false);
            }
            $pieces = $this->successPieces($type, (string) ($file['content'] ?? ''), $file['name']);
            if ($pieces['reason'] !== null) {
                return $this->refusedSuccess($pieces['reason'], $pieces['unmapped'], $pieces['php']);
            }
            $moments += $pieces['moments'];
            array_push($notes, ...$pieces['notes']);
        }
        if ($moments === []) {
            return null;
        }

        $parts = [];
        foreach (SuccessRenderer::LISTING_ACTIONS as $action) {
            if (isset($moments[$action])) {
                $condition = str_replace('-', '_', $action);
                $parts[]   = '{if_' . $condition . "}\n" . $moments[$action] . "\n{/if_" . $condition . '}';
            }
        }
        $message = implode("\n", $parts);
        // Each part was measured before it was built (successPieces()), so this is at
        // most five parts' worth; together they must still fit one template.
        if (strlen($message) > self::MAX_TEMPLATE_BYTES) {
            return $this->refusedSuccess(sprintf(
                'Together, your thank-you messages would be %s bytes, more than the %s Luster can keep in one template.',
                number_format(strlen($message)),
                number_format(self::MAX_TEMPLATE_BYTES),
            ), [], false);
        }
        if (isset($moments['reset-sent'])) {
            $notes[] = 'Fanatically emailed a new password, and Luster emails a link to choose one, so check the words of your message for '
                . lcfirst(SuccessRenderer::LISTING_ACTION_LABELS['reset-sent']) . '.';
        }

        return new TranslationResult(
            translatedContent:    $message,
            unmappedTokens:       [],
            containsPhp:          false,
            unsupportedStructure: false,
            targetTemplateKey:    'success_template',
            importable:           true,
            notes:                $notes,
        );
    }

    /**
     * The owner's thank-you words in one page, for each moment it covers, in Luster's
     * tokens. Each moment is drawn the way Fanatically drew the page once it was sent
     * (fanatically_parse_template(): each condition in its order, from {if_x} to the
     * first {/if_x}, kept when on and removed when off), with the moment's own blocks
     * marked, so what's left of them can be picked out (drawMoment()). A block inside
     * one that's off ({if_form} once someone has joined, {if_pending} after an update
     * that saved) gives nothing, as it showed nothing. The rest of the page (headings,
     * wrappers) belongs to the form template, so it isn't part of the message.
     *
     * {form} draws nothing, except on Update, where Luster's sentence for the moment
     * goes where Fanatically's own was (SUCCESS_MOMENTS); a moment that would draw it
     * twice can't come over. A moment with nothing of the owner's to show, or only
     * Fanatically's own default words, has no part.
     *
     * When the page's message can't come over, 'reason' says why, naming the moment,
     * and 'moments' is empty.
     *
     * @return array{moments: array<string, string>, reason: ?string, unmapped: list<string>, php: bool, notes: list<string>}
     */
    public function successPieces(string $type, string $content, string $name): array
    {
        $spec = self::SUCCESS_MOMENTS[$type] ?? throw new \InvalidArgumentException('Not a page with a thank-you message: ' . $type);
        $refuse = static fn(string $reason, array $unmapped = [], bool $php = false): array
            => ['moments' => [], 'reason' => $reason, 'unmapped' => $unmapped, 'php' => $php, 'notes' => []];

        [$working] = FanaticallyPageCleanup::stripComments($type, $content);
        if (str_contains($working, "\0")) {
            return $refuse(sprintf('%s has a character Luster can\'t read in it (a NUL), so Luster can\'t tell what its thank-you message said.', $name));
        }
        // Picked out, a block whose tag sits inside an HTML tag (or a script or
        // style) would carry half of that tag with it.
        foreach (array_unique(array_column($spec, 'own')) as $own) {
            foreach (['{if_' . $own . '}', '{/if_' . $own . '}'] as $tag) {
                if (FanaticallyPageCleanup::inMarkup($working, $tag)) {
                    return $refuse(sprintf('%s has %s inside an HTML tag (or a script or style), so Luster can\'t pick its thank-you message out.', $name, $tag));
                }
            }
        }

        $map     = self::SUCCESS_TOKEN_MAPS[$type];
        $moments = [];
        $notes   = [];
        foreach ($spec as $action => $moment) {
            $what     = sprintf('your message for %s in %s', lcfirst(SuccessRenderer::LISTING_ACTION_LABELS[$action]), $name);
            $segments = self::drawMoment($working, $moment);
            if ($segments === null) {
                return $refuse(sprintf('%s sits in conditions that don\'t open and close in order, so Luster can\'t tell when Fanatically showed it.', ucfirst($what)));
            }
            $words = array_column(array_filter($segments, static fn(array $s): bool => $s[0] === 'words'), 1);
            // Nothing of the owner's showed here: no block, or only empty ones (an Update
            // {if_success} inside {if_pending} leaves an empty pending block), or only
            // {form}, which is Fanatically's sentence or nothing. A block that wraps
            // {form} in markup counts: on Update that's the owner's design around the
            // sentence, which is what its {if_success} and {if_pending} were for.
            if (trim(str_replace('{form}', '', implode('', $words))) === '') {
                continue;
            }
            if (isset(self::FANATICALLY_DEFAULT_MESSAGES[$type]) && self::sameWords(implode("\n", $words)) === self::FANATICALLY_DEFAULT_MESSAGES[$type]) {
                $notes[] = sprintf('%s is Fanatically\'s default, so Luster keeps its own sentence there.', ucfirst($what));
                continue;
            }

            $text     = implode("\n", array_map(static fn(array $s): string => $s[0] === 'words' ? $s[1] : '{form}', $segments));
            $sentence = '';
            if ($moment['sentence']) {
                $forms = substr_count($text, '{form}');
                if ($forms > 1) {
                    return $refuse(sprintf('%s comes with {form} more than once, where Fanatically showed its own sentence, and Luster can only put its sentence in one place.', ucfirst($what)));
                }
                if ($forms === 1 && FanaticallyPageCleanup::inMarkup($text, '{form}')) {
                    return $refuse(sprintf('%s has {form} inside an HTML tag (or a script or style), where Luster can\'t put its sentence.', ucfirst($what)));
                }
                if ($forms === 1) {
                    $sentence = SuccessRenderer::defaultTemplate($action);
                    $notes[]  = sprintf('%s keeps Luster\'s own sentence with it, where Fanatically showed its own.', ucfirst($what));
                }
            }
            // At most one copy on Update, any number drawing nothing elsewhere.
            $text = str_replace('{form}', $sentence, $text);

            if ($this->detectPhp($text)) {
                return $refuse(sprintf('%s has PHP in it, which Luster doesn\'t run.', ucfirst($what)), [], true);
            }
            $unmapped = $this->unmappedTokens($text, $map, 'success_template');
            if ($unmapped !== []) {
                return $refuse(sprintf('%s uses %s, which Luster\'s Success Message doesn\'t fill.', ucfirst($what), self::tokensForReason($unmapped)), $unmapped);
            }
            $projected = $this->projectedLength($text, $map);
            if ($projected > self::MAX_TEMPLATE_BYTES) {
                return $refuse(sprintf(
                    'Translated, %s would be %s bytes, more than the %s Luster can keep in one template.',
                    $what,
                    number_format($projected),
                    number_format(self::MAX_TEMPLATE_BYTES),
                ));
            }
            $translated = trim(strtr($text, $map));
            // Only markup, spaces or an empty block: Luster would show its sentence
            // anyway. (Never with Luster's sentence in it, which shows.)
            if (SuccessRenderer::showsNothing($translated)) {
                continue;
            }
            $moments[$action] = $translated;
        }

        return ['moments' => $moments, 'reason' => null, 'unmapped' => [], 'php' => false, 'notes' => $notes];
    }

    /**
     * Each page's tokens as the Success Message fills them, so a test can check every
     * value is one it does.
     *
     * @return array<string, array<string, string>>
     */
    public static function successTokenMaps(): array
    {
        return self::SUCCESS_TOKEN_MAPS;
    }

    /**
     * One moment of a page, drawn the way Fanatically drew it: what's left of the
     * owner's blocks for it ('words'), and on Update each {form} drawn outside them
     * ('form'), in page order. The moment's own blocks are wrapped in marks as they're
     * kept, and every condition after can still remove them, as Fanatically's did.
     * Null when a pattern fails, or the marks come out crossed (conditions that don't
     * nest in order cut one in half), so Luster can't tell what showed.
     *
     * @param array{own: string, conditions: array<string, bool>, sentence: bool} $moment
     * @return list<array{0: string, 1: string}>|null
     */
    private static function drawMoment(string $page, array $moment): ?array
    {
        foreach ($moment['conditions'] as $name => $on) {
            $pattern = '/\{if_' . preg_quote($name, '/') . '\}(.*?)\{\/if_' . preg_quote($name, '/') . '\}/s';
            $page    = preg_replace_callback(
                $pattern,
                static fn(array $m): string => !$on ? '' : ($name === $moment['own'] ? self::SUCCESS_OPEN . $m[1] . self::SUCCESS_CLOSE : $m[1]),
                $page,
            );
            if (!is_string($page)) {
                return null;
            }
        }

        $parts = preg_split(
            '/(' . preg_quote(self::SUCCESS_OPEN, '/') . '|' . preg_quote(self::SUCCESS_CLOSE, '/') . ')/',
            $page,
            -1,
            PREG_SPLIT_DELIM_CAPTURE,
        );
        if ($parts === false) {
            return null;
        }
        $segments = [];
        $inside   = false;
        $forms    = 0;
        foreach ($parts as $part) {
            if ($part === self::SUCCESS_OPEN || $part === self::SUCCESS_CLOSE) {
                if (($part === self::SUCCESS_OPEN) === $inside) {
                    return null;
                }
                $inside = !$inside;
                continue;
            }
            if ($inside) {
                $segments[] = ['words', $part];
                continue;
            }
            // Outside the owner's words only {form} matters, and only where it drew
            // Fanatically's sentence. Two are enough to refuse, so no more are kept.
            for ($n = $moment['sentence'] ? substr_count($part, '{form}') : 0; $n > 0 && $forms < 2; $n--) {
                $segments[] = ['form', ''];
                $forms++;
            }
        }

        return $inside ? null : $segments;
    }

    /** Markup with its spaces evened out: runs made one space, none between tags, none at the ends. */
    private static function sameWords(string $html): string
    {
        $even = (string) preg_replace('/\s+/', ' ', $html);

        return trim((string) preg_replace('/>\s+</', '><', $even));
    }

    /**
     * A Success Message that can't come over, with why (Star's S3: all of it or none).
     *
     * @param list<string> $unmapped
     */
    private function refusedSuccess(string $reason, array $unmapped, bool $php): TranslationResult
    {
        return new TranslationResult(
            translatedContent:    '',
            unmappedTokens:       $unmapped,
            containsPhp:          $php,
            unsupportedStructure: false,
            targetTemplateKey:    'success_template',
            importable:           false,
            manualOnlyReason:     $reason . ' Luster brings a Success Message whole or not at all, so copy your thank-you messages by hand.',
        );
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
     * The Fanatically tokens Luster knows in a file of this kind: its token map's, an
     * item file's own map's, and a form page's thank-you words' too. A link that's
     * only one of these points wherever Luster fills it (TemplateAddresses). A token
     * that isn't here is never assumed to be one of Luster's addresses.
     *
     * @param string $category 'display' or 'email' (ZipTemplateReader)
     * @param string $kind     the file's name, a collective version by its base name
     * @return list<string>
     */
    public static function knownTokens(string $category, string $kind): array
    {
        $type = self::PATH_TO_TYPE['templates/' . ($category === 'email' ? 'email/' : 'display/') . $kind] ?? null;
        if ($type === null) {
            return [];
        }
        $maps = [
            self::TOKEN_MAPS[$type] ?? [],
            self::SUCCESS_TOKEN_MAPS[$type] ?? [],
            match ($type) {
                'owned_listing_item' => self::OWNED_ITEM_MAP,
                'wishlist_item'      => self::WISHLIST_ITEM_MAP,
                'affiliate_item'     => self::AFFILIATE_ITEM_MAP,
                // composeKim()'s own maps, kept out of TOKEN_MAPS: a KIM file in a
                // fanlisting folder has no destination and stays a manual copy.
                'kim_item'           => self::KIM_ITEM_MAP + ['{name}' => '{member_name}'],
                'kim_signup'         => self::KIM_PAGE_MAP,
                default              => [],
            },
        ];

        return array_values(array_unique(array_map('strval', array_merge(...array_map('array_keys', $maps)))));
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
