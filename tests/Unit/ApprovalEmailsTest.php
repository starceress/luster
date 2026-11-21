<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Repositories\EmailTemplateRepo;
use Luster\Tests\Unit\Support\RunsMemberAuthHarness;
use PHPUnit\Framework\TestCase;

/**
 * Every way of approving someone, through the real controllers: who gets an email,
 * whether it has a working set-password link, and what cancels that link later.
 *
 * Each scenario gets a fresh database, and mail goes to a file, never anywhere real.
 */
final class ApprovalEmailsTest extends TestCase
{
    use RunsMemberAuthHarness;

    private const RESET_PAGE = 'https://fans.test/reset.php';
    private const KIM_PAGE   = 'https://fans.test/kim-reset.php';
    private const LINK_WORDS = 'You can set or change your password here:';
    private const FAN        = 'a@x.test';
    private const OLD_DATE   = '2020-01-01';

    private const MEMBER_RESET_SET = ['do' => 'site_setting', 'key' => 'global_form_url_reset', 'value' => self::RESET_PAGE];
    private const KIM_RESET_SET    = ['do' => 'site_setting', 'key' => 'kim_url_reset', 'value' => self::KIM_PAGE];

    /** With nothing saved, the link goes to reset.php next to the listing, like every other link to it. */
    private const BUILT_IN_PAGE = 'https://fans.test/fl_moon/reset.php';

    /** A listing address typed without https://, so there's no whole address to link to. */
    private const NO_LISTING_ADDRESS = ['do' => 'sql', 'sql' => "UPDATE owned SET url = 'fans.test/fl_moon/' WHERE listingid = 1"];

    /** The same for KIM, whose pages hang off the Website Public URL. */
    private const NO_SITE_ADDRESS = ['site_url' => 'fans.test'];

    /** @return array<string, array<string, mixed>> */
    private static function memberPaths(): array
    {
        return [
            'Approve button'  => ['do' => 'member_approve'],
            'Bulk'            => ['do' => 'bulk', 'action' => 'approve'],
            'Approve All'     => ['do' => 'member_approve_all'],
            'Overview'        => ['do' => 'approve_overview'],
            'Pending bulk'    => ['do' => 'pending_approve'],
            'Edit Member'     => ['do' => 'edit', 'post' => ['status' => 'approved']],
        ];
    }

    /** @param list<array<string, mixed>> $steps */
    private static function memberScenario(array $steps, string $status = 'pending', string $layout = 'owned', array $extra = []): array
    {
        return $extra + [
            'layout'  => $layout,
            'members' => [['email' => self::FAN, 'name' => 'Fan A', 'status' => $status]],
            'steps'   => $steps,
        ];
    }

    private static function isApproved(array $row): bool
    {
        return array_key_exists('pending', $row) ? (int) $row['pending'] === 0 : (int) $row['approved'] === 1;
    }

    private static function mailText(array $r): string
    {
        return (string) $r['mail'];
    }

    private static function assertOneEmailWithALink(array $r, string $page, string $label): void
    {
        self::assertNull($r['error'], $label);
        self::assertSame(1, substr_count((string) $r['mail'], '--LSTR-MAIL-END--'), $label . ': one email');
        self::assertStringContainsString(self::LINK_WORDS, self::mailText($r), $label);
        self::assertMatchesRegularExpression('#' . preg_quote($page, '#') . '\?token=[0-9a-f]{64}#', self::mailText($r), $label);
    }

    // -------------------------------------------------------------------------
    // Members
    // -------------------------------------------------------------------------

    public function testEveryMemberApprovalSendsOneEmailWithAWorkingLink(): void
    {
        foreach (['owned', 'enth'] as $layout) {
            $scenarios = [];
            foreach (self::memberPaths() as $path => $step) {
                $scenarios[$path] = self::memberScenario([self::MEMBER_RESET_SET, $step, ['do' => 'use_mailed_link'], ['do' => 'reset_confirm', 'password' => 'a-new-password-1']], 'pending', $layout);
            }

            foreach ($this->runScenarios($scenarios) as $path => $r) {
                self::assertOneEmailWithALink($r, self::RESET_PAGE, "{$layout}, {$path}");
                self::assertTrue(self::isApproved($r['members'][1][0]), "{$layout}, {$path}: approved");
                self::assertSame([], $r['resets'], "{$layout}, {$path}: the link was used up");
                self::assertTrue(password_verify('a-new-password-1', (string) $r['members'][1][0]['password']), "{$layout}, {$path}: and it set the password");
                self::assertSame($r['today'], $r['last_updated'][1], "{$layout}, {$path}: Last Updated moved");
            }
        }
    }

    public function testTheLinkLastsThreeDays(): void
    {
        $r = $this->runOne(self::memberScenario([self::MEMBER_RESET_SET, ['do' => 'member_approve']]));

        self::assertCount(1, $r['expiries']['fan_resets']);
        $hours = (strtotime((string) $r['expiries']['fan_resets'][0]) - time()) / 3600;
        self::assertEqualsWithDelta(72, $hours, 0.1);
    }

    public function testApprovingARejectedMemberStillWorks(): void
    {
        $r = $this->runOne(self::memberScenario([self::MEMBER_RESET_SET, ['do' => 'member_approve']], 'rejected'));

        self::assertOneEmailWithALink($r, self::RESET_PAGE, 'Re-approve');
        self::assertTrue(self::isApproved($r['members'][1][0]));
    }

    public function testApprovingSomeoneAlreadyApprovedDoesNothing(): void
    {
        foreach (['owned', 'enth'] as $layout) {
            $scenarios = [];
            foreach (self::memberPaths() as $path => $step) {
                if ($path === 'Edit Member' || $path === 'Approve All' || $path === 'Overview') {
                    continue; // These only ever offer pending members, or see no status change.
                }
                $scenarios[$path] = self::memberScenario([self::MEMBER_RESET_SET, $step], 'approved', $layout);
            }

            foreach ($this->runScenarios($scenarios) as $path => $r) {
                self::assertNull($r['error'], "{$layout}, {$path}");
                self::assertSame('', (string) $r['mail'], "{$layout}, {$path}: no email");
                self::assertSame([], $r['resets'], "{$layout}, {$path}: no link");
                self::assertSame(self::OLD_DATE, $r['last_updated'][1], "{$layout}, {$path}: Last Updated left alone");
            }
        }
    }

    public function testAddMemberSavedAsApprovedGetsTheEmailAndLink(): void
    {
        $add = static fn(string $emailFan): array => [
            'layout'  => 'owned',
            'members' => [],
            'steps'   => [self::MEMBER_RESET_SET, ['do' => 'add', 'email' => 'new@x.test', 'post' => ['status' => 'approved', 'email_fan' => $emailFan]]],
        ];
        $results = $this->runScenarios(['on' => $add('1'), 'off' => $add('0')]);

        self::assertOneEmailWithALink($results['on'], self::RESET_PAGE, 'Add Member');
        self::assertCount(1, $results['on']['resets']);
        self::assertSame('', (string) $results['off']['mail'], 'Email Fan off');
        self::assertSame([], $results['off']['resets']);
    }

    public function testNoLinkIsMadeWhenTheEmailWontUseIt(): void
    {
        $results = $this->runScenarios([
            'turned off' => self::memberScenario([self::MEMBER_RESET_SET, ['do' => 'template', 'scope' => 0, 'type' => 'approve', 'enabled' => 0, 'subject' => 'x', 'body' => '{reset_url}'], ['do' => 'member_approve']]),
            'leaves it out' => self::memberScenario([self::MEMBER_RESET_SET, ['do' => 'template', 'scope' => 0, 'type' => 'approve', 'subject' => 'Welcome', 'body' => 'You are in.'], ['do' => 'member_approve']]),
        ]);

        self::assertSame('', (string) $results['turned off']['mail']);
        self::assertTrue(self::isApproved($results['turned off']['members'][1][0]), 'still approved');
        self::assertSame([], $results['turned off']['resets']);

        self::assertStringContainsString('You are in.', self::mailText($results['leaves it out']));
        self::assertSame([], $results['leaves it out']['resets']);
    }

    /**
     * With no Reset page saved anywhere, every way of approving still sends a working
     * link: reset.php next to the listing, or kim-reset.php under the Website Public URL.
     */
    public function testWithNothingSavedTheLinkGoesToTheBuiltInPage(): void
    {
        $scenarios = [];
        foreach (['owned', 'enth'] as $layout) {
            foreach (self::memberPaths() as $path => $step) {
                $scenarios["{$layout}, {$path}"] = self::memberScenario([$step, ['do' => 'use_mailed_link'], ['do' => 'reset_confirm', 'password' => 'a-new-password-1']], 'pending', $layout);
            }
        }
        foreach (self::kimPaths() as $path => $step) {
            $scenarios["KIM, {$path}"] = self::kimScenario([self::KIM_ENTRY, $step, ['do' => 'use_mailed_link'], ['do' => 'kim_reset_confirm', 'password' => 'a-new-password-1']]);
        }

        foreach ($this->runScenarios($scenarios) as $label => $r) {
            $isKim = str_starts_with($label, 'KIM');
            self::assertOneEmailWithALink($r, $isKim ? self::KIM_PAGE : self::BUILT_IN_PAGE, $label);
            $password = $isKim ? array_values($r['kim'])[0]['password'] : $r['members'][1][0]['password'];
            self::assertTrue(password_verify('a-new-password-1', (string) $password), $label . ': the link really worked');
        }
    }

    /**
     * The listing's own page beats the site-wide one, which beats reset.php. Only the
     * address it comes to has to be whole, so a saved full address works even when the
     * listing's own doesn't.
     */
    public function testWhichResetPageTheLinkGoesTo(): void
    {
        $listingPage = ['do' => 'sql', 'sql' => "UPDATE lstr_fanlisting_settings SET form_url_reset = 'https://fans.test/moon/lost.php' WHERE fanlisting_id = 1"];
        $results = $this->runScenarios([
            'the listing\'s own' => self::memberScenario([$listingPage, self::MEMBER_RESET_SET, ['do' => 'member_approve']]),
            'the site-wide one'  => self::memberScenario([self::MEMBER_RESET_SET, ['do' => 'member_approve']]),
            'neither'            => self::memberScenario([['do' => 'member_approve']]),
            'a full address, listing address unusable' => self::memberScenario([self::NO_LISTING_ADDRESS, self::MEMBER_RESET_SET, ['do' => 'member_approve']]),
            'KIM, a saved page'  => self::kimScenario([['do' => 'site_setting', 'key' => 'kim_url_reset', 'value' => 'https://fans.test/kim/lost.php'], self::KIM_ENTRY, ['do' => 'kim_approve', 'entry' => 'one']]),
            'KIM, a full address, site address unusable' => self::kimScenario([['do' => 'site_setting', 'key' => 'kim_url_reset', 'value' => 'https://fans.test/kim/lost.php'], self::KIM_ENTRY, ['do' => 'kim_approve', 'entry' => 'one']], self::NO_SITE_ADDRESS),
        ]);

        self::assertOneEmailWithALink($results['the listing\'s own'], 'https://fans.test/moon/lost.php', 'the listing\'s own');
        self::assertOneEmailWithALink($results['the site-wide one'], self::RESET_PAGE, 'the site-wide one');
        self::assertOneEmailWithALink($results['neither'], self::BUILT_IN_PAGE, 'neither');
        self::assertOneEmailWithALink($results['a full address, listing address unusable'], self::RESET_PAGE, 'a full address');
        self::assertOneEmailWithALink($results['KIM, a saved page'], 'https://fans.test/kim/lost.php', 'KIM, a saved page');
        self::assertOneEmailWithALink($results['KIM, a full address, site address unusable'], 'https://fans.test/kim/lost.php', 'KIM, a full address');
    }

    /**
     * A settings read that fails isn't "nothing saved": no link is made, rather than one
     * to the built-in page when the owner saved another, and a link the fan already had
     * is left alone. The approval and its email still go out.
     */
    public function testAFailedReadOfTheResetPageMakesNoLink(): void
    {
        $settingRead = '/SELECT setting_value FROM lstr_site_settings WHERE setting_key = :key/';
        $listingPage = ['do' => 'sql', 'sql' => "UPDATE lstr_fanlisting_settings SET form_url_reset = 'https://fans.test/moon/lost.php' WHERE fanlisting_id = 1"];
        $kimPage     = ['do' => 'site_setting', 'key' => 'kim_url_reset', 'value' => 'https://fans.test/kim/lost.php'];
        $results = $this->runScenarios([
            'member, the listing\'s page' => self::memberScenario([$listingPage, ['do' => 'reset_token'], ['do' => 'fail_on', 'regex' => '/SELECT form_url_reset FROM lstr_fanlisting_settings/'], ['do' => 'member_approve'], ['do' => 'reset_confirm', 'password' => 'a-new-password-1']]),
            'member, the site-wide page'  => self::memberScenario([self::MEMBER_RESET_SET, ['do' => 'reset_token'], ['do' => 'fail_on', 'regex' => $settingRead], ['do' => 'member_approve'], ['do' => 'reset_confirm', 'password' => 'a-new-password-1']]),
            'KIM'                         => self::kimScenario([$kimPage, self::KIM_ENTRY, ['do' => 'kim_reset_token', 'entry' => 'one'], ['do' => 'fail_on', 'regex' => $settingRead], ['do' => 'kim_approve', 'entry' => 'one'], ['do' => 'kim_reset_confirm', 'password' => 'a-new-password-1']]),
        ]);

        foreach ($results as $label => $r) {
            $isKim = $label === 'KIM';
            self::assertNull($r['error'], $label);
            self::assertSame(1, substr_count((string) $r['mail'], '--LSTR-MAIL-END--'), $label . ': the approval email still went');
            self::assertStringNotContainsString(self::LINK_WORDS, self::mailText($r), $label);
            self::assertStringNotContainsString('token=', self::mailText($r), $label);
            self::assertStringNotContainsString('reset.php', self::mailText($r), $label . ': not sent to the built-in page');
            $row = $isKim ? array_values($r['kim'])[0] : $r['members'][1][0];
            self::assertTrue($isKim ? (int) $row['pending'] === 0 : self::isApproved($row), $label . ': approved');
            self::assertTrue(password_verify('a-new-password-1', (string) $row['password']), $label . ': the link the fan already had still works');
        }
    }

    public function testWithNoWholeAddressTheBuiltInEmailOffersNoLink(): void
    {
        $results = $this->runScenarios([
            'nothing saved'  => self::memberScenario([self::NO_LISTING_ADDRESS, ['do' => 'member_approve']]),
            'a page saved without https://' => self::memberScenario([self::NO_LISTING_ADDRESS, ['do' => 'site_setting', 'key' => 'global_form_url_reset', 'value' => 'lost.php'], ['do' => 'member_approve']]),
        ]);

        foreach ($results as $label => $r) {
            self::assertNull($r['error'], $label);
            self::assertSame([], $r['resets'], $label . ': no link can be made');
            self::assertStringContainsString('has been approved!', self::mailText($r), $label);
            self::assertStringNotContainsString(self::LINK_WORDS, self::mailText($r), $label);
            self::assertStringNotContainsString('token=', self::mailText($r), $label);
        }
    }

    public function testACustomEmailGetsTheLinkOrKeepsTheAddress(): void
    {
        $custom  = ['do' => 'template', 'scope' => 0, 'type' => 'approve', 'subject' => 'Welcome', 'body' => 'Reset here: {reset_url}'];
        $results = $this->runScenarios([
            'nothing saved'       => self::memberScenario([$custom, ['do' => 'member_approve']]),
            'no whole address'    => self::memberScenario([self::NO_LISTING_ADDRESS, $custom, ['do' => 'member_approve']]),
        ]);

        self::assertCount(1, $results['nothing saved']['resets']);
        self::assertMatchesRegularExpression('#Reset here: ' . preg_quote(self::BUILT_IN_PAGE, '#') . '\?token=[0-9a-f]{64}#', str_replace("\n", '', self::mailText($results['nothing saved'])));

        self::assertSame([], $results['no whole address']['resets']);
        self::assertStringContainsString('Reset here: fans.test/fl_moon/reset.php', str_replace("\n", '', self::mailText($results['no whole address'])));
        self::assertStringNotContainsString('token=', self::mailText($results['no whole address']));
    }

    public function testAnEmailSavedUnchangedOffersNoLinkWithoutAWholeAddress(): void
    {
        $results = $this->runScenarios([
            'Global' => self::memberScenario([self::NO_LISTING_ADDRESS, ['do' => 'save_emails_page_unchanged', 'scope' => 'global', 'type' => 'approve'], ['do' => 'member_approve']]),
            'Listing' => self::memberScenario([self::NO_LISTING_ADDRESS, ['do' => 'save_emails_page_unchanged', 'scope' => '1', 'type' => 'approve'], ['do' => 'member_approve']]),
            'Collective' => self::kimScenario([['do' => 'save_emails_page_unchanged', 'scope' => 'collective', 'type' => 'kim_approved'], self::KIM_ENTRY, ['do' => 'kim_approve', 'entry' => 'one']], self::NO_SITE_ADDRESS),
        ]);
        $savedAt = ['Global' => 0, 'Listing' => 1, 'Collective' => -1];

        foreach ($results as $scope => $r) {
            self::assertNull($r['error'], $scope);
            self::assertCount(1, $r['saved_templates'], $scope . ': the page really saved it');
            self::assertSame($savedAt[$scope], (int) $r['saved_templates'][0]['fanlisting_id'], $scope);
            self::assertStringContainsString("\r\n", (string) $r['saved_templates'][0]['body'], $scope . ": in a form's line endings");
            self::assertStringContainsString('approved', self::mailText($r), $scope);
            self::assertStringNotContainsString(self::LINK_WORDS, self::mailText($r), $scope);
            self::assertStringNotContainsString('{reset_url}', self::mailText($r), $scope);
            self::assertStringNotContainsString('token=', self::mailText($r), $scope);
            self::assertSame([], $r['resets'], $scope);
            self::assertSame(0, $r['kim_tokens'], $scope);
        }
    }

    public function testAnEmailSavedUnchangedStillGetsItsLink(): void
    {
        $results = $this->runScenarios([
            'member' => self::memberScenario([self::MEMBER_RESET_SET, ['do' => 'save_emails_page_unchanged', 'scope' => 'global', 'type' => 'approve'], ['do' => 'member_approve']]),
            'KIM' => self::kimScenario([self::KIM_RESET_SET, ['do' => 'save_emails_page_unchanged', 'scope' => 'collective', 'type' => 'kim_approved'], self::KIM_ENTRY, ['do' => 'kim_approve', 'entry' => 'one']]),
            'member, nothing saved' => self::memberScenario([['do' => 'save_emails_page_unchanged', 'scope' => 'global', 'type' => 'approve'], ['do' => 'member_approve']]),
            'KIM, nothing saved' => self::kimScenario([['do' => 'save_emails_page_unchanged', 'scope' => 'collective', 'type' => 'kim_approved'], self::KIM_ENTRY, ['do' => 'kim_approve', 'entry' => 'one']]),
        ]);

        self::assertOneEmailWithALink($results['member'], self::RESET_PAGE, 'member');
        self::assertOneEmailWithALink($results['KIM'], self::KIM_PAGE, 'KIM');
        self::assertOneEmailWithALink($results['member, nothing saved'], self::BUILT_IN_PAGE, 'member, nothing saved');
        self::assertOneEmailWithALink($results['KIM, nothing saved'], self::KIM_PAGE, 'KIM, nothing saved');
    }

    /**
     * Any change to the body is sent as written, except Luster's sentence offering a
     * link, which only goes out with one: it promises a link that works for 3 days.
     */
    public function testAnEditedEmailKeepsItsWordsAndOnlyOffersALinkWithOne(): void
    {
        $member = str_replace('Thanks for joining!', 'Thanks a million!', EmailTemplateRepo::defaultBody('approve'));
        $kim    = str_replace('We will let you know', 'We will tell you', EmailTemplateRepo::defaultBody('kim_approved'));
        self::assertNotSame(EmailTemplateRepo::defaultBody('approve'), $member);
        self::assertNotSame(EmailTemplateRepo::defaultBody('kim_approved'), $kim);
        $memberEmail = ['do' => 'template', 'scope' => 0, 'type' => 'approve', 'subject' => 'Welcome', 'body' => $member];
        $kimEmail    = ['do' => 'template', 'scope' => -1, 'type' => 'kim_approved', 'subject' => 'Welcome', 'body' => $kim];

        $results = $this->runScenarios([
            'member, no link'      => self::memberScenario([self::NO_LISTING_ADDRESS, $memberEmail, ['do' => 'member_approve']]),
            'KIM, no link'         => self::kimScenario([$kimEmail, self::KIM_ENTRY, ['do' => 'kim_approve', 'entry' => 'one']], self::NO_SITE_ADDRESS),
            'member, a Reset page' => self::memberScenario([self::MEMBER_RESET_SET, $memberEmail, ['do' => 'member_approve']]),
            'KIM, a Reset page'    => self::kimScenario([self::KIM_RESET_SET, $kimEmail, self::KIM_ENTRY, ['do' => 'kim_approve', 'entry' => 'one']]),
        ]);

        foreach (['member, no link' => 'Thanks a million!', 'KIM, no link' => 'We will tell you'] as $label => $words) {
            $r = $results[$label];
            self::assertNull($r['error'], $label);
            self::assertSame(1, substr_count((string) $r['mail'], '--LSTR-MAIL-END--'), $label . ': one email');
            self::assertStringContainsString($words, self::mailText($r), $label . ': the rest is sent as written');
            self::assertStringNotContainsString(self::LINK_WORDS, self::mailText($r), $label);
            self::assertStringNotContainsString('It works for 3 days', self::mailText($r), $label);
            self::assertStringNotContainsString('token=', self::mailText($r), $label);
            self::assertSame([], $r['resets'], $label);
            self::assertSame(0, $r['kim_tokens'], $label);
        }

        self::assertOneEmailWithALink($results['member, a Reset page'], self::RESET_PAGE, 'member, a Reset page');
        self::assertStringContainsString('Thanks a million!', self::mailText($results['member, a Reset page']));
        self::assertOneEmailWithALink($results['KIM, a Reset page'], self::KIM_PAGE, 'KIM, a Reset page');
        self::assertStringContainsString('We will tell you', self::mailText($results['KIM, a Reset page']));
    }

    public function testAChangedSubjectStillDropsTheOfferWhenTheBodyIsLustersOwn(): void
    {
        $r = $this->runOne(self::memberScenario([self::NO_LISTING_ADDRESS, ['do' => 'template', 'scope' => 0, 'type' => 'approve', 'subject' => 'Welcome aboard', 'body' => EmailTemplateRepo::defaultBody('approve')], ['do' => 'member_approve']]));

        self::assertStringContainsString('Welcome aboard', self::mailText($r));
        self::assertStringNotContainsString(self::LINK_WORDS, self::mailText($r));
    }

    public function testTheTokenGoesBeforeAnAnchor(): void
    {
        $pages = [
            'anchor'           => ['saved' => '/reset.php#password', 'before' => '/reset.php?token=', 'after' => '#password'],
            'query and anchor' => ['saved' => '/page.php?id=7#password', 'before' => '/page.php?id=7&token=', 'after' => '#password'],
            '? in the anchor'  => ['saved' => '/reset.php#a?b', 'before' => '/reset.php?token=', 'after' => '#a?b'],
        ];

        $scenarios = [];
        foreach ($pages as $label => $page) {
            $scenarios["member, {$label}"] = self::memberScenario([['do' => 'site_setting', 'key' => 'global_form_url_reset', 'value' => 'https://fans.test' . $page['saved']], ['do' => 'member_approve'], ['do' => 'use_mailed_link'], ['do' => 'reset_confirm', 'password' => 'a-new-password-1']]);
            $scenarios["KIM, {$label}"] = self::kimScenario([['do' => 'site_setting', 'key' => 'kim_url_reset', 'value' => 'https://fans.test' . $page['saved']], self::KIM_ENTRY, ['do' => 'kim_approve', 'entry' => 'one'], ['do' => 'use_mailed_link'], ['do' => 'kim_reset_confirm', 'password' => 'a-new-password-1']]);
        }

        $results = $this->runScenarios($scenarios);
        foreach ($pages as $label => $page) {
            foreach (['member', 'KIM'] as $who) {
                $r = $results["{$who}, {$label}"];
                self::assertNull($r['error'], "{$who}, {$label}");
                self::assertMatchesRegularExpression('#https://fans\.test' . preg_quote($page['before'], '#') . '[0-9a-f]{64}' . preg_quote($page['after'], '#') . '\s#', self::mailText($r), "{$who}, {$label}");
                $password = $who === 'member' ? $r['members'][1][0]['password'] : array_values($r['kim'])[0]['password'];
                self::assertTrue(password_verify('a-new-password-1', (string) $password), "{$who}, {$label}: the link really worked");
            }
        }
    }

    public function testTheOlderLinksPutTheTokenBeforeAnAnchorToo(): void
    {
        $member = ['do' => 'site_setting', 'key' => 'global_form_url_reset', 'value' => 'https://fans.test/reset.php#password'];
        $kim    = ['do' => 'site_setting', 'key' => 'kim_url_reset', 'value' => 'https://fans.test/reset.php#password'];

        $results = $this->runScenarios([
            'a fan asks for a reset'  => self::memberScenario([$member, ['do' => 'reset_request'], ['do' => 'use_mailed_link'], ['do' => 'reset_confirm', 'password' => 'a-new-password-1']], 'approved'),
            'a KIM reset'             => self::kimScenario([$kim, ['do' => 'kim_entry', 'as' => 'one', 'password' => 'a-password-1', 'pending' => false, 'email' => self::FAN], ['do' => 'kim_reset_request', 'email' => self::FAN], ['do' => 'use_mailed_link'], ['do' => 'kim_reset_confirm', 'password' => 'a-new-password-1']]),
            'a KIM sign-up'           => self::kimScenario([$kim, ['do' => 'kim_signup', 'email' => 'signed@x.test'], ['do' => 'use_mailed_link'], ['do' => 'kim_reset_confirm', 'password' => 'a-new-password-1']]),
        ]);

        foreach ($results as $label => $r) {
            self::assertNull($r['error'], $label);
            self::assertMatchesRegularExpression('#https://fans\.test/reset\.php\?token=[0-9a-f]{64}\#password[\s.]#', self::mailText($r), $label);
        }
        self::assertTrue(password_verify('a-new-password-1', (string) $results['a fan asks for a reset']['members'][1][0]['password']), 'the member link really worked');
        self::assertTrue(password_verify('a-new-password-1', (string) array_values($results['a KIM reset']['kim'])[0]['password']), 'the KIM link really worked');
        self::assertTrue(password_verify('a-new-password-1', (string) array_values($results['a KIM sign-up']['kim'])[0]['password']), 'the sign-up link really worked');
    }

    public function testAListingsOwnResetPageIsUsed(): void
    {
        $r = $this->runOne(self::memberScenario([
            ['do' => 'sql', 'sql' => "UPDATE lstr_fanlisting_settings SET form_url_reset = 'https://fans.test/moon/lost.php' WHERE fanlisting_id = 1"],
            ['do' => 'member_approve'],
        ]));

        self::assertOneEmailWithALink($r, 'https://fans.test/moon/lost.php', 'per-listing page');
    }

    public function testAFailedEmailLeavesThemApprovedAndSaysSo(): void
    {
        $r = $this->runOne(self::memberScenario([self::MEMBER_RESET_SET, ['do' => 'bulk', 'action' => 'approve']], 'pending', 'owned', ['smtp_fail' => true]));

        self::assertNull($r['error']);
        self::assertTrue(self::isApproved($r['members'][1][0]));
        self::assertCount(1, $r['resets'], 'the link stays, for a resend');
        $flashes = $r['flashes'];
        self::assertStringContainsString("1 approval email couldn't be sent.", (string) end($flashes)['lstr_flash_success']);
    }

    public function testABusyAddressChangesNothing(): void
    {
        $results = $this->runScenarios([
            'Approve button' => self::memberScenario([self::MEMBER_RESET_SET, ['do' => 'set_lock'], ['do' => 'member_approve']]),
            'Bulk'           => self::memberScenario([self::MEMBER_RESET_SET, ['do' => 'set_lock'], ['do' => 'bulk', 'action' => 'approve']]),
            'Approve All'    => self::memberScenario([self::MEMBER_RESET_SET, ['do' => 'set_lock'], ['do' => 'member_approve_all']]),
            'Overview'       => self::memberScenario([self::MEMBER_RESET_SET, ['do' => 'set_lock'], ['do' => 'approve_overview']]),
            'Pending bulk'   => self::memberScenario([self::MEMBER_RESET_SET, ['do' => 'set_lock'], ['do' => 'pending_approve']]),
        ]);

        foreach ($results as $path => $r) {
            self::assertNull($r['error'], $path);
            self::assertFalse(self::isApproved($r['members'][1][0]), $path);
            self::assertSame([], $r['resets'], $path);
            self::assertSame('', (string) $r['mail'], $path);
            self::assertSame(self::OLD_DATE, $r['last_updated'][1], $path . ': Last Updated left alone');
        }
    }

    public function testABatchOnlyMovesLastUpdatedWhereSomeoneWasReallyApproved(): void
    {
        $fan   = static fn(int $listing, string $email, string $status): array => ['listing' => $listing, 'email' => $email, 'status' => $status];
        $items = ['1:a@x.test', '2:b@x.test'];
        $scenario = static fn(array $members, array $steps): array => ['layout' => 'owned', 'members' => $members, 'steps' => $steps];
        $lockB = ['do' => 'set_lock', 'listing' => 2, 'email' => 'b@x.test'];

        $results = $this->runScenarios([
            'Pending bulk, the other listing already approved' => $scenario([$fan(1, 'a@x.test', 'pending'), $fan(2, 'b@x.test', 'approved')], [['do' => 'pending_approve', 'items' => $items]]),
            'Pending bulk, the other listing busy' => $scenario([$fan(1, 'a@x.test', 'pending'), $fan(2, 'b@x.test', 'pending')], [$lockB, ['do' => 'pending_approve', 'items' => $items]]),
            'Overview, the other listing busy' => $scenario([$fan(1, 'a@x.test', 'pending'), $fan(2, 'b@x.test', 'pending')], [$lockB, ['do' => 'approve_overview']]),
        ]);

        foreach ($results as $path => $r) {
            self::assertNull($r['error'], $path);
            self::assertSame($r['today'], $r['last_updated'][1], $path . ': someone was approved here');
            self::assertSame(self::OLD_DATE, $r['last_updated'][2], $path . ': nobody was approved here');
        }

        $oneOfTwo = static fn(array $approve): array => $scenario(
            [$fan(1, 'a@x.test', 'pending'), $fan(1, 'b@x.test', 'pending')],
            [['do' => 'set_lock', 'listing' => 1, 'email' => 'b@x.test'], $approve],
        );
        $partial = $this->runScenarios([
            'Approve All'  => $oneOfTwo(['do' => 'member_approve_all']),
            'Pending bulk' => $oneOfTwo(['do' => 'pending_approve', 'items' => ['1:a@x.test', '1:b@x.test']]),
        ]);
        foreach ($partial as $path => $r) {
            self::assertSame($r['today'], $r['last_updated'][1], $path . ': one of two approved still counts');
        }
    }

    public function testTheMailGoesOutAfterTheLockIsLetGo(): void
    {
        $r = $this->runOne(self::memberScenario([self::MEMBER_RESET_SET, ['do' => 'member_approve']]));

        self::assertSame([0], $r['mail_at_release'], 'nothing sent yet when the lock was released');
        self::assertNotSame('', (string) $r['mail']);
    }

    public function testEditMemberSendsAfterItsLockToo(): void
    {
        $r = $this->runOne(self::memberScenario([self::MEMBER_RESET_SET, ['do' => 'edit', 'post' => ['status' => 'approved']]]));

        self::assertSame(0, array_sum($r['mail_at_release']), 'nothing sent while Edit Member held the lock');
        self::assertNotSame('', (string) $r['mail']);
    }

    // -------------------------------------------------------------------------
    // KIM
    // -------------------------------------------------------------------------

    private const KIM_ENTRY = ['do' => 'kim_entry', 'as' => 'one', 'password' => 'a-password-1', 'pending' => true];

    /** @return array<string, array<string, mixed>> */
    private static function kimPaths(): array
    {
        return [
            'Approve'     => ['do' => 'kim_approve', 'entry' => 'one'],
            'Bulk'        => ['do' => 'kim_bulk', 'entry' => 'one'],
            'Global bulk' => ['do' => 'kim_bulk_global', 'entry' => 'one'],
        ];
    }

    private static function kimScenario(array $steps, array $extra = []): array
    {
        return $extra + ['layout' => 'owned', 'members' => [], 'steps' => $steps];
    }

    public function testEveryKimApprovalSendsOneEmailWithAWorkingLink(): void
    {
        $scenarios = [];
        foreach (self::kimPaths() as $path => $step) {
            $scenarios[$path] = self::kimScenario([self::KIM_RESET_SET, self::KIM_ENTRY, $step, ['do' => 'use_mailed_link'], ['do' => 'kim_reset_confirm', 'password' => 'a-new-password-1']]);
        }
        $scenarios['Add, Approve now'] = self::kimScenario([self::KIM_RESET_SET, ['do' => 'kim_add'], ['do' => 'use_mailed_link'], ['do' => 'kim_reset_confirm', 'password' => 'a-new-password-1']]);

        foreach ($this->runScenarios($scenarios) as $path => $r) {
            self::assertOneEmailWithALink($r, self::KIM_PAGE, $path);
            $entry = array_values($r['kim'])[0];
            self::assertSame(0, (int) $entry['pending'], $path . ': approved');
            self::assertSame(0, $r['kim_tokens'], $path . ': the link was used up');
            self::assertTrue(password_verify('a-new-password-1', (string) $entry['password']), $path . ': and it set the password');
        }
    }

    /** KIM's own Approve button says whether its email went, like the member one does. */
    public function testTheKimApproveButtonSaysWhetherTheEmailWent(): void
    {
        $approve = [self::KIM_RESET_SET, self::KIM_ENTRY, ['do' => 'kim_approve', 'entry' => 'one']];
        $results = $this->runScenarios([
            'sent'   => self::kimScenario($approve),
            'failed' => self::kimScenario($approve, ['smtp_fail' => true]),
        ]);

        $said = ['sent' => 'KIM member approved.', 'failed' => "KIM member approved, but the approval email couldn't be sent."];
        foreach ($results as $case => $r) {
            self::assertNull($r['error'], $case);
            self::assertSame(0, (int) array_values($r['kim'])[0]['pending'], $case . ': approved either way');
            $flashes = $r['flashes'];
            self::assertSame($said[$case], (string) end($flashes)['lstr_flash_success'], $case);
        }
        self::assertStringContainsString('has been approved.', self::mailText($results['sent']));
        self::assertSame(1, $results['failed']['kim_tokens'], 'the link stays, for a resend');
    }

    public function testAKimLinkLastsThreeDays(): void
    {
        $r = $this->runOne(self::kimScenario([self::KIM_RESET_SET, self::KIM_ENTRY, ['do' => 'kim_approve', 'entry' => 'one']]));

        self::assertEqualsWithDelta(72, (strtotime((string) $r['expiries']['kim_resets'][0]) - time()) / 3600, 0.1);
    }

    public function testAKimSignUpLinkLastsThreeDaysToo(): void
    {
        // A welcome email may not be read straight away, and it's the only way in for a
        // fan who left the password blank. The email says how long the link works.
        $r = $this->runOne(self::kimScenario([self::KIM_RESET_SET, ['do' => 'kim_signup', 'email' => 'signed@x.test']]));

        self::assertNull($r['error']);
        self::assertEqualsWithDelta(72, (strtotime((string) $r['expiries']['kim_resets'][0]) - time()) / 3600, 0.1);
        self::assertStringContainsString('It works for 3 days. After that, you can ask for a new one on the same page.', self::mailText($r));
        self::assertStringNotContainsString('If you ever need', self::mailText($r));
    }

    public function testApprovingAKimEntryTwiceDoesNothing(): void
    {
        $r = $this->runOne(self::kimScenario([self::KIM_RESET_SET, ['do' => 'kim_entry', 'as' => 'one', 'password' => 'a-password-1'], ['do' => 'kim_approve', 'entry' => 'one'], ['do' => 'kim_bulk', 'entry' => 'one']]));

        self::assertNull($r['error']);
        self::assertSame('', (string) $r['mail']);
        self::assertSame(0, $r['kim_tokens']);
    }

    public function testWithNoWholeSiteAddressTheKimBuiltInOffersNoLink(): void
    {
        $r = $this->runOne(self::kimScenario([self::KIM_ENTRY, ['do' => 'kim_approve', 'entry' => 'one']], self::NO_SITE_ADDRESS));

        self::assertNull($r['error']);
        self::assertSame(0, $r['kim_tokens']);
        self::assertStringContainsString('has been approved.', self::mailText($r));
        self::assertStringNotContainsString(self::LINK_WORDS, self::mailText($r));
    }

    public function testAKimApprovalAndItsLinkLandTogetherOrNotAtAll(): void
    {
        $r = $this->runOne(self::kimScenario([
            self::KIM_RESET_SET,
            self::KIM_ENTRY,
            ['do' => 'fail_on', 'regex' => '/INSERT INTO lstr_kim_password_resets/'],
            ['do' => 'kim_bulk', 'entry' => 'one'],
        ]));

        self::assertNull($r['error'], 'bulk carries on and says so');
        self::assertSame(1, (int) array_values($r['kim'])[0]['pending'], 'the approval was undone with it');
        self::assertSame('', (string) $r['mail']);
        $flashes = $r['flashes'];
        self::assertStringContainsString("1 couldn't be approved because of a database error.", (string) end($flashes)['lstr_flash_success']);
    }

    // -------------------------------------------------------------------------
    // What cancels a link
    // -------------------------------------------------------------------------

    public function testChangingAPasswordCancelsTheLink(): void
    {
        $approved = [
            self::MEMBER_RESET_SET,
            ['do' => 'member_approve'],
            ['do' => 'use_mailed_link'],
        ];
        $results = $this->runScenarios([
            'Update' => self::memberScenario([...$approved, ['do' => 'signed_in'], ['do' => 'submit', 'post' => ['new_password' => 'a-different-pw-2', 'new_password_confirm' => 'a-different-pw-2']], ['do' => 'reset_confirm', 'password' => 'a-new-password-1']]),
            'Collective Update' => self::memberScenario([...$approved, ['do' => 'collective_token'], ['do' => 'collective', 'post' => ['listing_ids' => ['1'], 'new_password' => 'a-different-pw-2', 'new_password_confirm' => 'a-different-pw-2']], ['do' => 'reset_confirm', 'password' => 'a-new-password-1']]),
        ]);

        foreach ($results as $path => $r) {
            self::assertNull($r['error'], $path);
            self::assertSame([], $r['resets'], $path);
            self::assertFalse(password_verify('a-new-password-1', (string) $r['members'][1][0]['password']), $path . ': the old link set nothing');
            self::assertTrue(password_verify('a-different-pw-2', (string) $r['members'][1][0]['password']), $path);
        }
    }

    public function testKimLinksAreCancelledByAPasswordChangeOrAMove(): void
    {
        $approved = [self::KIM_RESET_SET, self::KIM_ENTRY, ['do' => 'kim_approve', 'entry' => 'one'], ['do' => 'use_mailed_link']];
        $results = $this->runScenarios([
            'admin sets a password' => self::kimScenario([...$approved, ['do' => 'kim_admin_edit', 'entry' => 'one', 'post' => ['email' => self::FAN, 'new_password' => 'a-different-pw-2', 'new_password_confirm' => 'a-different-pw-2']], ['do' => 'kim_reset_confirm', 'password' => 'a-new-password-1']]),
            'moved to another listing, same email' => self::kimScenario([...$approved, ['do' => 'kim_admin_edit', 'entry' => 'one', 'post' => ['email' => self::FAN, 'fanlisting_id' => '2']], ['do' => 'kim_reset_confirm', 'password' => 'a-new-password-1']]),
            'fan sets a password' => self::kimScenario([...$approved, ['do' => 'kim_sign_in', 'password' => 'a-password-1'], ['do' => 'kim_save', 'entries' => ['one'], 'post' => ['new_password' => 'a-different-pw-2', 'new_password_confirm' => 'a-different-pw-2']], ['do' => 'kim_reset_confirm', 'password' => 'a-new-password-1']]),
        ]);

        foreach ($results as $path => $r) {
            self::assertNull($r['error'], $path);
            self::assertSame(0, $r['kim_tokens'], $path);
            self::assertFalse(password_verify('a-new-password-1', (string) array_values($r['kim'])[0]['password']), $path . ': the old link set nothing');
        }
    }

    public function testEditingAKimEntryWithoutMovingItKeepsTheLink(): void
    {
        $r = $this->runOne(self::kimScenario([self::KIM_RESET_SET, self::KIM_ENTRY, ['do' => 'kim_approve', 'entry' => 'one'], ['do' => 'kim_admin_edit', 'entry' => 'one', 'post' => ['email' => self::FAN, 'name' => 'New Name']]]));

        self::assertNull($r['error']);
        self::assertSame(1, $r['kim_tokens']);
    }
}
