<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Repositories\EmailTemplateRepo;
use Luster\Support\TemplateCheck\CheckContext;
use Luster\Support\TemplateCheck\EmailCheck;
use Luster\Support\TemplateCheck\EmailReport;
use Luster\Support\TemplateCheck\Finding;
use Luster\Support\TemplateCheck\TemplateChecker;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The check of one email on the Emails page (EmailCheck::run()): the email that goes
 * out is checked, a switched-off one or one without a subject says what's sent
 * instead, and what's new since it was saved is marked. Which tokens each email fills
 * is EmailCheckPlacementTest's.
 */
final class EmailCheckTest extends TestCase
{
    // ---------------------------------------------------------------------
    // Which email goes out
    // ---------------------------------------------------------------------

    public function testAnEmailWithASubjectIsCheckedAsItIs(): void
    {
        $report = EmailCheck::run('join', CheckContext::LISTING, self::email('Welcome {fan_nme}', 'Hi'), self::email('Global', '{nope}'), null);

        self::assertSame(Finding::IN_BOX, $report->source);
        self::assertSame('', $report->note);
        self::assertSame(['unknown_token'], self::codes($report->subject));
        self::assertSame([], self::codes($report->body));
        self::assertSame(8, $report->subject[0]->start);
    }

    public function testASwitchedOffEmailSendsNothing(): void
    {
        $report = EmailCheck::run('join', CheckContext::LISTING, self::email('', '{nope}', false), self::email('Global', '{nope}'), null);

        self::assertNull($report->source);
        self::assertSame('This email is switched off, so nothing is sent.', $report->note);
        self::assertSame([], $report->subject);
        self::assertSame([], $report->body);
    }

    public function testAListingsEmailWithoutASubjectIsCheckedAsTheGlobalEmail(): void
    {
        $report = EmailCheck::run('join', CheckContext::LISTING, self::email(" \n", ''), self::email('Hi {fan_name}', "Line one\n{fan_nme}"), null);

        self::assertSame(Finding::IN_GLOBAL, $report->source);
        self::assertSame('This email\'s subject is empty, so this listing uses the Global email. This checks that one.', $report->note);
        self::assertSame([], $report->subject);
        self::assertSame(['unknown_token'], self::codes($report->body));

        $finding = $report->body[0]->toArray();
        self::assertSame(Finding::IN_GLOBAL, $finding['source']);
        self::assertNull($finding['start'], 'the Global email is not in the box, so there is nothing to show there');
        self::assertSame(2, $finding['line']);
    }

    public function testASwitchedOffGlobalEmailSendsNothingForTheListing(): void
    {
        $report = EmailCheck::run('join', CheckContext::LISTING, self::email('', ''), self::email('Hi', '{nope}', false), null);

        self::assertNull($report->source);
        self::assertSame('This email\'s subject is empty, so this listing uses the Global email, which is switched off: nothing is sent.', $report->note);
        self::assertSame([], $report->body);
    }

    /**
     * @return iterable<string, array{0: string, 1: string, 2: array{subject: string, body: string, enabled: bool}|null, 3: string}>
     */
    public static function builtInEmails(): iterable
    {
        yield 'a listing\'s, no Global email' => ['join', CheckContext::LISTING, null,
            'This email\'s subject is empty, so this listing gets Luster\'s own email. This checks that one.'];
        yield 'a listing\'s, a Global email without a subject' => ['join', CheckContext::LISTING, self::email(' ', '{nope}'),
            'This email\'s subject is empty, so this listing gets Luster\'s own email. This checks that one.'];
        yield 'Global' => ['join', CheckContext::GLOBAL, self::email('Not read here', '{nope}'),
            'This email\'s subject is empty, so listings without their own get Luster\'s own email. This checks that one.'];
        yield 'collective' => ['kim_signup', CheckContext::COLLECTIVE, null,
            'This email\'s subject is empty, so Luster sends its own email. This checks that one.'];
    }

    /**
     * @param array{subject: string, body: string, enabled: bool}|null $global
     */
    #[DataProvider('builtInEmails')]
    public function testAnEmailWithoutASubjectHandsOnToLustersOwn(string $type, string $scope, ?array $global, string $note): void
    {
        $report = EmailCheck::run($type, $scope, self::email('', ''), $global, null);

        self::assertSame(Finding::IN_BUILT_IN, $report->source);
        self::assertSame($note, $report->note);
    }

    public function testAnEmailThatIsOffByDefaultSendsNothingWithoutASubject(): void
    {
        foreach ([['affiliate_rejected', CheckContext::LISTING], ['affiliate_rejected', CheckContext::GLOBAL], ['adoption_rejected', CheckContext::COLLECTIVE]] as [$type, $scope]) {
            $report = EmailCheck::run($type, $scope, self::email('', ''), null, null);
            self::assertNull($report->source, $type);
            self::assertSame('This email\'s subject is empty, and Luster has no email of its own for this, so nothing is sent.', $report->note, $type);
        }
    }

    public function testABodyWithoutASubjectIsNotSent(): void
    {
        $unused = 'This text isn\'t sent: an email without a subject isn\'t used at all. Add a subject to send it.';

        $builtIn = EmailCheck::run('join', CheckContext::LISTING, self::email('', 'My own words'), null, null);
        self::assertSame(['email_body_unused'], self::codes($builtIn->body));
        self::assertSame(Finding::CHECK, $builtIn->body[0]->level);
        self::assertSame($unused, $builtIn->body[0]->message);

        $off = EmailCheck::run('join', CheckContext::LISTING, self::email('', 'My own words'), self::email('Hi', 'x', false), null);
        self::assertSame(['email_body_unused'], self::codes($off->body));

        $global = EmailCheck::run('join', CheckContext::LISTING, self::email('', 'My own words'), self::email('Hi', '{nope}'), null);
        self::assertSame(['email_body_unused', 'unknown_token'], self::codes($global->body));

        self::assertSame([], self::codes(EmailCheck::run('join', CheckContext::LISTING, self::email('', " \n"), null, null)->body));
    }

    public function testLustersOwnEmailsCheckClean(): void
    {
        $checked = 0;
        foreach (EmailTemplateRepo::TYPES as $type) {
            foreach ([CheckContext::LISTING, CheckContext::GLOBAL, CheckContext::COLLECTIVE] as $scope) {
                $offered = in_array($type, $scope === CheckContext::COLLECTIVE ? EmailTemplateRepo::COLLECTIVE_TYPES : EmailTemplateRepo::LISTING_TYPES, true);
                if (!$offered || in_array($type, EmailTemplateRepo::DISABLED_BY_DEFAULT, true)) {
                    continue;
                }
                $report = EmailCheck::run($type, $scope, self::email('', ''), null, null);
                self::assertSame(Finding::IN_BUILT_IN, $report->source, "{$type} ({$scope})");
                self::assertSame([], array_map(static fn(Finding $f): string => $f->message, [...$report->subject, ...$report->body]), "{$type} ({$scope})");
                $checked++;
            }
        }
        self::assertGreaterThanOrEqual(count(EmailTemplateRepo::TYPES) - 2, $checked);
    }

    /**
     * @return iterable<string, array{0: string, 1: string}>
     */
    public static function emailsOfOtherPages(): iterable
    {
        yield 'a collective email on a listing\'s page' => ['kim_signup', CheckContext::LISTING];
        yield 'a collective email on Global'           => ['collective_update', CheckContext::GLOBAL];
        yield 'a listing email on Collective'          => ['join', CheckContext::COLLECTIVE];
        yield 'a type no email has'                    => ['no_such_email', CheckContext::LISTING];
    }

    #[DataProvider('emailsOfOtherPages')]
    public function testAnEmailFromAnotherPageIsRefused(string $type, string $scope): void
    {
        $this->expectException(\InvalidArgumentException::class);
        EmailCheck::run($type, $scope, self::email('Hi', ''), null, null);
    }

    // ---------------------------------------------------------------------
    // What's in the email
    // ---------------------------------------------------------------------

    public function testTheLinkAnEmailIsForIsNeeded(): void
    {
        $reset = EmailCheck::run('reset', CheckContext::LISTING, self::email('Reset', 'Hi {fan_name}'), null, null);
        self::assertSame(['needs:reset_url'], self::codes($reset->body));
        self::assertSame(Finding::PROBLEM, $reset->body[0]->level);
        self::assertSame([], self::codes(EmailCheck::run('reset', CheckContext::LISTING, self::email('Reset: {reset_url}', 'Hi'), null, null)->body));

        $approve = EmailCheck::run('approve', CheckContext::LISTING, self::email('Approved', 'Hi'), null, null);
        self::assertSame(['needs:reset_url'], self::codes($approve->body));
        self::assertSame(Finding::CHECK, $approve->body[0]->level);

        foreach ([['kim_reset', 'needs:reset_url'], ['collective_update', 'needs:verify_url']] as [$type, $code]) {
            $report = EmailCheck::run($type, CheckContext::COLLECTIVE, self::email('Hi', 'Hi'), null, null);
            self::assertSame([$code], self::codes($report->body), $type);
        }
        self::assertSame([], self::codes(EmailCheck::run('join', CheckContext::LISTING, self::email('Hi', 'Hi'), null, null)->body));
    }

    public function testALinkTokenHasToBeWholeInOneBox(): void
    {
        // The subject and the body are filled one at a time, so the halves stay as typed.
        $cases = [
            ['reset', CheckContext::LISTING, '{reset_', 'url}', 'needs:reset_url'],
            ['kim_reset', CheckContext::COLLECTIVE, 'Reset {reset_', 'url}', 'needs:reset_url'],
            ['collective_update', CheckContext::COLLECTIVE, 'Update {verify_', 'url}', 'needs:verify_url'],
        ];
        foreach ($cases as [$type, $scope, $subject, $body, $code]) {
            self::assertContains($code, self::codes(EmailCheck::run($type, $scope, self::email($subject, $body), null, null)->body), $type);
            $token = '{' . substr($code, strlen('needs:')) . '}';
            self::assertNotContains($code, self::codes(EmailCheck::run($type, $scope, self::email('Hi', $token), null, null)->body), $type);
            self::assertNotContains($code, self::codes(EmailCheck::run($type, $scope, self::email($token, 'Hi'), null, null)->body), $type);
        }
    }

    public function testAnEmailListsAsManyFindingsAsATemplateDoes(): void
    {
        $limit = TemplateChecker::MAX_FINDINGS;

        $full = EmailCheck::run('join', CheckContext::LISTING, self::email('Hi', str_repeat('{z}', $limit)), null, null);
        self::assertCount($limit, $full->body);
        self::assertNotContains('too_many', self::codes($full->body));

        // As long as an email can be, every finding the same, saved that way too.
        $body   = str_repeat('{z}', intdiv(65535, 3));
        $report = EmailCheck::run('join', CheckContext::LISTING, self::email('Hi', $body), null, self::email('Hi', $body));
        self::assertCount($limit + 1, $report->body);
        self::assertSame(array_fill(0, $limit, 'unknown_token'), array_slice(self::codes($report->body), 0, $limit));
        self::assertSame('too_many', $report->body[$limit]->code);
        self::assertSame(Finding::TIP, $report->body[$limit]->level);
        self::assertSame(3 * ($limit - 1), $report->body[$limit - 1]->start);

        $subject = EmailCheck::run('join', CheckContext::LISTING, self::email(str_repeat('{z}', $limit + 1), 'Hi'), null, null);
        self::assertSame('too_many', $subject->subject[$limit]->code);
    }

    public function testAFindingPastTheCutIsNotNewWhenItMoves(): void
    {
        $limit  = TemplateChecker::MAX_FINDINGS;
        $saved  = self::email('Hi', str_repeat('{zz_a}', $limit) . '{zz_b}');
        $report = EmailCheck::run('join', CheckContext::LISTING, self::email('Hi', '{zz_b}' . str_repeat('{zz_a}', $limit)), null, $saved);
        self::assertSame('too_many', $report->body[$limit]->code);
        self::assertSame([], array_values(array_filter($report->body, static fn(Finding $f): bool => $f->new)));

        // In the subject too, and one more past the cut is new only where it's listed.
        $subject = EmailCheck::run('join', CheckContext::LISTING, self::email(str_repeat('{zz_a}', $limit + 1), 'Hi'), null, self::email(str_repeat('{zz_a}', $limit - 1), 'Hi'));
        self::assertSame(
            [$limit - 1 => 'unknown_token', $limit => 'too_many'],
            array_map(static fn(Finding $f): string => $f->code, array_filter($subject->subject, static fn(Finding $f): bool => $f->new)),
        );
    }

    public function testATokenThatIsAlwaysEmptyIsSaidOnce(): void
    {
        $report = EmailCheck::run('approve', CheckContext::LISTING, self::email('Hi', "{reset_url}\n{fan_password} {fan_password}"), null, null);

        self::assertSame(['email_empty_token'], self::codes($report->body));
        self::assertSame(Finding::CHECK, $report->body[0]->level);
        self::assertSame('{fan_password} is always empty in this email, so nothing shows where it is.', $report->body[0]->message);
    }

    public function testSomeTokensAreOnlyEmptyAtTheCollectiveScope(): void
    {
        $email = self::email('Code for {listing_subject}', 'x');

        self::assertSame([], self::codes(EmailCheck::run('notify_code', CheckContext::LISTING, $email, null, null)->subject));
        self::assertSame(['email_empty_token'], self::codes(EmailCheck::run('notify_code', CheckContext::COLLECTIVE, $email, null, null)->subject));
    }

    public function testAnEmailedPasswordIsATip(): void
    {
        $join = EmailCheck::run('join', CheckContext::LISTING, self::email('Hi', 'Your password: {fan_password}'), null, null);
        self::assertSame(['token_tip'], self::codes($join->body));
        self::assertSame(Finding::TIP, $join->body[0]->level);
        self::assertStringStartsWith('{fan_password} still works, but it isn\'t recommended', $join->body[0]->message);

        $kim = EmailCheck::run('kim_signup', CheckContext::COLLECTIVE, self::email('Hi', '{kim_password}'), null, null);
        self::assertSame(['token_tip'], self::codes($kim->body));
    }

    public function testHtmlIsATipOnceAnEmail(): void
    {
        $report = EmailCheck::run('join', CheckContext::LISTING, self::email('Hi', "<p>Hello</p>\n<br>\nIf a < b"), null, null);
        self::assertSame(['email_html'], self::codes($report->body));
        self::assertSame(Finding::TIP, $report->body[0]->level);
        self::assertSame('Emails go out as plain text, so HTML such as <p> shows exactly as typed.', $report->body[0]->message);

        $long = EmailCheck::run('join', CheckContext::LISTING, self::email('Hi', '<strong class="' . str_repeat('a', 60) . '">x'), null, null);
        self::assertSame(
            'Emails go out as plain text, so HTML such as <strong class="' . str_repeat('a', 22) . '... shows exactly as typed.',
            $long->body[0]->message,
        );

        self::assertSame(['email_html'], self::codes(EmailCheck::run('join', CheckContext::LISTING, self::email('Hi', 'a <!-- note --> b'), null, null)->body));
        self::assertSame([], self::codes(EmailCheck::run('join', CheckContext::LISTING, self::email('Hi', 'a < b > c, <3'), null, null)->body));
        // An address in angle brackets isn't a tag.
        self::assertSame([], self::codes(EmailCheck::run('join', CheckContext::LISTING, self::email('Hi', 'Write to <owner@example.com> or <https://example.com>'), null, null)->body));
    }

    public function testBlocksGoOutAsTyped(): void
    {
        $report = EmailCheck::run('join', CheckContext::LISTING, self::email('Hi', '{if_fan_url}{fan_url}{/if_fan_url} {each_member}'), null, null);

        self::assertSame(['email_block', 'email_block', 'email_block'], self::codes($report->body));
        self::assertSame('Emails can\'t show or hide parts, so {if_fan_url} goes out exactly as typed.', $report->body[0]->message);
    }

    public function testAMistypedTokenIsToldWhatItMeant(): void
    {
        $report = EmailCheck::run('join', CheckContext::LISTING, self::email('Hi', "{fan_nme}\n{applicant_message}\n\$\$fanlisting_title\$\$\n{password}"), null, null);

        self::assertSame([
            'Did you mean {fan_name}?',
            '{applicant_message} is filled in other emails, but not in this one.',
            'Did you mean {listing_title}?',
            'Did you mean {fan_password}?',
        ], array_map(static fn(Finding $f): ?string => $f->suggestion, self::sorted($report->body)));
        self::assertSame(['unknown_token'], array_values(array_unique(self::codes($report->body))));

        // Enthusiast's $$password$$ was the password, which Luster's reset link replaces.
        $reset = EmailCheck::run('reset', CheckContext::LISTING, self::email('Hi', '{reset_url} $$password$$'), null, null);
        self::assertSame('Did you mean {reset_url}?', $reset->body[0]->suggestion);
    }

    // ---------------------------------------------------------------------
    // New since saved
    // ---------------------------------------------------------------------

    public function testOnlyWhatTheSavedEmailDidNotHaveIsNew(): void
    {
        $saved = self::email('Hi {fan_nme}', '{nope}');

        $same = EmailCheck::run('join', CheckContext::LISTING, $saved, null, $saved);
        self::assertSame([false, false], self::news($same));

        $more = EmailCheck::run('join', CheckContext::LISTING, self::email('Hi {fan_nme}', "{nope}\n{nope} {other}"), null, $saved);
        self::assertSame([false, false, true, true], self::news($more));

        $fresh = EmailCheck::run('join', CheckContext::LISTING, $saved, null, null);
        self::assertSame([true, true], self::news($fresh), 'nothing saved: Luster\'s own email was sent, which has none of these');
    }

    public function testSwitchingAnEmailOnMarksWhatItSends(): void
    {
        $email = self::email('Hi', '{nope}');

        self::assertSame([true], self::news(EmailCheck::run('join', CheckContext::LISTING, $email, null, self::email('Hi', '{nope}', false))));
    }

    // ---------------------------------------------------------------------

    /** @return array{subject: string, body: string, enabled: bool} */
    private static function email(string $subject, string $body, bool $enabled = true): array
    {
        return ['subject' => $subject, 'body' => $body, 'enabled' => $enabled];
    }

    /**
     * @param list<Finding> $findings
     * @return list<string>
     */
    private static function codes(array $findings): array
    {
        return array_map(static fn(Finding $f): string => $f->code, $findings);
    }

    /**
     * In the order they're written, which the report keeps within one level.
     *
     * @param list<Finding> $findings
     * @return list<Finding>
     */
    private static function sorted(array $findings): array
    {
        usort($findings, static fn(Finding $a, Finding $b): int => ($a->offset ?? -1) <=> ($b->offset ?? -1));
        return $findings;
    }

    /** @return list<bool> */
    private static function news(EmailReport $report): array
    {
        return array_map(static fn(Finding $f): bool => $f->new, [...$report->subject, ...$report->body]);
    }
}
