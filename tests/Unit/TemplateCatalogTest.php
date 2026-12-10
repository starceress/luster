<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Support\TemplateCheck\Finding;
use Luster\Support\TemplateCheck\Need;
use Luster\Support\TemplateCheck\TemplateCatalog;
use Luster\Support\TemplateCheck\TemplateChecker;
use Luster\Support\TemplateCheck\TemplateProfile;
use Luster\Tests\Unit\Support\PlacementProbes;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What the catalog tells an owner besides where tokens work: each profile is the one for
 * its key, and its token Tips, its needs and its modes' Tips show where they should. A
 * form's boxes, its needs' tokens and its conditions that never change are its own, and
 * its needs are its controller's.
 */
final class TemplateCatalogTest extends TestCase
{
    /** @return array<string, array{string}> */
    public static function keys(): array
    {
        $keys = TemplateCatalog::keys();
        return array_combine($keys, array_map(static fn(string $key): array => [$key], $keys));
    }

    #[DataProvider('keys')]
    public function testAProfileIsTheOneForItsKey(string $key): void
    {
        self::assertSame($key, TemplateCatalog::profile($key)?->key);
    }

    public function testAKeyTheCatalogDoesntHaveHasNoProfile(): void
    {
        self::assertNull(TemplateCatalog::profile('adopt_form_template'));
        self::assertNull(TemplateCatalog::profile(''));
    }

    /** @return array<string, array{string, string, string}> each profile's token Tips */
    public static function tokenTips(): array
    {
        $cases = [];
        foreach (TemplateCatalog::keys() as $key) {
            foreach (TemplateCatalog::profile($key)->tokenTips as $token => $tip) {
                $cases["{$key} {$token}"] = [$key, $token, $tip];
            }
        }
        return $cases;
    }

    /** A token Tip shows wherever its token is written, but in a comment. */
    #[DataProvider('tokenTips')]
    public function testATokenTipShowsWhereItsTokenIs(string $key, string $token, string $tip): void
    {
        $profile = TemplateCatalog::profile($key);
        self::assertContains("token_tip {$tip}", self::said($profile, 'x ' . $token));
        self::assertNotContains("token_tip {$tip}", self::said($profile, 'x <!-- ' . $token . ' -->'));
    }

    /**
     * A fan's email address is only for the owner, so it's never on a public page: wherever
     * a profile knows {fan_email}, a Tip says it's always blank.
     */
    public function testFanEmailIsAlwaysSaidToBeBlank(): void
    {
        $knowing = 0;
        foreach (TemplateCatalog::keys() as $key) {
            $profile = TemplateCatalog::profile($key);
            if (!in_array('fan_email', PlacementProbes::names($profile)[0], true)) {
                continue;
            }
            $knowing++;
            $tips = array_filter(self::said($profile, 'x {fan_email}'), static fn(string $line): bool => str_starts_with($line, 'token_tip {fan_email} is always blank'));
            self::assertNotSame([], $tips, $key);
        }
        self::assertGreaterThan(0, $knowing);
    }

    /** @return array<string, array{string, string, string}> each profile's needs: what's said */
    public static function needs(): array
    {
        $cases = [];
        foreach (TemplateCatalog::keys() as $key) {
            foreach (TemplateCatalog::profile($key)->needs as $need) {
                $cases["{$key} {$need->id}"] = [$key, $need->id, $need->message];
            }
        }
        return $cases;
    }

    /**
     * A need is said of a template with nothing it needs, drawn some way the profile has,
     * or with what it needs only in a comment. One only needed when something else is
     * there is tried with that, and never said without it.
     */
    #[DataProvider('needs')]
    public function testANeedIsSaidOfATemplateWithoutIt(string $key, string $id, string $message): void
    {
        $profile = TemplateCatalog::profile($key);
        $when    = '';
        foreach ($profile->needs as $need) {
            if ($need->id === $id && $need->isConditional()) {
                $when = $need->when[0];
                self::assertSame([], array_filter(self::said($profile, 'x'), static fn(string $line): bool => str_starts_with($line, "needs:{$id} ")));
            }
        }
        $templates = ['x'];
        foreach ($profile->modes as $mode) {
            foreach ($mode->triggers as $loop) {
                $templates[] = 'x {each_' . $loop . '}y{/each_' . $loop . '}';
            }
        }
        foreach ($profile->needs as $need) {
            foreach ($need->anyOf as $token) {
                $closed      = str_starts_with($token, '{each_') ? $token . 'y{/' . substr($token, 1) : $token;
                $templates[] = 'x <!-- ' . $closed . ' -->';
            }
        }
        $said = array_merge(...array_map(static fn(string $template): array => self::said($profile, $when . $template), $templates));
        $as   = array_filter($said, static fn(string $line): bool => str_starts_with($line, "needs:{$id} {$message}"));
        self::assertNotSame([], $as, implode("\n", $said));
    }

    /** @return array<string, array{string, string}> each mode with a Tip */
    public static function modeTips(): array
    {
        $cases = [];
        foreach (TemplateCatalog::keys() as $key) {
            foreach (TemplateCatalog::profile($key)->modes as $mode) {
                if ($mode->tip !== '') {
                    $cases["{$key} {$mode->name}"] = [$key, $mode->name];
                }
            }
        }
        return $cases;
    }

    /** A mode's Tip is said of a template drawn that way. */
    #[DataProvider('modeTips')]
    public function testAModeTipIsSaidOfATemplateDrawnThatWay(string $key, string $name): void
    {
        $profile = TemplateCatalog::profile($key);
        foreach ($profile->modes as $mode) {
            if ($mode->name === $name) {
                $loop     = $mode->triggers[0] ?? null;
                $template = $loop === null ? 'x' : 'x {each_' . $loop . '}y{/each_' . $loop . '}';
                self::assertContains("mode:{$name} {$mode->tip}", self::said($profile, $template));
            }
        }
    }

    /**
     * A form's boxes are tokens it fills, and so is every token its needs ask for. Its
     * conditions that never change are early ones (settled before anything else).
     */
    #[DataProvider('keys')]
    public function testAFormsOwnPartsAreItsOwn(string $key): void
    {
        $profile = TemplateCatalog::profile($key);
        self::assertNotNull($profile);
        foreach (array_keys($profile->fixed) as $name) {
            self::assertTrue($profile->isEarlyCondition($name), "{$key}: {$name}");
        }
        $known = $profile->knownTokens();
        foreach (array_keys($profile->form?->boxes ?? []) as $token) {
            self::assertContains($token, $known, $key);
        }
        foreach ($profile->needs as $need) {
            foreach ([...$need->anyOf, ...$need->when] as $token) {
                self::assertContains($token, $known, "{$key}: {$need->id}");
            }
        }
    }

    /**
     * Each form's needs, written here from its controller: a way to send it, then each box
     * the controller turns a form down without (Validator's required(), the question's
     * answer, the code's file, and the confirm box wherever a password is typed).
     */
    private const FORM_NEEDS = [
        'join'                 => ['submit', 'question', 'question_shown', 'name', 'email', 'password_confirm'], // JoinController::submit()
        'update'               => ['submit', 'email', 'password'],                                               // UpdateController::auth()
        'reset'                => ['submit', 'email'],                                                           // ResetController
        'contact'              => ['submit', 'question', 'question_shown', 'name', 'email', 'subject', 'message'], // ContactController
        'codes_submit'         => ['submit', 'question', 'question_shown', 'email', 'image'],                    // CodesSubmitController
        'affiliate_apply'      => ['submit', 'question', 'question_shown', 'name', 'url'],                       // AffiliateApplyController
        'collective_adoption'  => ['submit', 'question', 'question_shown', 'listing', 'name', 'email'],          // AdoptPublicController
        'kim_signup'           => ['submit', 'question', 'question_shown', 'name', 'email', 'listing', 'password_confirm'], // KimSignupController
        'kim_update'           => ['submit', 'email', 'password'],                                               // KimUpdateController
        'kim_reset'            => ['submit', 'email'],                                                           // KimResetController
        'collective_update'    => ['submit', 'email'],                                                           // CollectiveUpdateController
    ];

    /** @return array<string, array{string, list<string>}> each form's key and what it needs */
    public static function formNeeds(): array
    {
        $cases = [];
        foreach (self::FORM_NEEDS as $form => $needs) {
            $keys = str_starts_with($form, 'kim_') || str_starts_with($form, 'collective_')
                ? [$form . '_form_template']
                : [$form . '_form_template', 'listing_default_' . $form . '_form_template'];
            if (in_array($form, ['contact', 'codes_submit', 'affiliate_apply'], true)) {
                $keys[] = 'collective_' . $form . '_form_template';
            }
            foreach ($keys as $key) {
                $cases[$key] = [$key, $needs];
            }
        }
        return $cases;
    }

    #[DataProvider('formNeeds')]
    public function testAFormNeedsWhatItsControllerTurnsAFormDownWithout(string $key, array $needs): void
    {
        $profile = TemplateCatalog::profile($key);
        self::assertNotNull($profile?->form, $key);
        self::assertSame($needs, array_map(static fn(Need $need): string => $need->id, $profile->needs), $key);
    }

    public function testEveryFormsNeedsAreWrittenDown(): void
    {
        $forms = array_filter(TemplateCatalog::keys(), static fn(string $key): bool => TemplateCatalog::profile($key)?->form !== null);
        self::assertEqualsCanonicalizing(array_values($forms), array_keys(self::formNeeds()));
    }

    /**
     * A box a form needs is there as its token or the token's _input twin (the box without
     * its label), wherever the form has both: either one sends the same name.
     */
    #[DataProvider('formNeeds')]
    public function testANeededBoxIsThereAsItsTokenOrItsTwin(string $key): void
    {
        $form = TemplateCatalog::profile($key)?->form;
        self::assertNotNull($form, $key);
        foreach (TemplateCatalog::profile($key)->needs as $need) {
            // A need that isn't only boxes, like the question shown with its box, has its own list.
            if (array_diff($need->anyOf, array_keys($form->boxes)) !== []) {
                continue;
            }
            foreach ($need->anyOf as $token) {
                $twin = substr($token, 0, -1) . '_input}';
                if (isset($form->boxes[$token], $form->boxes[$twin])) {
                    self::assertContains($twin, $need->anyOf, "{$key}: {$need->id}");
                }
            }
        }
    }

    public function testResetsEmailBoxCanBeTheBoxAlone(): void
    {
        foreach (['reset_form_template', 'listing_default_reset_form_template'] as $key) {
            self::assertSame([], self::said(TemplateCatalog::profile($key), '{field_email_input}{submit_button}'), $key);
            self::assertSame(
                ['needs:email Add {field_email}. Without it, Luster turns down every form fans send: it needs the email address they joined with.'],
                self::said(TemplateCatalog::profile($key), '{submit_button}'),
                $key,
            );
        }
    }

    /**
     * A box a form needs, inside a block that can be off, is needed that way too: Reset's
     * email box inside {if_update_url} is gone when a host page leaves that link out.
     */
    public function testAFormsBoxInsideABlockIsNeededWhenTheBlockIsOff(): void
    {
        self::assertSame(
            ['needs:email Add {field_email}. Without it, Luster turns down every form fans send: it needs the email address they joined with. (This only happens when {if_update_url} is off.)'],
            self::said(TemplateCatalog::profile('reset_form_template'), '{if_update_url}{field_email}{/if_update_url}{submit_button}'),
        );
    }

    /**
     * A condition the renderer works out from others goes with them: {if_any_link} is on
     * whenever {if_update_url} is, and on KIM forms {if_lost_password_url} is another
     * name for {if_kim_reset_url}.
     */
    public function testAFormsConditionsWorkedOutFromOthersGoWithThem(): void
    {
        self::assertSame([], self::said(
            TemplateCatalog::profile('join_form_template'),
            '{field_name}{field_email}{field_country}{captcha_block}{submit_button}'
                . '{if_update_url}{field_password}{/if_update_url}{if_any_link}{field_password_confirm}{/if_any_link}',
        ));
        $kim = '{field_name}{field_email}{field_fanlisting_id}{captcha_block}{submit_button}';
        self::assertSame([], self::said(
            TemplateCatalog::profile('kim_signup_form_template'),
            $kim . '{if_kim_reset_url}{field_password}{/if_kim_reset_url}{if_lost_password_url}{field_password_confirm}{/if_lost_password_url}',
        ));
        self::assertSame([], self::said(
            TemplateCatalog::profile('kim_signup_form_template'),
            $kim . '{if_kim_update_url}{field_password}{/if_kim_update_url}{if_kim_link_before_list}{field_password_confirm}{/if_kim_link_before_list}',
        ));
        self::assertSame(
            ['needs:password_confirm Add {field_password_confirm} next to {field_password}. Without it, Luster turns down every fan who types a password: it needs the password typed twice. (This only happens when {if_kim_link_before_list} is off and {if_kim_any_link} is on.)'],
            self::said(
                TemplateCatalog::profile('kim_signup_form_template'),
                $kim . '{if_kim_any_link}{field_password}{/if_kim_any_link}{if_kim_link_before_list}{field_password_confirm}{/if_kim_link_before_list}',
            ),
        );
        // Inside every one of its conditions, which come down to four page addresses: all are tried.
        $profile = TemplateCatalog::profile('kim_signup_form_template');
        $around  = array_diff($profile->conditions, array_keys($profile->derived));
        self::assertCount(4, $around);
        $email = implode('', array_map(static fn(string $name): string => '{if_' . $name . '}', $profile->conditions)) . '{field_email}'
            . implode('', array_map(static fn(string $name): string => '{/if_' . $name . '}', array_reverse($profile->conditions)));
        self::assertSame(
            ['needs:email Add {field_email}. Without it, Luster turns down every form fans send: it needs their email address. (This only happens sometimes.)'],
            self::said($profile, '{field_name}{field_fanlisting_id}{captcha_block}{submit_button}' . $email),
        );
        // In a tag: two names for the reset page's address are never one on and one off, and
        // five names there are four conditions, so it's read every way.
        $update = TemplateCatalog::profile('kim_update_form_template');
        self::assertSame([], self::said(
            $update,
            '{field_email}{field_password}{submit_button}{if_lost_password_url}<input name="pet" {if_kim_reset_url}disabled{/if_kim_reset_url}>{/if_lost_password_url}',
        ));
        self::assertSame(
            ['needs:email Add {field_email}. Without it, Luster turns down every form fans send: it needs the email address they signed up with. (This only happens when {if_kim_reset_url} is on.)'],
            self::said($update, '{field_password}{submit_button}<input name="email" {if_kim_list_url}data-a{/if_kim_list_url} {if_kim_join_url}data-b{/if_kim_join_url}'
                . ' {if_kim_update_url}data-c{/if_kim_update_url} {if_kim_overview_url}data-d{/if_kim_overview_url} {if_kim_reset_url}disabled{/if_kim_reset_url}>'),
        );
        // Inside {if_lost_password_url}, {if_kim_reset_url} is on: never a <form>, and a box that's only there disabled.
        self::assertSame([], self::said(
            $update,
            '{field_email}{field_password}{submit_button}{if_lost_password_url}<form{if_kim_reset_url}-x{/if_kim_reset_url}>Text</form{if_kim_reset_url}-x{/if_kim_reset_url}>{/if_lost_password_url}',
        ));
        self::assertSame(
            ['needs:email Add {field_email}. Without it, Luster turns down every form fans send: it needs the email address they signed up with.'],
            self::said($update, '{field_password}{submit_button}{if_lost_password_url}<input name="email" {if_kim_reset_url}disabled{/if_kim_reset_url}>{/if_lost_password_url}'),
        );
        // Nothing works out a condition from one that's settled early, one at a time.
        foreach (TemplateCatalog::keys() as $key) {
            $profile = TemplateCatalog::profile($key);
            foreach ($profile->derived as $name => $bases) {
                foreach ([$name, ...$bases] as $condition) {
                    self::assertFalse($profile->isEarlyCondition($condition), $key . ': ' . $condition);
                }
            }
        }
    }

    /**
     * Join reads a box for each of the listing's own fields as "field_" and the field's
     * name (FieldAnswers::fromPost()), so a box of the owner's own for one is read. No
     * other form reads those.
     */
    public function testOnlyJoinReadsTheListingsOwnFields(): void
    {
        foreach (TemplateCatalog::keys() as $key) {
            $form = TemplateCatalog::profile($key)?->form;
            if ($form !== null) {
                self::assertSame(str_ends_with($key, 'join_form_template'), $form->reads('field_colour'), $key);
            }
        }
        $found = TemplateChecker::checkProfile(TemplateCatalog::profile('join_form_template'), '{field_name}{field_email}{captcha_block}{submit_button}<input name="field_colour">');
        self::assertSame([], $found);
    }

    /** @return list<string> each finding as "code message" */
    private static function said(TemplateProfile $profile, string $template): array
    {
        return array_map(static fn(Finding $f): string => $f->code . ' ' . $f->message, TemplateChecker::checkProfile($profile, $template));
    }
}
