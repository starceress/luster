<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Core\Captcha;
use Luster\Core\Config;
use Luster\Core\Database;
use Luster\Core\Request;
use Luster\Support\FormGuard;
use Luster\Support\FormQuestions;
use Luster\Tests\Unit\Support\TracingPdo;
use PDO;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * FormGuard: the trap with a name unique to each site, and the entry each form
 * shown gets in the session (the time check, and its question's answer).
 */
final class FormGuardTest extends TestCase
{
    private TracingPdo $pdo;
    private Database $db;
    private int $now = 1_800_000_000;

    protected function setUp(): void
    {
        $_SESSION  = [];
        $this->pdo = TracingPdo::memory();
        $this->pdo->exec('CREATE TABLE lstr_site_settings (setting_key TEXT NOT NULL PRIMARY KEY, setting_value TEXT NULL)');

        $cfg = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lstr_guard_cfg_' . uniqid('', true) . '.php';
        file_put_contents($cfg, '<?php return [];');
        $this->db = new Database(new Config($cfg));
        unlink($cfg);
        (new ReflectionProperty(Database::class, 'pdo'))->setValue($this->db, $this->pdo);
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
    }

    private function guard(?Database $db = null): FormGuard
    {
        return new FormGuard($db ?? $this->db, fn(): int => $this->now);
    }

    /** @param array<string,mixed> $post */
    private static function post(array $post): Request
    {
        return new Request([], $post, [], [], []);
    }

    private function storedSecret(): ?string
    {
        $value = $this->pdo->query("SELECT setting_value FROM lstr_site_settings WHERE setting_key = 'form_secret'")->fetchColumn();
        return $value === false ? null : (string) $value;
    }

    // ------------------------------------------------------------------
    // The secret
    // ------------------------------------------------------------------

    public function testTheSecretIsMadeOnceAndKept(): void
    {
        $name = $this->guard()->trapName();
        $secret = $this->storedSecret();
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', (string) $secret);

        self::assertSame($name, $this->guard()->trapName(), 'Another request gets the same name');
        self::assertSame($secret, $this->storedSecret(), 'and the secret stays as it was');
        self::assertCount(1, $this->pdo->statementsMatching('/INSERT OR IGNORE INTO lstr_site_settings/'), 'SQLite gets INSERT OR IGNORE, once');
    }

    public function testTwoFirstRequestsAtOnceAgreeOnWhicheverSecretLanded(): void
    {
        $theirs = str_repeat('ab', 32);
        // Another request stores its secret between this one's read and its insert.
        $this->pdo->beforeStatement = function (string $sql) use ($theirs): void {
            if (str_starts_with($sql, 'INSERT OR IGNORE INTO lstr_site_settings')) {
                $this->pdo->quiet("INSERT INTO lstr_site_settings (setting_key, setting_value) VALUES ('form_secret', '{$theirs}')");
                $this->pdo->beforeStatement = null;
            }
        };
        $mine = $this->guard()->trapName();

        self::assertSame($theirs, $this->storedSecret(), "Theirs wasn't overwritten");
        self::assertSame($mine, $this->guard()->trapName(), 'Both use it');
    }

    /** @return array<string, array{0: string}> */
    public static function badSecretProvider(): array
    {
        return ['too short' => ['abc123'], 'not hex' => [str_repeat('zz', 32)], 'blank' => ['']];
    }

    /** @dataProvider badSecretProvider */
    public function testASecretThatIsntRightThrows(string $stored): void
    {
        $this->pdo->exec("INSERT INTO lstr_site_settings (setting_key, setting_value) VALUES ('form_secret', '{$stored}')");
        $this->expectException(\RuntimeException::class);
        $this->guard()->trapName();
    }

    public function testASecretThatCantBeReadThrows(): void
    {
        $this->pdo->failOn = '/lstr_site_settings/';
        $this->expectException(\PDOException::class);
        $this->guard()->trapName();
    }

    // ------------------------------------------------------------------
    // The trap
    // ------------------------------------------------------------------

    public function testTheTrapNameIsWebsiteIshAndCantBeAFieldName(): void
    {
        $names = [];
        foreach (range(1, 40) as $i) {
            $this->pdo->exec('DELETE FROM lstr_site_settings');
            $name = $this->guard()->trapName();
            self::assertMatchesRegularExpression('/^[a-z]+(-[a-z]+)+-[1-9][0-9]$/', $name);
            self::assertDoesNotMatchRegularExpression('/^[a-zA-Z0-9_]+$/', $name, 'An additional field can only be letters, digits and underscores');
            $names[$name] = true;
        }
        self::assertGreaterThan(10, count($names), 'Different sites get different names');
    }

    public function testTheTrapCatchesItsOwnNameAndTheOldOne(): void
    {
        $guard = $this->guard();
        $name  = $guard->trapName();

        self::assertTrue($guard->isTrapped(self::post([$name => 'https://spam.test'])));
        self::assertTrue($guard->isTrapped(self::post([FormGuard::OLD_TRAP => 'x'])), 'A bot posting a remembered form');
        self::assertTrue($guard->isTrapped(self::post([$name => ['x']])));
        self::assertFalse($guard->isTrapped(self::post([$name => '', FormGuard::OLD_TRAP => ''])));
        self::assertFalse($guard->isTrapped(self::post(['name' => 'A Fan'])));
    }

    public function testTheTrapMarkupIsHiddenFromPeopleAndBrowsers(): void
    {
        $guard = $this->guard();
        self::assertSame(
            '<div style="display:none" aria-hidden="true"><input type="text" name="' . $guard->trapName() . '" tabindex="-1" autocomplete="off"></div>',
            $guard->trapField(),
        );
        $id = $guard->open('join', 4);
        self::assertSame($guard->trapField() . '<input type="hidden" name="_luster_form_id" value="' . $id . '">', $guard->fields($id));
    }

    // ------------------------------------------------------------------
    // The form's entry
    // ------------------------------------------------------------------

    /** Opens a form, then checks it $after seconds later. */
    private function sentAfter(int $after, string $formKey = 'join', int $scope = 4, ?string $checkKey = null, ?int $checkScope = null): ?string
    {
        $guard = $this->guard();
        $id    = $guard->open($formKey, $scope);
        $this->now += $after;
        return $guard->check(self::post([FormGuard::ID_FIELD => $id]), $checkKey ?? $formKey, $checkScope ?? $scope)->message;
    }

    public function testAFormSentAfterThreeSecondsOrMorePasses(): void
    {
        self::assertNull($this->sentAfter(3));
        self::assertNull($this->sentAfter(600));
        self::assertNull($this->sentAfter(86400), 'A day is the most');
    }

    public function testAFormSentTooSoonIsTurnedAwayWithTheQuickMessage(): void
    {
        self::assertSame(FormGuard::QUICK_MESSAGE, $this->sentAfter(2));
        self::assertSame(FormGuard::QUICK_MESSAGE, $this->sentAfter(0));
    }

    public function testAFormThatIsntRightForThisOneNeedsRefreshing(): void
    {
        self::assertSame(FormGuard::REFRESH_MESSAGE, $this->sentAfter(86401), 'Over a day');
        self::assertSame(FormGuard::REFRESH_MESSAGE, $this->sentAfter(10, 'join', 4, 'contact_listing'), 'Another form');
        self::assertSame(FormGuard::REFRESH_MESSAGE, $this->sentAfter(10, 'join', 4, 'join', 5), "Another listing's");
        self::assertSame(FormGuard::REFRESH_MESSAGE, $this->sentAfter(10, 'adopt', 0, 'adopt', 3), 'A collective form is scope 0, whichever listing was picked');

        $guard = $this->guard();
        self::assertSame(FormGuard::REFRESH_MESSAGE, $guard->check(self::post([]), 'join', 4)->message, 'No id (shown before the update)');
        self::assertSame(FormGuard::REFRESH_MESSAGE, $guard->check(self::post([FormGuard::ID_FIELD => 'made-up']), 'join', 4)->message);
        self::assertSame(FormGuard::REFRESH_MESSAGE, $guard->check(self::post([FormGuard::ID_FIELD => ['x']]), 'join', 4)->message);
    }

    public function testEachFormShownIsGoodForOneSend(): void
    {
        $guard = $this->guard();
        $id    = $guard->open('join', 4);
        $this->now += 10;
        $send  = self::post([FormGuard::ID_FIELD => $id]);

        self::assertTrue($guard->check($send, 'join', 4)->ok());
        self::assertSame(FormGuard::REFRESH_MESSAGE, $guard->check($send, 'join', 4)->message, 'Sent again');

        $quick = $guard->open('join', 4);
        $guard->check(self::post([FormGuard::ID_FIELD => $quick]), 'join', 4);
        $this->now += 10;
        self::assertSame(FormGuard::REFRESH_MESSAGE, $guard->check(self::post([FormGuard::ID_FIELD => $quick]), 'join', 4)->message, 'A failed send uses it up too');
    }

    public function testTwoTabsOfTheSameFormEachGoThroughInEitherOrder(): void
    {
        $guard = $this->guard();
        $first  = $guard->open('join', 4);
        $second = $guard->open('join', 4);
        $this->now += 5;

        self::assertNotSame($first, $second);
        self::assertTrue($guard->check(self::post([FormGuard::ID_FIELD => $second]), 'join', 4)->ok());
        self::assertTrue($guard->check(self::post([FormGuard::ID_FIELD => $first]), 'join', 4)->ok());
    }

    public function testOpenKeepsThirtyFormsAndDropsWhatsOld(): void
    {
        $_SESSION = ['captcha_join_answer' => 7, 'captcha_join_question' => '3 + 4', 'lstr_flash_old:join:4' => ['name' => 'A']];
        $guard = $this->guard();
        $stale = $guard->open('join', 4);
        $this->now += 86401;

        $ids = [];
        foreach (range(1, 31) as $i) {
            $ids[] = $guard->open('join', 4);
            $this->now++;
        }

        self::assertCount(FormGuard::MAX_FORMS, $_SESSION[FormGuard::SESSION_KEY]);
        self::assertArrayNotHasKey($stale, $_SESSION[FormGuard::SESSION_KEY], 'Over a day old');
        self::assertArrayNotHasKey($ids[0], $_SESSION[FormGuard::SESSION_KEY], 'The oldest past 30');
        self::assertArrayHasKey($ids[30], $_SESSION[FormGuard::SESSION_KEY]);
        self::assertArrayNotHasKey('captcha_join_answer', $_SESSION, "The math question's old slots go");
        self::assertArrayNotHasKey('captcha_join_question', $_SESSION);
        self::assertArrayHasKey('lstr_flash_old:join:4', $_SESSION, 'Nothing else is touched');
    }

    // ------------------------------------------------------------------
    // The question's answer, in the form's entry
    // ------------------------------------------------------------------

    /**
     * Shows a form with its question. This fixture has no questions table (Migration
     * 116 not run), so it's a built-in one, and its answers are kept normalised.
     *
     * @return array{0: string, 1: list<string>} The form's id and the answers kept for it
     */
    private function shownWithQuestion(FormGuard $guard, string $formKey = 'join', int $scope = 4): array
    {
        $id       = $guard->open($formKey, $scope);
        $question = Captcha::getQuestion($id, $scope, new FormQuestions($this->db));
        $builtIn  = array_column(FormQuestions::BUILT_IN, 'answers', 'question');
        self::assertArrayHasKey($question, $builtIn, 'A built-in question');
        $answers = $_SESSION[FormGuard::SESSION_KEY][$id]['answer'];
        self::assertSame($builtIn[$question], $answers, 'Its accepted answers');
        return [$id, $answers];
    }

    public function testTheRightAnswerPassesAndAWrongOneDoesnt(): void
    {
        $guard = $this->guard();
        [$id, $answers] = $this->shownWithQuestion($guard);
        [$id2, $answers2] = $this->shownWithQuestion($guard);
        $this->now += 5;

        $form = $guard->check(self::post([FormGuard::ID_FIELD => $id]), 'join', 4);
        self::assertTrue(Captcha::validate(' The ' . strtoupper(end($answers)) . '. ', $form), 'Matched the forgiving way');
        self::assertFalse(Captcha::validate('not it', $form));
        self::assertFalse(Captcha::validate('', $form));
        self::assertFalse(Captcha::validate('?', $form), 'Only punctuation is empty, and empty never matches');
        self::assertFalse(Captcha::validate(['x'], $form));
        self::assertFalse(Captcha::validate(str_repeat('a', 401), $form));

        $again = $guard->check(self::post([FormGuard::ID_FIELD => $id]), 'join', 4);
        self::assertFalse(Captcha::validate($answers[0], $again), 'One try per form shown');

        self::assertTrue(Captcha::validate($answers2[0], $guard->check(self::post([FormGuard::ID_FIELD => $id2]), 'join', 4)), 'The other tab kept its own question');
    }

    public function testAnAnswerKeptAsANumberIsntAccepted(): void
    {
        // An entry from before questions (Phase A kept the sum's answer as a number).
        $guard = $this->guard();
        $id    = $guard->open('join', 4);
        FormGuard::keepAnswer($id, 7);
        $this->now += 5;
        self::assertFalse(Captcha::validate('7', $guard->check(self::post([FormGuard::ID_FIELD => $id]), 'join', 4)));
    }

    public function testAnOldSlotAnswerIsntReadAnyMore(): void
    {
        $guard = $this->guard();
        $id    = $guard->open('join', 4);
        $_SESSION['captcha_join_answer'] = 7;
        $this->now += 5;
        self::assertFalse(Captcha::validate('7', $guard->check(self::post([FormGuard::ID_FIELD => $id]), 'join', 4)), 'A form with no question has no answer');
    }

    // ------------------------------------------------------------------
    // Preview mode
    // ------------------------------------------------------------------

    public function testPreviewModeKeepsNothing(): void
    {
        $guard = $this->guard();
        [$open] = $this->shownWithQuestion($guard); // a public form open in another tab
        $before = $_SESSION;

        [$id, $question] = FormGuard::preview(function () use ($guard): array {
            self::assertTrue(FormGuard::previewing());
            $id = $guard->open('join', 4);
            return [$id, Captcha::getQuestion($id, 4, new FormQuestions($this->db))];
        });

        self::assertSame(FormGuard::PREVIEW_ID, $id);
        self::assertContains($question, array_column(FormQuestions::BUILT_IN, 'question'), 'It still shows a question');
        self::assertSame($before, $_SESSION, 'No entry, no answer, and the open form is as it was');
        self::assertFalse(FormGuard::previewing());

        Captcha::getQuestion(FormGuard::PREVIEW_ID, 4, new FormQuestions($this->db));
        self::assertSame($before, $_SESSION, 'The preview id never has an entry');
        self::assertArrayHasKey($open, $_SESSION[FormGuard::SESSION_KEY]);
    }

    /** A fan's form waiting in another tab, and the admin's own session. */
    private function fanAndAdminSession(): array
    {
        $guard = $this->guard();
        [$open] = $this->shownWithQuestion($guard);
        $_SESSION += [
            'lstr_flash_error:join:4'           => 'Incorrect answer — please try again.',
            'lstr_flash_old:join:4'             => ['name' => 'Waiting Fan'],
            'lstr_flash_old_email:reset:4'      => 'fan@example.com',
            'lstr_flash_success_html:contact:4' => '<p>Sent!</p>',
            'lstr_embed_return_to'              => 'https://fans.test/join-page',
            'lstr_rules_agreed_4'               => true,
            'lstr_update_authed_4'              => 'fan@example.com',
            'lstr_update_formtoken_update_4'    => 'abc',
            'lstr_kim_update_authed'            => 'fan@example.com',
            'lstr_kim_update_entries'           => [1, 2],
            // The admin's: none of these is a public form's.
            'lstr_admin_id'                     => 1,
            'lstr_flash_error'                  => 'An admin message',
            'lstr_update_staging_dir'           => '/tmp/stage',
        ];
        return [$open, $_SESSION];
    }

    public function testAPreviewSeesNoneOfAFansFormsAndPutsThemBack(): void
    {
        [, $before] = $this->fanAndAdminSession();

        $seen = FormGuard::preview(static function (): array {
            $seen = $_SESSION;
            // What a real embed does: use up the messages, and set where to go back to.
            unset($_SESSION['lstr_flash_error:join:4'], $_SESSION['lstr_flash_old:join:4']);
            $_SESSION['lstr_embed_return_to']    = '/admin/embed-codes/preview?key=join';
            $_SESSION['lstr_flash_error:join:9'] = 'Left by the preview';
            $_SESSION['lstr_flash_success']      = 'An admin message set meanwhile';
            return $seen;
        });

        self::assertSame(['lstr_admin_id' => 1, 'lstr_flash_error' => 'An admin message', 'lstr_update_staging_dir' => '/tmp/stage'], $seen, 'The preview sees only the admin\'s');
        $after = $_SESSION;
        self::assertSame('An admin message set meanwhile', $after['lstr_flash_success'], "The admin's own changes stay");
        unset($after['lstr_flash_success']);
        ksort($before);
        ksort($after);
        self::assertSame($before, $after, "The fan's are back as they were, and nothing the preview left is");
    }

    public function testAPreviewThatThrowsOrHasOneInsideItStillPutsThemBack(): void
    {
        [, $before] = $this->fanAndAdminSession();

        try {
            FormGuard::preview(static function (): never {
                FormGuard::preview(static function (): void {
                    $_SESSION['lstr_embed_return_to'] = '/inner';
                });
                self::assertArrayNotHasKey('lstr_flash_old:join:4', $_SESSION, 'Still hidden after the inner preview');
                self::assertSame('/inner', $_SESSION['lstr_embed_return_to']);
                $_SESSION['lstr_flash_old:join:4'] = ['name' => 'Overwritten'];
                // Not a RuntimeException: PHPUnit's failed assertions are, and must get out.
                throw new \DomainException('broken template');
            });
        } catch (\DomainException) {
        }

        ksort($before);
        ksort($_SESSION);
        self::assertSame($before, $_SESSION);
        self::assertFalse(FormGuard::previewing());
    }

    public function testPreviewModeEndsEvenWhenThePreviewThrows(): void
    {
        try {
            FormGuard::preview(static function (): never {
                throw new \RuntimeException('broken template');
            });
            self::fail('It should have thrown');
        } catch (\RuntimeException $e) {
            self::assertSame('broken template', $e->getMessage());
        }
        self::assertFalse(FormGuard::previewing());
    }

    public function testAPreviewInsideAPreviewStaysOneUntilTheOuterEnds(): void
    {
        $guard = $this->guard();
        FormGuard::preview(function () use ($guard): void {
            FormGuard::preview(static fn(): bool => true);
            self::assertTrue(FormGuard::previewing(), 'Still on after the inner one');
            try {
                FormGuard::preview(static function (): never {
                    throw new \DomainException('inner');
                });
            } catch (\DomainException) {
            }
            self::assertTrue(FormGuard::previewing(), 'Still on after the inner one threw');
            self::assertSame(FormGuard::PREVIEW_ID, $guard->open('join', 4));
        });
        self::assertFalse(FormGuard::previewing());
        self::assertSame([], $_SESSION);
    }
}
