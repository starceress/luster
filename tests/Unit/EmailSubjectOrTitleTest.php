<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Repositories\EmailTemplateRepo;
use Luster\Tests\Unit\Support\RunsMemberAuthHarness;
use PHPUnit\Framework\TestCase;

/**
 * {listing_subject_or_title} in emails: the listing's subject, or its title when it
 * has none, as on the Stats, codes and owned pages. Fanatically's approval emails
 * meant that by {listing_title}, so imported ones use it. It's filled by the two
 * builders, and by the admin's own emails to members, which have their own token
 * lists (Bulk Email, Email Member, Email Selected): an imported approval email can be
 * picked in Bulk Email, so it mustn't show there as typed.
 */
final class EmailSubjectOrTitleTest extends TestCase
{
    use RunsMemberAuthHarness;

    private const FAN = 'a@x.test';

    public function testTheBuildersFillTheSubjectElseTheTitle(): void
    {
        foreach (['The Moon' => 'The Moon', '' => 'Moon FL', '   ' => 'Moon FL'] as $subject => $expected) {
            $member = EmailTemplateRepo::buildTokens(listingName: 'Moon FL', listingUrl: '', siteName: 'Site', listingSubject: (string) $subject);
            $kim    = EmailTemplateRepo::buildKimTokens(listingName: 'Moon FL', listingSubject: (string) $subject);
            self::assertSame($expected, $member['{listing_subject_or_title}'], 'member: "' . $subject . '"');
            self::assertSame($expected, $kim['{listing_subject_or_title}'], 'KIM: "' . $subject . '"');
        }
        // A collective email passes the site's name as its title.
        self::assertSame('Site', EmailTemplateRepo::buildTokens(listingName: 'Site', listingUrl: '', siteName: 'Site')['{listing_subject_or_title}']);
    }

    /**
     * Each way the admin emails a member, and a real approval, with the listing's
     * subject and then with it blank.
     *
     * @dataProvider senders
     * @param array<string, mixed> $send
     */
    public function testEverySenderFillsIt(array $send, string $status): void
    {
        foreach (['The Moon FL' => 'The Moon FL', '' => 'Moon FL'] as $subject => $expected) {
            $r = $this->runOne([
                'layout'  => 'owned',
                'members' => [['email' => self::FAN, 'name' => 'Fan A', 'status' => $status]],
                'steps'   => [
                    ['do' => 'admin_user'],
                    ['do' => 'sql', 'sql' => "UPDATE owned SET subject = '" . $subject . "' WHERE listingid = 1"],
                    ['do' => 'template', 'scope' => 0, 'type' => 'approve', 'subject' => 'Approved', 'body' => '[{listing_subject_or_title}] {reset_url}'],
                    $send,
                ],
            ]);

            $label = $send['do'] . ', subject "' . $subject . '"';
            self::assertNull($r['error'], $label);
            self::assertStringContainsString('[' . $expected . ']', (string) $r['mail'], $label);
            self::assertStringNotContainsString('{listing_subject_or_title}', (string) $r['mail'], $label);
        }
    }

    /**
     * Tokens are filled in one pass, so a listing whose subject or title has a token's
     * name in it is sent as it's written, never filled in again. The three admin
     * senders used to fill tokens one after another. Email Member's subject starts
     * with the listing's name, which isn't read as a token either.
     *
     * @dataProvider senders
     * @param array<string, mixed> $send
     */
    public function testAValueThatLooksLikeATokenIsSentAsWritten(array $send, string $status): void
    {
        $words = ['subject' => 'Hello {fan_name}', 'body' => '[{listing_subject_or_title}|{listing_title}|{listing_subject}]'];
        $r = $this->runOne([
            'layout'  => 'owned',
            'members' => [['email' => self::FAN, 'name' => 'Fan A', 'status' => $status]],
            'steps'   => [
                ['do' => 'admin_user'],
                ['do' => 'sql', 'sql' => "UPDATE owned SET subject = 'Moon {site_name}', title = 'Sun {owner_name} FL' WHERE listingid = 1"],
                ['do' => 'template', 'scope' => 0, 'type' => 'approve', 'subject' => 'Approved', 'body' => $words['body'] . ' {reset_url}'],
                $send['do'] === 'member_approve' ? $send : $words + $send,
            ],
        ]);

        $mail = (string) $r['mail'];
        self::assertNull($r['error'], $send['do']);
        self::assertStringContainsString('[Moon {site_name}|Sun {owner_name} FL|Moon {site_name}]', $mail, $send['do']);
        self::assertStringNotContainsString('Test Collective', $mail, $send['do'] . ': {site_name} inside a value stays as written');
        if ($send['do'] === 'admin_email_member') {
            self::assertStringContainsString('Sun {owner_name} FL: Hello Fan A', $mail, 'The listing name in front of the subject');
        }
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function senders(): array
    {
        $words = ['subject' => 'Hello', 'body' => '[{listing_subject_or_title}]'];

        return [
            'Bulk Email'     => [['do' => 'admin_bulk_email'] + $words, 'approved'],
            'Email Member'   => [['do' => 'admin_email_member'] + $words, 'approved'],
            'Email Selected' => [['do' => 'admin_email_selected'] + $words, 'approved'],
            'an approval'    => [['do' => 'member_approve'], 'pending'],
        ];
    }
}
