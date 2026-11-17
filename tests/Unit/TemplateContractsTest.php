<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Import\TemplateContracts;
use Luster\Repositories\EmailTemplateRepo;
use PHPUnit\Framework\TestCase;

/**
 * What each import destination fills and needs. The page lists are checked against the
 * real embeds by the real-database check (TemplateContractsCheck); this covers the rules
 * and the emails, whose tokens come from their builders.
 */
final class TemplateContractsTest extends TestCase
{
    public function testAConditionCountsWithBothItsTags(): void
    {
        self::assertTrue(TemplateContracts::accepts('stats_template', '{if_approved_by}'));
        self::assertTrue(TemplateContracts::accepts('stats_template', '{/if_approved_by}'));
        self::assertFalse(TemplateContracts::accepts('stats_template', '{approved_by}'), 'Only the condition is listed');
    }

    public function testADestinationWithoutAContractAcceptsNothing(): void
    {
        self::assertFalse(TemplateContracts::has('members_template'));
        self::assertNull(TemplateContracts::tokens('members_template'));
        self::assertFalse(TemplateContracts::accepts('members_template', '{fan_name}'));
    }

    /**
     * Each email's tokens come from the builder its sender uses, plus {admin_url} for
     * the owner's notices that link to where their thing is waiting.
     *
     * @dataProvider emailBuilders
     * @param list<string> $built
     */
    public function testEmailsTakeTheirTokensFromTheirBuilder(string $type, array $built, bool $adminLink): void
    {
        self::assertSame($adminLink ? [...$built, '{admin_url}'] : $built, TemplateContracts::tokens('email:' . $type));
    }

    /** @return array<string, array{string, list<string>, bool}> */
    public static function emailBuilders(): array
    {
        $member    = array_keys(EmailTemplateRepo::buildTokens('', '', ''));
        $affiliate = array_keys(EmailTemplateRepo::buildAffiliateTokens('', '', ''));
        $kim       = array_keys(EmailTemplateRepo::buildKimTokens());
        return [
            'join'               => ['join', $member, false],
            'approve'            => ['approve', $member, false],
            'update'             => ['update', $member, false],
            'remove'             => ['remove', $member, false],
            'reset'              => ['reset', $member, false],
            'notify_join'        => ['notify_join', $member, true],
            'notify_update'      => ['notify_update', $member, true],
            'notify_code'        => ['notify_code', $member, true],
            'code_approved'      => ['code_approved', $member, false],
            'affiliate_applied'  => ['affiliate_applied', $affiliate, true],
            'affiliate_approved' => ['affiliate_approved', $affiliate, false],
            'kim_applied'        => ['kim_applied', $kim, true],
            'kim_approved'       => ['kim_approved', $kim, false],
        ];
    }

    public function testAnEmailNoImportWritesHasNoContract(): void
    {
        self::assertNull(TemplateContracts::tokens('email:adoption_applied'));
        self::assertNull(TemplateContracts::tokens('email:kim_signup'));
    }

    /** @dataProvider emailKeys */
    public function testEveryEmailTokenIsFilledWhenTheEmailIsBuilt(string $key, array $values): void
    {
        $tokens = TemplateContracts::tokens($key);
        self::assertNotNull($tokens);
        $body = EmailTemplateRepo::applyTokens(implode(' | ', $tokens), $values);
        foreach ($tokens as $token) {
            self::assertStringNotContainsString($token, $body, "{$key}: {$token} is left as typed");
        }
    }

    /** @return array<string, array{string, array<string, string>}> */
    public static function emailKeys(): array
    {
        $member = EmailTemplateRepo::buildTokens('Moon', 'https://fans.test/moon/', 'Site', fanName: 'Ann', resetUrl: 'https://fans.test/reset?t=1');
        return [
            'member email' => ['email:approve', $member],
            'kim approval' => ['email:kim_approved', EmailTemplateRepo::buildKimTokens('Moon', kimName: 'Ann', resetUrl: 'https://fans.test/kim-reset?t=1')],
        ];
    }

    /** @dataProvider linkEmails */
    public function testAnEmailThatSendsASetPasswordLinkNeedsResetUrl(string $key): void
    {
        $why = TemplateContracts::missing($key, 'Hi {fan_name}, you are approved!');
        self::assertNotNull($why);
        self::assertStringContainsString('{reset_url}', $why);
        self::assertNull(TemplateContracts::missing($key, 'Hi! Set your password: {reset_url}'));
    }

    /** @return array<string, array{string}> */
    public static function linkEmails(): array
    {
        return ['member approval' => ['email:approve'], 'KIM approval' => ['email:kim_approved']];
    }

    public function testOtherEmailsNeedNothing(): void
    {
        self::assertNull(TemplateContracts::missing('email:join', 'Thanks for joining, {fan_name}!'));
        self::assertNull(TemplateContracts::missing('email:remove', 'Bye, {fan_name}.'));
    }

    /** @dataProvider forms */
    public function testAFormNeedsItsSubmitButton(string $key): void
    {
        self::assertNotNull(TemplateContracts::missing($key, '<h2>{listing_title}</h2>'));
        self::assertNull(TemplateContracts::missing($key, '<h2>{listing_title}</h2>{field_email}{submit_button}'));
    }

    /** @return array<string, array{string}> */
    public static function forms(): array
    {
        return ['join' => ['join_form_template'], 'update' => ['update_form_template'], 'reset' => ['reset_form_template']];
    }

    /** @dataProvider lists */
    public function testAListNeedsOneOfItsLoopsOpenedAndClosed(string $key, string $loop): void
    {
        self::assertNotNull(TemplateContracts::missing($key, '<p>Hello</p>'));
        self::assertNotNull(TemplateContracts::missing($key, '{' . $loop . '}<p>row</p>'), 'An unclosed loop is no loop');
        self::assertNull(TemplateContracts::missing($key, '{' . $loop . '}<p>row</p>{/' . $loop . '}'));
    }

    /** @return array<string, array{string, string}> */
    public static function lists(): array
    {
        return [
            'owned, current'   => ['owned_template', 'each_current'],
            'owned, past'      => ['owned_template', 'each_past'],
            'joined'           => ['joined_template', 'each_current_joined'],
            'affiliates'       => ['affiliates_section_template', 'each_affiliate'],
            'codes, flat'      => ['codes_template', 'each_code'],
            'codes, grouped'   => ['codes_template', 'each_size_group'],
            'wishlist, flat'   => ['wishlist_template', 'each_wishlist_item'],
            'wishlist, top'    => ['wishlist_template', 'each_wishlist_item_top'],
        ];
    }

    public function testStatsNeedsNothingExtra(): void
    {
        self::assertNull(TemplateContracts::missing('stats_template', '<p>{stat_approved}</p>'));
        self::assertNull(TemplateContracts::missing('collective_stats_template', '<p>{owned_active}</p>'));
    }

    public function testEveryPageIsListedForTheRealDatabaseCheck(): void
    {
        $pages = TemplateContracts::pages();
        foreach (['stats_template', 'collective_stats_template', 'owned_template', 'joined_template',
                  'affiliates_section_template', 'codes_template', 'wishlist_template',
                  'join_form_template', 'update_form_template', 'reset_form_template', 'success_template'] as $key) {
            self::assertArrayHasKey($key, $pages);
        }
    }
}
