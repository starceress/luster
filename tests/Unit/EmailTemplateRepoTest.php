<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Repositories\EmailTemplateRepo;
use PHPUnit\Framework\TestCase;

final class EmailTemplateRepoTest extends TestCase
{
    /** @return array<string, array{0: string, 1: string, 2: string, 3: string}> */
    public static function signUpEmails(): array
    {
        return [
            // Join's {reset_url} is the Reset page itself, so "if you ever need to" is true.
            'join'        => [EmailTemplateRepo::TYPE_JOIN, '{fan_password}', "Your membership is currently in queue for approval. You'll receive another email once you've been approved.",
                'If you ever need to reset your password, you can do so at: {reset_url}.'],
            // KIM sign-up's is a one-time link that lasts three days, so it says that.
            'KIM sign-up' => [EmailTemplateRepo::TYPE_KIM_SIGNUP, '{kim_password}', "Your entry is currently in queue for approval. You'll receive another email once you've been approved.",
                'You can set or change your password here: {reset_url} It works for 3 days. After that, you can ask for a new one on the same page. To update your information, go to: {kim_update_url}'],
        ];
    }

    /** @dataProvider signUpEmails */
    public function testLustersOwnSignUpEmailsDontSendThePassword(string $type, string $token, string $queueSentence, string $linkSentence): void
    {
        $body = EmailTemplateRepo::defaultBody($type);

        self::assertStringNotContainsString($token, $body);
        self::assertStringNotContainsString('Password:', $body);
        self::assertStringNotContainsString('somewhere safe', $body);
        self::assertStringContainsString($queueSentence, $body, 'the queue sentence stays, and promises no link');
        self::assertStringContainsString($linkSentence, $body, 'the link says how long it lasts');
    }

    public function testTheKimSignUpLinkSaysWhatTheApprovalEmailsSay(): void
    {
        foreach ([EmailTemplateRepo::TYPE_APPROVE, EmailTemplateRepo::TYPE_KIM_APPROVED, EmailTemplateRepo::TYPE_KIM_SIGNUP] as $type) {
            self::assertStringContainsString(EmailTemplateRepo::KIM_SIGNUP_PASSWORD_SENTENCE, EmailTemplateRepo::defaultBody($type), $type);
        }
        self::assertStringNotContainsString('If you ever need', EmailTemplateRepo::defaultBody(EmailTemplateRepo::TYPE_KIM_SIGNUP));
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function sentencePlaces(): array
    {
        $s = EmailTemplateRepo::KIM_SIGNUP_PASSWORD_SENTENCE;
        return [
            'between two paragraphs' => ["Hi!\n\n{$s}\n\nBye", "Hi!\n\nBye"],
            'the first paragraph'    => ["{$s}\n\nBye", 'Bye'],
            'the last paragraph'     => ["Hi!\n\n{$s}", 'Hi!'],
            'last, then a line end'  => ["Hi!\n\n{$s}\n", "Hi!\n"],
            "a form's line endings"  => ["Hi!\r\n\r\n{$s}\r\n\r\nBye", "Hi!\r\n\r\nBye"],
            'inside a paragraph'     => ["Hi! {$s} Bye", 'Hi! Bye'],
            'twice'                  => ["{$s}\n\nHi!\n\n{$s}", 'Hi!'],
            "the owner's own link"   => ["Yours: {reset_url}\n\n{$s}\n\nBye", "Yours: {reset_url}\n\nBye"],
            'not there'              => ["Hi!\n\nReset here: {reset_url}", "Hi!\n\nReset here: {reset_url}"],
        ];
    }

    /**
     * With no set-password link, Luster's sentence offering one comes out of a saved
     * approval email, with the blank line that set it apart, and nothing else does.
     *
     * @dataProvider sentencePlaces
     */
    public function testWithNoLinkLustersSentenceComesOutAndTheRestStays(string $body, string $expected): void
    {
        self::assertSame($expected, EmailTemplateRepo::withoutPasswordSentence(EmailTemplateRepo::TYPE_APPROVE, $body));
    }

    public function testLustersOwnApprovalsWithoutTheSentenceAreTheirNoLinkVersions(): void
    {
        foreach ([EmailTemplateRepo::TYPE_APPROVE, EmailTemplateRepo::TYPE_KIM_APPROVED] as $type) {
            $noLink = EmailTemplateRepo::builtInWithoutResetLink($type);
            self::assertSame($noLink, EmailTemplateRepo::withoutPasswordSentence($type, EmailTemplateRepo::defaultBody($type)), $type);
            self::assertSame(
                str_replace("\n", "\r\n", $noLink),
                EmailTemplateRepo::withoutPasswordSentence($type, str_replace("\n", "\r\n", EmailTemplateRepo::defaultBody($type))),
                $type . ", saved from the Emails page's form",
            );
        }
    }

    public function testAnEmailThatWasOnlyTheSentenceBecomesLustersOwnWithoutIt(): void
    {
        foreach ([EmailTemplateRepo::TYPE_APPROVE, EmailTemplateRepo::TYPE_KIM_APPROVED] as $type) {
            self::assertSame(
                EmailTemplateRepo::builtInWithoutResetLink($type),
                EmailTemplateRepo::withoutPasswordSentence($type, EmailTemplateRepo::KIM_SIGNUP_PASSWORD_SENTENCE . "\r\n"),
                $type,
            );
        }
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
