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

    /** @dataProvider memberEmails */
    public function testMemberEmailsTakeTheirTokensFromBuildTokens(string $key): void
    {
        self::assertSame(array_keys(EmailTemplateRepo::buildTokens('', '', '')), TemplateContracts::tokens($key));
    }

    /** @return array<string, array{string}> */
    public static function memberEmails(): array
    {
        $keys = [];
        foreach (['join', 'approve', 'update', 'remove', 'reset', 'notify_join', 'code_approved'] as $type) {
            $keys[$type] = ['email:' . $type];
        }
        return $keys;
    }

    public function testKimApprovalTakesItsTokensFromBuildKimTokens(): void
    {
        self::assertSame(array_keys(EmailTemplateRepo::buildKimTokens()), TemplateContracts::tokens('email:kim_approved'));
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
                  'join_form_template', 'update_form_template', 'reset_form_template'] as $key) {
            self::assertArrayHasKey($key, $pages);
        }
    }
}
