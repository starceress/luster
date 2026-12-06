<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 The links between the KIM pages in the KIM form templates. Since Dec 2026 they're
 the KIM menu ({kim_nav}, Addons\Kim\KimNav) at the top of each form, which an owner
 can move or delete in the template; templates saved with the older link rows under
 the form keep them and still work. Pure strings and pure functions.
*/

declare(strict_types=1);

namespace Luster\Addons\Kim;

/**
 * Part of the built-in KIM form templates, and what Migration 112 added once to
 * templates that were already saved. This file is loaded by the migration runner
 * without the autoloader, so it can't depend on any other class.
 */
final class KimFormLinks
{
    public const TEMPLATE_KEYS = [
        'kim_signup_form_template',
        'kim_update_form_template',
        'kim_reset_form_template',
    ];

    /** The migration that moved the links into the templates. */
    public const MIGRATION = 112;

    /** Site setting: the id of the last History entry saved before that migration. */
    public const LAST_OLD_REVISION_SETTING = 'kim_links_last_old_revision';

    /** Pack field: true when the pack's KIM templates hold their own links. */
    public const PACK_MARKER = 'kim_links_in_templates';

    /** What a KIM template is given to link to the other KIM pages: the KIM menu. */
    public const NAV = '{kim_nav}';

    /** The tokens of the link rows templates had before the menu, which still work. */
    private const OLD_LINK_TOKENS = ['{kim_update_url}', '{kim_list_url}'];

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
     * A pack exported before the links moved into the templates has none in its KIM
     * templates, and nothing prints them for it any more. A pack with the marker is
     * left alone: if the links are missing from one of those, the owner removed them.
     *
     * @param array<string, mixed> $pack      The whole pack.
     * @param array<string, mixed> $templates Its templates.
     * @return array<string, mixed>
     */
    public static function addToOldPack(array $pack, array $templates): array
    {
        if (($pack[self::PACK_MARKER] ?? false) === true) {
            return $templates;
        }

        foreach (self::TEMPLATE_KEYS as $key) {
            if (is_string($templates[$key] ?? null)) {
                $templates[$key] = self::addTo($key, $templates[$key]);
            }
        }

        return $templates;
    }

    /**
     * What a History entry brings back. Only entries saved before the migration get
     * the links added: in a later entry, the links being gone was the owner's choice.
     */
    public static function forRevision(string $templateKey, ?string $value, int $revisionId, int $lastOldRevisionId): ?string
    {
        if ($value === null || $revisionId > $lastOldRevisionId || !in_array($templateKey, self::TEMPLATE_KEYS, true)) {
            return $value;
        }

        return self::addTo($templateKey, $value);
    }

    /**
     * Adds the KIM menu to the top of a saved template. A template with the menu, or
     * with the older link rows, already links to the other pages, and a blank one has
     * nothing to add it to.
     */
    public static function addTo(string $templateKey, string $template): string
    {
        if (!in_array($templateKey, self::TEMPLATE_KEYS, true)) {
            throw new \InvalidArgumentException('Not a KIM form template: ' . $templateKey);
        }
        if (trim($template) === '' || str_contains($template, self::NAV)) {
            return $template;
        }
        foreach (self::OLD_LINK_TOKENS as $token) {
            if (str_contains($template, $token)) {
                return $template;
            }
        }

        return self::NAV . "\n" . ltrim($template);
    }
}
