<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Repositories\EmailTemplateRepo;
use PHPUnit\Framework\TestCase;

final class EmailTemplateRepoTest extends TestCase
{
    /** @return array<string, array{0: string, 1: string, 2: string}> */
    public static function signUpEmails(): array
    {
        return [
            'join'        => [EmailTemplateRepo::TYPE_JOIN, '{fan_password}', "Your membership is currently in queue for approval. You'll receive another email once you've been approved."],
            'KIM sign-up' => [EmailTemplateRepo::TYPE_KIM_SIGNUP, '{kim_password}', "Your entry is currently in queue for approval. You'll receive another email once you've been approved."],
        ];
    }

    /** @dataProvider signUpEmails */
    public function testLustersOwnSignUpEmailsDontSendThePassword(string $type, string $token, string $queueSentence): void
    {
        $body = EmailTemplateRepo::defaultBody($type);

        self::assertStringNotContainsString($token, $body);
        self::assertStringNotContainsString('Password:', $body);
        self::assertStringNotContainsString('somewhere safe', $body);
        self::assertStringContainsString($queueSentence, $body, 'the queue sentence stays, and promises no link');
        self::assertStringContainsString('If you ever need to reset your password, you can do so at: {reset_url}.', $body);
    }

    public function testAPasswordTokenInAnOwnersEmailStillGetsFilledIn(): void
    {
        $tokens = EmailTemplateRepo::buildTokens(listingName: 'Example', listingUrl: 'https://example.test/', siteName: 'Luster', fanPassword: 'secret123');
        $kim    = EmailTemplateRepo::buildKimTokens(kimPassword: 'kimsecret456');

        self::assertSame('Yours is secret123', EmailTemplateRepo::applyTokens('Yours is {fan_password}', $tokens));
        self::assertSame('Yours is kimsecret456', EmailTemplateRepo::applyTokens('Yours is {kim_password}', $kim));
    }

    public function testAValueThatLooksLikeATokenIsNotFilledInToo(): void
    {
        $tokens = EmailTemplateRepo::buildKimTokens(kimName: '{kim_url}', kimUrl: 'https://secret.test/');

        self::assertSame('Hi {kim_url}, your site is https://secret.test/', EmailTemplateRepo::applyTokens('Hi {kim_name}, your site is {kim_url}', $tokens));
    }

    public function testBuildTokensIncludesResetUrlAndFanPassword(): void
    {
        $tokens = EmailTemplateRepo::buildTokens(
            listingName: 'Example',
            listingUrl: 'https://example.test/listing',
            siteName: 'Luster',
            resetUrl: 'https://example.test/reset/token',
            fanPassword: 'secret123',
        );

        self::assertSame('https://example.test/reset/token', $tokens['{reset_url}']);
        self::assertSame('secret123', $tokens['{fan_password}']);
    }

    public function testBuildTokensFanPasswordDefaultsToEmpty(): void
    {
        $tokens = EmailTemplateRepo::buildTokens(
            listingName: 'Example',
            listingUrl: 'https://example.test/listing',
            siteName: 'Luster',
        );

        self::assertSame('', $tokens['{fan_password}']);
    }

    public function testBuildTokensListingEmailPopulated(): void
    {
        $tokens = EmailTemplateRepo::buildTokens(
            listingName:  'Example',
            listingUrl:   'https://example.test/listing',
            siteName:     'Luster',
            listingEmail: 'contact@example.test',
        );

        self::assertSame('contact@example.test', $tokens['{listing_email}']);
    }

    public function testBuildTokensListingEmailDefaultsToEmpty(): void
    {
        $tokens = EmailTemplateRepo::buildTokens(
            listingName: 'Example',
            listingUrl:  'https://example.test/listing',
            siteName:    'Luster',
        );

        self::assertSame('', $tokens['{listing_email}']);
    }

    public function testBuildTokensFormUrlsPopulated(): void
    {
        $tokens = EmailTemplateRepo::buildTokens(
            listingName:   'Example',
            listingUrl:    'https://example.test/listing',
            siteName:      'Luster',
            formUrlJoin:   'https://example.test/join.php',
            formUrlUpdate: 'https://example.test/update.php',
            formUrlReset:  'https://example.test/reset.php',
        );

        self::assertSame('https://example.test/join.php',   $tokens['{join_url}']);
        self::assertSame('https://example.test/update.php', $tokens['{update_url}']);
        self::assertSame($tokens['{join_url}'],   $tokens['{form_url_join}'],   'Legacy alias must match');
        self::assertSame($tokens['{update_url}'], $tokens['{form_url_update}'], 'Legacy alias must match');
        self::assertSame('https://example.test/reset.php', $tokens['{form_url_reset}'], 'Legacy reset alias');
    }

    public function testBuildTokensFormUrlsFallBackToListingUrl(): void
    {
        $tokens = EmailTemplateRepo::buildTokens(
            listingName: 'Example',
            listingUrl:  'https://example.test/listing',
            siteName:    'Luster',
        );

        self::assertSame('https://example.test/listing', $tokens['{join_url}']);
        self::assertSame('https://example.test/listing', $tokens['{update_url}']);
    }

    public function testBuildTokensResolvesRelativeFormUrls(): void
    {
        $tokens = EmailTemplateRepo::buildTokens(
            listingName:   'Example',
            listingUrl:    'https://example.test/fanlisting/',
            siteName:      'Luster',
            formUrlJoin:   'join.php',
            formUrlUpdate: 'update.php',
            formUrlReset:  'reset.php',
        );

        self::assertSame('https://example.test/fanlisting/join.php',   $tokens['{join_url}']);
        self::assertSame('https://example.test/fanlisting/update.php', $tokens['{update_url}']);
    }

    public function testBuildTokensKeepsAbsoluteFormUrls(): void
    {
        $tokens = EmailTemplateRepo::buildTokens(
            listingName:   'Example',
            listingUrl:    'https://example.test/fanlisting/',
            siteName:      'Luster',
            formUrlJoin:   'https://other.example/join',
            formUrlUpdate: 'http://other.example/update',
            formUrlReset:  'https://other.example/reset',
        );

        self::assertSame('https://other.example/join',   $tokens['{join_url}']);
        self::assertSame('http://other.example/update',  $tokens['{update_url}']);
    }
}
