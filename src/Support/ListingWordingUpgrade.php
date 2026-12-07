<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Migration 124. Luster's built-in texts say "listing" instead of "fanlisting" since
 Dec 2026, and saved word-for-word copies of the old built-in texts get the same new
 words, so they don't keep the old ones forever.
*/

declare(strict_types=1);

namespace Luster\Support;

use Luster\Addons\Kim\KimFormLinks;
use PDO;

/**
 * Some boxes keep a word-for-word copy of a built-in text: Collective Templates fills
 * every box with the built-in and Save stores it, Join Rules start from the starter
 * rules, Global Templates' "Copy from listing" stores the Success Message, and template
 * packs and imports pin the built-in Success Messages. Such a copy would keep saying
 * "fanlisting" after the built-in changed. run() finds every saved copy that is exactly
 * one of the old built-in texts (line endings aside, PHP ===, no trimming, no case
 * folding) and swaps in the new words. Nothing else changes: not the copy's line
 * endings, not its updated_at, not a Rules version (fans who already agreed don't have
 * to agree again). A copy an owner changed, even by one letter's case or one space,
 * stays exactly as it is.
 *
 * OLD_TEXTS holds every version of these built-in texts that said "fanlisting", taken
 * from the released tags (v1.0.0 to v1.0.0-6) and from main since then, as fixed text.
 * A new text is its old text with SWAPS applied, so an older layout keeps its layout.
 * The two KIM lists also match what Migration 123 made of each old text
 * (KimFormLinks::withMenu()), and whether 123 ran first or not.
 */
final class ListingWordingUpgrade
{
    /** The old words and their new ones. Nothing else in a text changes. */
    public const SWAPS = [
        'Want to adopt a fanlisting?'                             => 'Want to adopt a listing?',
        'Joined more than one {site_name} fanlisting?'            => 'Joined more than one {site_name} listing?',
        'No fanlistings with sign-ups yet.'                       => 'No listings with sign-ups yet.',
        'Interested in adopting this fanlisting?'                 => 'Interested in adopting this listing?',
        'interest in adopting this fanlisting. Your application' => 'interest in adopting this listing. Your application',
        'registered for one or more fanlistings here'             => 'registered for one or more listings here',
        'Please save fanlisting codes and upload them'            => 'Please save the codes and upload them',
    ];

    /** The lstr_site_settings rows that can hold a copy, and the text each one copies. */
    public const SITE_SETTINGS = [
        'collective_adoption_form_template'     => 'collective_adoption_form',
        'collective_update_form_template'       => 'collective_update_form',
        'collective_kim_list_overview_template' => 'kim_overview',
        'collective_kim_list_subject_template'  => 'kim_subject',
        'listing_default_success_template'      => 'listing_success',
        'collective_success_template'           => 'collective_success',
        'rules_global_body'                     => 'rules_body',
    ];

    /** The texts Migration 123 changed, by their KIM template key. */
    private const KIM_KEYS = [
        'kim_overview' => 'collective_kim_list_overview_template',
        'kim_subject'  => 'collective_kim_list_subject_template',
    ];

    // --- OLD_TEXTS start (generated from the released tags and main's history)
    private const OLD_TEXTS = [
        'collective_adoption_form' => [
            // On main from 08b1721 to 06c6742.
            [
                '<h2 class="fl-heading">Adoption Application</h2>',
                '<p class="fl-form-intro">Want to adopt a fanlisting? Fill out the form below.</p>',
                '<div class="fl-form-fields">',
                '{field_name}',
                '{field_email}',
                '{field_url}',
                '{field_listing_id}',
                '{field_message}',
                '{captcha_block}',
                '</div>',
                '',
                '<div class="fl-form-actions">',
                '{submit_button}',
                '{clear_button}',
                '</div>',
            ],
        ],
        'collective_update_form' => [
            // Released in v1.0.0 to v1.0.0-6; on main from 8346304 to d73da61.
            [
                '<p class="fl-form-intro">Joined more than one {site_name} fanlisting? Enter the email address you joined with below to receive a secure link for updating your information across every matching membership.</p>',
                '<div class="fl-form-fields">',
                '{field_email}',
                '</div>',
                '',
                '<div class="fl-form-actions">',
                '{submit_button}',
                '{clear_button}',
                '</div>',
            ],
            // On main from 08b1721 to 06c6742.
            [
                '<h2 class="fl-heading">Update or Remove Information</h2>',
                '<p class="fl-form-intro">Joined more than one {site_name} fanlisting? Enter the email address you joined with below to receive a secure link for updating your information across every matching membership.</p>',
                '<div class="fl-form-fields">',
                '{field_email}',
                '</div>',
                '',
                '<div class="fl-form-actions">',
                '{submit_button}',
                '{clear_button}',
                '</div>',
            ],
        ],
        'kim_overview' => [
            // Released in v1.0.0 to v1.0.0-6; on main from 8346304 to d73da61.
            [
                '{if_no_listings}<p>No fanlistings with sign-ups yet.</p>{/if_no_listings}',
                '',
                '{if_has_listings}',
                '<ul>',
                '',
                '{each_kim_listing}',
                '<li><a href="{listing_kim_url}">{listing_subject}</a> &mdash; {listing_kim_count} Interested</li>',
                '{/each_kim_listing}',
                '',
                '</ul>',
                '{/if_has_listings}',
            ],
            // On main from 08b1721 to 8432fae.
            [
                '<h2 class="fl-heading">KIM List</h2>',
                '{if_no_listings}<p class="fl-empty">No fanlistings with sign-ups yet.</p>{/if_no_listings}',
                '',
                '{if_has_listings}',
                '<ul class="fl-kim-list">',
                '{each_kim_listing}',
                '<li class="fl-kim-item"><a href="{listing_kim_url}">{listing_subject}</a> <span class="fl-kim-count">({listing_kim_count} interested)</span></li>',
                '{/each_kim_listing}',
                '</ul>',
                '{/if_has_listings}',
            ],
            // On main from 3e7cff8 to 06c6742.
            [
                '{kim_nav}',
                '<h2 class="fl-heading">KIM List</h2>',
                '{if_no_listings}<p class="fl-empty">No fanlistings with sign-ups yet.</p>{/if_no_listings}',
                '',
                '{if_has_listings}',
                '<ul class="fl-kim-list">',
                '{each_kim_listing}',
                '<li class="fl-kim-item"><a href="{listing_kim_url}">{listing_subject}</a> <span class="fl-kim-count">({listing_kim_count} interested)</span></li>',
                '{/each_kim_listing}',
                '</ul>',
                '{/if_has_listings}',
            ],
        ],
        'kim_subject' => [
            // Released in v1.0.0 to v1.0.0-6; on main from 8346304 to d73da61.
            [
                '<h3>KIM &mdash; {listing_subject}</h3>',
                '{if_kim_overview_url}<p><a href="{kim_overview_url}">&larr; Back to KIM List</a></p>{/if_kim_overview_url}',
                '',
                '{if_kim_signup_url}<p>Interested in adopting this fanlisting? <a href="{kim_signup_url}">Click here to sign-up</a></p>{/if_kim_signup_url}',
                '',
                '{if_no_kim_members}<p>No one has signed up yet.</p>{/if_no_kim_members}',
                '',
                '{if_has_kim_members}',
                '<ul>',
                '{each_kim_member}',
                '',
                '<li>',
                '{if_member_url}<a href="{member_url}" target="_blank">{member_name}</a>{/if_member_url}{if_no_member_url}<span class="fl-kim-member-name">{member_name}</span>{/if_no_member_url}',
                '</li>',
                '',
                '{/each_kim_member}',
                '</ul>',
                '{/if_has_kim_members}',
            ],
            // On main from 08b1721 to 8432fae.
            [
                '<h2 class="fl-heading">KIM List &mdash; {listing_subject}</h2>',
                '{if_kim_overview_url}<p class="fl-kim-meta"><a href="{kim_overview_url}">&larr; Back to KIM List</a></p>{/if_kim_overview_url}',
                '',
                '{if_no_kim_members}<p class="fl-empty">No one has signed up yet.</p>{/if_no_kim_members}',
                '',
                '{if_has_kim_members}',
                '<ul class="fl-kim-member-list">',
                '{each_kim_member}',
                '<li class="fl-kim-member-item">{if_member_url}<a class="fl-kim-member-name" href="{member_url}" rel="noopener noreferrer" target="_blank">{member_name}</a>{/if_member_url}{if_no_member_url}<span class="fl-kim-member-name">{member_name}</span>{/if_no_member_url}</li>',
                '{/each_kim_member}',
                '</ul>',
                '{/if_has_kim_members}',
                '',
                '{if_kim_signup_url}<p class="fl-kim-meta">Interested in adopting this fanlisting? <a href="{kim_signup_url}">Sign up to be on this list</a></p>{/if_kim_signup_url}',
            ],
            // On main at 3e7cff8.
            [
                '{kim_nav}',
                '<h2 class="fl-heading">KIM List &mdash; {listing_subject}</h2>',
                '{if_no_kim_members}<p class="fl-empty">No one has signed up yet.</p>{/if_no_kim_members}',
                '',
                '{if_has_kim_members}',
                '<ul class="fl-kim-member-list">',
                '{each_kim_member}',
                '<li class="fl-kim-member-item">{if_member_url}<a class="fl-kim-member-name" href="{member_url}" rel="noopener noreferrer" target="_blank">{member_name}</a>{/if_member_url}{if_no_member_url}<span class="fl-kim-member-name">{member_name}</span>{/if_no_member_url}</li>',
                '{/each_kim_member}',
                '</ul>',
                '{/if_has_kim_members}',
                '',
                '{if_kim_signup_url}<p class="fl-kim-meta">Interested in adopting this fanlisting? <a href="{kim_signup_url}">Sign up to be on this list</a></p>{/if_kim_signup_url}',
            ],
            // On main from f91d9ac to 7b0abb5.
            [
                '{kim_nav}',
                '<h2 class="fl-heading">KIM List &mdash; {listing_subject}</h2>',
                '{if_no_kim_members}<p class="fl-empty">No one has signed up yet.</p>{/if_no_kim_members}',
                '',
                '{if_has_kim_members}',
                '<ul class="fl-kim-member-list">',
                '{each_kim_member}',
                '<li class="fl-kim-member-item">{if_member_url}<a class="fl-kim-member-name" href="{member_url}" rel="noopener noreferrer" target="_blank">{member_name}</a>{/if_member_url}{if_no_member_url}<span class="fl-kim-member-name">{member_name}</span>{/if_no_member_url}</li>',
                '{/each_kim_member}',
                '</ul>',
                '{/if_has_kim_members}',
                '',
                '{if_kim_join_url}<p class="fl-kim-meta">Interested in adopting this fanlisting? <a href="{kim_join_url}">Sign up to be on this list</a></p>{/if_kim_join_url}',
            ],
            // On main at 06c6742.
            [
                '{kim_nav}',
                '<h2 class="fl-heading">KIM List - {listing_subject}</h2>',
                '{if_no_kim_members}<p class="fl-empty">No one has signed up yet.</p>{/if_no_kim_members}',
                '',
                '{if_has_kim_members}',
                '<ul class="fl-kim-member-list">',
                '{each_kim_member}',
                '<li class="fl-kim-member-item">{if_member_url}<a class="fl-kim-member-name" href="{member_url}" rel="noopener noreferrer" target="_blank">{member_name}</a>{/if_member_url}{if_no_member_url}<span class="fl-kim-member-name">{member_name}</span>{/if_no_member_url}</li>',
                '{/each_kim_member}',
                '</ul>',
                '{/if_has_kim_members}',
                '',
                '{if_kim_join_url}<p class="fl-kim-meta">Interested in adopting this fanlisting? <a href="{kim_join_url}">Sign up to be on this list</a></p>{/if_kim_join_url}',
            ],
        ],
        'listing_success' => [
            // Released in v1.0.0-6; on main from 1159951 to 8801ce3.
            [
                '{if_joined_pending}<div class="fl-success"><p>Thank you for joining! Your membership is awaiting approval and will appear in the member list once it\'s approved.</p></div>{/if_joined_pending}',
                '{if_updated}<div class="fl-success"><p>Your membership has been updated successfully.</p></div>{/if_updated}',
                '{if_updated_pending}<div class="fl-success"><p>Your update has been submitted and is awaiting admin review. Changes will appear once approved.</p></div>{/if_updated_pending}',
                '{if_removed}<div class="fl-success"><p>You have been removed from the listing. We\'re sorry to see you go!</p></div>{/if_removed}',
                '{if_reset_sent}<div class="fl-success"><p>If that email address is registered, you will receive a password reset link shortly. The link expires in 1 hour.</p></div>{/if_reset_sent}',
                '{if_reset_done}<div class="fl-success"><p>Your password has been updated. You can now use it to update or remove your membership.</p></div>{/if_reset_done}',
                '{if_code_submitted}<div class="fl-success"><p>Thank you for your code submission! It will appear after review.</p></div>{/if_code_submitted}',
                '{if_adopt_submitted}<div class="fl-success"><p>Thank you for your interest in adopting this fanlisting. Your application has been received.</p></div>{/if_adopt_submitted}',
            ],
            // On main from 9666630 to 06c6742.
            [
                '{if_joined_pending}<div class="fl-success"><p>Thank you for joining! Your membership is awaiting approval and will appear in the member list once it\'s approved.</p></div>{/if_joined_pending}',
                '{if_updated}<div class="fl-success"><p>Your membership has been updated successfully.</p></div>{/if_updated}',
                '{if_updated_pending}<div class="fl-success"><p>Your update has been submitted and is awaiting admin review. Changes will appear once approved.</p></div>{/if_updated_pending}',
                '{if_removed}<div class="fl-success"><p>You have been removed from the listing. We\'re sorry to see you go!</p></div>{/if_removed}',
                '{if_reset_sent}<div class="fl-success"><p>If that email address is registered, you will receive a password reset link shortly. The link expires in 1 hour.</p></div>{/if_reset_sent}',
                '{if_reset_done}<div class="fl-success"><p>Your password has been updated. You can now use it to update or remove your membership.</p></div>{/if_reset_done}',
                '{if_code_submitted}<div class="fl-success"><p>Thank you for your code submission! It will appear after review.</p></div>{/if_code_submitted}',
                '{if_adopt_submitted}<div class="fl-success"><p>Thank you for your interest in adopting this fanlisting. Your application has been received.</p></div>{/if_adopt_submitted}',
                '{if_contact_sent}<div class="fl-success"><p>Your message has been sent. Thank you for getting in touch, {sender_name}!</p></div>{/if_contact_sent}',
                '{if_affiliate_apply_sent}<div class="fl-success"><p>Your application has been received. Thank you!</p></div>{/if_affiliate_apply_sent}',
            ],
        ],
        'collective_success' => [
            // On main at 1e379ae.
            [
                '{if_contact_sent}<div class="fl-success"><p>Your message has been sent. Thank you for getting in touch, {sender_name}!</p></div>{/if_contact_sent}',
                '{if_affiliate_apply_sent}<div class="fl-success"><p>Your application has been received. Thank you!</p></div>{/if_affiliate_apply_sent}',
                '{if_code_submitted}<div class="fl-success"><p>Thank you for your code submission! It will appear after review.</p></div>{/if_code_submitted}',
                '{if_adopt_submitted}<div class="fl-success"><p>Thank you for your interest in adopting this fanlisting. Your application has been received.</p></div>{/if_adopt_submitted}',
                '{if_kim_signed_up}<div class="fl-success"><p>Thank you for signing up! Your entry is pending approval.</p></div>{/if_kim_signed_up}',
                '{if_kim_updated}<div class="fl-success"><p>Your KIM List entry has been updated successfully.</p></div>{/if_kim_updated}',
                '{if_kim_email_changed}<div class="fl-success"><p>Your entries were updated. Please sign in again with your new email address.</p></div>{/if_kim_email_changed}',
                '{if_kim_removed}<div class="fl-success"><p>Your KIM List entries have been removed.</p></div>{/if_kim_removed}',
                '{if_kim_reset_sent}<div class="fl-success"><p>If that email address is registered, you will receive a password reset link shortly. The link expires in 1 hour.</p></div>{/if_kim_reset_sent}',
                '{if_kim_reset_done}<div class="fl-success"><p>Your KIM List password has been updated successfully.</p></div>{/if_kim_reset_done}',
            ],
            // On main from d73da61 to 06c6742.
            [
                '{if_contact_sent}<div class="fl-success"><p>Your message has been sent. Thank you for getting in touch, {sender_name}!</p></div>{/if_contact_sent}',
                '{if_affiliate_apply_sent}<div class="fl-success"><p>Your application has been received. Thank you!</p></div>{/if_affiliate_apply_sent}',
                '{if_code_submitted}<div class="fl-success"><p>Thank you for your code submission! It will appear after review.</p></div>{/if_code_submitted}',
                '{if_adopt_submitted}<div class="fl-success"><p>Thank you for your interest in adopting this fanlisting. Your application has been received.</p></div>{/if_adopt_submitted}',
                '{if_kim_signed_up}<div class="fl-success"><p>Thank you for signing up! Your entry is pending approval.</p></div>{/if_kim_signed_up}',
                '{if_kim_updated}<div class="fl-success"><p>Your KIM List entry has been updated successfully.</p></div>{/if_kim_updated}',
                '{if_kim_email_changed}<div class="fl-success"><p>Your entries were updated. Please sign in again with your new email address.</p></div>{/if_kim_email_changed}',
                '{if_kim_removed}<div class="fl-success"><p>Your KIM List entries have been removed.</p></div>{/if_kim_removed}',
                '{if_kim_reset_sent}<div class="fl-success"><p>If that email address is registered, you will receive a password reset link shortly. The link expires in 1 hour.</p></div>{/if_kim_reset_sent}',
                '{if_kim_reset_done}<div class="fl-success"><p>Your KIM List password has been updated successfully.</p></div>{/if_kim_reset_done}',
                '{if_collective_update_sent}<p class="fl-success">If your email is registered for one or more fanlistings here, you\'ll receive a verification link shortly.</p>{/if_collective_update_sent}',
                '{if_collective_updated}{if_no_changes}<p class="fl-success">No changes were needed — your membership details were already up to date.</p>{/if_no_changes}{changes_html}{/if_collective_updated}',
                '{if_collective_update_removed}<p class="fl-success">Done! {changes_html}.</p>{/if_collective_update_removed}',
            ],
        ],
        'rules_body' => [
            // Released in v1.0.0 to v1.0.0-6; on main from 8346304 to 5246401.
            [
                '<h1>Join Rules</h1>',
                '',
                '<p>Only submit the join form once. If you need to change your membership details later, use the <a href="{update_url}">update form</a> instead. Memberships may be edited, declined, or removed if they are inappropriate or unsafe.</p>',
                '',
                '<ol class="fl-rules-list">',
                '  <li>You must be a genuine fan of {subject}.</li>',
                '  <li>Please use a real name or nickname. Offensive, impersonating, or spam-like names may be declined.</li>',
                '  <li>A valid email address is required so your membership can be approved or updated.</li>',
                '  <li>If you include a website URL, please make sure it is your own site or one you help maintain.</li>',
                '  <li>Do not direct-link images. Please save fanlisting codes and upload them to your own server.</li>',
                '</ol>',
                '',
                '<p class="fl-rules-gate-checkbox">{if_gate_checkbox}{gate_checkbox}{/if_gate_checkbox}By joining, you agree to follow the rules.</p>',
                '',
                '<div class="fl-form-actions">',
                '  {gate_button}',
                '</div>',
            ],
            // On main from 8432fae to 06c6742.
            [
                '<h2 class="fl-heading">Join Rules</h2>',
                '',
                '<p>Only submit the join form once. If you need to change your membership details later, use the <a href="{update_url}">update form</a> instead. Memberships may be edited, declined, or removed if they are inappropriate or unsafe.</p>',
                '',
                '<ol class="fl-rules-list">',
                '  <li>You must be a genuine fan of {subject}.</li>',
                '  <li>Please use a real name or nickname. Offensive, impersonating, or spam-like names may be declined.</li>',
                '  <li>A valid email address is required so your membership can be approved or updated.</li>',
                '  <li>If you include a website URL, please make sure it is your own site or one you help maintain.</li>',
                '  <li>Do not direct-link images. Please save fanlisting codes and upload them to your own server.</li>',
                '</ol>',
                '',
                '<p class="fl-rules-gate-checkbox">{if_gate_checkbox}{gate_checkbox}{/if_gate_checkbox}By joining, you agree to follow the rules.</p>',
                '',
                '<div class="fl-form-actions">',
                '  {gate_button}',
                '</div>',
            ],
        ],
    ];
    // --- OLD_TEXTS end

    /**
     * Every old version of a built-in text (a SITE_SETTINGS value), with "\n" line
     * breaks. For the KIM lists, also what Migration 123 made of each.
     *
     * @return list<string>
     */
    public static function oldTexts(string $text): array
    {
        $old = array_map(
            static fn(array $lines): string => implode("\n", $lines),
            self::OLD_TEXTS[$text] ?? []
        );
        if (isset(self::KIM_KEYS[$text])) {
            foreach ($old as $one) {
                $old[] = KimFormLinks::withMenu(self::KIM_KEYS[$text], $one);
            }
        }

        return array_values(array_unique($old));
    }

    /**
     * The saved copy with the new words, or null when it isn't word for word one of
     * the old built-in texts. Each line keeps its own line ending (a copy saved from a
     * browser has CRLF), so the next untouched Save still sees the same text.
     */
    public static function rewrite(string $text, string $saved): ?string
    {
        $normalised = str_replace("\r\n", "\n", $saved);
        if (!in_array($normalised, self::oldTexts($text), true)) {
            return null;
        }

        $newLines   = explode("\n", strtr($normalised, self::SWAPS));
        $savedLines = explode("\n", $saved);
        if (count($newLines) !== count($savedLines)) {
            return null; // Can't happen: no swap adds or removes a line.
        }
        foreach ($savedLines as $i => $line) {
            if (str_ends_with($line, "\r")) {
                $newLines[$i] .= "\r";
            }
        }

        return implode("\n", $newLines);
    }

    /**
     * Rewrites every saved copy: the SITE_SETTINGS rows, each listing's Success
     * Message, and each listing's Join Rules when the Join Rules table exists. Only
     * the text column is written; updated_at is set to itself so MySQL's ON UPDATE
     * doesn't move it. Returns how many copies changed.
     *
     * @param callable(string): bool $hasTable Whether a table exists (lstr_rules is
     *                                         only there once Join Rules was switched on).
     */
    public static function run(PDO $pdo, callable $hasTable): int
    {
        $changed = 0;

        $read  = $pdo->prepare('SELECT setting_value FROM `lstr_site_settings` WHERE setting_key = :k');
        $write = $pdo->prepare('UPDATE `lstr_site_settings` SET setting_value = :v, updated_at = updated_at WHERE setting_key = :k');
        foreach (self::SITE_SETTINGS as $key => $text) {
            $read->execute(['k' => $key]);
            $saved = $read->fetchColumn();
            $read->closeCursor();
            $new = is_string($saved) ? self::rewrite($text, $saved) : null;
            if ($new !== null) {
                $write->execute(['k' => $key, 'v' => $new]);
                $changed++;
            }
        }

        $rows  = $pdo->query(
            'SELECT fanlisting_id, success_template FROM `lstr_fanlisting_settings` WHERE success_template IS NOT NULL'
        )->fetchAll(PDO::FETCH_ASSOC);
        $write = $pdo->prepare(
            'UPDATE `lstr_fanlisting_settings` SET success_template = :v, updated_at = updated_at WHERE fanlisting_id = :id'
        );
        foreach ($rows as $row) {
            $new = self::rewrite('listing_success', (string) $row['success_template']);
            if ($new !== null) {
                $write->execute(['id' => (int) $row['fanlisting_id'], 'v' => $new]);
                $changed++;
            }
        }

        if ($hasTable('lstr_rules')) {
            $rows  = $pdo->query('SELECT id, body FROM `lstr_rules`')->fetchAll(PDO::FETCH_ASSOC);
            $write = $pdo->prepare('UPDATE `lstr_rules` SET body = :v, updated_at = updated_at WHERE id = :id');
            foreach ($rows as $row) {
                $new = self::rewrite('rules_body', (string) $row['body']);
                if ($new !== null) {
                    $write->execute(['id' => (int) $row['id'], 'v' => $new]);
                    $changed++;
                }
            }
        }

        return $changed;
    }
}
