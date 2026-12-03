<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Produces the success/confirmation HTML shown to visitors after a public
 form submission (join, update, reset, codes-submit, contact, etc.). Every
 public controller stores the rendered HTML in a flash session key so it
 survives the POST-redirect-GET cycle. When no custom template is configured,
 a sensible hardcoded default is returned for each action type.
*/

declare(strict_types=1);

namespace Luster\Support;

use Luster\Core\TemplateEngine;

/**
 * Renders public-form success / action confirmation HTML.
 *
 * Used by all public form controllers (join, update, remove, reset, codes-submit,
 * contact, affiliate-apply, adopt, KIM) to produce the pre-rendered HTML stored in
 * the lstr_flash_success_html session key.
 *
 * When $template is empty the method returns a hardcoded default that reproduces the
 * pre-Phase-6 plain-text message for that action. When $template is set it is
 * processed via TemplateEngine with action-based conditionals and context tokens.
 *
 * Processing order: conditionals → flat tokens (no loops used).
 *
 * $context keys (all plain scalars — escaped automatically by TemplateEngine):
 *   fan_name, listing_title, listing_url   — generic success
 *   sender_name, sender_email              — contact-sent
 *   aff_name, aff_url, aff_email           — affiliate-apply-sent
 *
 * $html: markup Luster built and escaped itself (never anything a fan typed), as
 * raw tokens whose keys end in _html.
 *
 * Conditions resolved from $action (key = action slug, '-' → '_'):
 *   joined_pending, updated, updated_pending, removed,
 *   reset_sent, reset_done, code_submitted,
 *   kim_signed_up, kim_updated, kim_email_changed, kim_removed,
 *   kim_reset_sent, kim_reset_done,
 *   adopt_submitted, contact_sent, affiliate_apply_sent,
 *   collective_update_sent, collective_updated, collective_update_removed
 *
 * Additional context-based conditions:
 *   aff_email    — true when $context['aff_email'] is non-empty
 *   no_aff_email — inverse
 *   no_changes   — $flags['no_changes']: a collective update that changed nothing
 *
 * {changes_html} (an $html token, '' unless given) is the collective update's lists of
 * what happened, as Luster builds them; CollectiveSuccessMessage::drawWithChanges()
 * makes sure they always reach the fan.
 *
 * Retired actions (see RETIRED_ACTIONS) still have their condition registered,
 * always false, so an old saved template's block is hidden rather than printed.
 *
 * A saved template that shows nothing for this action (showsNothing()) gives
 * the action's built-in message instead, so a fan never gets an empty box: a
 * listing's Success Message only has to say something for the moments it
 * wants to change.
 *
 * A built-in message may use tokens and conditions too ('contact-sent' says the
 * sender's name): one with a "{" in it goes through the same TemplateEngine pass
 * as an owner's message, with the same values, wherever it's used.
 */
final class SuccessRenderer
{
    /**
     * All recognised action slugs and their hardcoded default HTML.
     *
     * @var array<string, string>
     */
    private const DEFAULTS = [
        'joined-pending'       => '<div class="fl-success"><p>Thank you for joining! Your membership is awaiting approval and will appear in the member list once it\'s approved.</p></div>',
        'updated'              => '<div class="fl-success"><p>Your membership has been updated successfully.</p></div>',
        'updated-pending'      => '<div class="fl-success"><p>Your update has been submitted and is awaiting admin review. Changes will appear once approved.</p></div>',
        'removed'              => '<div class="fl-success"><p>You have been removed from the listing. We\'re sorry to see you go!</p></div>',
        'reset-sent'           => '<div class="fl-success"><p>If that email address is registered, you will receive a password reset link shortly. The link expires in 1 hour.</p></div>',
        'reset-done'           => '<div class="fl-success"><p>Your password has been updated. You can now use it to update or remove your membership.</p></div>',
        'code-submitted'       => '<div class="fl-success"><p>Thank you for your code submission! It will appear after review.</p></div>',
        'kim-signed-up'        => '<div class="fl-success"><p>Thank you for signing up! Your entry is pending approval.</p></div>',
        'kim-updated'          => '<div class="fl-success"><p>Your KIM List entry has been updated successfully.</p></div>',
        'kim-email-changed'    => '<div class="fl-success"><p>Your entries were updated. Please sign in again with your new email address.</p></div>',
        'kim-reset-sent'       => '<div class="fl-success"><p>If that email address is registered, you will receive a password reset link shortly. The link expires in 1 hour.</p></div>',
        'kim-reset-done'       => '<div class="fl-success"><p>Your KIM List password has been updated successfully.</p></div>',
        'kim-removed'          => '<div class="fl-success"><p>Your KIM List entries have been removed.</p></div>',
        'adopt-submitted'      => '<div class="fl-success"><p>Thank you for your interest in adopting this fanlisting. Your application has been received.</p></div>',
        'contact-sent'         => '<div class="fl-success"><p>Your message has been sent. Thank you for getting in touch, {sender_name}!</p></div>',
        'affiliate-apply-sent' => '<div class="fl-success"><p>Your application has been received. Thank you!</p></div>',
        // The collective update form's, exactly as its controller wrote them before. The
        // lists ({changes_html}) bring their own <div class="fl-success"> boxes.
        'collective-update-sent'    => '<p class="fl-success">If your email is registered for one or more fanlistings here, you\'ll receive a verification link shortly.</p>',
        'collective-updated'        => '{if_no_changes}<p class="fl-success">No changes were needed — your membership details were already up to date.</p>{/if_no_changes}{changes_html}',
        'collective-update-removed' => '<p class="fl-success">Done! {changes_html}.</p>',
    ];

    /**
     * The moments a listing's Success Message covers, in the order its forms
     * come: Join, Update (saved, held, removed), Reset (link sent, password
     * set), code donation, adoption, the contact form and the affiliate
     * application. Each is a part of the default message (defaultListingTemplate()).
     *
     * @var list<string>
     */
    public const LISTING_ACTIONS = [
        'joined-pending',
        'updated',
        'updated-pending',
        'removed',
        'reset-sent',
        'reset-done',
        'code-submitted',
        'adopt-submitted',
        'contact-sent',
        'affiliate-apply-sent',
    ];

    /**
     * What each of LISTING_ACTIONS is, in words, for the editor's Preview and
     * token list. Same keys, same order.
     *
     * @var array<string, string>
     */
    public const LISTING_ACTION_LABELS = [
        'joined-pending'  => 'After joining',
        'updated'         => 'After an update that saves right away',
        'updated-pending' => 'After an update that waits for your approval',
        'removed'         => 'After a member removes themselves',
        'reset-sent'      => 'After asking for a new password link',
        'reset-done'      => 'After setting a new password',
        'code-submitted'  => 'After donating a code',
        'adopt-submitted'      => 'After applying to adopt (Adoption add-on)',
        'contact-sent'         => 'After sending a contact message',
        'affiliate-apply-sent' => 'After applying to be an affiliate',
    ];

    /**
     * The moments the Collective Success Message covers (Collective Templates), in the
     * order its forms come: the collective contact form, affiliate application and code
     * donation, the Adoption add-on's collective form, and the KIM add-on's sign-up,
     * signed-in save (updated, new address, everything removed) and password reset (link
     * sent, password set), then the collective update form (link sent, updated, memberships
     * removed). Each is a part of its default (defaultCollectiveTemplate()).
     *
     * @var list<string>
     */
    public const COLLECTIVE_ACTIONS = [
        'contact-sent',
        'affiliate-apply-sent',
        'code-submitted',
        'adopt-submitted',
        'kim-signed-up',
        'kim-updated',
        'kim-email-changed',
        'kim-removed',
        'kim-reset-sent',
        'kim-reset-done',
        'collective-update-sent',
        'collective-updated',
        'collective-update-removed',
    ];

    /**
     * What each of COLLECTIVE_ACTIONS is, in words. Same keys, same order.
     *
     * @var array<string, string>
     */
    public const COLLECTIVE_ACTION_LABELS = [
        'contact-sent'         => 'After sending a contact message',
        'affiliate-apply-sent' => 'After applying to be an affiliate',
        'code-submitted'       => 'After donating a code',
        'adopt-submitted'      => 'After applying to adopt (Adoption add-on)',
        'kim-signed-up'        => 'After signing up to the KIM List (KIM add-on)',
        'kim-updated'          => 'After saving changes to KIM entries (KIM add-on)',
        'kim-email-changed'    => 'After a KIM save that changed the email address (KIM add-on)',
        'kim-removed'          => 'After removing every KIM entry (KIM add-on)',
        'kim-reset-sent'       => 'After asking for a new KIM password link (KIM add-on)',
        'kim-reset-done'       => 'After setting a new KIM password (KIM add-on)',
        'collective-update-sent'    => 'After asking for a link to update memberships',
        'collective-updated'        => 'After updating memberships with that link',
        'collective-update-removed' => 'After removing memberships with that link',
    ];

    /**
     * Actions that no longer happen, mapped to the action used in their place.
     *
     * 'joined' was the "your membership is now live" message for auto-approved
     * joins. Auto Approve Joins was removed (Migration 106), so every join is
     * 'joined-pending'. Owners' saved templates may still contain
     * {if_joined}...{/if_joined}: that condition stays registered and is always
     * false, so the block disappears instead of showing its raw tags.
     *
     * @var array<string, string>
     */
    private const RETIRED_ACTIONS = [
        'joined' => 'joined-pending',
    ];

    /**
     * Returns the hardcoded default template HTML for the given action,
     * or an empty string for an unknown action.
     */
    public static function defaultTemplate(string $action): string
    {
        $action = self::RETIRED_ACTIONS[$action] ?? $action;

        return self::DEFAULTS[$action] ?? '';
    }

    /**
     * The default listing Success Message: one part for each moment in
     * LISTING_ACTIONS, each holding that moment's built-in message, one part to
     * a line. Drawn for any of those moments, it gives exactly that moment's
     * built-in message, apart from the line breaks around it.
     */
    public static function defaultListingTemplate(): string
    {
        $parts = [];
        foreach (self::LISTING_ACTIONS as $action) {
            $condition = str_replace('-', '_', $action);
            $parts[]   = '{if_' . $condition . '}' . self::DEFAULTS[$action] . '{/if_' . $condition . '}';
        }

        return implode("\n", $parts);
    }

    /**
     * The default Collective Success Message: one part for each moment in
     * COLLECTIVE_ACTIONS, each holding that moment's built-in message, one part to a
     * line, like defaultListingTemplate().
     */
    public static function defaultCollectiveTemplate(): string
    {
        $parts = [];
        foreach (self::COLLECTIVE_ACTIONS as $action) {
            $condition = str_replace('-', '_', $action);
            $parts[]   = '{if_' . $condition . '}' . self::DEFAULTS[$action] . '{/if_' . $condition . '}';
        }

        return implode("\n", $parts);
    }

    /**
     * The rest of an HTML tag after its name, up to the ">" that really ends it: a quoted
     * attribute value may hold a ">" (or a "</style>"), so it's read quote by quote.
     * Used after "<script", "<style" or any tag name, here and in
     * CollectiveSuccessMessage::drawWithChanges().
     */
    public const TAG_REST = '(?:[^>"\']|"[^"]*"|\'[^\']*\')*>';

    /**
     * Whether drawn HTML shows a fan nothing at all. It reads the markup, not
     * the CSS, so it can't know what a style hides:
     *
     * - comments, and <script> and <style> elements with what's in them, show nothing
     *   (their opening tags read with TAG_REST);
     * - an <img> or inline <svg> tag shows something;
     * - otherwise what's left is the text, with entities decoded, and every
     *   Unicode space, separator, control and format character taken out (the
     *   no-break space that &nbsp; and &#160; become, zero-width spaces and
     *   joiners, the BOM). Anything left shows.
     *
     * Text that isn't valid UTF-8 counts as showing something, so an owner's
     * message is never swapped for the built-in one by mistake.
     */
    public static function showsNothing(string $html): bool
    {
        $markup = preg_replace(['/<!--.*?-->/s', '/<(script|style)\b' . self::TAG_REST . '.*?<\/\1\s*>/is'], '', $html);
        if ($markup === null) {
            return false;
        }
        if (preg_match('/<(?:img|svg)[\s\/>]/i', $markup) === 1) {
            return false;
        }

        $text = html_entity_decode(strip_tags($markup), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return preg_replace('/[\s\p{Z}\p{Cc}\p{Cf}]+/u', '', $text) === '';
    }

    /**
     * Renders success HTML for the given action.
     *
     * @param array<string, string> $context  plain-text token values — escaped by TemplateEngine
     * @param array<string, string> $html     markup Luster built and escaped itself; keys must end in _html
     * @param array{no_changes?: bool} $flags conditions only the caller knows (no_changes)
     * @throws \InvalidArgumentException for an $html key that doesn't end in _html
     */
    public static function render(
        string $template,
        string $action,
        array $context = [],
        array $html = [],
        array $flags = [],
    ): string {
        [$action, $escaped, $html, $conditions] = self::prepare($action, $context, $html, $flags);
        $builtIn = self::DEFAULTS[$action] ?? '<div class="fl-success"><p>Done.</p></div>';

        $draw = static fn(string $tpl): string => str_contains($tpl, '{')
            ? TemplateEngine::render($tpl, $escaped, $html, $conditions)
            : $tpl;

        if ($template === '') {
            return $draw($builtIn);
        }

        $drawn = TemplateEngine::render($template, $escaped, $html, $conditions);

        // Nothing for this moment (its part deleted, or a message that only
        // covers others): the built-in message, never an empty box.
        return self::showsNothing($drawn) ? $draw($builtIn) : $drawn;
    }

    /**
     * An owner's message drawn as render() draws it, but without the built-in fallback:
     * for a caller that has to look at the drawing before deciding (drawWithChanges()).
     *
     * @param array<string, string> $context
     * @param array<string, string> $html
     * @param array{no_changes?: bool} $flags
     */
    public static function drawOnly(string $template, string $action, array $context = [], array $html = [], array $flags = []): string
    {
        [, $escaped, $html, $conditions] = self::prepare($action, $context, $html, $flags);

        return TemplateEngine::render($template, $escaped, $html, $conditions);
    }

    /**
     * The values both of the above draw with.
     *
     * @param array<string, string> $context
     * @param array<string, string> $html
     * @param array{no_changes?: bool} $flags
     * @return array{0: string, 1: array<string, string>, 2: array<string, string>, 3: array<string, bool>}
     */
    private static function prepare(string $action, array $context, array $html, array $flags): array
    {
        foreach (array_keys($html) as $key) {
            if (!str_ends_with((string) $key, '_html')) {
                throw new \InvalidArgumentException("SuccessRenderer::render(): '{$key}' is markup, so its name must end in _html.");
            }
        }

        $action = self::RETIRED_ACTIONS[$action] ?? $action;

        // Build action-based conditions: 'joined-pending' → condition key 'joined_pending'
        $conditions = [];
        foreach (array_keys(self::DEFAULTS) as $knownAction) {
            $condKey               = str_replace('-', '_', $knownAction);
            $conditions[$condKey]  = ($action === $knownAction);
        }
        foreach (array_keys(self::RETIRED_ACTIONS) as $retiredAction) {
            $conditions[str_replace('-', '_', $retiredAction)] = false;
        }

        // Context-based conditions for affiliate-apply-sent
        $affEmail                    = (string) ($context['aff_email'] ?? '');
        $conditions['aff_email']     = ($affEmail !== '');
        $conditions['no_aff_email']  = ($affEmail === '');

        // Only the collective update knows whether it changed anything.
        $conditions['no_changes'] = (bool) ($flags['no_changes'] ?? false);

        // Token map — all known keys pre-populated as empty strings so unset
        // context keys produce empty output rather than an unreplaced {token}
        $escaped = array_merge([
            'action'        => $action,
            'fan_name'      => '',
            'listing_title' => '',
            'listing_url'   => '',
            'sender_name'   => '',
            'sender_email'  => '',
            'site_name'     => '',
            'owner_name'    => '',
            'owner_email'   => '',
            'aff_name'      => '',
            'aff_url'       => '',
            'aff_email'     => '',
        ], array_map('strval', $context));

        // {changes_html} draws nothing where no lists were given, never the token itself.
        return [$action, $escaped, array_merge(['changes_html' => ''], $html), $conditions];
    }
}
