<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Addons\Kim\Controllers\KimUpdateController;
use Luster\Support\FormGuard;
use Luster\Tests\Unit\Support\RunsMemberAuthHarness;
use PHPUnit\Framework\TestCase;

/**
 * Thank-you messages, unit T2a: a KIM Update form caught by the spam trap ends exactly
 * like the real one (the same message, the same sign-in state afterwards), and changes
 * nothing and sends nothing. Before, a trapped sign-in said "updated" (the real one says
 * nothing) and a trapped save said nothing (the real one says what it did).
 */
final class KimTrapParityTest extends TestCase
{
    use RunsMemberAuthHarness;

    private const TRAP = [FormGuard::OLD_TRAP => 'https://spam.example/'];

    private const READ_KIM    = ['do' => 'read', 'sql' => 'SELECT * FROM lstr_kim_members ORDER BY id'];
    private const READ_RESETS = ['do' => 'read', 'sql' => 'SELECT * FROM lstr_kim_password_resets ORDER BY id'];

    /**
     * Two entries at a@x.test (listings 1 and 2), one password, a reset link waiting, signed
     * in; and someone else's address on listing 1. Every entry and reset link is read just
     * before the save and just after it.
     */
    private static function steps(array $save, bool $trapped): array
    {
        return ['layout' => 'owned', 'steps' => [
            ['do' => 'kim_entry', 'as' => 'one', 'name' => 'Fan A', 'url' => 'https://a.example/', 'password' => 'same-password-1'],
            ['do' => 'kim_entry', 'as' => 'two', 'listing' => 2, 'name' => 'Fan A', 'url' => 'https://a.example/two', 'password' => 'same-password-1'],
            ['do' => 'kim_entry', 'as' => 'taken', 'email' => 'taken@x.test', 'name' => 'Fan B', 'url' => 'https://b.example/', 'password' => 'other-password-1'],
            ['do' => 'kim_reset_token', 'entry' => 'one'],
            ['do' => 'kim_sign_in', 'password' => 'same-password-1'],
            self::READ_KIM,
            self::READ_RESETS,
            ['post' => ($save['post'] ?? []) + ($trapped ? self::TRAP : [])] + $save + ['do' => 'kim_save'],
            self::READ_KIM,
            self::READ_RESETS,
        ]];
    }

    /** @return array<string, array{0: array<string, mixed>, 1: string}> */
    public static function saves(): array
    {
        return [
            'a new name'              => [['entries' => ['one'], 'post' => ['new_name' => 'Renamed']], 'kim-updated'],
            'a new address'           => [['entries' => ['one', 'two'], 'post' => ['new_email' => 'new@x.test']], 'kim-email-changed'],
            'an address already used' => [['entries' => ['one'], 'post' => ['new_email' => 'taken@x.test', 'new_name' => 'Renamed']], 'kim-updated'],
            'one removed'             => [['removes' => ['one']], 'kim-updated'],
            'everything removed'      => [['removes' => ['one', 'two']], 'kim-removed'],
        ];
    }

    /** @param array<string, mixed> $save */
    #[\PHPUnit\Framework\Attributes\DataProvider('saves')]
    public function testATrappedSaveEndsLikeTheRealOneAndChangesNothing(array $save, string $action): void
    {
        $results = $this->runScenarios([
            'real'    => self::steps($save, false),
            'trapped' => self::steps($save, true),
        ]);
        $real    = $results['real'];
        $trapped = $results['trapped'];

        self::assertNull($real['error']);
        self::assertNull($trapped['error']);
        $at = count($real['flashes']) - 3; // the save, before the two reads after it
        self::assertSame($real['flashes'][$at], $trapped['flashes'][$at], 'the same messages');
        self::assertStringContainsString(
            (string) \Luster\Support\SuccessRenderer::render('', $action),
            (string) ($real['flashes'][$at]['lstr_flash_success_html:kim_update'] ?? ''),
            "the real save's message is {$action}",
        );
        self::assertSame($real['session_authed'] === [], $trapped['session_authed'] === [], 'signed out, or not, alike');
        self::assertSame([], $real['old_flashes'][$at], 'a real save takes the typed values back out');
        self::assertSame($real['old_flashes'][$at], $trapped['old_flashes'][$at], 'and so does a trapped one');

        [$kimBefore, $resetsBefore, $kimAfter, $resetsAfter] = $trapped['reads'];
        self::assertCount(3, $kimBefore);
        self::assertCount(1, $resetsBefore, 'a reset link was waiting');
        self::assertSame($kimBefore, $kimAfter, 'every entry just as it was: names, addresses, sites, passwords');
        self::assertSame($resetsBefore, $resetsAfter, 'the reset link still waiting');
        self::assertSame('', $trapped['mail'], 'nothing sent');
        self::assertNotSame('', $real['mail'] . json_encode($real['kim']), 'the real one did something');
    }

    /** Sent back with an error, both keep what was typed for the form to show again. */
    public function testATrappedSaveWithAnErrorKeepsWhatWasTypedLikeTheRealOne(): void
    {
        $save    = ['entries' => ['one'], 'post' => ['new_name' => 'Typed Name', 'new_url' => 'not a web address']];
        $results = $this->runScenarios([
            'real'    => self::steps($save, false),
            'trapped' => self::steps($save, true),
        ]);
        $at = count($results['real']['flashes']) - 3;

        self::assertNull($results['real']['error']);
        self::assertNotSame([], $results['real']['flashes'][$at], 'an error');
        self::assertSame($results['real']['flashes'][$at], $results['trapped']['flashes'][$at]);
        self::assertSame('Typed Name', $results['real']['old_flashes'][$at]['lstr_flash_old:kim_update']['new_name'] ?? null);
        self::assertSame($results['real']['old_flashes'][$at], $results['trapped']['old_flashes'][$at]);
    }

    public function testATrappedSignInShowsNoMessageLikeTheRealOne(): void
    {
        $results = $this->runScenarios([
            'real'    => ['layout' => 'owned', 'steps' => [
                ['do' => 'kim_entry', 'as' => 'one', 'password' => 'same-password-1'],
                ['do' => 'kim_sign_in', 'password' => 'same-password-1'],
            ]],
            'trapped' => ['layout' => 'owned', 'steps' => [
                ['do' => 'kim_entry', 'as' => 'one', 'password' => 'same-password-1'],
                ['do' => 'kim_sign_in', 'password' => 'same-password-1', 'post' => self::TRAP],
            ]],
        ]);

        self::assertSame([], end($results['real']['flashes']));
        self::assertSame([], end($results['trapped']['flashes']), 'no "updated" message any more');
        self::assertSame([], $results['trapped']['session_authed'], 'and not signed in');
    }

    /** @return array<string, array{0: bool, 1: string, 2: bool, 3: string}> */
    public static function actions(): array
    {
        return [
            'updated'                => [true, 'old@x.test', '', true, 'kim-updated'],
            'removed only'           => [false, 'old@x.test', '', false, 'kim-removed'],
            'a new address'          => [true, 'old@x.test', 'new@x.test', true, 'kim-email-changed'],
            'a new address wins'     => [true, 'old@x.test', 'new@x.test', false, 'kim-email-changed'],
            'the same address'       => [true, 'old@x.test', 'old@x.test', true, 'kim-updated'],
            'no update, no new address' => [false, 'old@x.test', 'new@x.test', true, 'kim-updated'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('actions')]
    public function testTheMessageItEndsWith(bool $updated, string $authed, string $newEmail, bool $stillReaches, string $action): void
    {
        self::assertSame($action, KimUpdateController::successAction($updated, $authed, $newEmail, $stillReaches));
    }
}
