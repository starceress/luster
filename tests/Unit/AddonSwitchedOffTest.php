<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Tests\Unit\Support\RunsMemberAuthHarness;
use PHPUnit\Framework\TestCase;

/**
 * Disable on the Add-ons page switches an add-on off on the owner's site too. Its
 * snippets print nothing and give back nothing, and a form sent to one (or straight
 * to its controller) saves nothing, emails nothing and uses nothing up. Nothing is
 * deleted, so switching it back on brings everything back.
 *
 * Runs the real snippets and controllers through member-auth-harness.php. A form is
 * opened while the add-on is on (its token, entry and question are real), then the
 * add-on is switched off and the form sent. The same send with the add-on left on
 * is the control: it goes through, so the switched-off case can't pass just because
 * the form was broken anyway. A snippet answers a form it handles with a redirect
 * and exit(), which ends the harness run, so those scenarios run on their own and
 * come back marked "exited" (the redirect itself is checked over HTTP, in the
 * real-database check, since PHP's command line doesn't show the Location header).
 */
final class AddonSwitchedOffTest extends TestCase
{
    use RunsMemberAuthHarness;

    /** What a fan types into the collective adoption form; the rest comes from the form drawn. */
    private const ADOPTER = ['listing_id' => '1', 'name' => 'Adopter', 'email' => 'adopter@x.test', 'url' => '', 'message' => 'Pick me', 'captcha_answer' => '7'];

    private const KIM_PASSWORD     = 'one-password-1';
    private const KIM_NEW_PASSWORD = 'chosen-by-fan-a-99';

    /** An approved KIM entry at a@x.test in listing 1. */
    private const KIM_ENTRY = ['do' => 'kim_entry', 'as' => 'mine', 'name' => 'Fan A', 'password' => self::KIM_PASSWORD];

    /** @param list<array<string, mixed>> $steps */
    private static function scenario(array $steps): array
    {
        return [
            'layout'        => 'owned',
            'owner_notices' => true,
            'owner_email'   => 'contact-email@x.test',
            'steps'         => [['do' => 'admin_user'], ...$steps],
        ];
    }

    // -------------------------------------------------------------------------
    // Adoption
    // -------------------------------------------------------------------------

    public function testTheAdoptionSnippetShowsNothingWhileSwitchedOff(): void
    {
        $r = $this->runOne(self::scenario([
            ['do' => 'addon_off', 'key' => 'Adoption'],
            ['do' => 'embed', 'embed' => 'adopt'],
            ['do' => 'embed', 'embed' => 'adopt', 'echo' => true],
        ]));

        self::assertNull($r['error']);
        self::assertSame('', $r['embeds'][0]['html'], 'Given back to a page that uses $luster_return');
        self::assertSame('', $r['embeds'][1]['printed'], 'Printed on a page that lets it echo');
    }

    public function testSwitchingAdoptionBackOnBringsTheFormBack(): void
    {
        $r = $this->runOne(self::scenario([
            ['do' => 'embed', 'embed' => 'adopt'],
            ['do' => 'addon_off', 'key' => 'Adoption'],
            ['do' => 'addon_on', 'key' => 'Adoption'],
            ['do' => 'embed', 'embed' => 'adopt', 'echo' => true],
        ]));

        self::assertNull($r['error']);
        self::assertStringContainsString('<form', $r['embeds'][0]['html'], 'On: the form shows');
        self::assertStringContainsString('<form', $r['embeds'][1]['printed'], 'Back on: the form shows again');
    }

    public function testAnAdoptionFormOpenedBeforeSwitchingOffSavesNothing(): void
    {
        $r = $this->runOne(self::scenario([
            ['do' => 'embed', 'embed' => 'adopt'],
            ['do' => 'addon_off', 'key' => 'Adoption'],
            ['do' => 'embed_post', 'embed' => 'adopt', 'post' => self::ADOPTER],
        ]));

        self::assertNull($r['error']);
        self::assertFalse($r['exited'], 'The snippet stops before it handles the form, so nothing redirects');
        self::assertSame('', $r['embeds'][1]['html'], 'and it gives back nothing');
        self::assertSame([], $r['adoptions']);
        self::assertSame('', $r['mail']);
        self::assertSame(1, $r['form_entries'], 'The form and its question are still unused');
        self::assertSame(0, $r['rate_limits'], 'and nothing counted against the visitor');
    }

    public function testTheSameAdoptionFormGoesThroughWhileSwitchedOn(): void
    {
        $r = $this->runOne(self::scenario([
            ['do' => 'embed', 'embed' => 'adopt'],
            ['do' => 'embed_post', 'embed' => 'adopt', 'post' => self::ADOPTER],
        ]));

        self::assertNull($r['error']);
        self::assertTrue($r['exited'], 'Handled, and redirected back to the page');
        self::assertSame(['Adopter'], array_column($r['adoptions'], 'name'));
        self::assertStringContainsString('New adoption application for The Moon FL', $r['mail']);
        self::assertSame(0, $r['form_entries'], 'The form was used up');
    }

    /** @return array<string, array{0: bool, 1: int}> */
    public static function adoptionSwitch(): array
    {
        return [
            'switched off' => [false, 0],
            'switched on'  => [true, 2],
        ];
    }

    /** @dataProvider adoptionSwitch */
    public function testTheAdoptionControllerOnlyTakesApplicationsWhileSwitchedOn(bool $on, int $saved): void
    {
        $r = $this->runOne(self::scenario([
            ...($on ? [] : [['do' => 'addon_off', 'key' => 'Adoption']]),
            ['do' => 'adopt', 'listing' => 1, 'email' => 'one@x.test'],
            ['do' => 'adopt_collective', 'listing' => 1, 'email' => 'two@x.test'],
        ]));

        self::assertNull($r['error']);
        self::assertCount($saved, $r['adoptions']);
        if ($on) {
            self::assertSame(0, $r['form_entries'], 'On: both forms were used up');
            return;
        }
        self::assertSame('', $r['mail']);
        self::assertSame(2, $r['form_entries'], 'Off: neither form was used up');
        self::assertSame(0, $r['rate_limits']);
    }

    // -------------------------------------------------------------------------
    // KIM
    // -------------------------------------------------------------------------

    /**
     * Every KIM snippet, as a page draws it: the sign-up form, the update page (the
     * fan is signed in, so their dashboard), the reset form, a reset link opened,
     * and the list both ways.
     *
     * @return list<array<string, mixed>>
     */
    private static function kimDraws(bool $echo): array
    {
        return [
            ['do' => 'embed', 'embed' => 'kim-signup', 'echo' => $echo],
            ['do' => 'embed', 'embed' => 'kim-update', 'echo' => $echo],
            ['do' => 'embed', 'embed' => 'kim-reset', 'echo' => $echo],
            ['do' => 'embed', 'embed' => 'kim-reset', 'kim_reset_link' => true, 'echo' => $echo],
            ['do' => 'embed', 'embed' => 'kim-list', 'echo' => $echo],
            ['do' => 'embed', 'embed' => 'kim-list', 'vars' => ['luster_kim_subject_id' => 1], 'echo' => $echo],
        ];
    }

    /** @return list<array<string, mixed>> The entry, signed in on the update page, with a reset link out. */
    private static function kimFan(): array
    {
        return [
            self::KIM_ENTRY,
            ['do' => 'kim_sign_in', 'password' => self::KIM_PASSWORD],
            ['do' => 'kim_reset_token', 'entry' => 'mine'],
        ];
    }

    /** @param array<string, mixed> $r */
    private static function kimSignedIn(array $r): bool
    {
        return in_array('lstr_kim_update_authed', $r['session_authed'], true);
    }

    public function testTheKimSnippetsShowNothingWhileSwitchedOff(): void
    {
        $r = $this->runOne(self::scenario([
            ...self::kimFan(),
            ['do' => 'addon_off', 'key' => 'Kim'],
            ...self::kimDraws(false),
            ...self::kimDraws(true),
        ]));

        self::assertNull($r['error']);
        self::assertCount(12, $r['embeds']);
        foreach ($r['embeds'] as $i => $drawn) {
            self::assertSame('', $drawn['html'], "Draw {$i} gives back nothing");
            self::assertSame('', $drawn['printed'], "Draw {$i} prints nothing");
        }
        self::assertSame(1, $r['kim_tokens'], 'Opening the reset link used nothing up');
        self::assertTrue(self::kimSignedIn($r), 'and nobody was signed out');
    }

    public function testSwitchingKimBackOnBringsTheSnippetsBack(): void
    {
        $r = $this->runOne(self::scenario([
            ...self::kimFan(),
            ['do' => 'addon_off', 'key' => 'Kim'],
            ['do' => 'addon_on', 'key' => 'Kim'],
            ...self::kimDraws(false),
        ]));

        self::assertNull($r['error']);
        [$signUp, $dashboard, $reset, $link, $list, $subject] = array_column($r['embeds'], 'html');
        self::assertStringContainsString('value="kim_signup"', $signUp, 'The sign-up form is back');
        self::assertStringContainsString('value="kim_update_save"', $dashboard, 'and the fan is still signed in, on their dashboard');
        self::assertStringContainsString('Fan A', $dashboard);
        self::assertStringContainsString('value="kim_reset"', $reset, 'and the reset form');
        self::assertStringContainsString('name="token"', $link, 'and the link sent before still works');
        self::assertStringContainsString('Moon FL', $list, 'and the list');
        self::assertStringContainsString('Fan A', $subject);
    }

    /**
     * Each KIM form: what's there before, which snippet draws it, what the fan types,
     * and what sending it changes while KIM is on.
     *
     * @return array<string, array{0: list<array<string, mixed>>, 1: array<string, mixed>, 2: array<string, mixed>, 3: array<string, mixed>}>
     */
    public static function kimForms(): array
    {
        return [
            'sign-up' => [
                [],
                ['embed' => 'kim-signup'],
                ['name' => 'Signed Up', 'email' => 'new@x.test', 'fanlisting_id' => '1', 'captcha_answer' => '7'],
                ['names' => ['Signed Up'], 'tokens' => 1, 'mail' => 'new@x.test', 'form_entries' => 0],
            ],
            'sign-in' => [
                [self::KIM_ENTRY],
                ['embed' => 'kim-update'],
                ['email' => 'a@x.test', 'password' => self::KIM_PASSWORD],
                ['signed_in' => true],
            ],
            'save' => [
                [self::KIM_ENTRY, ['do' => 'kim_sign_in', 'password' => self::KIM_PASSWORD]],
                ['embed' => 'kim-update'],
                ['new_name' => 'Changed'],
                ['names' => ['Changed']],
            ],
            'reset request' => [
                [self::KIM_ENTRY],
                ['embed' => 'kim-reset'],
                ['email' => 'a@x.test'],
                ['tokens' => 1, 'mail' => 'Reset your KIM List password'],
            ],
            'reset confirm' => [
                [self::KIM_ENTRY, ['do' => 'kim_reset_token', 'entry' => 'mine']],
                ['embed' => 'kim-reset', 'kim_reset_link' => true],
                ['new_password' => self::KIM_NEW_PASSWORD, 'new_password_confirm' => self::KIM_NEW_PASSWORD],
                ['tokens' => 0, 'password' => self::KIM_NEW_PASSWORD],
            ],
        ];
    }

    /**
     * Draws the form with KIM on, switches KIM off unless $on, then sends it.
     *
     * @param list<array<string, mixed>> $before
     * @param array<string, mixed> $draw
     * @param array<string, mixed> $typed
     */
    private static function kimSend(array $before, array $draw, array $typed, bool $on): array
    {
        return self::scenario([
            ...$before,
            ['do' => 'embed'] + $draw,
            ...($on ? [] : [['do' => 'addon_off', 'key' => 'Kim']]),
            ['do' => 'embed_post', 'embed' => $draw['embed'], 'post' => $typed],
        ]);
    }

    /**
     * Checks the KIM state against what was there before, with $changed on top.
     *
     * @param array<string, mixed> $r
     * @param list<array<string, mixed>> $before
     * @param array<string, mixed> $draw
     * @param array<string, mixed> $changed
     */
    private static function assertKimState(array $r, array $before, array $draw, array $changed): void
    {
        $steps = array_column($before, 'do');
        self::assertSame($changed['names'] ?? ($before === [] ? [] : ['Fan A']), array_column($r['kim'], 'name'), 'Who is on the KIM list');
        foreach ($r['kim'] as $entry) {
            if ($entry['name'] !== 'Signed Up') {
                self::assertTrue(password_verify($changed['password'] ?? self::KIM_PASSWORD, (string) $entry['password']), 'Their password');
            }
        }
        self::assertSame($changed['tokens'] ?? count(array_keys($steps, 'kim_reset_token', true)), $r['kim_tokens'], 'Reset links out');
        self::assertSame($changed['signed_in'] ?? in_array('kim_sign_in', $steps, true), self::kimSignedIn($r), 'Signed in');
        self::assertSame($changed['form_entries'] ?? ($draw['embed'] === 'kim-signup' ? 1 : 0), $r['form_entries'], 'Forms not used up');
    }

    /**
     * @dataProvider kimForms
     * @param list<array<string, mixed>> $before
     * @param array<string, mixed> $draw
     * @param array<string, mixed> $typed
     */
    public function testAKimFormOpenedBeforeSwitchingOffChangesNothing(array $before, array $draw, array $typed): void
    {
        $r = $this->runOne(self::kimSend($before, $draw, $typed, false));

        self::assertNull($r['error']);
        self::assertFalse($r['exited'], 'The snippet stops before it handles the form, so nothing redirects');
        self::assertSame('', $r['embeds'][1]['html'], 'and it gives back nothing');
        self::assertSame('', $r['embeds'][1]['printed']);
        self::assertKimState($r, $before, $draw, []);
        self::assertSame('', $r['mail']);
        self::assertSame(0, $r['rate_limits'], 'and nothing counted against the visitor');
    }

    /**
     * @dataProvider kimForms
     * @param list<array<string, mixed>> $before
     * @param array<string, mixed> $draw
     * @param array<string, mixed> $typed
     * @param array<string, mixed> $changed
     */
    public function testTheSameKimFormGoesThroughWhileSwitchedOn(array $before, array $draw, array $typed, array $changed): void
    {
        $r = $this->runOne(self::kimSend($before, $draw, $typed, true));

        self::assertNull($r['error']);
        self::assertTrue($r['exited'], 'Handled, and redirected back to the page');
        self::assertKimState($r, $before, $draw, $changed);
        if (isset($changed['mail'])) {
            self::assertStringContainsString($changed['mail'], $r['mail']);
        }
    }

    /** @return array<string, array{0: bool}> */
    public static function switchedOnOrOff(): array
    {
        return [
            'switched off' => [false],
            'switched on'  => [true],
        ];
    }

    /** @dataProvider switchedOnOrOff */
    public function testTheKimControllersOnlyTakeFormsWhileSwitchedOn(bool $on): void
    {
        $r = $this->runOne(self::scenario([
            self::KIM_ENTRY,
            ['do' => 'kim_reset_token', 'entry' => 'mine'],
            ...($on ? [] : [['do' => 'addon_off', 'key' => 'Kim']]),
            ['do' => 'kim_signup', 'email' => 'new@x.test', 'as' => 'new'],
            ['do' => 'kim_sign_in', 'password' => self::KIM_PASSWORD],
            ['do' => 'kim_save', 'entries' => ['mine'], 'post' => ['new_name' => 'Changed']],
            ['do' => 'kim_reset_confirm', 'password' => self::KIM_NEW_PASSWORD],
            ['do' => 'kim_reset_request'],
        ]));

        self::assertNull($r['error']);
        if ($on) {
            self::assertSame(['Changed', 'Signed Up'], array_column($r['kim'], 'name'), 'On: signed up, signed in and saved');
            self::assertTrue(password_verify(self::KIM_NEW_PASSWORD, (string) $r['kim']['mine']['password']), 'and the link set the new password');
            self::assertSame(2, $r['kim_tokens'], "and links went out: the sign-up's set-a-password link and a new reset link");
            self::assertStringContainsString('Reset your KIM List password', $r['mail']);
            return;
        }
        self::assertSame(['Fan A'], array_column($r['kim'], 'name'), 'Off: nobody signed up, nothing renamed');
        self::assertTrue(password_verify(self::KIM_PASSWORD, (string) $r['kim']['mine']['password']), 'and the password is the same');
        self::assertSame(1, $r['kim_tokens'], 'and the link sent before is still unused');
        self::assertFalse(self::kimSignedIn($r), 'and nobody got signed in');
        self::assertSame('', $r['mail']);
        self::assertSame(1, $r['form_entries'], 'and the sign-up form was not used up');
        self::assertSame(0, $r['rate_limits']);
    }

    // -------------------------------------------------------------------------
    // News Feed, Wishlist and the rules gate
    // -------------------------------------------------------------------------

    /** What each snippet shows for listing 1 while its add-on is on. */
    private const SHOWS = [
        'newsfeed'            => 'Moon News',
        'collective-newsfeed' => 'Collective News',
        'wishlist'            => 'A Wished Subject',
        'rules-gate'          => 'Be kind to the moon.',
        'rules'               => 'Be kind to the moon.',
    ];

    /**
     * The three add-ons' tables (SQLite stand-ins for what their install() makes), each
     * with something to show: news for listing 1 and for the collective, a wish, and
     * rules for listing 1 that ask the fan to agree.
     *
     * @return list<array<string, mixed>>
     */
    private static function listsAndRules(): array
    {
        return [
            ['do' => 'sql', 'sql' => "CREATE TABLE lstr_newsfeed (id INTEGER PRIMARY KEY AUTOINCREMENT, fanlisting_id INTEGER NULL, title TEXT NOT NULL,
                body TEXT NOT NULL, category TEXT NOT NULL DEFAULT '', author TEXT NOT NULL DEFAULT '', posted_at TEXT NOT NULL,
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)"],
            ['do' => 'sql', 'sql' => "INSERT INTO lstr_newsfeed (fanlisting_id, title, body, posted_at) VALUES (1, 'Moon News', 'News for the moon.', '2026-11-01 10:00:00')"],
            ['do' => 'sql', 'sql' => "INSERT INTO lstr_newsfeed (fanlisting_id, title, body, posted_at) VALUES (NULL, 'Collective News', 'News for everyone.', '2026-11-02 10:00:00')"],
            ['do' => 'sql', 'sql' => "CREATE TABLE lstr_wishlist (id INTEGER PRIMARY KEY AUTOINCREMENT, subject TEXT NOT NULL DEFAULT '', url TEXT NOT NULL DEFAULT '',
                image TEXT NULL, category TEXT NOT NULL DEFAULT '', type TEXT NOT NULL DEFAULT 'wanted', description TEXT NULL, added_at TEXT NULL,
                sort_order INTEGER NOT NULL DEFAULT 0, active INTEGER NOT NULL DEFAULT 1)"],
            ['do' => 'sql', 'sql' => "INSERT INTO lstr_wishlist (subject, type) VALUES ('A Wished Subject', 'wanted')"],
            ['do' => 'sql', 'sql' => "CREATE TABLE lstr_rules (id INTEGER PRIMARY KEY AUTOINCREMENT, fanlisting_id INTEGER NOT NULL UNIQUE, body TEXT NOT NULL,
                enabled INTEGER NOT NULL DEFAULT 1, list_style TEXT NOT NULL DEFAULT 'numbered', gate_type TEXT NOT NULL DEFAULT 'checkbox',
                gate_label TEXT NOT NULL DEFAULT '', title TEXT NOT NULL DEFAULT '', version INTEGER NOT NULL DEFAULT 1,
                updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)"],
            ['do' => 'sql', 'sql' => "INSERT INTO lstr_rules (fanlisting_id, body) VALUES (1, 'Be kind to the moon.')"],
        ];
    }

    /** @return list<array<string, mixed>> The snippets for listing 1, as a page draws them. */
    private static function listAndRulesDraws(bool $echo): array
    {
        return array_map(static fn(string $embed): array => ['do' => 'embed', 'embed' => $embed, 'echo' => $echo], array_keys(self::SHOWS));
    }

    /** @return array<string, array{0: string, 1: list<string>}> Each add-on, and its snippets. */
    public static function listAddons(): array
    {
        return [
            'News Feed' => ['Newsfeed', ['newsfeed', 'collective-newsfeed']],
            'Wishlist'  => ['Wishlist', ['wishlist']],
            'Rules'     => ['Rules', ['rules-gate', 'rules']],
        ];
    }

    /**
     * @dataProvider listAddons
     * @param list<string> $its
     */
    public function testASwitchedOffAddonsSnippetsShowNothingAndTheOthersCarryOn(string $key, array $its): void
    {
        $r = $this->runOne(self::scenario([
            ...self::listsAndRules(),
            ['do' => 'addon_off', 'key' => $key],
            ...self::listAndRulesDraws(false),
            ...self::listAndRulesDraws(true),
        ]));

        self::assertNull($r['error']);
        $count = count(self::SHOWS);
        self::assertCount(2 * $count, $r['embeds']);
        $embeds = array_keys(self::SHOWS);
        foreach ($r['embeds'] as $i => $drawn) {
            $embed = $embeds[$i % $count];
            $how   = $i < $count ? 'given back' : 'printed';
            if (in_array($embed, $its, true)) {
                self::assertSame('', $drawn['html'], "{$embed} ({$how}) gives back nothing while {$key} is off");
                self::assertSame('', $drawn['printed'], "{$embed} ({$how}) prints nothing while {$key} is off");
                continue;
            }
            self::assertStringContainsString(self::SHOWS[$embed], $drawn['html'] . $drawn['printed'], "{$embed} ({$how}) still shows: only {$key} is off");
        }
    }

    public function testSwitchingThemBackOnBringsThemBack(): void
    {
        $r = $this->runOne(self::scenario([
            ...self::listsAndRules(),
            ['do' => 'addon_off', 'key' => 'Newsfeed'],
            ['do' => 'addon_off', 'key' => 'Wishlist'],
            ['do' => 'addon_off', 'key' => 'Rules'],
            ['do' => 'addon_on', 'key' => 'Newsfeed'],
            ['do' => 'addon_on', 'key' => 'Wishlist'],
            ['do' => 'addon_on', 'key' => 'Rules'],
            ...self::listAndRulesDraws(false),
        ]));

        self::assertNull($r['error']);
        foreach (array_keys(self::SHOWS) as $i => $embed) {
            self::assertStringContainsString(self::SHOWS[$embed], $r['embeds'][$i]['html'], "{$embed} is back");
        }
    }

    /** @dataProvider switchedOnOrOff */
    public function testAnAgreementSentWhileRulesIsOffRecordsNothing(bool $on): void
    {
        $r = $this->runOne(self::scenario([
            ...self::listsAndRules(),
            ['do' => 'embed', 'embed' => 'rules-gate'],
            ...($on ? [] : [['do' => 'addon_off', 'key' => 'Rules']]),
            ['do' => 'embed_post', 'embed' => 'rules-gate', 'post' => ['agree' => '1']],
        ]));

        self::assertNull($r['error']);
        self::assertStringContainsString(self::SHOWS['rules-gate'], $r['embeds'][0]['html'], 'The gate was showing');
        if ($on) {
            self::assertTrue($r['exited'], 'On: handled, and sent on to the join form');
            self::assertSame(['lstr_rules_agreed_1'], $r['rules_agreed']);
            return;
        }
        self::assertFalse($r['exited'], 'Off: the snippet stops before it handles the form, so nothing redirects');
        self::assertSame('', $r['embeds'][1]['html'], 'and it gives back nothing');
        self::assertSame('', $r['embeds'][1]['printed']);
        self::assertSame([], $r['rules_agreed'], 'and no agreement is recorded');
    }

    /** @dataProvider switchedOnOrOff */
    public function testTheRulesControllerOnlyRecordsAnAgreementWhileSwitchedOn(bool $on): void
    {
        $r = $this->runOne(self::scenario([
            ...self::listsAndRules(),
            ...($on ? [] : [['do' => 'addon_off', 'key' => 'Rules']]),
            ['do' => 'rules_agree'],
        ]));

        self::assertNull($r['error']);
        self::assertSame($on ? ['lstr_rules_agreed_1'] : [], $r['rules_agreed']);
    }

    /** @dataProvider switchedOnOrOff */
    public function testAJoinNeedsNoAgreementWhileRulesIsOff(bool $on): void
    {
        $r = $this->runOne(self::scenario([
            ...self::listsAndRules(),
            ...($on ? [] : [['do' => 'addon_off', 'key' => 'Rules']]),
            ['do' => 'join', 'email' => 'joiner@x.test'],
        ]));

        self::assertNull($r['error']);
        self::assertSame(
            $on ? [] : ['Joined Fan'],
            array_column($r['members'][1], 'name'),
            $on ? 'On: the rules are really there, so a join without agreeing is turned away' : 'Off: the join goes through',
        );
    }
}
