<?php

declare(strict_types=1);

namespace Luster\Tests\Unit\Support;

/**
 * The six KIM templates as v1.0.0-6 shipped them (SiteSettingsRepo::collectiveDefaults()
 * at that tag, Migration 112's rows included), and what Migration 123 makes of each
 * (KimFormLinks::withMenu()). An owner who saved Collective Templates without changing
 * them has exactly these saved. Always "\n" line breaks, however this file is checked out.
 */
final class KimTemplatesV6
{
    /** @return array<string, string> Each template by its setting. */
    public static function saved(): array
    {
        return array_map([self::class, 'lf'], [
            'kim_signup_form_template' => <<<'TPL'
                <p class="fl-form-intro">Want to be kept in mind if a listing becomes available for adoption? Sign up below.</p>
                <div class="fl-form-fields">
                {field_name}
                {field_url}
                {field_email}
                {field_fanlisting_id}
                {field_password}
                {field_password_confirm}
                {captcha_block}
                </div>

                <div class="fl-form-actions">
                {submit_button}
                {clear_button}
                </div>

                {if_kim_any_link}
                <p class="fl-kim-meta">
                Already signed up?
                {if_kim_update_url}<a href="{kim_update_url}">Update your entry</a>{/if_kim_update_url}
                {if_lost_password_url}{if_kim_update_url}&middot; {/if_kim_update_url}<a href="{lost_password_url}">Forgot password?</a>{/if_lost_password_url}
                {if_kim_list_url}{if_kim_link_before_list}&middot; {/if_kim_link_before_list}<a href="{kim_list_url}">View the KIM list</a>{/if_kim_list_url}
                </p>
                {/if_kim_any_link}
                TPL,
            'kim_update_form_template' => <<<'TPL'
                <p class="fl-form-intro">Enter the email and password you signed up with to update your Keep In Mind info.</p>
                <div class="fl-form-fields">
                {field_email}
                {field_password}
                </div>

                <div class="fl-form-actions">
                {submit_button}
                {clear_button}
                </div>

                {if_lost_password_url}<p class="fl-form-hint"><a href="{lost_password_url}">Forgot your password?</a></p>{/if_lost_password_url}

                {if_kim_list_url}<p class="fl-kim-meta"><a href="{kim_list_url}">View the KIM list</a></p>{/if_kim_list_url}
                TPL,
            'kim_reset_form_template' => <<<'TPL'
                <p class="fl-form-intro">Enter the email you signed up with and we'll send you a link to reset your Keep In Mind password.</p>
                <div class="fl-form-fields">
                {field_email}
                </div>
                <div class="fl-form-actions">
                {submit_button}
                {clear_button}
                </div>

                {if_kim_update_url}<p class="fl-kim-meta"><a href="{kim_update_url}">&larr; Back to Update</a></p>{/if_kim_update_url}
                TPL,
            'collective_kim_list_overview_template' => <<<'TPL'
                {if_no_listings}<p>No fanlistings with sign-ups yet.</p>{/if_no_listings}

                {if_has_listings}
                <ul>

                {each_kim_listing}
                <li><a href="{listing_kim_url}">{listing_subject}</a> &mdash; {listing_kim_count} Interested</li>
                {/each_kim_listing}

                </ul>
                {/if_has_listings}
                TPL,
            'collective_kim_list_subject_template' => <<<'TPL'
                <h3>KIM &mdash; {listing_subject}</h3>
                {if_kim_overview_url}<p><a href="{kim_overview_url}">&larr; Back to KIM List</a></p>{/if_kim_overview_url}

                {if_kim_signup_url}<p>Interested in adopting this fanlisting? <a href="{kim_signup_url}">Click here to sign-up</a></p>{/if_kim_signup_url}

                {if_no_kim_members}<p>No one has signed up yet.</p>{/if_no_kim_members}

                {if_has_kim_members}
                <ul>
                {each_kim_member}

                <li>
                {if_member_url}<a href="{member_url}" target="_blank">{member_name}</a>{/if_member_url}{if_no_member_url}<span class="fl-kim-member-name">{member_name}</span>{/if_no_member_url}
                </li>

                {/each_kim_member}
                </ul>
                {/if_has_kim_members}
                TPL,
            'collective_kim_list_grouped_template' => <<<'TPL'
                {if_no_kim_members}<p class="fl-empty">No one has signed up yet.</p>{/if_no_kim_members}

                {if_has_kim_members}
                {each_kim_listing}
                <div class="fl-kim-group">
                <h3 class="fl-kim-heading">{listing_subject_or_title}</h3>
                <ul class="fl-kim-member-list">
                {each_kim_member}
                <li class="fl-kim-member-item">{if_member_url}<a class="fl-kim-member-name" href="{member_url}" rel="noopener noreferrer" target="_blank">{member_name}</a>{/if_member_url}{if_no_member_url}<span class="fl-kim-member-name">{member_name}</span>{/if_no_member_url}</li>
                {/each_kim_member}
                </ul>
                {if_listing_kim_more}<p class="fl-kim-more"><a href="{listing_kim_more_url}">See all {listing_kim_count}</a></p>{/if_listing_kim_more}
                </div>
                {/each_kim_listing}
                {pagination}
                {/if_has_kim_members}
                TPL,
        ]);
    }

    /**
     * What Migration 123 makes of each: the menu on top, and the link lines it replaced
     * gone (the rows under the three forms, the Update form's "Forgot your password?",
     * the subject page's "Back to KIM List"), with the line breaks before them.
     *
     * @return array<string, string>
     */
    public static function withMenu(): array
    {
        $saved = self::saved();
        $cut   = static fn(string $key, string $from): string => substr($saved[$key], 0, (int) strpos($saved[$key], $from));

        return [
            'kim_signup_form_template'              => "{kim_nav}\n" . rtrim($cut('kim_signup_form_template', '{if_kim_any_link}')),
            'kim_update_form_template'              => "{kim_nav}\n" . rtrim($cut('kim_update_form_template', '{if_lost_password_url}')),
            'kim_reset_form_template'               => "{kim_nav}\n" . rtrim($cut('kim_reset_form_template', '{if_kim_update_url}')),
            'collective_kim_list_overview_template' => "{kim_nav}\n" . $saved['collective_kim_list_overview_template'],
            'collective_kim_list_subject_template'  => "{kim_nav}\n" . str_replace(
                "\n" . '{if_kim_overview_url}<p><a href="{kim_overview_url}">&larr; Back to KIM List</a></p>{/if_kim_overview_url}',
                '',
                $saved['collective_kim_list_subject_template'],
            ),
            'collective_kim_list_grouped_template'  => "{kim_nav}\n" . $saved['collective_kim_list_grouped_template'],
        ];
    }

    private static function lf(string $text): string
    {
        return str_replace("\r\n", "\n", $text);
    }
}
