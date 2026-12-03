<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Controllers\Public\CollectiveUpdateController;
use Luster\Support\CollectiveSuccessMessage;
use Luster\Support\FormGuard;
use Luster\Support\SuccessRenderer;
use Luster\Tests\Unit\Support\RunsMemberAuthHarness;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Thank-you messages, unit T3: the Collective Update Membership Form's messages come from
 * the Collective Success Message. The link request says the same for a found, an unknown
 * and a trapped address (a rate-limited one is still an error). After an update or a
 * removal, the owner's words go around Luster's lists of what happened ({changes_html}),
 * which always reach the fan exactly once; with no message saved, fans get exactly what
 * the form showed before.
 */
final class CollectiveUpdateSuccessTest extends TestCase
{
    use RunsMemberAuthHarness;

    private const FLASH = 'lstr_flash_success_html:collective_update';
    private const ERROR = 'lstr_flash_error:collective_update';
    private const TRAP  = [FormGuard::OLD_TRAP => 'https://spam.example/'];

    private const MOON = ['listing' => 1, 'email' => 'a@x.test', 'name' => 'Fan A', 'url' => 'https://a.test/', 'password' => 'a-password-1'];
    private const SUN  = ['listing' => 2, 'email' => 'a@x.test', 'name' => 'Fan A', 'url' => 'https://a.test/', 'password' => 'a-password-1'];

    /** A message for the update form's three moments; the other moments are left to Luster. */
    private const OWN = '{if_collective_update_sent}<p>Link on its way</p>{/if_collective_update_sent}'
        . '{if_collective_updated}<p>Thanks!</p>{changes_html}{/if_collective_updated}'
        . '{if_collective_update_removed}<p>Sorry to see you go.</p>{changes_html}{/if_collective_update_removed}';

    private const SENT = '<p class="fl-success">If your email is registered for one or more fanlistings here, you\'ll receive a verification link shortly.</p>';

    private static function section(string $intro, array $items, string $outro = ''): string
    {
        return '<div class="fl-success"><p>' . $intro . '</p><ul class="fl-success-list"><li>' . implode('</li><li>', $items) . '</li></ul>'
            . ($outro !== '' ? '<p>' . $outro . '</p>' : '') . '</div>';
    }

    private static function shown(array $r, string $key = self::FLASH): ?string
    {
        $last = $r['flashes'][array_key_last($r['flashes'])];

        return isset($last[$key]) ? (string) $last[$key] : null;
    }

    /** @param list<array<string, mixed>> $steps */
    private static function scenario(array $members, array $steps, bool $own, array $extra = []): array
    {
        $saved = $own ? [['do' => 'site_setting', 'key' => CollectiveSuccessMessage::KEY, 'value' => self::OWN]] : [];

        return $extra + ['layout' => 'owned', 'members' => $members, 'steps' => [...$saved, ...$steps]];
    }

    // -----------------------------------------------------------------------
    // The link request
    // -----------------------------------------------------------------------

    public function testTheLinkRequestSaysTheSameForAFoundAnUnknownAndATrappedAddress(): void
    {
        $request   = static fn(array $more = []): array => ['do' => 'collective_request', 'return_to' => 'https://fans.test/update.php'] + $more;
        $scenarios = [];
        foreach (['built-in' => false, 'own' => true] as $which => $own) {
            $scenarios["found {$which}"]   = self::scenario([self::MOON], [$request()], $own);
            $scenarios["unknown {$which}"] = self::scenario([self::MOON], [$request(['email' => 'nobody@x.test'])], $own);
            $scenarios["trapped {$which}"] = self::scenario([self::MOON], [$request(['post' => self::TRAP])], $own);
        }
        $results = $this->runScenarios($scenarios);

        foreach (['built-in' => self::SENT, 'own' => '<p>Link on its way</p>'] as $which => $expected) {
            foreach (['found', 'unknown', 'trapped'] as $who) {
                self::assertNull($results["{$who} {$which}"]['error']);
                self::assertSame($expected, self::shown($results["{$who} {$which}"]), "{$who}, {$which}");
            }
            self::assertNotSame('', $results["found {$which}"]['mail'], 'the found address got its link');
            self::assertSame('', $results["unknown {$which}"]['mail'] . $results["trapped {$which}"]['mail']);
        }
    }

    public function testARateLimitedLinkRequestIsStillAnError(): void
    {
        $r = $this->runOne(self::scenario([self::MOON], [
            ['do' => 'sql', 'sql' => "INSERT INTO lstr_rate_limits (identifier, action, attempts, blocked_until) VALUES ('127.0.0.1', 'public_collective_update_req', 5, '2100-01-01 00:00:00')"],
            ['do' => 'collective_request', 'return_to' => 'https://fans.test/update.php'],
        ], true));

        self::assertNull(self::shown($r));
        self::assertSame('Too many attempts. Please try again later.', self::shown($r, self::ERROR));
    }

    // -----------------------------------------------------------------------
    // After an update
    // -----------------------------------------------------------------------

    /**
     * Each result, with what the form showed before (Luster's built-in, unchanged) as
     * its lists.
     *
     * @return array<string, array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>, 2: string, 3: array<string, mixed>}>
     */
    public static function results(): array
    {
        $token   = ['do' => 'collective_token'];
        $both    = ['listing_ids' => ['1', '2']];
        $moon    = 'Moon FL (The Moon FL)';
        $sun     = 'Sun FL (The Sun FL)';
        $updated = self::section('Your information has been successfully updated across the following listing(s):', [$moon, $sun], 'Your changes are effective immediately.');

        return [
            'updated' => [[self::MOON, self::SUN], [$token, ['do' => 'collective', 'post' => $both + ['name' => 'New Name']]], $updated, []],
            'held for review' => [[self::MOON, self::SUN], [$token, ['do' => 'collective', 'post' => $both + ['name' => 'New Name']]],
                self::section('Your requested changes have been submitted for approval on the following listing(s):', [$moon, $sun], 'You&#039;ll see them reflected once an admin approves the update.'),
                ['queue_updates' => true]],
            'one already matched' => [[self::MOON, ['name' => 'New Name'] + self::SUN], [$token, ['do' => 'collective', 'post' => $both + ['name' => 'New Name']]],
                self::section('Your information has been successfully updated across the following listing(s):', [$moon], 'Your changes are effective immediately.')
                . self::section('No changes were needed for the following listing(s), since your details already matched:', [$sun]), []],
            'address taken, nothing else' => [[self::MOON, ['listing' => 1, 'email' => 'taken@x.test', 'name' => 'Fan T']], [$token, ['do' => 'collective', 'post' => ['listing_ids' => ['1'], 'new_email' => 'taken@x.test']]],
                self::section('That email address is already in use, so it was not changed for the following listing(s):', [$moon]), []],
            'one listing can\'t take changes' => [[self::MOON, self::SUN], [$token, ['do' => 'drop_member_table'], ['do' => 'collective', 'post' => $both + ['name' => 'New Name']]],
                self::section('Your information has been successfully updated across the following listing(s):', [$sun], 'Your changes are effective immediately.')
                . self::section('The following listing(s) can&#039;t take changes right now, so nothing was changed there:', [$moon], 'Please request a new link and try again later.'), []],
            'nothing to change' => [[self::MOON, self::SUN], [$token, ['do' => 'collective', 'post' => $both + ['name' => 'Fan A']]], '', []],
            // The second listing's pending-update rename fails: Moon is saved, Sun isn't.
            'one listing failed' => [[self::MOON, self::SUN], [
                $token,
                ['do' => 'fail_on_after', 'regex' => '/UPDATE lstr_pending_updates SET member_email/', 'let_through' => 1],
                ['do' => 'collective', 'post' => $both + ['new_email' => 'new@x.test']],
            ], self::section('Your information has been successfully updated across the following listing(s):', [$moon], 'Your changes are effective immediately.')
                . self::section('We couldn&#039;t save your changes on the following listing(s) because of a database error, and nothing was changed there:', [$sun], 'Please request a new link and try again.'), []],
            // Sun's change survives a rollback, and reading it back fails: nobody can say.
            'one listing unconfirmed' => [[self::MOON, self::SUN], [
                $token,
                ['do' => 'survives_rollback', 'sql' => "UPDATE fl_sun SET email = 'new@x.test' WHERE email = 'a@x.test'"],
                ['do' => 'fail_after', 'seen' => '/^UPDATE fl_sun/', 'regex' => '/^SELECT \* FROM fl_sun/'],
                ['do' => 'collective', 'post' => $both + ['new_email' => 'new@x.test']],
            ], self::section('Your information has been successfully updated across the following listing(s):', [$moon], 'Your changes are effective immediately.')
                . self::section('We couldn&#039;t confirm your changes were saved on the following listing(s):', [$sun], 'Please check your details there before trying again, or contact the listing owner.'), []],
        ];
    }

    /** With nothing saved, fans get exactly what the form showed before. */
    #[DataProvider('results')]
    public function testWithoutAMessageEachResultIsShownAsBefore(array $members, array $steps, string $lists, array $extra): void
    {
        $r = $this->runOne(self::scenario($members, $steps, false, $extra));

        self::assertNull($r['error']);
        self::assertSame(
            $lists !== '' ? $lists : '<p class="fl-success">No changes were needed — your membership details were already up to date.</p>',
            self::shown($r),
        );
    }

    /** The owner's words, then the same lists, exactly once; "Thanks!" alone when nothing changed. */
    #[DataProvider('results')]
    public function testTheOwnersMessageGoesAroundTheLists(array $members, array $steps, string $lists, array $extra): void
    {
        $r = $this->runOne(self::scenario($members, $steps, true, $extra));

        self::assertNull($r['error']);
        self::assertSame('<p>Thanks!</p>' . $lists, self::shown($r));
    }

    public function testNothingSucceededIsStillAnError(): void
    {
        $r = $this->runOne(self::scenario([self::MOON], [
            ['do' => 'collective_token'],
            ['do' => 'fail_on', 'regex' => '/UPDATE lstr_pending_updates SET member_email/'],
            ['do' => 'collective', 'post' => ['listing_ids' => ['1'], 'new_email' => 'new@x.test']],
        ], true));

        self::assertNull($r['error']);
        self::assertNull(self::shown($r));
        self::assertStringContainsString("We couldn't save your changes because of a database error, and nothing was changed.", (string) self::shown($r, self::ERROR));
    }

    /** A listing's name is text in the lists, whatever the message. */
    public function testTheListsShowListingNamesAsText(): void
    {
        $rename = ['do' => 'sql', 'sql' => "UPDATE owned SET title = '<b>Moon</b> & co' WHERE listingid = 1"];
        $steps  = [$rename, ['do' => 'collective_token'], ['do' => 'collective', 'post' => ['listing_ids' => ['1'], 'name' => 'New Name']]];
        $results = $this->runScenarios([
            'built-in' => self::scenario([self::MOON], $steps, false),
            'own'      => self::scenario([self::MOON], $steps, true),
        ]);

        $lists = self::section('Your information has been successfully updated across the following listing(s):', ['&lt;b&gt;Moon&lt;/b&gt; &amp; co (The Moon FL)'], 'Your changes are effective immediately.');
        self::assertSame($lists, self::shown($results['built-in']));
        self::assertSame('<p>Thanks!</p>' . $lists, self::shown($results['own']));
    }

    // -----------------------------------------------------------------------
    // After a removal
    // -----------------------------------------------------------------------

    public function testARemovalSaysDoneAsBeforeOrInTheOwnersWords(): void
    {
        $steps   = [['do' => 'collective_token'], ['do' => 'drop_member_table'], ['do' => 'collective', 'post' => ['listing_ids' => ['1', '2'], 'delete_membership' => '1']]];
        $partial = '{if_collective_updated}<p>Thanks!</p>{changes_html}{/if_collective_updated}';
        $results = $this->runScenarios([
            'built-in'        => self::scenario([self::MOON, self::SUN], $steps, false),
            'own'             => self::scenario([self::MOON, self::SUN], $steps, true),
            'no removal part' => ['layout' => 'owned', 'members' => [self::MOON, self::SUN], 'steps' => [
                ['do' => 'site_setting', 'key' => CollectiveSuccessMessage::KEY, 'value' => $partial], ...$steps,
            ]],
        ]);

        $what = "Membership deleted: Sun FL. Can't be changed right now, so your membership is still there: Moon FL (The Moon FL)";
        self::assertSame('<p class="fl-success">Done! ' . $what . '.</p>', self::shown($results['built-in']), 'as before, byte for byte');
        self::assertSame('<p>Sorry to see you go.</p>' . $what, self::shown($results['own']));
        self::assertSame(self::shown($results['built-in']), self::shown($results['no removal part']), 'no part for it: the whole built-in, not the bare list');
    }

    // -----------------------------------------------------------------------
    // Where {changes_html} goes
    // -----------------------------------------------------------------------

    /** @return array<string, array{0: string, 1: string, 2: bool, 3: string}> */
    public static function placements(): array
    {
        $l = 'LISTS';

        return [
            'left out'                  => ['{if_collective_updated}<p>Thanks!</p>{/if_collective_updated}', $l, false, '<p>Thanks!</p>LISTS'],
            'only in another part'      => ['{if_collective_update_removed}{changes_html}{/if_collective_update_removed}{if_collective_updated}<p>Thanks!</p>{/if_collective_updated}', $l, false, '<p>Thanks!</p>LISTS'],
            'inside a comment'          => ['{if_collective_updated}<p>Thanks!</p><!-- {changes_html} -->{/if_collective_updated}', $l, false, '<p>Thanks!</p><!--  -->LISTS'],
            'inside an attribute'       => ['{if_collective_updated}<p title="{changes_html}">Thanks!</p>{/if_collective_updated}', $l, false, '<p title="">Thanks!</p>LISTS'],
            'inside a quoted >'         => ['{if_collective_updated}<p title="a > {changes_html}">Thanks!</p>{/if_collective_updated}', $l, false, '<p title="a > ">Thanks!</p>LISTS'],
            'inside a script'           => ['{if_collective_updated}<p>Thanks!</p><script>var x = "{changes_html}";</script>{/if_collective_updated}', $l, false, '<p>Thanks!</p><script>var x = "";</script>LISTS'],
            'a style, its tag quoting >' => ['{if_collective_updated}<p>Thanks!</p><style data-note="> </style>">/* {changes_html} */</style>{/if_collective_updated}', $l, false, '<p>Thanks!</p><style data-note="> </style>">/*  */</style>LISTS'],
            'a script, its tag quoting >' => ["{if_collective_updated}<p>Thanks!</p><script data-x='> </script>'>var x = '{changes_html}';</script>{/if_collective_updated}", $l, false, "<p>Thanks!</p><script data-x='> </script>'>var x = '';</script>LISTS"],
            'where it is put'           => ['{if_collective_updated}<p>Thanks!</p>{changes_html}<p>Bye</p>{/if_collective_updated}', $l, false, '<p>Thanks!</p>LISTS<p>Bye</p>'],
            'only it, nothing changed'  => ['{if_collective_updated}{changes_html}{/if_collective_updated}', '', true, '<p class="fl-success">No changes were needed — your membership details were already up to date.</p>'],
            'only it, with changes'     => ['{if_collective_updated}{changes_html}{/if_collective_updated}', $l, false, 'LISTS'],
            'a blank part'              => ['{if_collective_updated} &nbsp; {/if_collective_updated}', $l, false, 'LISTS'],
            'no part at all'            => ['{if_contact_sent}<p>Hi</p>{/if_contact_sent}', $l, false, 'LISTS'],
            'its own no-changes words'  => ['{if_collective_updated}{if_no_changes}<p>All set already!</p>{/if_no_changes}{changes_html}{/if_collective_updated}', '', true, '<p>All set already!</p>'],
            // A part with nothing a fan sees but a style or script whose tag quotes a ">":
            // Luster's sentence, never an empty box.
            'only a style, nothing changed' => ['{if_collective_updated}<style data-note="> </style>">/* {changes_html} */</style>{/if_collective_updated}', '', true, '<p class="fl-success">No changes were needed — your membership details were already up to date.</p>'],
            'only a script, nothing changed' => ["{if_collective_updated}<script data-x='> </script>'>var x = '{changes_html}';</script>{/if_collective_updated}", '', true, '<p class="fl-success">No changes were needed — your membership details were already up to date.</p>'],
            'only a style, with changes' => ['{if_collective_updated}<style data-note="> </style>">/* {changes_html} */</style>{/if_collective_updated}', $l, false, 'LISTS'],
        ];
    }

    #[DataProvider('placements')]
    public function testTheListsReachTheFanExactlyOnce(string $template, string $lists, bool $noChanges, string $expected): void
    {
        self::assertSame($expected, CollectiveSuccessMessage::drawWithChanges($template, 'collective-updated', $lists, $noChanges));
    }

    public function testAMessageWithoutAPartForARemovalGetsTheWholeBuiltIn(): void
    {
        foreach ([
            'no removal part'          => '{if_collective_updated}<p>Thanks!</p>{/if_collective_updated}',
            'only a style in its part' => '{if_collective_update_removed}<style data-note="> </style>">/* {changes_html} */</style>{/if_collective_update_removed}',
        ] as $case => $template) {
            self::assertSame(
                '<p class="fl-success">Done! Membership deleted: Moon FL.</p>',
                CollectiveSuccessMessage::drawWithChanges($template, 'collective-update-removed', 'Membership deleted: Moon FL'),
                $case,
            );
        }
    }

    /** Every one of the seven kinds of list, mixed, comes through Luster's built-in untouched. */
    public function testTheBuiltInShowsEveryKindOfListUntouched(): void
    {
        $item     = [['title' => 'Moon <FL>', 'subject' => 'The "Moon"']];
        $sections = [];
        foreach (['updated', 'held', 'matched', 'address taken', 'failed', 'unconfirmed', 'unavailable'] as $kind) {
            $sections[] = ['intro' => "Intro for {$kind}:", 'items' => $item, 'outro' => $kind === 'matched' ? '' : "Outro for {$kind}."];
        }
        $lists = CollectiveUpdateController::renderSuccessSections($sections);

        self::assertSame(7, substr_count($lists, '<div class="fl-success">'));
        self::assertSame($lists, CollectiveSuccessMessage::drawWithChanges('', 'collective-updated', $lists));
        self::assertSame($lists, SuccessRenderer::render('', 'collective-updated', [], ['changes_html' => $lists]));
    }

    /** {changes_html} anywhere else draws nothing, never the token itself. */
    public function testTheTokenDrawsNothingAtOtherMoments(): void
    {
        self::assertSame('<p>Hi</p>', SuccessRenderer::render('<p>Hi</p>{changes_html}', 'contact-sent'));
    }
}
