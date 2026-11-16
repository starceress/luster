<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Controllers\Public\UpdateController;
use Luster\Support\SuccessRenderer;
use Luster\Tests\Unit\Support\RunsMemberAuthHarness;
use PHPUnit\Framework\TestCase;

/**
 * A listing's Success Message, through the real public forms: the listing's own
 * message, else the Global one, else Luster's built-in one, the same on a real
 * request and on one the spam trap caught (and on a reset request that was blocked
 * or rate limited). The collective's forms keep Luster's own message.
 */
final class ListingSuccessMessageTest extends TestCase
{
    use RunsMemberAuthHarness;

    private const MOON     = ['listing' => 1, 'email' => 'a@x.test', 'name' => 'Fan A', 'url' => 'https://a.test/', 'added' => '2020-01-01'];
    private const PASSWORD = 'A-Long-Enough-Password-1';
    private const SUCCESS  = 'lstr_flash_success_html:m1';
    private const ERROR    = 'lstr_flash_error:m1';
    private const TRAP     = ['website_confirm' => 'x'];

    /** A message with a part for every listing moment, each saying which it is. */
    private const MESSAGE = '{if_joined_pending}<p>J {fan_name} {listing_title}</p>{/if_joined_pending}'
        . '{if_updated}<p>U {listing_title}</p>{/if_updated}'
        . '{if_updated_pending}<p>H {listing_title}</p>{/if_updated_pending}'
        . '{if_removed}<p>R {listing_title}</p>{/if_removed}'
        . '{if_reset_sent}<p>S {listing_title}</p>{/if_reset_sent}'
        . '{if_reset_done}<p>D {listing_url}</p>{/if_reset_done}'
        . '{if_code_submitted}<p>C {listing_title}</p>{/if_code_submitted}'
        . '{if_adopt_submitted}<p>A {listing_title}</p>{/if_adopt_submitted}';

    private static function own(string $message, int $listing = 1): array
    {
        return ['do' => 'sql', 'sql' => "UPDATE lstr_fanlisting_settings SET success_template = '{$message}' WHERE fanlisting_id = {$listing}"];
    }

    private static function global(string $message): array
    {
        return ['do' => 'site_setting', 'key' => 'listing_default_success_template', 'value' => $message];
    }

    /** What the last step left for the fan to see. */
    private static function shown(array $r, string $key = self::SUCCESS): ?string
    {
        $last = $r['flashes'][array_key_last($r['flashes'])];
        return $last[$key] ?? null;
    }

    /**
     * Each listing moment: the scenario's settings, its steps, and what MESSAGE draws.
     *
     * @return array<string, array{array<string, mixed>, list<array<string, mixed>>, string}>
     */
    private static function moments(): array
    {
        $signedIn = ['do' => 'signed_in'];
        return [
            'joined-pending'  => [[], [['do' => 'join', 'email' => 'new@x.test']], '<p>J Joined Fan Moon FL</p>'],
            'updated'         => [[], [$signedIn, ['do' => 'submit', 'post' => ['new_name' => 'New Name']]], '<p>U Moon FL</p>'],
            'updated-pending' => [['queue_updates' => true], [$signedIn, ['do' => 'submit', 'post' => ['new_name' => 'New Name']]], '<p>H Moon FL</p>'],
            'password only'   => [['queue_updates' => true], [$signedIn, ['do' => 'submit', 'post' => ['new_password' => self::PASSWORD, 'new_password_confirm' => self::PASSWORD]]], '<p>U Moon FL</p>'],
            'removed'         => [[], [$signedIn, ['do' => 'submit', 'post' => ['delete_membership' => '1']]], '<p>R Moon FL</p>'],
            'reset-sent'      => [[], [['do' => 'reset_request']], '<p>S Moon FL</p>'],
            'reset-done'      => [[], [['do' => 'reset_token'], ['do' => 'reset_confirm', 'password' => self::PASSWORD]], '<p>D https://fans.test/fl_moon/</p>'],
            'code-submitted'  => [[], [['do' => 'codes']], '<p>C Moon FL</p>'],
            'adopt-submitted' => [[], [['do' => 'adopt']], '<p>A Moon FL</p>'],
        ];
    }

    public function testEveryListingFormShowsTheListingsOwnMessage(): void
    {
        $scenarios = [];
        foreach (self::moments() as $name => [$settings, $steps]) {
            $scenarios[$name] = $settings + ['layout' => 'owned', 'members' => [self::MOON], 'steps' => [
                self::global('<p>The global one</p>'),
                self::own(self::MESSAGE),
                ...$steps,
            ]];
        }
        foreach ($this->runScenarios($scenarios) as $name => $r) {
            self::assertNull($r['error'], $name . ': ' . (string) $r['error']);
            self::assertSame(self::moments()[$name][2], self::shown($r), $name);
        }
    }

    public function testWithNoMessageOfItsOwnEveryListingFormShowsTheGlobalOne(): void
    {
        $scenarios = [];
        foreach (self::moments() as $name => [$settings, $steps]) {
            $scenarios[$name] = $settings + ['layout' => 'enth', 'members' => [self::MOON], 'steps' => [self::global(self::MESSAGE), ...$steps]];
        }
        foreach ($this->runScenarios($scenarios) as $name => $r) {
            self::assertNull($r['error'], $name . ': ' . (string) $r['error']);
            self::assertSame(self::moments()[$name][2], self::shown($r), $name);
        }
    }

    public function testWithNeitherEveryListingFormShowsLustersOwnMessage(): void
    {
        $scenarios = [];
        foreach (self::moments() as $name => [$settings, $steps]) {
            $scenarios[$name] = $settings + ['layout' => 'owned', 'members' => [self::MOON], 'steps' => $steps];
        }
        foreach ($this->runScenarios($scenarios) as $name => $r) {
            $action = $name === 'password only' ? 'updated' : $name;
            self::assertSame(SuccessRenderer::defaultTemplate($action), self::shown($r), $name);
        }
    }

    /** Another listing's message, or a moment the message says nothing for, never shows. */
    public function testOnlyThisListingsMessageAndOnlyTheMomentsItFills(): void
    {
        $r = $this->runScenarios([
            'other listing' => ['layout' => 'owned', 'members' => [self::MOON], 'steps' => [
                self::own('<p>Sun only</p>', 2),
                ['do' => 'join', 'email' => 'new@x.test'],
            ]],
            'blank part' => ['layout' => 'owned', 'members' => [self::MOON], 'steps' => [
                self::own('{if_joined_pending}<p>Joined!</p>{/if_joined_pending}{if_updated}<p>&nbsp;</p>{/if_updated}'),
                ['do' => 'signed_in'],
                ['do' => 'submit', 'post' => ['new_name' => 'New Name']],
            ]],
        ]);
        self::assertSame(SuccessRenderer::defaultTemplate('joined-pending'), self::shown($r['other listing']));
        self::assertSame(SuccessRenderer::defaultTemplate('updated'), self::shown($r['blank part']));
    }

    // -----------------------------------------------------------------------
    // The spam trap shows what a real request would
    // -----------------------------------------------------------------------

    public function testAJoinCodeDonationOrAdoptionCaughtByTheTrapShowsTheRealMessage(): void
    {
        $forms = [
            'join'  => ['do' => 'join', 'email' => 'new@x.test'],
            'codes' => ['do' => 'codes'],
            'adopt' => ['do' => 'adopt'],
        ];
        $scenarios = [];
        foreach ($forms as $form => $step) {
            foreach (['real' => [], 'trapped' => self::TRAP] as $how => $post) {
                $scenarios[$form . ' ' . $how] = ['layout' => 'owned', 'members' => [self::MOON], 'steps' => [
                    self::own(self::MESSAGE),
                    $step + ['post' => $post],
                ]];
            }
        }
        $r = $this->runScenarios($scenarios);
        foreach (array_keys($forms) as $form) {
            self::assertNotNull(self::shown($r[$form . ' real']), $form);
            self::assertSame(self::shown($r[$form . ' real']), self::shown($r[$form . ' trapped']), $form);
        }
        self::assertSame([], $r['codes trapped']['codes']);
        self::assertSame([], $r['adopt trapped']['adoptions']);
        self::assertCount(1, $r['join trapped']['members'][1], 'nobody joined');
    }

    /**
     * A reset request never says whether the address was found, so a found address, an
     * unknown one, a blocked one, a rate-limited request and a trapped one all show the
     * same message.
     */
    public function testEveryResetRequestShowsTheSameMessage(): void
    {
        $request = ['do' => 'reset_request'];
        $cases   = [
            'found'        => [$request],
            'not found'    => [$request + ['email' => 'nobody@x.test']],
            'blocked'      => [['do' => 'sql', 'sql' => "INSERT INTO lstr_blacklist (pattern) VALUES ('a@x.test')"], $request],
            'rate limited' => [['do' => 'sql', 'sql' => "INSERT INTO lstr_rate_limits (identifier, action, attempts, blocked_until) VALUES ('127.0.0.1', 'public_reset', 5, '2099-01-01 00:00:00')"], $request],
            'trapped'      => [$request + ['post' => self::TRAP]],
        ];
        $scenarios = [];
        foreach ($cases as $name => $steps) {
            $scenarios[$name] = ['layout' => 'owned', 'members' => [self::MOON], 'steps' => [self::own(self::MESSAGE), ...$steps]];
        }
        $results = $this->runScenarios($scenarios);
        foreach ($results as $name => $r) {
            self::assertSame('<p>S Moon FL</p>', self::shown($r), $name);
        }
        // The found address got its link and the trapped request, for that same address, didn't.
        self::assertStringContainsString('a@x.test', $results['found']['mail'], 'the found address was sent a link');
        self::assertSame('', $results['trapped']['mail'], 'the trapped request sent nothing');
    }

    /**
     * Update's trap is checked where the real request would start writing, so a caught
     * request gets the same moment as a real one: saved, held, a new password alone, or
     * removed. Signed in through the session, or with only the form's token.
     *
     * @return array<string, array{array<string, mixed>, array<string, string>, string}>
     */
    public static function updates(): array
    {
        $password = ['new_password' => self::PASSWORD, 'new_password_confirm' => self::PASSWORD];
        $cases = [
            'saved'         => [[], ['new_name' => 'New Name'], '<p>U Moon FL</p>'],
            'held'          => [['queue_updates' => true], ['new_name' => 'New Name'], '<p>H Moon FL</p>'],
            'password only' => [['queue_updates' => true], $password, '<p>U Moon FL</p>'],
            'removed'       => [[], ['delete_membership' => '1'], '<p>R Moon FL</p>'],
        ];
        $out = [];
        foreach ($cases as $name => $case) {
            $out[$name . ', session']      = [...$case, false];
            $out[$name . ', token only']   = [...$case, true];
        }
        return $out;
    }

    /**
     * @dataProvider updates
     * @param array<string, mixed>  $settings
     * @param array<string, string> $post
     */
    public function testAnUpdateCaughtByTheTrapShowsTheRealMoment(array $settings, array $post, string $expected, bool $tokenOnly): void
    {
        $steps = static function (array $post) use ($tokenOnly): array {
            $submit = ['do' => 'submit', 'post' => $post, 'use_token' => $tokenOnly];
            return [
                self::own(self::MESSAGE),
                ['do' => 'signed_in'],
                ...($tokenOnly ? [['do' => 'lose_session']] : []),
                $submit,
                $submit, // the same request again
            ];
        };
        $r = $this->runScenarios([
            'real'    => $settings + ['layout' => 'owned', 'members' => [self::MOON], 'steps' => $steps($post)],
            'trapped' => $settings + ['layout' => 'owned', 'members' => [self::MOON], 'steps' => $steps($post + self::TRAP)],
        ]);
        $first = static fn(array $r): array => $r['flashes'][array_key_last($r['flashes']) - 1];
        $again = static fn(array $r): array => $r['flashes'][array_key_last($r['flashes'])];

        self::assertNull($r['trapped']['error'], (string) $r['trapped']['error']);
        self::assertSame($expected, $first($r['real'])[self::SUCCESS] ?? null, 'real');
        self::assertSame($first($r['real']), $first($r['trapped']), 'the trapped request is answered like the real one');

        // Nothing written for the trapped one, and its sign-in is used up.
        $trapped = $r['trapped'];
        self::assertSame('Fan A', $trapped['members'][1][0]['name'] ?? null);
        self::assertTrue(password_verify('a-password-1', (string) $trapped['members'][1][0]['password']), 'the old password still works');
        self::assertSame([], $trapped['queue']);
        self::assertSame('', $trapped['mail']);
        self::assertSame([], array_filter($trapped['session_authed'], static fn(string $k): bool => str_contains($k, 'authed')));
        if ($tokenOnly) {
            $used = array_filter($trapped['form_tokens'], static fn(array $t): bool => $t['used_at'] !== null);
            self::assertCount(1, $used, 'the form token is used');
        }

        // Sent again: a trapped request can't be replayed any more than a real one. The
        // session sign-in is gone and a used form token can't be looked up, so both say
        // nothing, the removal included (where the real member is gone and the trapped
        // one's is still there).
        self::assertSame($again($r['real']), $again($r['trapped']), 'the same request again');
        self::assertSame([], $again($r['trapped']), 'no sign-in left: nothing to show');
    }

    /** The trap is no longer a way to tell: everything before the first write is checked the same. */
    public function testAnUpdateCaughtByTheTrapGetsTheSameRefusalsAsARealOne(): void
    {
        $cases = [
            'no sign-in'           => [['do' => 'submit', 'post' => ['new_name' => 'New Name']]],
            'a stale sign-in'      => [['do' => 'signed_in'], ['do' => 'sql', 'sql' => "UPDATE fl_moon SET password = 'changed' WHERE email = 'a@x.test'"], ['do' => 'submit', 'post' => ['new_name' => 'New Name']]],
            'a bad new address'    => [['do' => 'signed_in'], ['do' => 'submit', 'post' => ['new_email' => 'not an address']]],
            'passwords that differ' => [['do' => 'signed_in'], ['do' => 'submit', 'post' => ['new_password' => self::PASSWORD, 'new_password_confirm' => 'different']]],
        ];
        $scenarios = [];
        foreach ($cases as $name => $steps) {
            foreach (['real' => [], 'trapped' => self::TRAP] as $how => $trap) {
                $last = array_pop($steps);
                // array_replace, not +: the step already has a post, and + would keep it as it was.
                $submit = array_replace($last, ['post' => $last['post'] + $trap]);
                self::assertSame($how === 'trapped', array_intersect_assoc(self::TRAP, $submit['post']) === self::TRAP, $name . ' ' . $how . ': the trap field is sent only when trapped');
                $scenarios[$name . ' ' . $how] = ['layout' => 'owned', 'members' => [self::MOON], 'steps' => [
                    self::own(self::MESSAGE),
                    ...$steps,
                    $submit,
                ]];
                $steps[] = $last;
            }
        }
        $r = $this->runScenarios($scenarios);
        foreach (array_keys($cases) as $name) {
            $real    = $r[$name . ' real']['flashes'][array_key_last($r[$name . ' real']['flashes'])];
            $trapped = $r[$name . ' trapped']['flashes'][array_key_last($r[$name . ' trapped']['flashes'])];
            self::assertArrayNotHasKey(self::SUCCESS, $real, $name);
            self::assertSame($real, $trapped, $name);
            if ($name === 'no sign-in') {
                self::assertSame([], $real, 'nothing to show without a sign-in');
            } else {
                self::assertArrayHasKey(self::ERROR, $real, $name);
            }
        }
    }

    public function testSuccessActionPicksTheMomentWithoutWriting(): void
    {
        self::assertSame('removed', UpdateController::successAction(true, true, ['name' => 'x']));
        self::assertSame('updated-pending', UpdateController::successAction(false, true, ['name' => 'x']));
        self::assertSame('updated', UpdateController::successAction(false, true, []), 'a password alone is never held');
        self::assertSame('updated', UpdateController::successAction(false, false, ['name' => 'x']));
    }

    // -----------------------------------------------------------------------
    // The collective's forms keep Luster's own message
    // -----------------------------------------------------------------------

    public function testTheCollectivesCodeDonationAndAdoptionFormsKeepLustersOwnMessage(): void
    {
        $scenarios = [];
        foreach (['codes' => ['do' => 'codes', 'listing' => 0], 'adopt' => ['do' => 'adopt_collective']] as $form => $step) {
            foreach (['real' => [], 'trapped' => self::TRAP] as $how => $post) {
                $scenarios[$form . ' ' . $how] = ['layout' => 'owned', 'members' => [self::MOON], 'steps' => [
                    self::global(self::MESSAGE),
                    self::own(self::MESSAGE),
                    $step + ['post' => $post],
                ]];
            }
        }
        $r = $this->runScenarios($scenarios);
        // The collective adoption form flashes under its own name, whatever the page's form is called.
        $keys = ['codes' => self::SUCCESS, 'adopt' => 'lstr_flash_success_html:adopt_collective'];
        foreach (['codes' => 'code-submitted', 'adopt' => 'adopt-submitted'] as $form => $action) {
            self::assertNull($r[$form . ' real']['error'], (string) $r[$form . ' real']['error']);
            self::assertSame(SuccessRenderer::defaultTemplate($action), self::shown($r[$form . ' real'], $keys[$form]), $form);
            self::assertSame(SuccessRenderer::defaultTemplate($action), self::shown($r[$form . ' trapped'], $keys[$form]), $form);
        }
        self::assertCount(1, $r['codes real']['codes'], 'a real collective donation went through');
        self::assertCount(1, $r['adopt real']['adoptions'], 'a real collective application went through');
        self::assertSame([], $r['codes trapped']['codes'], 'the trapped collective donation was caught');
        self::assertSame([], $r['adopt trapped']['adoptions'], 'the trapped collective application was caught');
    }
}
