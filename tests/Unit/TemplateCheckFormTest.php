<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Support\TemplateCheck\Finding;
use Luster\Support\TemplateCheck\FormProfile;
use Luster\Support\TemplateCheck\Need;
use Luster\Support\TemplateCheck\TemplateChecker;
use Luster\Support\TemplateCheck\TemplateProfile;
use Luster\Tests\Unit\Support\SpeedLimit;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What the checker says about a form's own HTML, its needs that only apply when
 * something else is there, and conditions that are always settled the same way: each
 * rule with a template that breaks it and one that doesn't, on a form made up for the
 * test. The real forms' profiles have tests of their own.
 */
final class TemplateCheckFormTest extends TestCase
{
    /**
     * A form with a name box, a password box and its confirm box, a question, a link
     * condition and its opposite, and a step that's always on and one that's always off.
     * It reads "name", "password", "password_confirm", "answer" and any "extra_..." box.
     * $derived are conditions worked out from others, $more conditions of its own besides.
     *
     * @param array<string, list<string>> $derived
     * @param list<string>                $more
     * @param list<array{string, string}> $opposites more opposites, of those
     */
    private static function form(array $derived = [], array $more = [], array $opposites = []): TemplateProfile
    {
        $boxes = [
            '{field_name}' => 'name', '{field_name_input}' => 'name', '{field_password}' => 'password',
            '{field_password_confirm}' => 'password_confirm', '{captcha_block}' => 'answer', '{captcha_block_input}' => 'answer',
        ];
        return new TemplateProfile(
            'form_template',
            'Form',
            values: [...array_map(static fn(string $token): string => substr($token, 1, -1), array_keys($boxes)), 'captcha_question', 'submit_button', 'link'],
            conditions: array_values(array_unique(['link', 'no_link', ...array_keys($derived), ...array_merge([], ...array_values($derived)), ...$more])),
            opposites: [['link', 'no_link'], ...$opposites],
            needs: [
                new Need('submit', ['{submit_button}'], 'Nobody can send it.', orHtml: FormProfile::SUBMIT_HTML),
                new Need('name', ['{field_name}', '{field_name_input}'], 'No name box.', orHtml: FormProfile::boxHtml('name')),
                new Need('confirm', ['{field_password_confirm}'], 'No confirm box.', orHtml: FormProfile::boxHtml('password_confirm'), when: ['{field_password}'], whenHtml: FormProfile::boxHtml('password')),
                new Need('shown', ['{captcha_question}', '{captcha_block}'], 'No question.', when: ['{captcha_block_input}']),
            ],
            tokenTips: ['{if_later}' => '{if_later} never shows.'],
            earlyConditions: ['now', 'later'],
            fixed: ['now' => true, 'later' => false],
            form: new FormProfile($boxes, ['extra_']),
            derived: $derived,
        );
    }

    /** What's needed of every template below but the one under test. */
    private const OK = '{field_name}{submit_button}';

    /**
     * @return list<string> "level code text" for each finding, in order
     */
    private static function found(string $template, ?TemplateProfile $profile = null): array
    {
        return array_map(
            static fn(Finding $f): string => trim($f->level . ' ' . $f->code . ' ' . $f->text),
            TemplateChecker::checkProfile($profile ?? self::form(), $template),
        );
    }

    /**
     * @return list<string> "code text: message" for each need's finding, in order
     */
    private static function needs(string $template, ?TemplateProfile $profile = null): array
    {
        return array_values(array_map(
            static fn(Finding $f): string => $f->code . ' ' . $f->text . ': ' . $f->message,
            array_filter(TemplateChecker::checkProfile($profile ?? self::form(), $template), static fn(Finding $f): bool => str_starts_with($f->code, 'needs:')),
        ));
    }

    // ---------------------------------------------------------------------
    // A way to send it
    // ---------------------------------------------------------------------

    /** @return array<string, array{string, bool}> template => whether it can be sent */
    public static function buttons(): array
    {
        return [
            'the token'                 => ['{submit_button}', true],
            'a button with no type'     => ['<button>Send</button>', true],
            'a submit button'           => ['<button class="x" type="submit">Send</button>', true],
            'a submit input'            => ['<input type=submit value="Send">', true],
            'an image input'            => ["<input type='image' src='send.png' alt='Send'>", true],
            'a plain button'            => ['<button type="button">Send</button>', false],
            'a reset button'            => ['<BUTTON TYPE=RESET>Clear</BUTTON>', false],
            'a text input'              => ['<input type="text" value="submit">', false],
            'a button in a comment'     => ['<!-- <button>Send</button> -->', false],
            'the token in a comment'    => ['<!-- {submit_button} -->', false],
            'a button that never shows' => ['{if_later}<button>Send</button>{/if_later}', false],
            'a button that always does' => ['{if_now}<button>Send</button>{/if_now}', true],
            'a disabled button'         => ['<button type="submit" disabled>Send</button>', false],
            'a tag like it'             => ['<button-row>Send</button-row>', false],
            'a type in another value'   => ['<button title="type=button">Send</button>', true],
            'a data-type'               => ['<button data-type="reset">Send</button>', true],
            'a > in a quoted value'     => ['<button title="a>b" type="button">Send</button>', false],
            'an input with a data-type' => ['<input data-type="submit" value="Send">', false],
            'type written twice'        => ['<button type="button" type="submit">Send</button>', false],
            'an input\'s type twice'    => ['<input type="text" type="submit">', false],
            'inside its own opposite'   => ['{if_link}{if_no_link}<button>Send</button>{/if_no_link}{/if_link}', false],
            'a type with no value first' => ['<button type type="reset">Send</button>', true],
            'an input\'s, first'        => ['<input type type="submit">', false],
            'a type in references'      => ['<button type="re&#115;et">Clear</button>', false],
            'an input\'s, in references' => ['<input type="&#x73;ubmit" value="Send">', true],
            'only when a block is on'   => ['{if_link}<button>Send</button>{/if_link}', false],
            'one way or the other'      => ['{if_link}<button>Send</button>{/if_link}{if_no_link}{submit_button}{/if_no_link}', true],
            'in a disabled fieldset'    => ['<fieldset disabled><button>Send</button></fieldset>', false],
            'the token in one'          => ['<fieldset disabled>{submit_button}</fieldset>', false],
            'in its first legend'       => ['<fieldset disabled><legend><button>Send</button></legend></fieldset>', true],
            'in its second legend'      => ['<fieldset disabled><legend>a</legend><legend><button>Send</button></legend></fieldset>', false],
            'after one'                 => ['<fieldset disabled></fieldset><button>Send</button>', true],
            'in a fieldset not disabled' => ['<fieldset><button>Send</button></fieldset>', true],
            'disabled only when a block is on' => ['<button {if_link}disabled{/if_link}>Send</button>', false],
            'disabled in a block that never shows' => ['<button {if_later}disabled{/if_later}>Send</button>', true],
            'a type only when a block is on' => ['<button {if_link}type="button"{/if_link}>Send</button>', false],
            'a type that sends either way' => ['<input {if_link}type="submit"{/if_link}{if_no_link}type="image"{/if_no_link}>', true],
            'in a fieldset disabled only when a block is on' => ['<fieldset {if_link}disabled{/if_link}>{submit_button}</fieldset>', false],
            'in its first legend either way' => ['<fieldset disabled>{if_link}<legend>{submit_button}</legend>{/if_link}<legend><button>Send</button></legend></fieldset>', true],
            'in a legend that\'s second when a block is on' => ['<fieldset disabled>{if_link}<legend>a</legend>{/if_link}<legend><button>Send</button></legend></fieldset>', false],
        ];
    }

    #[DataProvider('buttons')]
    public function testAFormNeedsAWayToSendIt(string $template, bool $sent): void
    {
        $said = array_filter(self::found('{field_name}' . $template), static fn(string $line): bool => str_starts_with($line, 'problem needs:submit'));
        self::assertSame(!$sent, $said !== [], $template);
    }

    // ---------------------------------------------------------------------
    // A box it needs
    // ---------------------------------------------------------------------

    /** @return array<string, array{string, bool}> template => whether it has the name box */
    public static function nameBoxes(): array
    {
        return [
            'the token'           => ['{field_name}', true],
            'its _input twin'     => ['{field_name_input}', true],
            'double quotes'       => ['<input type="text" name="name">', true],
            'single quotes'       => ["<input name='name' />", true],
            'no quotes'           => ['<textarea name=name></textarea>', true],
            'a slash before it'   => ['<input/name="name">', true],
            'a > in a quoted value' => ['<input title="a>b" name="name">', true],
            'a list'              => ['<select name="name[]"></select>', false],
            'another case'        => ['<input name="Name">', false],
            'a data-name'         => ['<input data-name="name">', false],
            'in another value'    => ['<input title=\' name="name"\' name="names">', false],
            'a disabled box'      => ['<input name="name" disabled>', false],
            'a tag like it'       => ['<input-row name="name">', false],
            'first of two names'  => ['<input name="name" name="names">', true],
            'second of two names' => ['<input name="names" name="name">', false],
            'another name'        => ['<input name="names">', false],
            'a name like it'      => ['<input name="fan_name">', false],
            'in a comment'        => ['<!-- <input name="name"> -->', false],
            'in a box of its own' => ['<textarea><input name="name"></textarea>', false],
            'inside its own opposite' => ['{if_link}{if_no_link}<input name="name">{/if_no_link}{/if_link}', false],
            'a reset button'      => ['<input type="reset" name="name">', false],
            'a plain button'      => ['<INPUT TYPE=BUTTON name="name">', false],
            'an image button'     => ['<input type="image" name="name">', false],
            'a name with no value first' => ['<input name name="name">', false],
            'a name in references' => ['<input name="n&#97;me">', true],
            'only when a block is on' => ['{if_link}{field_name}{/if_link}', false],
            'one way or the other' => ['{if_link}{field_name}{/if_link}{if_no_link}<input name="name">{/if_no_link}', true],
            'in a disabled fieldset' => ['<fieldset disabled><input name="name"></fieldset>', false],
            'the token in one'    => ['<FIELDSET DISABLED>{field_name}</FIELDSET>', false],
            'in its first legend' => ['<fieldset disabled><legend>{field_name}</legend></fieldset>', true],
            'in it, after a <br>' => ['<fieldset disabled><br><legend>{field_name}</legend></fieldset>', true],
            'in a legend that isn\'t its child' => ['<fieldset disabled><div><legend>{field_name}</legend></div></fieldset>', false],
            'in one only when a block is on' => ['{if_link}<fieldset disabled>{/if_link}{field_name}{if_link}</fieldset>{/if_link}', false],
            'in one disabled only when a block is on' => ['<fieldset {if_link}disabled{/if_link}>{field_name}</fieldset>', false],
            'disabled only when a block is on' => ['<input name="name" {if_link}disabled{/if_link}>', false],
            'disabled in a block that always shows' => ['<input name="name" {if_now}disabled{/if_now}>', false],
            'a name only when a block is on' => ['<input {if_link}name="name"{/if_link}>', false],
            'a name either way' => ['<input {if_link}name="name"{/if_link}{if_no_link}name="name"{/if_no_link}>', true],
            'in its first legend either way' => ['<fieldset disabled>{if_link}<legend>{field_name}</legend>{/if_link}<legend><input name="name"></legend></fieldset>', true],
            'in a legend that\'s second when a block is on' => ['<fieldset disabled>{if_link}<legend>a</legend>{/if_link}<legend>{field_name}</legend></fieldset>', false],
            'in a legend only when a block is on' => ['<fieldset disabled>{if_link}<legend>{/if_link}{field_name}{if_link}</legend>{/if_link}</fieldset>', false],
        ];
    }

    #[DataProvider('nameBoxes')]
    public function testABoxTheFormNeedsIsATokenOrABoxOfYourOwn(string $template, bool $met): void
    {
        $said = array_filter(self::found('{submit_button}' . $template), static fn(string $line): bool => str_starts_with($line, 'problem needs:name'));
        self::assertSame(!$met, $said !== [], $template);
    }

    public function testANeedMetOnlySomeWaysIsSaidWithWhen(): void
    {
        $needs = self::needs(...);
        self::assertSame(['needs:name {field_name}: No name box. (This only happens when {if_link} is off.)'], $needs('{submit_button}{if_link}{field_name}{/if_link}'));
        self::assertSame(['needs:name {field_name}: No name box. (This only happens when {if_no_link} is off.)'], $needs('{submit_button}{if_no_link}{field_name}{/if_no_link}'));
        // A password box one way and its confirm box only the other way.
        self::assertSame(
            ['needs:confirm {field_password_confirm}: No confirm box. (This only happens when {if_link} is on.)'],
            $needs(self::OK . '{if_link}{field_password}{/if_link}{if_no_link}{field_password_confirm}{/if_no_link}'),
        );
        self::assertSame([], $needs(self::OK . '{if_link}{field_password}{field_password_confirm}{/if_link}'));
        self::assertSame(
            ['needs:confirm {field_password}: No confirm box. (This only happens when {if_link} is on.)'],
            $needs(self::OK . '{if_link}{field_password}{/if_link}'),
        );
        // Turned off by its own tag one way.
        self::assertSame(
            ['needs:name <input name="name" {if_link}disabled{/if_link}>: No name box. (This only happens when {if_link} is on.)'],
            $needs('{submit_button}<input name="name" {if_link}disabled{/if_link}>'),
        );
        self::assertSame(
            ['needs:name {field_name}: No name box. (This only happens when {if_no_link} is on.)'],
            $needs('{submit_button}<fieldset {if_no_link}disabled{/if_no_link}>{field_name}</fieldset>'),
        );
        // A disabled fieldset that's there only one way.
        self::assertSame(
            ['needs:name {field_name}: No name box. (This only happens when {if_link} is on.)'],
            $needs('{submit_button}{if_link}<fieldset disabled>{/if_link}{field_name}{if_link}</fieldset>{/if_link}'),
        );
    }

    /**
     * A condition the renderer works out from others (any of them on, or another name
     * for one) is tried only the ways it can come out with them.
     */
    public function testAConditionWorkedOutFromOthersGoesWithThem(): void
    {
        $profile = self::form(['any_link' => ['link', 'other'], 'alias' => ['link'], 'unlinked' => ['no_link']]);
        self::assertSame([], self::needs(self::OK . '{if_no_link}{field_password}{/if_no_link}{if_unlinked}{field_password_confirm}{/if_unlinked}', $profile));
        // One written down by its opposite's name: {if_none} is on when {if_link} is, so {if_some}
        // is one decision with {if_link}, named by the first one written.
        $opposite = self::form(['none' => ['link']], ['some'], [['some', 'none']]);
        self::assertSame([], self::needs(self::OK . '{if_link}{field_password}{/if_link}{if_none}{field_password_confirm}{/if_none}', $opposite));
        self::assertSame(
            ['needs:confirm {field_password_confirm}: No confirm box. (This only happens when {if_link} is on.)'],
            self::needs(self::OK . '{if_link}{field_password}{/if_link}{if_some}{field_password_confirm}{/if_some}', $opposite),
        );
        // And one written down by the name of the pair that sorts second: {if_zero} is on when {if_link} is.
        $second = self::form(['zero' => ['link']], ['alpha'], [['alpha', 'zero']]);
        self::assertSame([], self::needs(self::OK . '{if_link}{field_password}{/if_link}{if_zero}{field_password_confirm}{/if_zero}', $second));
        self::assertSame(
            ['needs:confirm {field_password_confirm}: No confirm box. (This only happens when {if_link} is on.)'],
            self::needs(self::OK . '{if_link}{field_password}{/if_link}{if_alpha}{field_password_confirm}{/if_alpha}', $second),
        );
        self::assertSame([], self::needs(self::OK . '{if_link}{field_password}{/if_link}{if_any_link}{field_password_confirm}{/if_any_link}', $profile));
        self::assertSame([], self::needs(self::OK . '{if_link}{field_password}{/if_link}{if_alias}{field_password_confirm}{/if_alias}', $profile));
        self::assertSame([], self::needs(self::OK . '{if_alias}{field_password}{/if_alias}{if_link}{field_password_confirm}{/if_link}', $profile));
        self::assertSame(
            ['needs:confirm {field_password_confirm}: No confirm box. (This only happens when {if_link} is off and {if_any_link} is on.)'],
            self::needs(self::OK . '{if_any_link}{field_password}{/if_any_link}{if_link}{field_password_confirm}{/if_link}', $profile),
        );
        self::assertSame(
            ['needs:confirm {field_password_confirm}: No confirm box. (This only happens when {if_link} is on.)'],
            self::needs(self::OK . '{if_link}{field_password}{/if_link}{if_no_link}{if_any_link}{field_password_confirm}{/if_any_link}{/if_no_link}', $profile),
        );
        // A box that's there only when it's disabled sends nothing.
        self::assertSame([], self::found(self::OK . '{if_alias}<input name="pet" {if_link}disabled{/if_link}>{/if_alias}', $profile));
        // {if_alias} is another name for {if_link}, so {if_no_link} never shows inside it.
        self::assertSame(
            ['check unread_box <input name="pet" {if_no_link}disabled{/if_no_link}>', 'check never_shown {if_no_link}'],
            self::found(self::OK . '{if_alias}<input name="pet" {if_no_link}disabled{/if_no_link}>{/if_alias}', $profile),
        );
        // A box that's only ever there disabled isn't turned off by a fieldset: there's none.
        self::assertSame(
            ['needs:name : No name box.'],
            self::needs('{submit_button}{if_alias}<input name="name" {if_link}disabled{/if_link}>{/if_alias}', $profile),
        );
        self::assertSame(
            ['needs:name <input name="name">: No name box. (<input name="name"> is inside a disabled <fieldset>, so it\'s turned off.)'],
            self::needs('{submit_button}{if_link}<input name="name" {if_alias}disabled{/if_alias}>{/if_link}<fieldset disabled>{if_alias}<input name="name">{/if_alias}</fieldset>', $profile),
        );
        self::assertSame(
            ['needs:confirm <input name="password">: No confirm box.'],
            self::needs(self::OK . '{if_alias}<input name="password" {if_link}disabled{/if_link}>{/if_alias}<input name="password">', $profile),
        );
        // A confirm box needed only one way is said on the one that's there.
        self::assertSame(
            ['needs:confirm <input name="password_confirm">: No confirm box. (This only happens when {if_alias} is off.)'],
            self::needs(self::OK . '{if_alias}<input name="password_confirm" {if_link}disabled{/if_link}>{/if_alias}{field_password}{if_link}<input name="password_confirm">{/if_link}', $profile),
        );
        // A form tag only a way the blocks around it never let it be drawn isn't one.
        self::assertSame([], self::found(self::OK . '{if_alias}<form{if_link}-x{/if_link}>Text</form{if_link}-x{/if_link}>{/if_alias}', $profile));
        self::assertSame(
            [
                'problem form_tag <form{if_no_link}-x{/if_no_link}>', 'problem form_tag </form{if_no_link}-x{/if_no_link}>',
                'check never_shown {if_no_link}', 'check never_shown {if_no_link}',
            ],
            self::found(self::OK . '{if_alias}<form{if_no_link}-x{/if_no_link}>Text</form{if_no_link}-x{/if_no_link}>{/if_alias}', $profile),
        );
    }

    /**
     * Past ten conditions around a need's boxes, the ways aren't all tried: any place
     * it's met at will do, and a Tip says so.
     */
    public function testABoxInsideTooManyConditionsHasATip(): void
    {
        $names   = array_map(static fn(int $i): string => 'c' . $i, range(0, 10));
        $profile = self::form(more: $names);
        $around  = static fn(array $names, string $inside): string => implode('', array_map(static fn(string $n): string => '{if_' . $n . '}', $names))
            . $inside . implode('', array_map(static fn(string $n): string => '{/if_' . $n . '}', array_reverse($names)));
        $limit = 'tip form_limit';

        $ten = self::found('{submit_button}' . $around(array_slice($names, 0, 10), '{field_name}'), $profile);
        self::assertNotContains($limit, $ten);
        self::assertSame(['needs:name {field_name}: No name box. (This only happens sometimes.)'], self::needs('{submit_button}' . $around(array_slice($names, 0, 10), '{field_name}'), $profile));

        $eleven = self::found('{submit_button}' . $around($names, '{field_name}'), $profile);
        self::assertSame([$limit], $eleven);
        // A box that's nowhere is still said, and one of the form's own boxes counts.
        self::assertSame(['problem needs:name', $limit], self::found($around($names, '{submit_button}'), $profile));
        self::assertSame(['problem needs:confirm {field_password}', $limit], self::found(self::OK . $around($names, '{field_password}'), $profile));
        self::assertSame([$limit], self::found(self::OK . $around($names, '<fieldset disabled><input name="extra_a"></fieldset>'), $profile));
        // A form tag there is taken to be drawn.
        self::assertSame(['problem form_tag <form>', $limit], self::found(self::OK . $around($names, '<form>'), $profile));
        // Said once for the form, however many needs it's true of.
        self::assertSame([$limit], array_values(array_filter(
            self::found($around($names, '{submit_button}') . $around($names, '{field_name}'), $profile),
            static fn(string $line): bool => $line === $limit,
        )));

        // Inside one tag, past sixteen ways (four conditions), it's read as written.
        $inside = static fn(array $names, string $last): string => '<input name="name"'
            . implode('', array_map(static fn(string $n): string => ' {if_' . $n . '}data-' . $n . '{/if_' . $n . '}', $names)) . ' ' . $last . '>';
        self::assertSame(
            ['needs:name ' . $inside(array_slice($names, 0, 3), '{if_c3}disabled{/if_c3}') . ': No name box. (This only happens when {if_c3} is on.)'],
            self::needs('{submit_button}' . $inside(array_slice($names, 0, 3), '{if_c3}disabled{/if_c3}'), $profile),
        );
        self::assertSame([$limit], self::found('{submit_button}' . $inside(array_slice($names, 0, 4), '{if_c4}disabled{/if_c4}'), $profile));
        // A disabled fieldset with more than ten conditions around the tags that decide what's in it.
        self::assertSame([$limit], self::found(self::OK . '<fieldset disabled>' . implode('', array_map(
            static fn(string $n): string => '{if_' . $n . '}<b>' . $n . '</b>{/if_' . $n . '}',
            $names,
        )) . '<input name="extra_a"></fieldset>', $profile));
        // Only a tag the form's checks read.
        self::assertSame([], self::found(self::OK . '<p' . implode('', array_map(static fn(string $n): string => ' {if_' . $n . '}data-' . $n . '{/if_' . $n . '}', $names)) . '></p>', $profile));
    }

    /**
     * A block in a tag's name changes which element it is: each way is read as the
     * element it is then. Text that's never a tag (a comment, a quoted value, a text
     * box) isn't read as one.
     */
    public function testATagIsTheElementItIsEachWay(): void
    {
        self::assertSame(
            ['needs:name {field_name}: No name box. (This only happens when {if_link} is on.)'],
            self::needs('<fieldset disabled><legend{if_link}-x{/if_link}>{field_name}</legend{if_link}-x{/if_link}></fieldset>{submit_button}'),
        );
        self::assertSame(
            ['needs:name <input{if_link}-x{/if_link} name="name">: No name box. (This only happens when {if_link} is on.)'],
            self::needs('{submit_button}<input{if_link}-x{/if_link} name="name">'),
        );
        self::assertSame(
            ['needs:submit <butto{if_link}n{/if_link}>: Nobody can send it. (This only happens when {if_link} is off.)'],
            self::needs('{field_name}<butto{if_link}n{/if_link}>Send</button>'),
        );
        self::assertSame(['problem form_tag <form{if_link}x{/if_link}>'], self::found(self::OK . '<form{if_link}x{/if_link}>'));
        // A block after the name is part of the tag.
        self::assertSame(
            ['needs:name <input{if_link} disabled{/if_link} name="name">: No name box. (This only happens when {if_link} is on.)'],
            self::needs('{submit_button}<input{if_link} disabled{/if_link} name="name">'),
        );
        foreach (['<!-- <input{if_link}-x{/if_link}> -->', '<p title="<form{if_link}x{/if_link}>">a</p>', '<textarea name="extra_a"><form{if_link}x{/if_link}></textarea>'] as $never) {
            self::assertSame([], self::found(self::OK . $never), $never);
        }
    }

    /**
     * Which <legend> is a fieldset's first child depends on the blocks around the tags
     * between them: a <div> that's only there one way takes the legend in it out of
     * the fieldset's children that way.
     */
    public function testAFieldsetsFirstLegendIsTheOneThatIsEachWay(): void
    {
        self::assertSame([], self::needs(
            '<fieldset disabled>{if_link}<div>{/if_link}<legend><input name="name"></legend>{if_link}</div><legend>{field_name}</legend>{/if_link}</fieldset>{submit_button}',
        ));
        self::assertSame(
            ['needs:name {field_name}: No name box. (This only happens when {if_link} is on.)'],
            self::needs('<fieldset disabled>{if_link}<div>{/if_link}<legend>{field_name}</legend>{if_link}</div>{/if_link}</fieldset>{submit_button}'),
        );
        // A closing tag a block takes out leaves the fieldset open that way.
        self::assertSame(
            ['needs:name {field_name}: No name box. (This only happens when {if_link} is off.)'],
            self::needs('<div><fieldset disabled>{if_link}</div>{/if_link}{field_name}</fieldset>{submit_button}'),
        );
    }

    public function testABoxADisabledFieldsetHoldsIsSaidSo(): void
    {
        $found = array_values(array_filter(
            TemplateChecker::checkProfile(self::form(), '{submit_button}<fieldset disabled>{field_name}</fieldset>'),
            static fn(Finding $f): bool => $f->code === 'needs:name',
        ));
        self::assertCount(1, $found);
        self::assertSame('{field_name}', $found[0]->text);
        self::assertSame('No name box. ({field_name} is inside a disabled <fieldset>, so it\'s turned off.)', $found[0]->message);
    }

    public function testATagOfAnyLengthIsReadWholeAndQuickly(): void
    {
        $start = microtime(true);
        // A name far along a long tag still counts.
        self::assertSame([], self::found('{submit_button}<input ' . str_repeat('data-a="b" ', 6000) . 'name="name">'));
        // Boxes written inside a quoted value aren't tags.
        self::assertSame(['problem needs:name'], self::found('{submit_button}<input title="' . str_repeat("<input name='name' ", 3000) . '">'));
        self::assertLessThan(SpeedLimit::seconds(3.0), microtime(true) - $start);
    }

    // ---------------------------------------------------------------------
    // Needs that only apply when something else is there
    // ---------------------------------------------------------------------

    public function testAPasswordBoxNeedsItsConfirmBox(): void
    {
        self::assertSame(['problem needs:confirm {field_password}'], self::found(self::OK . '{field_password}'));
        self::assertSame([], self::found(self::OK . '{field_password}{field_password_confirm}'));
        self::assertSame([], self::found(self::OK . '{field_password}<input type="password" name="password_confirm">'));
        // Without a password box, no confirm box is needed.
        self::assertSame([], self::found(self::OK));
        // A password box of the owner's own needs it too, and is where it's said.
        self::assertSame(['problem needs:confirm <input type="password" name="password">'], self::found(self::OK . '<input type="password" name="password">'));
    }

    public function testAPasswordBoxNobodySeesNeedsNothing(): void
    {
        self::assertSame([], self::found(self::OK . '<!-- {field_password} -->'));
        self::assertSame(['tip token_tip {if_later}'], self::found(self::OK . '{if_later}{field_password}{/if_later}'));
    }

    public function testAConfirmBoxNobodySeesIsSaidWhereItIs(): void
    {
        $finding = array_values(array_filter(
            TemplateChecker::checkProfile(self::form(), self::OK . '{field_password}<!-- {field_password_confirm} -->'),
            static fn(Finding $f): bool => $f->code === 'needs:confirm',
        ));
        self::assertCount(1, $finding);
        self::assertSame('{field_password_confirm}', $finding[0]->text);
        self::assertStringContainsString('(... is inside an HTML comment', str_replace('{field_password_confirm}', '...', $finding[0]->message));
    }

    public function testTheBoxAloneNeedsItsQuestion(): void
    {
        self::assertSame(['problem needs:shown {captcha_block_input}'], self::found(self::OK . '{captcha_block_input}'));
        self::assertSame([], self::found(self::OK . '{captcha_question} {captcha_block_input}'));
        // {captcha_block} shows the question with its box.
        self::assertSame([], self::found(self::OK . '{captcha_block}'));
        // A disabled fieldset turns boxes off, but still shows what's in it.
        self::assertSame([], self::found(self::OK . '<fieldset disabled>{captcha_question}</fieldset>{captcha_block_input}'));
    }

    // ---------------------------------------------------------------------
    // A form tag of its own
    // ---------------------------------------------------------------------

    public function testAFormTagOfItsOwnIsAProblem(): void
    {
        self::assertSame(
            ['problem form_tag <form action="/join.php" method="post">', 'problem form_tag </FORM>'],
            self::found('<form action="/join.php" method="post">' . self::OK . '</FORM>'),
        );
        self::assertStringStartsWith('Take out this </form> tag', TemplateChecker::checkProfile(self::form(), self::OK . '</form>')[0]->message);
        // A disabled fieldset turns off boxes, not a form tag.
        self::assertSame(
            ['problem form_tag <form>', 'problem form_tag </form>'],
            self::found(self::OK . '<fieldset disabled><form>x</form></fieldset>'),
        );
    }

    /** @return array<string, array{string}> */
    public static function notFormTags(): array
    {
        return [
            'in a comment'      => ['<!-- <form> -->'],
            'in a script'       => ['<script>var a = "<form>";</script>'],
            'in a text box'     => ['<textarea><form></textarea>'],
            'that never shows'  => ['{if_later}<form>{/if_later}'],
            'inside its own opposite' => ['{if_link}{if_no_link}<form>{/if_no_link}{/if_link}'],
            'another tag'       => ['<formula>x</formula>'],
            'a tag like it'     => ['<form-row>x</form-row>'],
            'text'              => ['form &lt;form&gt;'],
        ];
    }

    #[DataProvider('notFormTags')]
    public function testAFormTagNobodysBrowserReadsIsFine(string $template): void
    {
        self::assertSame([], array_values(array_filter(self::found(self::OK . $template), static fn(string $line): bool => str_contains($line, 'form_tag'))));
    }

    // ---------------------------------------------------------------------
    // The same box twice
    // ---------------------------------------------------------------------

    /** @return array<string, array{string, string|null}> template => the second box, or null */
    public static function twoBoxes(): array
    {
        return [
            'one token twice'               => ['{field_name}<p>{field_name}</p>', '{field_name}'],
            'a token and its twin'          => ['{field_name_input}{field_name}', '{field_name}'],
            'a token and a box of your own' => ['{field_name}<input name="name">', '<input name="name">'],
            'a hidden box with that name'   => ['{field_name}<input type="hidden" name="name" value="x">', '<input type="hidden" name="name" value="x">'],
            'a box before the token'        => ['<input name="name">{field_name}', '{field_name}'],
            'radio buttons of one group'    => ['{field_name_input}<input type="radio" name="extra_a"><input type="radio" name="extra_a">', null],
            'a list'                        => ['{field_name}<input type="checkbox" name="extra_b[]"><input type="checkbox" name="extra_b[]">', null],
            'one in a comment'              => ['{field_name}<!-- {field_name} -->', null],
            'one disabled'                  => ['{field_name}<input name="name" disabled>', null],
            'one in a block never shown'    => ['{field_name}{if_later}{field_name}{/if_later}', null],
            'one inside its own opposite'   => ['{field_name}{if_link}{if_no_link}<input name="name">{/if_no_link}{/if_link}', null],
            'one in a disabled fieldset'    => ['{field_name}<fieldset disabled><input name="name"></fieldset>', null],
            'one in a fieldset not disabled' => ['{field_name}<fieldset><input name="name"></fieldset>', '<input name="name">'],
            'a name in references'          => ['{field_name}<input name="&#110;ame">', '<input name="&#110;ame">'],
            'one in a link block'           => ['{field_name}{if_link}{field_name}{/if_link}', '{field_name}'],
            'two different boxes'           => ['{field_name}{field_password}{field_password_confirm}', null],
            'one each way'                  => ['{if_link}{field_name}{/if_link}{if_no_link}<input name="name">{/if_no_link}', null],
            'one off whenever the other shows' => ['<input name="name" {if_link}disabled{/if_link}>{if_link}{field_name}{/if_link}', null],
            'one in a fieldset off whenever the other shows' => ['{if_link}{field_name}{/if_link}<fieldset {if_link}disabled{/if_link}><input name="name"></fieldset>', null],
            'both, one way'                 => ['{if_link}{field_name}{/if_link}<input name="name" {if_no_link}disabled{/if_no_link}>', '<input name="name" {if_no_link}disabled{/if_no_link}>'],
            'one named either way'          => ['{field_name}<input {if_link}name="name"{/if_link}{if_no_link}name="name"{/if_no_link}>', '<input {if_link}name="name"{/if_link}{if_no_link}name="name"{/if_no_link}>'],
            'the second and third together' => ['{if_link}{field_name}{/if_link}{if_no_link}{field_name_input}{/if_no_link}{if_no_link}<input name="name">{/if_no_link}', '<input name="name">'],
            'a radio button after the first with a box' => [
                '{if_link}<input type="radio" name="name" value="a">{/if_link}<input type="radio" name="name" value="b" {if_link}disabled{/if_link}><input name="name" {if_link}disabled{/if_link}>',
                '<input name="name" {if_link}disabled{/if_link}>',
            ],
            'radio buttons never with a box' => [
                '{if_link}<input type="radio" name="name" value="a">{/if_link}<input type="radio" name="name" value="b" {if_no_link}disabled{/if_no_link}>{if_no_link}<input name="name">{/if_no_link}',
                null,
            ],
        ];
    }

    #[DataProvider('twoBoxes')]
    public function testTheSameBoxTwiceIsACheck(string $template, ?string $second): void
    {
        $said = array_values(array_filter(self::found('{submit_button}' . $template), static fn(string $line): bool => str_starts_with($line, 'check same_box')));
        self::assertSame($second === null ? [] : ['check same_box ' . $second], $said);
    }

    // ---------------------------------------------------------------------
    // A box the form doesn't read
    // ---------------------------------------------------------------------

    public function testABoxTheFormDoesntReadIsACheck(): void
    {
        $findings = array_values(array_filter(
            TemplateChecker::checkProfile(self::form(), self::OK . '<input name="nmae"><select name="pet"></select>'),
            static fn(Finding $f): bool => $f->code === 'unread_box',
        ));
        self::assertSame([Finding::CHECK, Finding::CHECK], array_map(static fn(Finding $f): string => $f->level, $findings));
        self::assertSame('Rename or take out the box called "nmae". Luster doesn\'t read it on this form, so whatever fans put in it is lost.', $findings[0]->message);
        self::assertSame('Did you mean "name"? {field_name} gives you that box.', $findings[0]->suggestion);
        self::assertSame('<select name="pet">', $findings[1]->text);
        self::assertNull($findings[1]->suggestion);
    }

    /** @return array<string, array{string}> */
    public static function readBoxes(): array
    {
        return [
            'a name it reads'          => ['<input name="password">'],
            'a name starting with one' => ['<input name="extra_colour">'],
            'one of Luster\'s own'     => ['<input type="hidden" name="_csrf" value="x">'],
            'a hidden box'             => ['<input type="hidden" name="from" value="x">'],
            'a button'                 => ['<input type="submit" name="go" value="Go">'],
            'a name from a token'      => ['<input name="{link}">'],
            'no name'                  => ['<input type="text">'],
            'in a comment'             => ['<!-- <input name="pet"> -->'],
            'a disabled box'           => ['<input name="pet" disabled>'],
            'a tag like it'            => ['<input-row name="pet">'],
            'inside its own opposite'  => ['{if_link}{if_no_link}<input name="pet">{/if_no_link}{/if_link}'],
            'in a disabled fieldset'   => ['<fieldset disabled><input name="pet"></fieldset>'],
            'a name it reads, in references' => ['<input name="p&#97;ssword">'],
            'a reset button'           => ['<input type="&#114;eset" name="pet">'],
            'named only a way it can\'t be drawn' => ['{if_link}<input {if_no_link}name="pet"{/if_no_link}>{/if_link}'],
            'disabled whenever it\'s named' => ['<input {if_link}name="pet" disabled{/if_link}>'],
        ];
    }

    #[DataProvider('readBoxes')]
    public function testABoxTheFormReadsOrThatSendsNothingIsFine(string $template): void
    {
        self::assertSame([], array_values(array_filter(self::found(self::OK . $template), static fn(string $line): bool => str_contains($line, 'unread_box'))));
    }

    public function testABoxsNameIsReadTheWayBrowsersReadIt(): void
    {
        // Not from another attribute's value or name.
        $box = '<input title=\'name="password"\' data-name="password" name="pet">';
        self::assertSame(['check unread_box ' . $box], self::found(self::OK . $box));
        // The first of a name written twice.
        self::assertSame(['check unread_box <input name="pet" name="password">'], self::found(self::OK . '<input name="pet" name="password">'));
        // A name in another case is another name.
        self::assertSame(['check unread_box <input name="Password">'], self::found(self::OK . '<input name="Password">'));
        // Its character references read.
        $found = TemplateChecker::checkProfile(self::form(), self::OK . '<input name="pe&#x74;">');
        self::assertSame('Rename or take out the box called "pet". Luster doesn\'t read it on this form, so whatever fans put in it is lost.', $found[0]->message);
    }

    public function testRadioButtonsTheFormDoesntReadAreSaidOnce(): void
    {
        self::assertSame(
            ['check unread_box <input type="radio" name="pet" value="a">'],
            self::found(self::OK . '<input type="radio" name="pet" value="a"><input type="radio" name="pet" value="b">'),
        );
    }

    // ---------------------------------------------------------------------
    // Conditions that are always settled the same way
    // ---------------------------------------------------------------------

    public function testABlockThatNeverShowsIsGoneBeforeAnythingElse(): void
    {
        // Nothing in it is read, and its Tip is said on its tag.
        self::assertSame(['tip token_tip {if_later}'], self::found(self::OK . '{if_later}{typo}<form>{/if_later}'));
        // Nothing in it counts for a need.
        self::assertSame(['problem needs:name', 'tip token_tip {if_later}'], self::found('{submit_button}{if_later}{field_name}{/if_later}'));
    }

    public function testABlockThatAlwaysShowsIsRead(): void
    {
        self::assertSame(['problem unknown_token {typo}'], self::found(self::OK . '{if_now}{typo}{/if_now}'));
        self::assertSame([], self::found('{if_now}' . self::OK . '{/if_now}'));
    }

    public function testAFindingNeverSaysWhenAConditionThatNeverChangesIsOnOrOff(): void
    {
        foreach (TemplateChecker::checkProfile(self::form(), self::OK . '{if_now}{typo}{/if_now}{if_later}x{/if_later}') as $finding) {
            self::assertStringNotContainsString('When ', $finding->message);
            self::assertStringNotContainsString('depends on', $finding->message);
        }
    }
}
