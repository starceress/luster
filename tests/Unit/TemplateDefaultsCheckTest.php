<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Repositories\ListingSettingsRepo;
use Luster\Repositories\SiteSettingsRepo;
use Luster\Support\RulesBodyRenderer;
use Luster\Support\SuccessRenderer;
use Luster\Support\TemplateCheck\Finding;
use Luster\Support\TemplateCheck\TemplateCatalog;
use Luster\Support\TemplateCheck\TemplateChecker;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Luster's own templates check clean: every built-in default the checker has a profile
 * for gives no finding at all, not even a Tip. (Luster ships no template packs; a pack
 * is only ever an export of someone's own templates.)
 */
final class TemplateDefaultsCheckTest extends TestCase
{
    #[DataProvider('defaults')]
    public function testABuiltInTemplateChecksClean(string $key, string $template): void
    {
        $profile = TemplateCatalog::profile($key);
        self::assertNotNull($profile, "{$key} has a profile");

        $found = array_map(
            static fn(Finding $f): string => "{$f->level} {$f->code}: {$f->message}",
            TemplateChecker::checkProfile($profile, $template),
        );
        self::assertSame([], $found, $key);
    }

    /** @return array<string, array{string, string}> */
    public static function defaults(): array
    {
        $cases = [
            'members_template'             => ListingSettingsRepo::defaultMembersTemplate(),
            'stats_template'               => ListingSettingsRepo::defaultStatsTemplate(),
            'affiliates_section_template'  => ListingSettingsRepo::defaultAffiliatesSectionTemplate(),
            'codes_template'               => ListingSettingsRepo::defaultCodesTemplate(),
            'newsfeed_template'            => ListingSettingsRepo::defaultNewsfeedTemplate(),
            'collective_codes_template'    => SiteSettingsRepo::defaultCollectiveCodesTemplate(),
            'collective_newsfeed_template' => SiteSettingsRepo::defaultCollectiveNewsfeedTemplate(),
            'wishlist_template'            => SiteSettingsRepo::defaultWishlistTemplate(),
            'join_form_template'           => ListingSettingsRepo::defaultJoinFormTemplate(),
            'update_form_template'         => ListingSettingsRepo::defaultUpdateFormTemplate(),
            'reset_form_template'          => ListingSettingsRepo::defaultResetFormTemplate(),
            'contact_form_template'        => ListingSettingsRepo::defaultContactFormTemplate(),
            'codes_submit_form_template'   => ListingSettingsRepo::defaultCodesSubmitFormTemplate(),
            'affiliate_apply_form_template' => ListingSettingsRepo::defaultAffiliateApplyFormTemplate(),
        ];
        $collective = SiteSettingsRepo::collectiveDefaults();
        foreach ([
            'owned_template', 'past_owned_template', 'latest_listing_template', 'random_listing_template',
            'joined_template', 'latest_joined_listing_template', 'random_joined_listing_template',
            'collective_stats_template', 'collective_affiliates_section_template', 'collective_success_template',
            'collective_kim_list_overview_template', 'collective_kim_list_subject_template', 'collective_kim_list_grouped_template',
            'collective_contact_form_template', 'collective_codes_submit_form_template', 'collective_affiliate_apply_form_template',
            'collective_adoption_form_template', 'collective_update_form_template', 'kim_signup_form_template',
            'kim_update_form_template', 'kim_reset_form_template',
        ] as $key) {
            $cases[$key] = $collective[$key];
        }

        $rows = [];
        foreach ($cases as $key => $template) {
            $rows[$key] = [$key, $template];
        }
        // The editors' List style for Members, the Join Rules body, and each moment's own success message.
        $rows['members_template, List style'] = ['members_template', ListingSettingsRepo::defaultMembersListTemplate()];
        $rows['rules_body']                   = ['rules_body', RulesBodyRenderer::defaultBody()];
        foreach (SuccessRenderer::LISTING_ACTIONS as $action) {
            $rows["success_template, {$action}"] = ['success_template', SuccessRenderer::defaultTemplate($action)];
        }
        foreach (SuccessRenderer::COLLECTIVE_ACTIONS as $action) {
            $rows["collective_success_template, {$action}"] = ['collective_success_template', SuccessRenderer::defaultTemplate($action)];
        }
        return $rows;
    }
}
