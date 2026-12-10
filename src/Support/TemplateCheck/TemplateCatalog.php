<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 What the Template Checker knows about every template: one profile each, written
 from the code that draws it.
*/

declare(strict_types=1);

namespace Luster\Support\TemplateCheck;

use Luster\Core\FieldRenderer;
use Luster\Core\FieldWrapper;
use Luster\Models\AdditionalField;
use Luster\Support\FormFieldBuilder;

/**
 * Every template the checker knows, by its setting name.
 *
 * Page and form templates. What depends on where a template is checked (a listing's own
 * fields, its Join form's Country) is added by inContext(); the email templates are
 * EmailCheck's.
 *
 * Each entry is written from the renderer that fills it (the file named above it),
 * not from the docs or the editors' token lists, and the placement test in
 * TemplatePlacementTest draws every token in and out of every loop, in every mode,
 * through that renderer and compares. When a renderer changes what it fills, change
 * its entry here and raise VERSION. Raise it too when the checker's messages change:
 * Check All Templates keeps what it found (AllTemplatesReport), and only checks again,
 * in the new words, what an older VERSION saved.
 */
final class TemplateCatalog
{
    public const VERSION = 2;

    /** Fans' email addresses are only for the owner (Star's rule), so the token is always blank. */
    private const FAN_EMAIL_TIP = '{fan_email} is always blank on public pages: fans\' email addresses are only for you.';

    // ---------------------------------------------------------------------
    // Rows of the Owned family (ListingRowRenderer::render())
    // ---------------------------------------------------------------------

    private const OWNED_ROW_VALUES = [
        'listing_title', 'listing_url', 'listing_subject', 'listing_subject_or_title', 'listing_status',
        'listing_email', 'listing_type', 'listing_category', 'listing_image_url', 'date_opened', 'date_updated',
        'member_count', 'member_pending_count', 'pending_count', 'country_count', 'approved_by', 'network_name',
        'tfl_url', 'tafl_url', 'approval_url', 'listing_description', 'adopted_to_name', 'adopted_to_url',
        'archive_note', 'archived_at',
    ];

    private const OWNED_ROW_CONDITIONS = [
        'listing_image', 'no_listing_image', 'listing_url', 'no_listing_url', 'countries', 'pending',
        'listing_category', 'date_opened', 'status_current', 'status_upcoming', 'status_pending', 'status_closed',
        'status_adopted_out', 'tfl', 'tafl', 'approved_by', 'date_updated', 'description', 'archived_at',
        'archived_at_unknown',
    ];

    private const OWNED_SECTIONS = ['current', 'upcoming', 'pending', 'closed', 'adopted_out', 'past'];

    // ---------------------------------------------------------------------
    // The KIM list's shell (KimNav::fill(), before anything else)
    // ---------------------------------------------------------------------

    /** Each KIM page's address, old names too, in KimNav::fill()'s order: also each one's condition. */
    private const KIM_PAGE_TOKENS = [
        'kim_list_url', 'kim_join_url', 'kim_update_url', 'kim_reset_url', 'kim_overview_url', 'kim_signup_url', 'lost_password_url',
    ];

    /** @return list<string> every template key the catalog has */
    public static function keys(): array
    {
        return array_keys(self::builders());
    }

    /** The profile for a template key, or null for one the catalog doesn't have. */
    public static function profile(string $key): ?TemplateProfile
    {
        $build = self::builders()[$key] ?? null;
        return $build === null ? null : $build();
    }

    /**
     * A profile as it is where it's checked (CheckContext): on a listing's Templates tab,
     * Members fills that listing's own fields and Join needs its Country (when it asks)
     * and its required fields. On Global Templates, used by listings with different
     * fields, Members takes the tokens of any field some listing has, with a Tip, and
     * Join gets Tips for what some listings need. Anything else is the profile as it is.
     *
     * @param string $text the template being checked, for the field tokens it uses
     */
    public static function inContext(TemplateProfile $profile, CheckContext $context, string $text): TemplateProfile
    {
        $members = in_array($profile->key, ['members_template', 'listing_default_members_template'], true);
        $join    = in_array($profile->key, ['join_form_template', 'listing_default_join_form_template'], true);
        if ($context->scope === CheckContext::LISTING && $context->fields !== null) {
            return match (true) {
                $members => self::membersWith($profile, $context->fields, false, $text),
                $join    => self::joinWith($profile, $context->fields, $context->countryOn === true),
                default  => $profile,
            };
        }
        if ($context->scope === CheckContext::GLOBAL) {
            return match (true) {
                $members => self::membersWith($profile, $context->anyFields, true, $text),
                $join    => self::joinForAnyListing($profile, $context->anyFields),
                default  => $profile,
            };
        }
        return $profile;
    }

    /**
     * Members with these fields (MembersTemplateRenderer::render()): each one's answer is
     * {fan_<key>} (AdditionalField::tokenKey()), and its blocks are {if_fan_<name>} and
     * {if_no_fan_<name>}, plus {if_fan_field:<name>} for a field that shares a member's
     * own name. A field called url or country never sees {if_fan_<name>}: the member's
     * own are settled first. One called name or added has both, settled from the same
     * answer, so they're one decision (TemplateProfile::$derived). Each is removed with
     * Members' own regex, like the rest. A field called email fills {fan_email}, so that
     * token is no longer always blank.
     *
     * $some (Global Templates): the fields are every listing's, so each token gets a Tip
     * that it only works on listings with that field, and only the blocks $text uses
     * are taken (each is one more way the template can come out).
     *
     * @param list<AdditionalField> $fields
     */
    private static function membersWith(TemplateProfile $profile, array $fields, bool $some, string $text): TemplateProfile
    {
        $loop       = $profile->loops['member'];
        $values     = $loop->values;
        $conditions = $loop->conditions;
        $opposites  = $profile->opposites();
        $loose      = $profile->looseConditions;
        $tips       = $profile->tokenTips;
        $derived    = $profile->derived;
        foreach ($fields as $field) {
            $keys = [$field->name];
            if ($field->sharesABuiltInToken()) {
                $keys[] = AdditionalField::tokenKey($field->name);
            }
            $value  = 'fan_' . AdditionalField::tokenKey($field->name);
            $used   = static fn(string $token): bool => !$some || str_contains($text, $token);
            $tipFor = static fn(string $token): string => sprintf(
                '%s only works on listings that have a field called %s.',
                $token,
                $field->name,
            );
            // Every field's answer, used or not, so a typo is told the closest one.
            if (!in_array($value, $values, true)) {
                $values[] = $value;
                if ($some) {
                    $tips['{' . $value . '}'] = $tipFor('{' . $value . '}');
                }
            }
            if ($value === 'fan_email') {
                // A field of that name fills it with what the fan typed in (only on the
                // listings that have one, on Global Templates).
                $some
                    ? $tips['{fan_email}'] = self::FAN_EMAIL_TIP . ' On listings with a field called email, it shows that field instead.'
                    : $tips = array_diff_key($tips, ['{fan_email}' => true]);
            }
            $added = [];
            foreach ($keys as $key) {
                [$on, $off] = ['fan_' . $key, 'no_fan_' . $key];
                if (in_array($on, $conditions, true) || (!$used('{if_' . $on . '}') && !$used('{if_' . $off . '}'))) {
                    continue;
                }
                array_push($conditions, $on, $off);
                array_push($loose, $on, $off);
                $opposites[] = [$on, $off];
                $added[]     = $on;
                if ($some) {
                    $tips['{if_' . $on . '}']  = $tipFor('{if_' . $on . '}');
                    $tips['{if_' . $off . '}'] = $tipFor('{if_' . $off . '}');
                }
            }
            if (count($added) === 2) {
                $derived[$added[1]] = [$added[0]];
            }
        }

        $loops = [];
        foreach ($profile->loops as $each) {
            $loops[] = $each->name === 'member'
                ? new LoopProfile($each->name, $values, $conditions, $each->parent, $each->once, $each->listed)
                : $each;
        }
        return $profile->with(loops: $loops, opposites: $opposites, tokenTips: $tips, looseConditions: $loose, derived: $derived);
    }

    /**
     * Join on one listing's Templates tab (JoinController::submit()): Country when the
     * listing's form asks for one, and each required field (FieldAnswers::fromPost()),
     * which {additional_fields} draws with the rest. The form reads field_ and each
     * field's name, and no other field_ box. {additional_fields} and its _input draw the
     * fields' boxes the way public/embed/join.php does, so a hand-written box of the
     * same name is a second one.
     *
     * @param list<AdditionalField> $fields
     */
    private static function joinWith(TemplateProfile $profile, array $fields, bool $countryOn): TemplateProfile
    {
        $needs = $profile->needs;
        if ($countryOn) {
            $needs[] = self::boxNeed('country', '{field_country}', 'country', 'their country');
        }
        $names = [];
        foreach ($fields as $field) {
            $names[] = 'field_' . $field->name;
            if ($field->required) {
                $needs[] = new Need(
                    'field:' . $field->name,
                    ['{additional_fields}', '{additional_fields_input}'],
                    sprintf(
                        'Add {additional_fields}. Without it, Luster turns down every form fans send: it needs their answer to %s, a required field.',
                        $field->displayName(),
                    ),
                    orHtml: $field->controlKind() === 'checkboxes'
                        ? FormProfile::boxOrListHtml('field_' . $field->name)
                        : FormProfile::boxHtml('field_' . $field->name),
                );
            }
        }
        $form = $profile->form;
        if ($form === null) {
            return $profile->with(needs: $needs);
        }
        // Without their ids: only the names count here, and the page's ids stay unclaimed (FormIds).
        $builder = new FormFieldBuilder(new FieldRenderer(), new FieldWrapper());
        $drawn   = $builder->build(array_map(
            static fn(array $descriptor): array => ['id' => ''] + $descriptor,
            $builder->descriptorsFromAdditionalFields($fields, []),
        ), '');
        $html    = implode("
", array_map(static fn(AdditionalField $field): string => $drawn['field_' . $field->name] ?? '', $fields));
        return $profile->with(
            needs: $needs,
            form: new FormProfile($form->boxes, [], array_values(array_unique($names)), [
                '{additional_fields}'       => $html,
                '{additional_fields_input}' => $html,
            ]),
        );
    }

    /**
     * Join on Global Templates: some listings' forms ask for a country, or have required
     * fields of their own, and turn down a form without them. Tips, since it depends on
     * the listing: one for each required field's name, met by {additional_fields} or a
     * hand-written box of that name (a list too, when every listing's field of that name
     * is a checkbox list). Which boxes {additional_fields} draws depends on the listing
     * too, so two of one name are found on each listing's own Templates tab, where an
     * empty box is checked as the Global template.
     *
     * @param list<AdditionalField> $anyFields every field any listing has
     */
    private static function joinForAnyListing(TemplateProfile $profile, array $anyFields): TemplateProfile
    {
        $needs   = $profile->needs;
        $needs[] = new Need(
            'country',
            ['{field_country}', '{field_country_input}'],
            'Add {field_country}. Without it, listings whose Join form asks for a country turn down every form fans send.',
            Finding::TIP,
            orHtml: FormProfile::boxHtml('country'),
        );
        // A list only meets the need when every listing's field of that name takes one,
        // required or not: a text field turns a list down even when it's optional.
        $required = [];
        $lists    = [];
        foreach ($anyFields as $field) {
            if ($field->required) {
                $required[$field->name] = true;
            }
            $lists[$field->name] = ($lists[$field->name] ?? true) && $field->controlKind() === 'checkboxes';
        }
        foreach (array_keys($required) as $name) {
            $name    = (string) $name;
            $list    = $lists[$name];
            $needs[] = new Need(
                'field:' . $name,
                ['{additional_fields}', '{additional_fields_input}'],
                sprintf(
                    'Add {additional_fields}. Without it, listings with a required field called %s turn down every form fans send.',
                    $name,
                ),
                Finding::TIP,
                orHtml: $list ? FormProfile::boxOrListHtml('field_' . $name) : FormProfile::boxHtml('field_' . $name),
            );
        }
        return $profile->with(needs: $needs);
    }

    /** @return array<string, \Closure(): TemplateProfile> */
    private static function builders(): array
    {
        return [
            'members_template'                       => static fn(): TemplateProfile => self::members('members_template', 'Members List'),
            'listing_default_members_template'       => static fn(): TemplateProfile => self::members('listing_default_members_template', 'Members List'),
            'stats_template'                         => static fn(): TemplateProfile => self::stats('stats_template', 'Statistics'),
            'listing_default_stats_template'         => static fn(): TemplateProfile => self::stats('listing_default_stats_template', 'Statistics'),
            'affiliates_section_template'            => static fn(): TemplateProfile => self::affiliates('affiliates_section_template'),
            'listing_default_affiliates_section_template' => static fn(): TemplateProfile => self::affiliates('listing_default_affiliates_section_template'),
            'collective_affiliates_section_template' => static fn(): TemplateProfile => self::affiliates('collective_affiliates_section_template'),
            'codes_template'                         => static fn(): TemplateProfile => self::codes('codes_template'),
            'listing_default_codes_template'         => static fn(): TemplateProfile => self::codes('listing_default_codes_template'),
            'collective_codes_template'              => static fn(): TemplateProfile => self::codes('collective_codes_template'),
            'newsfeed_template'                      => static fn(): TemplateProfile => self::newsfeed('newsfeed_template', true),
            'listing_default_newsfeed_template'      => static fn(): TemplateProfile => self::newsfeed('listing_default_newsfeed_template', true),
            'collective_newsfeed_template'           => static fn(): TemplateProfile => self::newsfeed('collective_newsfeed_template', false),
            'wishlist_template'                      => static fn(): TemplateProfile => self::wishlist(),
            'owned_template'                         => static fn(): TemplateProfile => self::owned('owned_template', 'Owned Listings'),
            'past_owned_template'                    => static fn(): TemplateProfile => self::owned('past_owned_template', 'Past Listings'),
            'latest_listing_template'                => static fn(): TemplateProfile => self::owned('latest_listing_template', 'Latest Owned'),
            'random_listing_template'                => static fn(): TemplateProfile => self::owned('random_listing_template', 'Random Owned'),
            'joined_template'                        => static fn(): TemplateProfile => self::joined('joined_template', 'Joined Listings'),
            'latest_joined_listing_template'         => static fn(): TemplateProfile => self::joined('latest_joined_listing_template', 'Latest Joined'),
            'random_joined_listing_template'         => static fn(): TemplateProfile => self::joined('random_joined_listing_template', 'Random Joined'),
            'collective_stats_template'              => static fn(): TemplateProfile => self::collectiveStats(),
            'success_template'                       => static fn(): TemplateProfile => self::success('success_template', false),
            'listing_default_success_template'       => static fn(): TemplateProfile => self::success('listing_default_success_template', false),
            'collective_success_template'            => static fn(): TemplateProfile => self::success('collective_success_template', true),
            'collective_kim_list_overview_template'  => static fn(): TemplateProfile => self::kimOverview(),
            'collective_kim_list_subject_template'   => static fn(): TemplateProfile => self::kimSubject(),
            'collective_kim_list_grouped_template'   => static fn(): TemplateProfile => self::kimGrouped(),
            // Join Rules live in RulesRepo, not in settings: they're checked as type 'rules'.
            'rules_body'                             => static fn(): TemplateProfile => self::rules(),

            // Forms
            'join_form_template'                     => static fn(): TemplateProfile => self::joinForm('join_form_template'),
            'listing_default_join_form_template'     => static fn(): TemplateProfile => self::joinForm('listing_default_join_form_template'),
            'update_form_template'                   => static fn(): TemplateProfile => self::updateForm('update_form_template'),
            'listing_default_update_form_template'   => static fn(): TemplateProfile => self::updateForm('listing_default_update_form_template'),
            'reset_form_template'                    => static fn(): TemplateProfile => self::resetForm('reset_form_template'),
            'listing_default_reset_form_template'    => static fn(): TemplateProfile => self::resetForm('listing_default_reset_form_template'),
            'contact_form_template'                  => static fn(): TemplateProfile => self::contactForm('contact_form_template', false),
            'listing_default_contact_form_template'  => static fn(): TemplateProfile => self::contactForm('listing_default_contact_form_template', false),
            'collective_contact_form_template'       => static fn(): TemplateProfile => self::contactForm('collective_contact_form_template', true),
            'codes_submit_form_template'             => static fn(): TemplateProfile => self::codesSubmitForm('codes_submit_form_template', false),
            'listing_default_codes_submit_form_template' => static fn(): TemplateProfile => self::codesSubmitForm('listing_default_codes_submit_form_template', false),
            'collective_codes_submit_form_template'  => static fn(): TemplateProfile => self::codesSubmitForm('collective_codes_submit_form_template', true),
            'affiliate_apply_form_template'          => static fn(): TemplateProfile => self::affiliateApplyForm('affiliate_apply_form_template', false),
            'listing_default_affiliate_apply_form_template' => static fn(): TemplateProfile => self::affiliateApplyForm('listing_default_affiliate_apply_form_template', false),
            'collective_affiliate_apply_form_template' => static fn(): TemplateProfile => self::affiliateApplyForm('collective_affiliate_apply_form_template', true),
            'collective_adoption_form_template'      => static fn(): TemplateProfile => self::adoptionForm(),
            'kim_signup_form_template'               => static fn(): TemplateProfile => self::kimSignupForm(),
            'kim_update_form_template'               => static fn(): TemplateProfile => self::kimUpdateForm(),
            'kim_reset_form_template'                => static fn(): TemplateProfile => self::kimResetForm(),
            'collective_update_form_template'        => static fn(): TemplateProfile => self::collectiveUpdateForm(),
        ];
    }

    // ---------------------------------------------------------------------
    // Entries
    // ---------------------------------------------------------------------

    /**
     * MembersTemplateRenderer::render(): the search, date-sort and country-sort blocks
     * are settled on the whole template first; then a whole
     * {each_member}...{/each_member} (preg_match) picks the loop style, whose first
     * block only is filled, and the page tokens after it. Without one, the whole
     * template is one member's row. Every condition is removed with Members' own regex
     * and str_replace, so a stray tag goes in one state and stays in the other.
     *
     * The country view is renderWithBody() (the view): only a template with a whole
     * {each_member}...{/each_member} as written is used; the search blocks are settled,
     * date sort is off, the country list takes the first whole block, and only then
     * are the country-sort blocks settled, so a list inside {if_no_country_sort} goes
     * with it. Then {if_members}, always on: the page only draws this view when a
     * member gave a country (public/embed/members.php).
     */
    private static function members(string $key, string $label): TemplateProfile
    {
        $loose = [
            'members', 'no_members', 'show_search', 'no_show_search', 'sort_date', 'no_sort_date',
            'country_sort', 'no_country_sort', 'fan_url', 'no_fan_url', 'fan_country', 'no_fan_country',
            'fan_additional_fields', 'no_fan_additional_fields',
        ];
        return new TemplateProfile(
            $key,
            $label,
            values: ['join_url', 'member_count', 'stats_line', 'sort_link_date', 'sort_link_name', 'sort_link_country', 'additional_field_headers'],
            conditions: ['members', 'no_members'],
            loops: [new LoopProfile(
                'member',
                ['fan_name', 'fan_url', 'fan_email', 'fan_country', 'fan_added', 'fan_additional_fields', 'fan_additional_field_cells'],
                ['fan_url', 'no_fan_url', 'fan_country', 'no_fan_country', 'fan_additional_fields', 'no_fan_additional_fields'],
                once: true,
                listed: ['members'],
            )],
            modes: [
                new TemplateMode('loop', ['member'], ['member'], triggerKind: TemplateMode::PAIR),
                new TemplateMode(
                    'legacy',
                    [],
                    [],
                    false,
                    'when the template has an {each_member}...{/each_member} loop',
                    'member',
                    'Without {each_member}...{/each_member}, the whole template repeats once for each member (the old Enthusiast style). That works, but nothing around the list can show, such as a heading, the member count or sort links.',
                ),
            ],
            opposites: [
                ['members', 'no_members'], ['show_search', 'no_show_search'], ['sort_date', 'no_sort_date'],
                ['country_sort', 'no_country_sort'], ['fan_url', 'no_fan_url'], ['fan_country', 'no_fan_country'],
                ['fan_additional_fields', 'no_fan_additional_fields'],
            ],
            tokenTips: ['{fan_email}' => self::FAN_EMAIL_TIP],
            looseConditions: $loose,
            earlyConditions: ['show_search', 'no_show_search', 'sort_date', 'no_sort_date', 'country_sort', 'no_country_sort'],
            view: new TemplateView('country_sort', 'member', ['sort_date'], ['members']),
        );
    }

    /**
     * public/embed/stats.php: each condition is removed by name (like the engine), then
     * every value in one strtr(). PreviousOwnersRenderer fills its own loop and tokens,
     * {if_previous_owners} (on with any owner) before the loop.
     */
    private static function stats(string $key, string $label): TemplateProfile
    {
        return new TemplateProfile(
            $key,
            $label,
            values: [
                'stat_opened', 'stat_updated', 'stat_approved', 'stat_pending', 'stat_total', 'stat_countries',
                'stat_affiliates', 'stat_newmembers', 'stat_growth', 'stat_growth_rate', 'listing_title',
                'listing_subject', 'listing_subject_or_title', 'listing_url', 'listing_description', 'approved_by',
                'approved_by_link', 'network_name', 'tfl_url', 'tafl_url', 'approval_url', 'site_name', 'site_url',
                'owner_name', 'previous_owners', 'previous_owners_count',
            ],
            conditions: [
                'listing_description', 'stat_updated', 'stat_opened', 'stat_newmembers', 'stat_affiliates',
                'site_name', 'approved_by', 'tfl', 'tafl', 'stat_pending', 'previous_owners',
            ],
            loops: [new LoopProfile('previous_owner', ['previous_owner_name', 'previous_owner_url'], ['previous_owner_url'], listed: ['previous_owners'])],
        );
    }

    /**
     * public/embed/affiliates.php: the first {each_affiliate} block only (preg_replace
     * with a limit of 1), rows by AffiliateRowRenderer; then {if_affiliates} /
     * {if_no_affiliates} with its own regex and str_replace; then the page values.
     * {pagination} isn't a token: the page adds its links after the template.
     */
    private static function affiliates(string $key): TemplateProfile
    {
        return new TemplateProfile(
            $key,
            'Affiliates',
            values: ['affiliate_apply_toggle', 'affiliate_apply_form', 'site_name', 'affiliates_count', 'affiliate_apply_url'],
            conditions: ['affiliates', 'no_affiliates'],
            loops: [new LoopProfile('affiliate', ['aff_name', 'aff_url', 'aff_image_url', 'aff_image'], ['aff_image', 'no_aff_image'], once: true, listed: ['affiliates'])],
            opposites: [['affiliates', 'no_affiliates'], ['aff_image', 'no_aff_image']],
            needs: [new Need('list', ['{each_affiliate}'], 'Add {each_affiliate}...{/each_affiliate}. Without it, no affiliates are listed.')],
            looseConditions: ['affiliates', 'no_affiliates'],
        );
    }

    /**
     * public/embed/codes.php and CodesTemplateRenderer: {codes_submit_toggle} and
     * {codes_submit_form} are swapped out of the raw template first; the page values
     * next (on the collective page {listing_title} is the site's name); then
     * {if_codes} / {if_no_codes}, before the loop style is picked; then
     * {each_size_group} with {each_code} inside it, or {each_code} alone. A template
     * with neither opening tag as written (str_contains(), before any of that) isn't
     * used at all; one whose loops don't show lists nothing. {if_codes} is on exactly
     * when there are codes to list.
     */
    private static function codes(string $key): TemplateProfile
    {
        $codeValues     = ['code_url', 'code_width', 'code_height', 'code_size', 'code_name', 'code_donor_name', 'code_donor_url'];
        $codeConditions = ['size', 'size_changed', 'donor', 'no_donor', 'donor_url', 'no_donor_url', 'code_name'];
        return new TemplateProfile(
            $key,
            'Codes',
            values: ['site_name', 'listing_title', 'listing_url', 'listing_subject_or_title'],
            loops: [
                new LoopProfile('size_group', ['group_size', 'group_code_count']),
                // Inside {each_size_group} when the template has one (TemplateChecker only
                // holds a loop to its parent in a mode that fills the parent).
                new LoopProfile('code', $codeValues, $codeConditions, parent: 'size_group'),
            ],
            modes: [
                new TemplateMode('grouped', ['size_group'], ['size_group', 'code']),
                new TemplateMode('flat', [], ['code']),
            ],
            opposites: [['codes', 'no_codes'], ['donor', 'no_donor'], ['donor_url', 'no_donor_url']],
            needs: [
                new Need(
                    'used',
                    ['{each_size_group}', '{each_code}'],
                    'Add {each_code} or {each_size_group}. Without one, Luster doesn\'t use this template: your page shows the built-in codes list instead.',
                    asWritten: true,
                ),
                // Used, but with no loop where it shows (in a comment, say): nothing is listed.
                new Need('list', ['{each_size_group}', '{each_code}'], 'Add {each_code} or {each_size_group}. Without one, no codes are listed.'),
            ],
            tokenTips: ['{if_size_changed}' => '{if_size_changed} only shows in a template without {each_size_group}: codes in size groups are already split by size.'],
            earlyValues: ['codes_submit_toggle', 'codes_submit_form'],
            earlyConditions: ['codes', 'no_codes'],
            rowsWhen: 'codes',
        );
    }

    /**
     * public/embed/newsfeed.php (a listing's) and collective-newsfeed.php:
     * {site_name} on the whole template, a listing's own values on the template before
     * its posts are drawn (the collective page has none), {if_newsfeed} /
     * {if_no_newsfeed}, then {each_newsfeed_entry}.
     */
    private static function newsfeed(string $key, bool $listing): TemplateProfile
    {
        return new TemplateProfile(
            $key,
            'News Feed',
            values: $listing ? ['site_name', 'listing_title', 'listing_subject', 'listing_url'] : ['site_name'],
            conditions: ['newsfeed', 'no_newsfeed'],
            loops: [new LoopProfile(
                'newsfeed_entry',
                ['newsfeed_title', 'newsfeed_date', 'newsfeed_author', 'newsfeed_categories', 'newsfeed_body_html'],
                ['author', 'categories'],
                listed: ['newsfeed'],
            )],
            opposites: [['newsfeed', 'no_newsfeed']],
            needs: [new Need('list', ['{each_newsfeed_entry}'], 'Add {each_newsfeed_entry}...{/each_newsfeed_entry}. Without it, no posts are shown.')],
        );
    }

    /**
     * public/embed/wishlist.php: {site_name}, the page conditions, then four loops one
     * after another over the whole page, so each works anywhere, even inside another.
     */
    private static function wishlist(): TemplateProfile
    {
        $values     = ['item_subject', 'item_url', 'item_type', 'item_category', 'item_description', 'item_image_url'];
        $conditions = ['item_url', 'no_item_url', 'item_category', 'item_description', 'item_image', 'type_top', 'type_wanted', 'type_granted'];
        $loops = [];
        foreach ([
            'wishlist_item'         => ['has_items'],
            'wishlist_item_top'     => ['has_top', 'has_items'],
            'wishlist_item_wanted'  => ['has_wanted', 'has_items'],
            'wishlist_item_granted' => ['has_granted', 'has_items'],
        ] as $name => $listed) {
            $loops[] = new LoopProfile($name, $values, $conditions, listed: $listed);
        }
        return new TemplateProfile(
            'wishlist_template',
            'Wishlist',
            values: ['site_name'],
            conditions: ['has_top', 'has_wanted', 'has_granted', 'has_items', 'no_items'],
            loops: $loops,
            opposites: [['has_items', 'no_items'], ['item_url', 'no_item_url']],
            needs: [new Need(
                'list',
                ['{each_wishlist_item}', '{each_wishlist_item_top}', '{each_wishlist_item_wanted}', '{each_wishlist_item_granted}'],
                'Add an {each_wishlist_item} loop (or one of its _top, _wanted, _granted kinds). Without one, no wishes are listed.',
            )],
        );
    }

    /**
     * public/embed/owned.php, latest-listing.php and random-listing.php through
     * ListingRowRenderer::renderTemplate(). {site_name} is filled first, in every
     * style. A section loop's opening tag anywhere (str_contains) draws the template
     * "sectioned": its page values and conditions first, then each section's loop.
     * Otherwise only {each_listing} is filled.
     */
    private static function owned(string $key, string $label): TemplateProfile
    {
        // A section's rows mean its condition is on; a closed or adopted-out listing is past too.
        $loops = [];
        foreach ([
            'current'     => ['current_listings'],
            'upcoming'    => ['upcoming_listings'],
            'pending'     => ['pending_listings'],
            'closed'      => ['closed_listings', 'past_listings'],
            'adopted_out' => ['adopted_out_listings', 'past_listings'],
            'past'        => ['past_listings'],
            'listing'     => [],
        ] as $name => $listed) {
            $loops[] = new LoopProfile($name, self::OWNED_ROW_VALUES, self::OWNED_ROW_CONDITIONS, listed: $listed);
        }
        $anyLoop = array_map(static fn(string $name): string => '{each_' . $name . '}', [...self::OWNED_SECTIONS, 'listing']);
        return new TemplateProfile(
            $key,
            $label,
            values: [
                'current_owned_count', 'upcoming_owned_count', 'pending_owned_count', 'closed_owned_count',
                'adopted_out_owned_count', 'past_owned_count', 'total_count',
            ],
            conditions: ['current_listings', 'upcoming_listings', 'pending_listings', 'closed_listings', 'adopted_out_listings', 'past_listings'],
            loops: $loops,
            modes: [
                new TemplateMode('sectioned', self::OWNED_SECTIONS, self::OWNED_SECTIONS),
                new TemplateMode('flat', [], ['listing'], false, 'when the template uses {each_current} or another section loop'),
            ],
            opposites: [['listing_image', 'no_listing_image'], ['listing_url', 'no_listing_url']],
            needs: [new Need('list', $anyLoop, 'Add {each_listing} or a section loop (such as {each_current}). Without one, no listings are listed.')],
            tokenTips: ['{pending_count}' => '{pending_count} is one listing\'s members waiting for approval. For how many listings are on hiatus, use {pending_owned_count}.'],
            earlyValues: ['site_name'],
        );
    }

    /**
     * public/embed/joined.php, latest-joined-listing.php and random-joined-listing.php
     * through JoinedListingRowRenderer::renderTemplate(): {site_name} first; with
     * {each_current_joined} anywhere, the page values and conditions, then that loop;
     * otherwise {each_joined} only.
     */
    private static function joined(string $key, string $label): TemplateProfile
    {
        $values     = ['listing_subject', 'listing_url', 'listing_category', 'listing_type', 'listing_image_url', 'date_joined', 'listing_status'];
        $conditions = ['listing_image', 'no_listing_image'];
        return new TemplateProfile(
            $key,
            $label,
            values: ['current_count', 'total_count'],
            conditions: ['current_listings', 'no_current_listings'],
            loops: [new LoopProfile('current_joined', $values, $conditions, listed: ['current_listings']), new LoopProfile('joined', $values, $conditions)],
            modes: [
                new TemplateMode('grouped', ['current_joined'], ['current_joined']),
                new TemplateMode('flat', [], ['joined'], false, 'when the template uses {each_current_joined}'),
            ],
            opposites: [['current_listings', 'no_current_listings'], ['listing_image', 'no_listing_image']],
            needs: [new Need('list', ['{each_current_joined}', '{each_joined}'], 'Add {each_joined} or {each_current_joined}. Without one, no listings are listed.')],
            earlyValues: ['site_name'],
        );
    }

    /**
     * public/embed/kim.php without a listing: KimNav::fill() first (the page addresses'
     * conditions, then {kim_nav}, the addresses and {site_name}), then {if_has_listings},
     * then each listing's row through TemplateEngine::render(). No {pagination} here.
     */
    private static function kimOverview(): TemplateProfile
    {
        return new TemplateProfile(
            'collective_kim_list_overview_template',
            'KIM List',
            conditions: ['has_listings', 'no_listings'],
            loops: [new LoopProfile('kim_listing', ['listing_title', 'listing_subject', 'listing_url', 'listing_kim_url', 'listing_kim_count'], listed: ['has_listings'])],
            opposites: [['has_listings', 'no_listings']],
            needs: [new Need('list', ['{each_kim_listing}'], 'Add an {each_kim_listing} loop. Without it, no listings are listed.')],
            earlyValues: ['kim_nav', ...self::KIM_PAGE_TOKENS, 'site_name'],
            earlyConditions: self::KIM_PAGE_TOKENS,
        );
    }

    /**
     * public/embed/kim.php for one listing: KimNav::fill() first, then the page
     * conditions, then each sign-up's row (TemplateEngine::render()), then the page
     * values, {pagination} included, so those work inside the rows too.
     */
    private static function kimSubject(): TemplateProfile
    {
        return new TemplateProfile(
            'collective_kim_list_subject_template',
            'KIM Subject View',
            values: ['listing_title', 'listing_subject', 'listing_subject_or_title', 'listing_url', 'pagination'],
            conditions: ['has_kim_members', 'no_kim_members', 'listing_subject', 'listing_title'],
            loops: [new LoopProfile('kim_member', ['member_name', 'member_url'], ['member_url', 'no_member_url'], listed: ['has_kim_members'])],
            opposites: [['has_kim_members', 'no_kim_members'], ['member_url', 'no_member_url']],
            needs: [new Need('list', ['{each_kim_member}'], 'Add an {each_kim_member} loop. Without it, no sign-ups are listed.')],
            earlyValues: ['kim_nav', ...self::KIM_PAGE_TOKENS, 'site_name'],
            earlyConditions: self::KIM_PAGE_TOKENS,
        );
    }

    /**
     * public/embed/kim.php grouped, through KimGroupedList::render(): KimNav::fill()
     * and {site_name} first, then {if_has_kim_members} and {pagination}, then each
     * listing's block (its conditions and values, then its sign-ups). Sign-ups are only
     * listed inside a listing's block. A blank box uses the built-in template.
     */
    private static function kimGrouped(): TemplateProfile
    {
        return new TemplateProfile(
            'collective_kim_list_grouped_template',
            'KIM Grouped View',
            values: ['pagination'],
            conditions: ['has_kim_members', 'no_kim_members'],
            loops: [
                new LoopProfile(
                    'kim_listing',
                    ['listing_title', 'listing_subject', 'listing_subject_or_title', 'listing_url', 'listing_kim_count', 'listing_kim_more_url'],
                    ['listing_kim_more', 'listing_subject', 'listing_title'],
                    listed: ['has_kim_members'],
                ),
                new LoopProfile('kim_member', ['member_name', 'member_url'], ['member_url', 'no_member_url'], parent: 'kim_listing'),
            ],
            opposites: [['has_kim_members', 'no_kim_members'], ['member_url', 'no_member_url']],
            needs: [new Need('list', ['{each_kim_listing}'], 'Add an {each_kim_listing} loop. Without it, no listings are listed.')],
            earlyValues: ['kim_nav', ...self::KIM_PAGE_TOKENS, 'site_name'],
            earlyConditions: self::KIM_PAGE_TOKENS,
        );
    }

    /** public/embed/collective-stats.php: each condition removed by name, then one strtr(). */
    private static function collectiveStats(): TemplateProfile
    {
        return new TemplateProfile(
            'collective_stats_template',
            'Statistics',
            values: [
                'site_name', 'site_url', 'owner_name', 'owned_active', 'owned_upcoming', 'owned_pending',
                'owned_tfl_count', 'owned_tafl_count', 'joined_active', 'joined_pending', 'joined_tfl_count',
                'joined_tafl_count', 'members_total', 'members_approved', 'members_pending', 'countries_count',
                'wishlist_granted', 'owned_newest_title', 'owned_newest_subject', 'owned_newest_url',
                'owned_random_title', 'owned_random_subject', 'owned_random_url', 'collective_last_updated',
                'joined_total_cats', 'affiliates', 'affiliates_sitewide', 'affiliates_total', 'tfl_url', 'tafl_url',
            ],
            conditions: [
                'countries', 'pending', 'owned_upcoming', 'owned_pending', 'affiliates_sitewide', 'affiliates_total',
                'wishlist_granted', 'site_name',
            ],
        );
    }

    /**
     * SuccessRenderer: one TemplateEngine::render() with every value set ('' when the
     * moment has none), a condition per moment, and no loops. A message that would
     * show nothing gives the built-in one instead, so nothing is needed.
     */
    private static function success(string $key, bool $collective): TemplateProfile
    {
        $listingMoments    = ['joined_pending', 'updated', 'updated_pending', 'removed', 'reset_sent', 'reset_done', 'code_submitted', 'adopt_submitted', 'contact_sent', 'affiliate_apply_sent'];
        $collectiveMoments = ['code_submitted', 'kim_signed_up', 'kim_updated', 'kim_email_changed', 'kim_reset_sent', 'kim_reset_done', 'kim_removed', 'adopt_submitted', 'contact_sent', 'affiliate_apply_sent', 'collective_update_sent', 'collective_updated', 'collective_update_removed'];
        $all   = array_values(array_unique([...$listingMoments, ...$collectiveMoments]));
        $never = array_values(array_diff($all, $collective ? $collectiveMoments : $listingMoments));

        $where = $collective ? 'on the collective\'s own forms' : 'on a listing\'s forms';
        $tips  = [
            '{if_joined}'   => '{if_joined} is from an older version and never shows now. Use {if_joined_pending}.',
            '{site_name}'   => '{site_name} is always blank in a success message.',
            '{owner_name}'  => '{owner_name} is always blank in a success message.',
            '{owner_email}' => '{owner_email} is always blank in a success message.',
        ];
        foreach ($never as $moment) {
            $tips['{if_' . $moment . '}'] = sprintf('{if_%s} never shows here: that moment doesn\'t happen %s.', $moment, $where);
        }
        if ($collective) {
            // AdoptPublicController::collectiveSubmitted() fills them (the listing applied for).
            $tips['{listing_title}'] = '{listing_title} is only filled after an adoption application ({if_adopt_submitted}); the rest of the time it\'s blank.';
            $tips['{listing_url}']   = '{listing_url} is only filled after an adoption application ({if_adopt_submitted}); the rest of the time it\'s blank.';
        }

        // Checked Dec 6: the two lists are SuccessRenderer::LISTING_ACTIONS and
        // COLLECTIVE_ACTIONS (their union is DEFAULTS' keys, one condition each), and
        // 'joined' is RETIRED_ACTIONS: registered, always false. When building, take
        // the lists from those constants instead of copying them.
        return new TemplateProfile(
            $key,
            'Success Message',
            values: [
                'action', 'fan_name', 'listing_title', 'listing_url', 'sender_name', 'sender_email', 'site_name',
                'owner_name', 'owner_email', 'aff_name', 'aff_url', 'aff_email', 'changes_html',
            ],
            conditions: [...$all, 'joined', 'aff_email', 'no_aff_email', 'no_changes'],
            opposites: [['aff_email', 'no_aff_email']],
            tokenTips: $tips,
        );
    }

    /**
     * RulesBodyRenderer: {if_gate_checkbox} first, in both styles; a body with any
     * HTML tag (or {gate_button}) is drawn as HTML with the gate's own controls where
     * the tokens are; otherwise it's plain lines, and {gate_checkbox} isn't filled.
     */
    private static function rules(): TemplateProfile
    {
        return new TemplateProfile(
            'rules_body',
            'Join Rules',
            values: ['gate_checkbox', 'gate_button'],
            modes: [
                new TemplateMode('html', [], [], pattern: '/<\/?[a-zA-Z!]|\{gate_button\}/'),
                new TemplateMode('plain', [], [], false, 'when the rules have HTML in them'),
            ],
            earlyValues: ['subject', 'listing_title', 'listing_type', 'listing_url', 'join_url', 'update_url'],
            earlyConditions: ['gate_checkbox'],
        );
    }

    // ---------------------------------------------------------------------
    // Forms (each embed settles its conditions, then fills every token in one
    // FormTemplateRenderer::expandTokens(); wrapForm() puts Luster's own <form>
    // around it). The boxes and what's needed come from each form's controller.
    // ---------------------------------------------------------------------

    /** What Update's second step is now, for the tokens and blocks left from before. */
    private const UPDATE_LATER = 'fans change their details on the next page, which is always Luster\'s own form';

    /** What the Password Reset forms' second step is now, likewise. */
    private const RESET_LATER = 'fans choose their new password on the page the email links to, which is always Luster\'s own form';

    /** The Password Reset forms' second-step blocks, settled before anything else. */
    private const RESET_STEPS = ['step_email', 'step_confirm', 'token_valid', 'token_invalid'];

    /** The KIM page tokens' older names, each on exactly when its page has an address (KimNav::OLD_TOKENS). */
    private const KIM_ALIASES = [
        'kim_overview_url'  => ['kim_list_url'],
        'kim_signup_url'    => ['kim_join_url'],
        'lost_password_url' => ['kim_reset_url'],
    ];

    /**
     * public/embed/join.php and JoinController::submit(). Country (when it's on) and a
     * listing's required fields depend on the listing; {additional_fields} holds every
     * field's box, each sending field_ and its name.
     */
    private static function joinForm(string $key): TemplateProfile
    {
        $boxes = self::boxes([
            '{field_name}' => 'name', '{field_email}' => 'email', '{field_url}' => 'url', '{field_country}' => 'country',
            '{field_password}' => 'password', '{field_password_confirm}' => 'password_confirm', '{captcha_block}' => 'captcha_answer',
        ]);
        return new TemplateProfile(
            $key,
            'Join Form',
            values: [
                ...self::names($boxes), 'listing_title', 'listing_subject', 'listing_url', 'additional_fields',
                'additional_fields_input', 'captcha_question', 'submit_button', 'clear_button', 'update_url', 'lost_password_url',
            ],
            conditions: ['any_link', 'update_url', 'lost_password_url'],
            needs: [
                self::sendNeed(),
                ...self::questionNeeds('captcha_answer'),
                self::boxNeed('name', '{field_name}', 'name', 'their name'),
                self::boxNeed('email', '{field_email}', 'email', 'their email address'),
                self::passwordNeed(),
            ],
            form: new FormProfile($boxes, ['field_']),
            derived: ['any_link' => ['update_url', 'lost_password_url']],
        );
    }

    /**
     * public/embed/update.php's sign-in step (UpdateController::auth()): the only step
     * the template draws. The tokens of the step that came after it are still filled,
     * with nothing, and its blocks are settled the one way they always are now.
     */
    private static function updateForm(string $key): TemplateProfile
    {
        $boxes  = ['{field_signin_email}' => 'email', '{field_signin_password}' => 'password'];
        $blanks = [
            'field_new_name', 'field_new_email', 'field_new_url', 'field_new_country', 'additional_fields', 'field_password',
            'field_password_confirm', 'field_remove',
        ];
        $tips = [
            '{field_email}'   => '{field_email} is always blank on this form. The email box here is {field_signin_email}.',
            '{sign_out_url}'  => '{sign_out_url} is always "#" here: fans aren\'t signed in yet on this form.',
            '{if_signed_in}'  => '{if_signed_in} never shows now: ' . self::UPDATE_LATER . '.',
        ];
        foreach ($blanks as $name) {
            $tips['{' . $name . '}'] = '{' . $name . '} is always blank here: ' . self::UPDATE_LATER . '.';
        }
        foreach (['captcha_block', 'captcha_block_input', 'captcha_question'] as $name) {
            $tips['{' . $name . '}'] = '{' . $name . '} is always blank here: this form has no question.';
        }
        return new TemplateProfile(
            $key,
            'Update Form',
            values: [
                ...self::names($boxes), ...$blanks, 'listing_title', 'listing_subject', 'listing_url', 'captcha_block',
                'captcha_block_input', 'captcha_question', 'submit_button', 'clear_button', 'sign_out_url', 'field_email',
                'lost_password_url',
            ],
            conditions: ['lost_password_url'],
            needs: [
                self::sendNeed(),
                self::boxNeed('email', '{field_signin_email}', 'email', 'the email address they joined with', false),
                self::boxNeed('password', '{field_signin_password}', 'password', 'their password', false),
            ],
            tokenTips: $tips,
            earlyConditions: ['not_signed_in', 'signed_in'],
            fixed: ['not_signed_in' => true, 'signed_in' => false],
            form: new FormProfile($boxes),
        );
    }

    /**
     * public/embed/reset.php's first step (ResetController, the request): the only step
     * the template draws, with the second step's tokens filled with nothing and its
     * blocks settled the one way they always are now.
     */
    private static function resetForm(string $key): TemplateProfile
    {
        $boxes = self::boxes(['{field_email}' => 'email']);
        $tips  = self::resetTips();
        foreach (['field_new_password', 'field_new_password_confirm'] as $name) {
            $tips['{' . $name . '}'] = '{' . $name . '} is always blank here: ' . self::RESET_LATER . '.';
        }
        foreach (['captcha_block', 'captcha_block_input', 'captcha_question'] as $name) {
            $tips['{' . $name . '}'] = '{' . $name . '} is always blank here: this form has no question.';
        }
        return new TemplateProfile(
            $key,
            'Password Reset Form',
            values: [
                ...self::names($boxes), 'listing_title', 'listing_subject', 'listing_url', 'captcha_block', 'captcha_block_input',
                'captcha_question', 'field_new_password', 'field_new_password_confirm', 'reset_request_url', 'update_url',
                'submit_button', 'clear_button',
            ],
            conditions: ['update_url'],
            needs: [self::sendNeed(), self::boxNeed('email', '{field_email}', 'email', 'the email address they joined with')],
            tokenTips: $tips,
            earlyConditions: self::RESET_STEPS,
            fixed: self::resetFixed(),
            form: new FormProfile($boxes),
        );
    }

    /**
     * public/embed/contact.php and collective-contact.php (ContactController): on the
     * collective's own form, {listing_title} and {listing_subject} are the site's name
     * and {listing_url} its address.
     */
    private static function contactForm(string $key, bool $collective): TemplateProfile
    {
        $boxes = self::boxes([
            '{field_name}' => 'name', '{field_email}' => 'email', '{field_url}' => 'url', '{field_subject}' => 'subject',
            '{field_message}' => 'message', '{captcha_block}' => 'captcha_answer',
        ]);
        return new TemplateProfile(
            $key,
            'Contact Form',
            values: [
                ...self::names($boxes), ...($collective ? ['site_name'] : []), 'listing_title', 'listing_subject', 'listing_url',
                'captcha_question', 'submit_button', 'clear_button',
            ],
            needs: [
                self::sendNeed(),
                ...self::questionNeeds('captcha_answer'),
                self::boxNeed('name', '{field_name}', 'name', 'their name'),
                self::boxNeed('email', '{field_email}', 'email', 'their email address'),
                self::boxNeed('subject', '{field_subject}', 'subject', 'a subject'),
                self::boxNeed('message', '{field_message}', 'message', 'a message'),
            ],
            form: new FormProfile($boxes),
        );
    }

    /**
     * public/embed/codes-submit.php, and collective-codes-submit.php for the collective's
     * own (CodesSubmitController): there {listing_title} and {listing_subject} are the
     * site's name and {listing_url} its address. The question is sent as "captcha".
     */
    private static function codesSubmitForm(string $key, bool $collective): TemplateProfile
    {
        $boxes = self::boxes([
            '{field_code_image}' => 'code_image', '{field_submitter_name}' => 'submitter_name',
            '{field_submitter_email}' => 'submitter_email', '{field_submitter_url}' => 'submitter_url', '{captcha_block}' => 'captcha',
        ]);
        return new TemplateProfile(
            $key,
            'Code Donation Form',
            values: [
                ...self::names($boxes), ...($collective ? ['site_name'] : []), 'listing_title', 'listing_subject', 'listing_url',
                'captcha_question', 'submit_button', 'clear_button',
            ],
            needs: [
                self::sendNeed(),
                ...self::questionNeeds('captcha'),
                self::boxNeed('email', '{field_submitter_email}', 'submitter_email', 'their email address'),
                self::boxNeed('image', '{field_code_image}', 'code_image', 'the code itself'),
            ],
            form: new FormProfile($boxes),
        );
    }

    /**
     * public/embed/affiliate-apply.php, listing and collective (AffiliateApplyController):
     * on the collective's own form, {listing_title} and {listing_subject} are the site's
     * name and {listing_url} its address.
     */
    private static function affiliateApplyForm(string $key, bool $collective): TemplateProfile
    {
        $boxes = self::boxes([
            '{field_name}' => 'name', '{field_url}' => 'url', '{field_email}' => 'email', '{field_image}' => 'image',
            '{field_message}' => 'message', '{captcha_block}' => 'captcha_answer',
        ]);
        return new TemplateProfile(
            $key,
            'Affiliate Application',
            values: [
                ...self::names($boxes), ...($collective ? ['site_name'] : []), 'listing_title', 'listing_subject', 'listing_url',
                'captcha_question', 'submit_button', 'clear_button',
            ],
            needs: [
                self::sendNeed(),
                ...self::questionNeeds('captcha_answer'),
                self::boxNeed('name', '{field_name}', 'name', 'the name of their site'),
                self::boxNeed('url', '{field_url}', 'url', 'their site\'s address'),
            ],
            form: new FormProfile($boxes),
        );
    }

    /** public/embed/adopt.php for the collective (AdoptPublicController). */
    private static function adoptionForm(): TemplateProfile
    {
        $boxes = self::boxes([
            '{field_listing_id}' => 'listing_id', '{field_name}' => 'name', '{field_email}' => 'email', '{field_url}' => 'url',
            '{field_message}' => 'message', '{captcha_block}' => 'captcha_answer',
        ]);
        return new TemplateProfile(
            'collective_adoption_form_template',
            'Collective Adoption Form',
            values: [...self::names($boxes), 'site_name', 'captcha_question', 'submit_button', 'clear_button'],
            needs: [
                self::sendNeed(),
                ...self::questionNeeds('captcha_answer'),
                self::boxNeed('listing', '{field_listing_id}', 'listing_id', 'the listing they\'d like to adopt'),
                self::boxNeed('name', '{field_name}', 'name', 'their name'),
                self::boxNeed('email', '{field_email}', 'email', 'their email address'),
            ],
            form: new FormProfile($boxes),
        );
    }

    /**
     * public/embed/kim-join.php (KimSignupController): the links' conditions
     * (KimFormLinks::signUpConditions()), then KimNav::fill(), then the boxes.
     */
    private static function kimSignupForm(): TemplateProfile
    {
        $boxes = self::boxes([
            '{field_name}' => 'name', '{field_url}' => 'url', '{field_email}' => 'email', '{field_fanlisting_id}' => 'fanlisting_id',
            '{field_password}' => 'password', '{field_password_confirm}' => 'password_confirm', '{captcha_block}' => 'captcha_answer',
        ]);
        return new TemplateProfile(
            'kim_signup_form_template',
            'KIM Join Form',
            values: [...self::names($boxes), 'site_name', 'kim_nav', ...self::KIM_PAGE_TOKENS, 'captcha_question', 'submit_button', 'clear_button'],
            conditions: [...self::KIM_PAGE_TOKENS, 'kim_any_link', 'kim_link_before_list'],
            needs: [
                self::sendNeed(),
                ...self::questionNeeds('captcha_answer'),
                self::boxNeed('name', '{field_name}', 'name', 'their name'),
                self::boxNeed('email', '{field_email}', 'email', 'their email address'),
                self::boxNeed('listing', '{field_fanlisting_id}', 'fanlisting_id', 'the listing they\'re signing up for'),
                self::passwordNeed(),
            ],
            form: new FormProfile($boxes),
            derived: [
                'kim_any_link'         => ['kim_update_url', 'kim_reset_url', 'kim_list_url'],
                'kim_link_before_list' => ['kim_update_url', 'kim_reset_url'],
                ...self::KIM_ALIASES,
            ],
        );
    }

    /**
     * public/embed/kim-update.php's sign-in step (KimUpdateController): the links'
     * conditions (KimFormLinks::updateConditions()), then KimNav::fill(), then the boxes.
     */
    private static function kimUpdateForm(): TemplateProfile
    {
        $boxes = self::boxes(['{field_email}' => 'email', '{field_password}' => 'password']);
        return new TemplateProfile(
            'kim_update_form_template',
            'KIM Update Form',
            values: [...self::names($boxes), 'site_name', 'kim_nav', ...self::KIM_PAGE_TOKENS, 'submit_button', 'clear_button'],
            conditions: [...self::KIM_PAGE_TOKENS, 'kim_any_link'],
            needs: [
                self::sendNeed(),
                self::boxNeed('email', '{field_email}', 'email', 'the email address they signed up with'),
                self::boxNeed('password', '{field_password}', 'password', 'their password'),
            ],
            form: new FormProfile($boxes),
            derived: ['kim_any_link' => ['kim_reset_url', 'kim_list_url'], ...self::KIM_ALIASES],
        );
    }

    /**
     * public/embed/kim-reset.php's first step (KimResetController): the second step's
     * blocks settled the one way they always are now, then KimNav::fill().
     */
    private static function kimResetForm(): TemplateProfile
    {
        $boxes = self::boxes(['{field_email}' => 'email']);
        return new TemplateProfile(
            'kim_reset_form_template',
            'KIM Reset Form',
            values: [...self::names($boxes), 'site_name', 'kim_nav', ...self::KIM_PAGE_TOKENS, 'reset_request_url', 'submit_button', 'clear_button'],
            conditions: self::KIM_PAGE_TOKENS,
            needs: [self::sendNeed(), self::boxNeed('email', '{field_email}', 'email', 'the email address they signed up with')],
            tokenTips: self::resetTips(),
            earlyConditions: self::RESET_STEPS,
            fixed: self::resetFixed(),
            form: new FormProfile($boxes),
            derived: self::KIM_ALIASES,
        );
    }

    /** public/embed/collective-update.php's first step (CollectiveUpdateController). */
    private static function collectiveUpdateForm(): TemplateProfile
    {
        $boxes = self::boxes(['{field_email}' => 'email']);
        return new TemplateProfile(
            'collective_update_form_template',
            'Collective Update Membership Form',
            values: [...self::names($boxes), 'site_name', 'submit_button', 'clear_button'],
            needs: [self::sendNeed(), self::boxNeed('email', '{field_email}', 'email', 'the email address they joined with')],
            form: new FormProfile($boxes),
        );
    }

    /** @return array<string, bool> how the Password Reset forms always settle RESET_STEPS */
    private static function resetFixed(): array
    {
        return ['step_email' => true, 'step_confirm' => false, 'token_valid' => false, 'token_invalid' => false];
    }

    /** @return array<string, string> a Tip for each Password Reset block that never shows now */
    private static function resetTips(): array
    {
        $tips = [];
        foreach (['step_confirm', 'token_valid', 'token_invalid'] as $name) {
            $tips['{if_' . $name . '}'] = '{if_' . $name . '} never shows now: ' . self::RESET_LATER . '.';
        }
        return $tips;
    }

    /**
     * Each box token with its _input twin (the box without its label and wrapper), both
     * sending the same name.
     *
     * @param array<string, string> $boxes token => name
     * @return array<string, string>
     */
    private static function boxes(array $boxes): array
    {
        $all = [];
        foreach ($boxes as $token => $name) {
            $all[$token]                            = $name;
            $all[substr($token, 0, -1) . '_input}'] = $name;
        }
        return $all;
    }

    /**
     * The values these tokens are, without their braces.
     *
     * @param array<string, string> $boxes token => name
     * @return list<string>
     */
    private static function names(array $boxes): array
    {
        return array_map(static fn(string $token): string => substr($token, 1, -1), array_keys($boxes));
    }

    private static function sendNeed(): Need
    {
        return new Need(
            'submit',
            ['{submit_button}'],
            'Add {submit_button}, or a submit button of your own. Without one, nobody can send this form.',
            orHtml: FormProfile::SUBMIT_HTML,
        );
    }

    /**
     * A box the form's controller turns a form down without: its token, or the token's
     * _input twin ($twin), or a hand-written box sending $name.
     */
    private static function boxNeed(string $id, string $token, string $name, string $what, bool $twin = true): Need
    {
        return new Need(
            $id,
            $twin ? [$token, substr($token, 0, -1) . '_input}'] : [$token],
            sprintf('Add %s. Without it, Luster turns down every form fans send: it needs %s.', $token, $what),
            orHtml: FormProfile::boxHtml($name),
        );
    }

    /**
     * The question's box, which every form that asks one turns a form down without, and
     * the question itself wherever the box is used alone ({captcha_block_input} or a
     * box of the owner's own): {captcha_block} shows both.
     *
     * @return list<Need>
     */
    private static function questionNeeds(string $name): array
    {
        return [
            new Need(
                'question',
                ['{captcha_block}', '{captcha_block_input}'],
                'Add {captcha_block}. Without it, Luster turns down every form fans send: it needs the answer to the form\'s question.',
                orHtml: FormProfile::boxHtml($name),
            ),
            new Need(
                'question_shown',
                ['{captcha_question}', '{captcha_block}'],
                'Add {captcha_question} next to the question\'s box. Without it, fans can\'t see what to answer.',
                when: ['{captcha_block_input}'],
                whenHtml: FormProfile::boxHtml($name),
            ),
        ];
    }

    /** A password, when one is typed, has to be typed twice: a password box needs its confirm box. */
    private static function passwordNeed(): Need
    {
        return new Need(
            'password_confirm',
            ['{field_password_confirm}', '{field_password_confirm_input}'],
            'Add {field_password_confirm} next to {field_password}. Without it, Luster turns down every fan who types a password: it needs the password typed twice.',
            orHtml: FormProfile::boxHtml('password_confirm'),
            when: ['{field_password}', '{field_password_input}'],
            whenHtml: FormProfile::boxHtml('password'),
        );
    }
}
