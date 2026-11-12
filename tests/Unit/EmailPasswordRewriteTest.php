<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Repositories\EmailTemplateRepo;
use Luster\Support\EmailPasswordReminder;
use Luster\Support\EmailPasswordRewrite;
use PHPUnit\Framework\TestCase;

final class EmailPasswordRewriteTest extends TestCase
{
    private const OLD_JOIN = "Hi {fan_name},\n\nHere are your membership details:\n  Name: {fan_name}\n  Country: {fan_country}\n  Password: {fan_password}\n\n"
        . "Your membership is currently in queue for approval.\n\n"
        . "Keep your password somewhere safe! If you ever need to reset your password, you can do so at: {reset_url}. If you need to update your information, you can do so at: {update_url}.\n\n-- {owner_name}";

    private const OLD_KIM = "Hi {kim_name},\n\n  Website: {kim_url}\n  Password: {kim_password}\n\n"
        . "Keep your password somewhere safe! If you ever need to reset it, you can do so at: {reset_url}. If you need to update your information, you can do so at: {kim_update_url}.\n\n-- {owner_name}";

    public function testASavedCopyOfTheOldJoinEmailReadsRight(): void
    {
        $s = EmailPasswordRewrite::suggest('join', 'Welcome!', self::OLD_JOIN);

        self::assertSame(
            "Hi {fan_name},\n\nHere are your membership details:\n  Name: {fan_name}\n  Country: {fan_country}\n\n"
            . "Your membership is currently in queue for approval.\n\n"
            . "If you ever need to reset your password, you can do so at: {reset_url}. If you need to update your information, you can do so at: {update_url}.\n\n-- {owner_name}",
            $s['body'],
        );
        self::assertSame(['Password: {fan_password}', 'Keep your password somewhere safe!'], $s['removed'], 'the owner is shown everything that goes');
    }

    public function testASavedKimSignUpEmailGetsTheWordsForItsShortLivedLink(): void
    {
        $s = EmailPasswordRewrite::suggest('kim_signup', 'Welcome!', self::OLD_KIM);

        self::assertSame(
            "Hi {kim_name},\n\n  Website: {kim_url}\n\n"
            . 'You can set or change your password here: {reset_url} It works for 3 days. After that, you can ask for a new one on the same page.'
            . " If you need to update your information, you can do so at: {kim_update_url}.\n\n-- {owner_name}",
            $s['body'],
        );
        self::assertSame(
            ['Password: {kim_password}', 'Keep your password somewhere safe! If you ever need to reset it, you can do so at: {reset_url}.'],
            $s['removed'],
            'the owner sees the old sentence go',
        );
    }

    public function testASavedKimSignUpEmailWithTodaysOldSentenceGetsItToo(): void
    {
        $body = "Hi {kim_name},\n\nYour password: {kim_password}\n\nIf you ever need to reset your password, you can do so at: {reset_url}. Bye.";
        $s    = EmailPasswordRewrite::suggest('kim_signup', 'Welcome!', $body);

        self::assertSame(
            "Hi {kim_name},\n\nYou can set or change your password here: {reset_url} It works for 3 days. After that, you can ask for a new one on the same page. Bye.",
            $s['body'],
        );
    }

    public function testTheJoinEmailKeepsIfYouEverNeedTo(): void
    {
        // Join's link is the Reset page itself, which never runs out.
        $s = EmailPasswordRewrite::suggest('join', 'Welcome!', str_replace('{kim_', '{fan_', self::OLD_KIM));

        self::assertStringContainsString('If you ever need to reset your password, you can do so at: {reset_url}.', $s['body']);
        self::assertStringNotContainsString('It works for 3 days', $s['body']);
    }

    public function testOnlyTheSentenceWithTheTokenGoes(): void
    {
        $s = EmailPasswordRewrite::suggest('join', 'Hi', "Welcome! Your password is {fan_password}. Update at {update_url}.\n\nBye");

        self::assertSame("Welcome! Update at {update_url}.\n\nBye", $s['body']);
    }

    public function testALabelOnTheLineAboveGoesWithIt(): void
    {
        $s = EmailPasswordRewrite::suggest('join', 'Hi', "Hello.\n\nYour password:\n{fan_password}\n\nBye");

        self::assertSame("Hello.\n\nBye", $s['body']);
    }

    public function testAnAddressWithDotsIsNotCutUp(): void
    {
        $s = EmailPasswordRewrite::suggest('join', 'Hi', "Go to https://fans.example.test/a.php and use {fan_password} there. Thanks.");

        self::assertSame('Thanks.', $s['body']);
    }

    public function testATokenInTheSubjectComesOutToo(): void
    {
        $s = EmailPasswordRewrite::suggest('join', 'Welcome! Your password is {fan_password}', 'Hello');

        self::assertSame('Welcome!', $s['subject']);
    }

    public function testASubjectIsNeverLeftBlankSoTheEmailStaysOn(): void
    {
        $s = EmailPasswordRewrite::suggest('join', '{fan_password}', 'Hello');

        self::assertSame(EmailTemplateRepo::defaultSubject('join'), $s['subject']);
    }

    public function testASubjectThatWasAlreadyBlankStaysBlank(): void
    {
        self::assertSame('', EmailPasswordRewrite::suggest('join', '', 'Your password: {fan_password}')['subject']);
    }

    public function testAnEmailThatWasOnlyThePasswordBecomesLustersOwn(): void
    {
        $s = EmailPasswordRewrite::suggest('join', 'Hi', '{fan_password}');

        self::assertSame(EmailTemplateRepo::defaultBody('join'), $s['body']);
    }

    public function testAFormsLineEndingsMakeNoDifference(): void
    {
        $s = EmailPasswordRewrite::suggest('join', 'Hi', str_replace("\n", "\r\n", self::OLD_JOIN));

        self::assertSame(EmailPasswordRewrite::suggest('join', 'Hi', self::OLD_JOIN)['body'], $s['body']);
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function emails(): array
    {
        return [
            'old join'        => ['join', self::OLD_JOIN],
            'old KIM'         => ['kim_signup', self::OLD_KIM],
            'twice on a line' => ['join', 'a {fan_password} b {fan_password}'],
            'both tokens'     => ['join', "{fan_password}\n{kim_password}\nkeep"],
            'no punctuation'  => ['join', 'your password is {fan_password} ok then'],
        ];
    }

    /** @dataProvider emails */
    public function testNoTokenIsEverLeftBehind(string $type, string $body): void
    {
        $s = EmailPasswordRewrite::suggest($type, 'Your password is {fan_password}', $body);

        self::assertFalse(EmailPasswordReminder::mentionsPassword($s['subject'] . $s['body']));
    }
}
