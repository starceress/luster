<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 The links under the KIM sign-up, update and reset forms ("Already signed up?",
 "Back to Update" and so on). They live in each form's template, so an owner
 can reword, move, restyle or delete them. Pure strings and one pure function.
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

    public const SIGNUP = '{if_kim_any_link}' . "\n"
        . '<p class="fl-kim-meta">' . "\n"
        . 'Already signed up?' . "\n"
        . '{if_kim_update_url}<a href="{kim_update_url}">Update your entry</a>{/if_kim_update_url}' . "\n"
        . '{if_lost_password_url}{if_kim_update_url}&middot; {/if_kim_update_url}<a href="{lost_password_url}">Forgot password?</a>{/if_lost_password_url}' . "\n"
        . '{if_kim_list_url}{if_kim_link_before_list}&middot; {/if_kim_link_before_list}<a href="{kim_list_url}">View the KIM list</a>{/if_kim_list_url}' . "\n"
        . '</p>' . "\n"
        . '{/if_kim_any_link}';

    public const RESET = '{if_kim_update_url}<p class="fl-kim-meta"><a href="{kim_update_url}">&larr; Back to Update</a></p>{/if_kim_update_url}';

    /** The Update form's built-in template already has its own "Forgot your password?" link. */
    public const UPDATE = '{if_kim_list_url}<p class="fl-kim-meta"><a href="{kim_list_url}">View the KIM list</a></p>{/if_kim_list_url}';

    private const UPDATE_WITH_FORGOT_LINK = '{if_kim_any_link}' . "\n"
        . '<p class="fl-kim-meta">' . "\n"
        . '{if_lost_password_url}<a href="{lost_password_url}">Forgot password?</a>{/if_lost_password_url}' . "\n"
        . '{if_kim_list_url}{if_lost_password_url}&middot; {/if_lost_password_url}<a href="{kim_list_url}">View the KIM list</a>{/if_kim_list_url}' . "\n"
        . '</p>' . "\n"
        . '{/if_kim_any_link}';

    /**
     * What decides which links show on the sign-up form. Pass '' for a page there's no link to.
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
     * What decides which links show on the update form's sign-in step.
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
     * Adds the links to a saved template. A template with any of the link tokens
     * already has them, and a blank one has nothing to add them to.
     */
    public static function addTo(string $templateKey, string $template): string
    {
        if (trim($template) === '' || str_contains($template, '{kim_update_url}') || str_contains($template, '{kim_list_url}')) {
            return $template;
        }

        $links = match ($templateKey) {
            'kim_signup_form_template' => self::SIGNUP,
            'kim_reset_form_template'  => self::RESET,
            'kim_update_form_template' => str_contains($template, '{lost_password_url}') ? self::UPDATE : self::UPDATE_WITH_FORGOT_LINK,
            default                    => throw new \InvalidArgumentException('Not a KIM form template: ' . $templateKey),
        };

        return rtrim($template) . "\n\n" . $links;
    }
}
