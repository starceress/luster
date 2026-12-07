<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 The links between the KIM pages in the KIM templates. Since Dec 2026 they're the
 KIM menu ({kim_nav}, Addons\Kim\KimNav) at the top of each, which an owner can move
 or delete in the template. Saved templates get it once (Migration 123), with the
 link lines Luster used to write taken out; a link row an owner changed stays and
 still works. Pure strings and pure functions.
*/

declare(strict_types=1);

namespace Luster\Addons\Kim;

/**
 * Part of the built-in KIM templates, and what Migrations 112 and 123 change once in
 * templates that were already saved. This file is loaded by the migration runner
 * without the autoloader, so it can't depend on any other class.
 */
final class KimFormLinks
{
    /** The three KIM forms, the templates Migration 112 gave their links. */
    public const TEMPLATE_KEYS = [
        'kim_signup_form_template',
        'kim_update_form_template',
        'kim_reset_form_template',
    ];

    /** Every KIM template, the ones Migration 123 gives the menu. */
    public const MENU_TEMPLATE_KEYS = [
        'kim_signup_form_template',
        'kim_update_form_template',
        'kim_reset_form_template',
        'collective_kim_list_overview_template',
        'collective_kim_list_subject_template',
        'collective_kim_list_grouped_template',
    ];

    /** The migration that moved the links into the form templates. */
    public const MIGRATION = 112;

    /** Site setting: the id of the last History entry saved before Migration 112. */
    public const LAST_OLD_REVISION_SETTING = 'kim_links_last_old_revision';

    /** Pack field: true when the pack's KIM templates hold their own links (Migration 112 had run). */
    public const PACK_MARKER = 'kim_links_in_templates';

    /** The migration that gave saved KIM templates the menu. */
    public const MENU_MIGRATION = 123;

    /** Site setting: the id of the last History entry saved before Migration 123. */
    public const MENU_LAST_OLD_REVISION_SETTING = 'kim_nav_last_old_revision';

    /** Pack field: true when the pack's KIM templates have had the menu added (Migration 123 had run). */
    public const MENU_PACK_MARKER = 'kim_nav_in_templates';

    /** What a KIM template is given to link to the other KIM pages: the KIM menu. */
    public const NAV = '{kim_nav}';

    /**
     * The link lines the menu replaced, exactly as Luster wrote them into saved
     * templates: the built-in "Forgot your password?" under the Update form and "Back
     * to KIM List" on one listing's sign-ups (the same in every release), and the rows
     * Migration 112 added under the forms (v1.0.0-6). Each goes with the blank line or
     * line break before it.
     */
    private const REPLACED_LINES = [
        'kim_signup_form_template' => [
            '{if_kim_any_link}' . "\n"
            . '<p class="fl-kim-meta">' . "\n"
            . 'Already signed up?' . "\n"
            . '{if_kim_update_url}<a href="{kim_update_url}">Update your entry</a>{/if_kim_update_url}' . "\n"
            . '{if_lost_password_url}{if_kim_update_url}&middot; {/if_kim_update_url}<a href="{lost_password_url}">Forgot password?</a>{/if_lost_password_url}' . "\n"
            . '{if_kim_list_url}{if_kim_link_before_list}&middot; {/if_kim_link_before_list}<a href="{kim_list_url}">View the KIM list</a>{/if_kim_list_url}' . "\n"
            . '</p>' . "\n"
            . '{/if_kim_any_link}',
        ],
        'kim_update_form_template' => [
            '{if_kim_list_url}<p class="fl-kim-meta"><a href="{kim_list_url}">View the KIM list</a></p>{/if_kim_list_url}',
            '{if_kim_any_link}' . "\n"
            . '<p class="fl-kim-meta">' . "\n"
            . '{if_lost_password_url}<a href="{lost_password_url}">Forgot password?</a>{/if_lost_password_url}' . "\n"
            . '{if_kim_list_url}{if_lost_password_url}&middot; {/if_lost_password_url}<a href="{kim_list_url}">View the KIM list</a>{/if_kim_list_url}' . "\n"
            . '</p>' . "\n"
            . '{/if_kim_any_link}',
            '{if_lost_password_url}<p class="fl-form-hint"><a href="{lost_password_url}">Forgot your password?</a></p>{/if_lost_password_url}',
        ],
        'kim_reset_form_template' => [
            '{if_kim_update_url}<p class="fl-kim-meta"><a href="{kim_update_url}">&larr; Back to Update</a></p>{/if_kim_update_url}',
        ],
        'collective_kim_list_subject_template' => [
            '{if_kim_overview_url}<p><a href="{kim_overview_url}">&larr; Back to KIM List</a></p>{/if_kim_overview_url}',
        ],
    ];

    /**
     * What decides which links show on the sign-up form, for a template saved with the
     * older link rows. Pass '' for a page there's no link to.
     *
     * @return array<string, bool>
     */
    public static function signUpConditions(string $updateUrl, string $resetUrl, string $listUrl): array
    {
        return [
            'kim_any_link'         => $updateUrl !== '' || $resetUrl !== '' || $listUrl !== '',
            'kim_link_before_list' => $updateUrl !== '' || $resetUrl !== '',
            'kim_update_url'       => $updateUrl !== '',
            'lost_password_url'    => $resetUrl !== '',
            'kim_list_url'         => $listUrl !== '',
        ];
    }

    /**
     * What decides which links show on the update form's sign-in step, for a template
     * saved with the older link rows.
     *
     * @return array<string, bool>
     */
    public static function updateConditions(string $resetUrl, string $listUrl): array
    {
        return [
            'kim_any_link'      => $resetUrl !== '' || $listUrl !== '',
            'lost_password_url' => $resetUrl !== '',
            'kim_list_url'      => $listUrl !== '',
        ];
    }

    /**
     * A pack exported before Migration 123 had run has KIM templates without the menu,
     * the way saved ones were: they get what the migration gave those. A pack with the
     * marker is left alone: if the menu is missing from one of those, the owner removed it.
     *
     * @param array<string, mixed> $pack      The whole pack.
     * @param array<string, mixed> $templates Its templates.
     * @return array<string, mixed>
     */
    public static function addToOldPack(array $pack, array $templates): array
    {
        if (($pack[self::MENU_PACK_MARKER] ?? false) === true) {
            return $templates;
        }

        foreach (self::MENU_TEMPLATE_KEYS as $key) {
            if (is_string($templates[$key] ?? null)) {
                $templates[$key] = self::withMenu($key, $templates[$key]);
            }
        }

        return $templates;
    }

    /**
     * What a History entry brings back. Only entries saved before the migration that
     * gave that template the menu get it added: in a later entry, the menu being gone
     * was the owner's choice. $lastOldRevisionId is the last entry before it.
     */
    public static function forRevision(string $templateKey, ?string $value, int $revisionId, int $lastOldRevisionId): ?string
    {
        if ($value === null || $revisionId > $lastOldRevisionId || !in_array($templateKey, self::MENU_TEMPLATE_KEYS, true)) {
            return $value;
        }

        return self::withMenu($templateKey, $value);
    }

    /**
     * A saved KIM template brought up to the menu: the link lines the menu replaced
     * (REPLACED_LINES, exactly as Luster wrote them) come out, and {kim_nav} goes on top.
     * Everything else stays as the owner had it, and so do its line endings. A template
     * that already has the menu, wherever the owner put it, and a blank one are left
     * alone, so running it twice changes nothing.
     */
    public static function withMenu(string $templateKey, string $template): string
    {
        if (!in_array($templateKey, self::MENU_TEMPLATE_KEYS, true)) {
            throw new \InvalidArgumentException('Not a KIM template: ' . $templateKey);
        }
        if (trim($template) === '' || str_contains($template, self::NAV)) {
            return $template;
        }

        $crlf = str_contains($template, "\r\n");
        $text = str_replace("\r\n", "\n", $template);
        foreach (self::REPLACED_LINES[$templateKey] ?? [] as $line) {
            $text = str_replace(["\n\n" . $line, "\n" . $line, $line], '', $text);
        }
        $text = self::NAV . "\n" . ltrim($text);

        return $crlf ? str_replace("\n", "\r\n", $text) : $text;
    }
}
