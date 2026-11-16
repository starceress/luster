<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Import\FanaticallyTemplateTranslator;
use Luster\Import\TemplateContracts;
use Luster\Repositories\EmailTemplateRepo;
use Luster\Support\OwnerNotice;
use Luster\Tests\Unit\Support\RunsMemberAuthHarness;
use PHPUnit\Framework\TestCase;

/**
 * The emails a Fanatically template import can write, sent for real: every token the
 * import may put in one (TemplateContracts) is filled when that email goes out, at
 * each scope the import offers it. And an approval email from Fanatically, which had
 * no set-password link, sends a working one with Luster's sentence (Star's S3), or
 * leaves the sentence out when there's no Reset page to link to.
 *
 * Through the real controllers, with mail captured.
 */
final class ImportedEmailTokensTest extends TestCase
{
    use RunsMemberAuthHarness;

    private const FAN        = 'a@x.test';
    private const PASS       = 'a-password-1';
    private const RESET_PAGE = 'https://fans.test/reset.php';
    private const KIM_PAGE   = 'https://fans.test/kim-reset.php';

    /**
     * Each email the import can write, at each scope it's offered, and how to send it.
     *
     * @return array<string, array{type: string, scope: int, steps: list<array<string, mixed>>, queue_updates?: bool}>
     */
    private static function sends(): array
    {
        $member   = ['do' => 'insert_member', 'member' => ['listing' => 1, 'email' => self::FAN, 'name' => 'Fan A', 'password' => self::PASS]];
        $pending  = ['do' => 'insert_member', 'member' => ['listing' => 1, 'email' => self::FAN, 'name' => 'Fan A', 'password' => self::PASS, 'status' => 'pending']];
        $signedIn = [$member, ['do' => 'signed_in']];
        $join     = ['do' => 'join', 'email' => 'new@x.test', 'post' => ['send_email' => '1']];

        return [
            'join'                          => ['type' => 'join', 'scope' => 0, 'steps' => [$join]],
            'approve'                       => ['type' => 'approve', 'scope' => 0, 'steps' => [$pending, ['do' => 'member_approve']]],
            // Luster's update email goes out when a held update is approved.
            'update'                        => ['type' => 'update', 'scope' => 0, 'steps' => [$member, ['do' => 'queue', 'changes' => ['name' => 'New Name']], ['do' => 'approve']]],
            'remove'                        => ['type' => 'remove', 'scope' => 0, 'steps' => [...$signedIn, ['do' => 'submit', 'use_token' => true, 'post' => ['email' => self::FAN, 'delete_membership' => '1']]]],
            'notify_join'                   => ['type' => 'notify_join', 'scope' => 0, 'steps' => [$join]],
            'notify_update'                 => ['type' => 'notify_update', 'scope' => 0, 'steps' => [...$signedIn, ['do' => 'submit', 'use_token' => true, 'post' => ['email' => self::FAN, 'new_name' => 'New Name']]]],
            'notify_code'                   => ['type' => 'notify_code', 'scope' => 0, 'steps' => [['do' => 'codes']]],
            'notify_code, collective'       => ['type' => 'notify_code', 'scope' => -1, 'steps' => [['do' => 'codes', 'listing' => 0]]],
            'code_approved'                 => ['type' => 'code_approved', 'scope' => 0, 'steps' => [['do' => 'codes'], ['do' => 'code_approve']]],
            'affiliate_applied'             => ['type' => 'affiliate_applied', 'scope' => 0, 'steps' => [['do' => 'affiliate']]],
            'affiliate_applied, collective' => ['type' => 'affiliate_applied', 'scope' => -1, 'steps' => [['do' => 'affiliate_collective']]],
            'affiliate_approved'            => ['type' => 'affiliate_approved', 'scope' => 0, 'steps' => [['do' => 'affiliate'], ['do' => 'affiliate_approve']]],
            'affiliate_approved, collective' => ['type' => 'affiliate_approved', 'scope' => -1, 'steps' => [['do' => 'affiliate_collective'], ['do' => 'affiliate_approve']]],
            'kim_applied'                   => ['type' => 'kim_applied', 'scope' => -1, 'steps' => [['do' => 'kim_signup']]],
            'kim_approved'                  => ['type' => 'kim_approved', 'scope' => -1, 'steps' => [['do' => 'kim_signup'], ['do' => 'kim_approve', 'entry' => 'signed_up']]],
        ];
    }

    public function testEveryTokenAnImportCanWriteIsFilledWhenTheEmailIsSent(): void
    {
        $scenarios = [];
        foreach (self::sends() as $name => $send) {
            $tokens = TemplateContracts::tokens('email:' . $send['type']);
            self::assertNotNull($tokens, $name);
            // One token a line, so no line is long enough to be wrapped in the mail.
            $scenarios[$name] = [
                'layout'        => 'owned',
                'owner_notices' => true,
                'owner_email'   => 'contact@x.test',
                'app_url'       => 'https://fans.test/luster',
                'steps'         => [
                    ['do' => 'admin_user'],
                    ['do' => 'site_setting', 'key' => 'global_form_url_reset', 'value' => self::RESET_PAGE],
                    ['do' => 'site_setting', 'key' => 'kim_url_reset', 'value' => self::KIM_PAGE],
                    ['do' => 'template', 'scope' => $send['scope'], 'type' => $send['type'], 'subject' => 'Tokens', 'body' => "CONTRACT-START\n" . implode("\n", $tokens) . "\nCONTRACT-END"],
                    ...$send['steps'],
                ],
            ];
        }

        foreach ($this->runScenarios($scenarios) as $name => $r) {
            self::assertNull($r['error'], $name);
            $sent = self::sentBody((string) $r['mail']);
            self::assertNotNull($sent, "{$name}: the email with the imported text wasn't sent");
            foreach ((array) TemplateContracts::tokens('email:' . self::sends()[$name]['type']) as $token) {
                self::assertStringNotContainsString($token, $sent, "{$name}: {$token} went out as typed");
            }
        }
    }

    public function testEveryEmailTheImportCanWriteIsSentAbove(): void
    {
        $sent = array_unique(array_column(self::sends(), 'type'));
        foreach (FanaticallyTemplateTranslator::targetKeys() as $key) {
            // The reset email never comes over (manual only).
            if (str_starts_with($key, 'email:') && $key !== 'email:reset') {
                self::assertContains(substr($key, 6), $sent, "{$key} isn't sent by this test");
            }
        }
    }

    /**
     * Fanatically's approval emails, as the import translates them.
     *
     * @return array{member: string, kim: string}
     */
    private static function importedApprovals(): array
    {
        $translator = new FanaticallyTemplateTranslator();
        $approved   = $translator->translate('templates/email/approved.txt', 'email',
            "Hello {name},\n\nYour membership to {listing_title} has been approved!\n\nUpdate here:\n  {update_link}\n\nThank you for joining!\n{owner_name}\n");
        $kim        = $translator->translate('templates/email/kim-approved.txt', 'email',
            "Hello {name},\n\nYou're on the Keep in Mind list for {listing_title}!\n\nThank you!\n{owner_name}\n");
        self::assertTrue($approved->importable);
        self::assertTrue($kim->importable);
        self::assertSame([EmailTemplateRepo::KIM_SIGNUP_PASSWORD_SENTENCE], $approved->added);
        self::assertSame([EmailTemplateRepo::KIM_SIGNUP_PASSWORD_SENTENCE], $kim->added);

        return ['member' => $approved->translatedContent, 'kim' => $kim->translatedContent];
    }

    /**
     * Fanatically's approval emails had no set-password link. Imported, they get
     * Luster's sentence with one, before the sign-off, and approving someone sends a
     * working link in the owner's own words.
     */
    public function testAnImportedApprovalEmailSendsAWorkingSetPasswordLink(): void
    {
        $emails = self::importedApprovals();

        $r = $this->runScenarios([
            'member' => [
                'layout' => 'owned',
                'steps'  => [
                    ['do' => 'site_setting', 'key' => 'global_form_url_reset', 'value' => self::RESET_PAGE],
                    ['do' => 'template', 'scope' => 0, 'type' => 'approve', 'subject' => 'Approved', 'body' => $emails['member']],
                    ['do' => 'insert_member', 'member' => ['listing' => 1, 'email' => self::FAN, 'name' => 'Fan A', 'password' => self::PASS, 'status' => 'pending']],
                    ['do' => 'member_approve'],
                ],
            ],
            'kim' => [
                'layout' => 'owned',
                'steps'  => [
                    ['do' => 'site_setting', 'key' => 'kim_url_reset', 'value' => self::KIM_PAGE],
                    ['do' => 'template', 'scope' => -1, 'type' => 'kim_approved', 'subject' => 'Approved', 'body' => $emails['kim']],
                    ['do' => 'kim_signup'],
                    ['do' => 'kim_approve', 'entry' => 'signed_up'],
                ],
            ],
        ]);

        $sentence = '#You can set or change your password here: %s\?token=[0-9a-f]{64} It works for 3 days\. After that, you can ask for a new one on the same page\.\s+Thank you%s#';
        self::assertNull($r['member']['error']);
        $member = self::unwrapped((string) $r['member']['mail']);
        self::assertMatchesRegularExpression(sprintf($sentence, preg_quote(self::RESET_PAGE, '#'), ' for joining!'), $member);
        // Fanatically's {listing_title} here was the subject, or the title without one.
        self::assertStringContainsString('Your membership to The Moon FL has been approved!', $member);
        self::assertStringContainsString("Update here:\n  https://fans.test/fl_moon/", str_replace("\r\n", "\n", $member));

        self::assertNull($r['kim']['error']);
        $kimMail = self::unwrapped((string) $r['kim']['mail']);
        self::assertMatchesRegularExpression(sprintf($sentence, preg_quote(self::KIM_PAGE, '#'), '!'), $kimMail);
        self::assertStringContainsString("You're on the Keep in Mind list for The Moon FL!", $kimMail);
    }

    /**
     * With no Reset page, no link can be made, so the sentence Luster added comes out
     * of the email and the owner's words around it go out as they were: no address
     * with nothing after it, no page without a token, and no 3 days.
     */
    public function testWithNoResetPageAnImportedApprovalEmailOffersNoLink(): void
    {
        $emails = self::importedApprovals();

        $r = $this->runScenarios([
            'member' => [
                'layout' => 'owned',
                'steps'  => [
                    ['do' => 'template', 'scope' => 0, 'type' => 'approve', 'subject' => 'Approved', 'body' => $emails['member']],
                    ['do' => 'insert_member', 'member' => ['listing' => 1, 'email' => self::FAN, 'name' => 'Fan A', 'password' => self::PASS, 'status' => 'pending']],
                    ['do' => 'member_approve'],
                ],
            ],
            'kim' => [
                'layout' => 'owned',
                'steps'  => [
                    ['do' => 'template', 'scope' => -1, 'type' => 'kim_approved', 'subject' => 'Approved', 'body' => $emails['kim']],
                    // Put on the list straight away, so the approval is the only email.
                    ['do' => 'kim_entry', 'as' => 'one', 'password' => self::PASS, 'pending' => true],
                    ['do' => 'kim_approve', 'entry' => 'one'],
                ],
            ],
        ]);

        foreach (['member', 'kim'] as $label) {
            self::assertNull($r[$label]['error'], $label);
            $mail = self::unwrapped((string) $r[$label]['mail']);
            self::assertSame(1, substr_count($mail, '--LSTR-MAIL-END--'), $label . ': one email');
            self::assertStringNotContainsString('You can set or change your password here:', $mail, $label);
            self::assertStringNotContainsString('It works for 3 days', $mail, $label);
            self::assertStringNotContainsString('reset.php', $mail, $label);
            self::assertStringNotContainsString('token=', $mail, $label);
            self::assertSame([], $r[$label]['resets'], $label . ': no member link was made');
            self::assertSame(0, $r[$label]['kim_tokens'], $label . ': no KIM link was made');
        }

        $member = str_replace("\r\n", "\n", self::unwrapped((string) $r['member']['mail']));
        self::assertMatchesRegularExpression('#Your membership to The Moon FL has been approved!\n\nUpdate here:\n  https://fans\.test/fl_moon/\S*\n\nThank you for joining!\n#', $member);

        $kimMail = str_replace("\r\n", "\n", self::unwrapped((string) $r['kim']['mail']));
        self::assertStringContainsString("You're on the Keep in Mind list for The Moon FL!\n\nThank you!\n", $kimMail);
    }

    public function testTheSetPasswordSentenceIsTheOneLustersOwnApprovalsUse(): void
    {
        self::assertStringContainsString(EmailTemplateRepo::KIM_SIGNUP_PASSWORD_SENTENCE, EmailTemplateRepo::defaultBody('approve'));
        self::assertStringContainsString(EmailTemplateRepo::KIM_SIGNUP_PASSWORD_SENTENCE, EmailTemplateRepo::defaultBody('kim_approved'));
    }

    public function testTheNoticesWithAnAdminLinkAreTheOnesOwnerNoticeLinks(): void
    {
        // TemplateContracts reads ADMIN_LINK_TYPES; OwnerNotice::adminUrl() decides.
        $notice = new \ReflectionClass(OwnerNotice::class);
        $method = $notice->getMethod('adminUrl');
        $method->setAccessible(true);
        $object = $notice->newInstanceWithoutConstructor();
        $file   = tempnam(sys_get_temp_dir(), 'lstr_cfg_');
        file_put_contents($file, "<?php return ['app_url' => 'https://fans.test'];");
        try {
            $config = $notice->getProperty('config');
            $config->setAccessible(true);
            $config->setValue($object, new \Luster\Core\Config($file));
        } finally {
            unlink($file);
        }

        foreach (EmailTemplateRepo::TYPES as $type) {
            self::assertSame(
                in_array($type, OwnerNotice::ADMIN_LINK_TYPES, true),
                $method->invoke($object, $type, 1) !== null,
                $type,
            );
        }
    }

    /** The body between the markers in the email the imported text went out in, or null. */
    private static function sentBody(string $mail): ?string
    {
        return preg_match('/CONTRACT-START(.*?)CONTRACT-END/s', self::unwrapped($mail), $m) === 1 ? $m[1] : null;
    }

    /** Mail as written, with quoted-printable's soft line breaks and = taken back out. */
    private static function unwrapped(string $mail): string
    {
        return str_replace('=3D', '=', str_replace(["=\r\n", "=\n"], '', $mail));
    }
}
