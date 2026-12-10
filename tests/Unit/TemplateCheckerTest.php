<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Core\TemplateEngine;
use Luster\Models\Member;
use Luster\Support\MembersTemplateRenderer;
use Luster\Support\TemplateCheck\Finding;
use Luster\Support\TemplateCheck\LoopProfile;
use Luster\Support\TemplateCheck\Need;
use Luster\Support\TemplateCheck\TemplateCheck;
use Luster\Support\TemplateCheck\TemplateChecker;
use Luster\Support\TemplateCheck\TemplateMode;
use Luster\Support\TemplateCheck\TemplateProfile;
use Luster\Support\TemplateCheck\TemplateView;
use Luster\Tests\Unit\Support\SpeedLimit;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The Template Checker's rules, each with a template that breaks it and one that
 * doesn't, on profiles made up for the test. The real templates' profiles have
 * tests of their own.
 */
final class TemplateCheckerTest extends TestCase
{
    // ---------------------------------------------------------------------
    // Profiles
    // ---------------------------------------------------------------------

    /** A page with two values, a pair of opposite conditions and one loop. */
    private static function page(array $needs = [], array $tips = []): TemplateProfile
    {
        return new TemplateProfile(
            'test_template',
            'Test',
            values: ['title', 'count', 'fan_field:pet'],
            conditions: ['open', 'no_open'],
            loops: [new LoopProfile('item', ['name', 'url'], ['url', 'no_url'])],
            opposites: [['open', 'no_open'], ['url', 'no_url']],
            needs: $needs,
            tokenTips: $tips,
        );
    }

    /**
     * Members: one loop filled once, found as a whole pair after the Search and Date
     * Sort conditions are settled, or no loop and the whole template per member.
     */
    private static function members(): TemplateProfile
    {
        return new TemplateProfile(
            'members_template',
            'Members List',
            values: ['member_count'],
            conditions: ['members', 'no_members'],
            loops: [new LoopProfile('member', ['fan_name'], ['fan_url'], once: true)],
            modes: [
                new TemplateMode('loop', ['member'], ['member'], triggerKind: TemplateMode::PAIR),
                new TemplateMode('legacy', [], [], false, 'when the template has an {each_member} loop', 'member', 'The whole template repeats for each member.'),
            ],
            opposites: [['members', 'no_members'], ['show_search', 'no_show_search'], ['sort_date', 'no_sort_date']],
            looseConditions: ['members', 'no_members', 'show_search', 'no_show_search', 'sort_date', 'no_sort_date'],
            earlyConditions: ['show_search', 'no_show_search', 'sort_date', 'no_sort_date'],
        );
    }

    /** Owned: sectioned with page tokens, or flat without. */
    private static function owned(): TemplateProfile
    {
        $row = ['listing_title'];
        return new TemplateProfile(
            'owned_template',
            'Owned',
            values: ['total_count'],
            conditions: ['current_listings'],
            loops: [
                new LoopProfile('current', $row, ['listing_image']),
                new LoopProfile('past', $row, ['listing_image']),
                new LoopProfile('listing', $row, ['listing_image']),
            ],
            modes: [
                new TemplateMode('sectioned', ['current', 'past'], ['current', 'past']),
                new TemplateMode('flat', [], ['listing'], false, 'when the template uses {each_current} or another section loop'),
            ],
            needs: [new Need('list', ['{each_current}', '{each_past}', '{each_listing}'], 'Nothing is listed.')],
            earlyValues: ['site_name'],
        );
    }

    /** The grouped KIM list: members inside each listing's block. */
    private static function grouped(): TemplateProfile
    {
        return new TemplateProfile(
            'grouped_template',
            'Grouped',
            values: ['site_name'],
            loops: [
                new LoopProfile('kim_listing', ['listing_title']),
                new LoopProfile('kim_member', ['member_name'], parent: 'kim_listing'),
            ],
        );
    }

    /** A form: needs a button (or a hand-written one) and the question box. */
    private static function form(): TemplateProfile
    {
        return new TemplateProfile(
            'form_template',
            'Form',
            values: ['submit_button', 'captcha_block', 'field_name'],
            conditions: ['open', 'no_open'],
            opposites: [['open', 'no_open']],
            needs: [
                new Need('submit', ['{submit_button}'], 'Nobody can send this form.', orHtml: '/<button\b[^>]*type=["\']?submit|<input\b[^>]*type=["\']?submit/i'),
                new Need('question', ['{captcha_block}'], 'Every fan is turned away.', Finding::CHECK),
            ],
        );
    }

    /**
     * @return list<string> "level code text" for each finding, in order
     */
    private static function found(TemplateProfile $profile, string $template): array
    {
        return array_map(
            static fn(Finding $f): string => trim($f->level . ' ' . $f->code . ' ' . $f->text),
            TemplateChecker::checkProfile($profile, $template),
        );
    }

    private static function only(TemplateProfile $profile, string $template, string $code): Finding
    {
        $matching = array_values(array_filter(
            TemplateChecker::checkProfile($profile, $template),
            static fn(Finding $f): bool => $f->code === $code,
        ));
        self::assertCount(1, $matching, "one {$code}");
        return $matching[0];
    }

    // ---------------------------------------------------------------------
    // A clean template
    // ---------------------------------------------------------------------

    #[DataProvider('cleanTemplates')]
    public function testACleanTemplateHasNothingToFix(string $template): void
    {
        self::assertSame([], self::found(self::page(), $template));
    }

    /** @return array<string, array{string}> */
    public static function cleanTemplates(): array
    {
        return [
            'empty'                       => [''],
            'only spaces'                 => ["  \n\t "],
            'plain HTML'                  => ['<div class="x"><p>Hello</p></div>'],
            'everything in place'         => ['{if_open}<h2>{title}</h2>{/if_open}{if_no_open}Closed{/if_no_open}<ul>{each_item}<li>{if_url}<a href="{url}">{/if_url}{name}{if_url}</a>{/if_url}</li>{/each_item}</ul>'],
            'page tokens inside the loop' => ['{each_item}{name} of {count} {if_open}open{/if_open}{/each_item}'],
            'blocks of different names'   => ['{if_open}{each_item}{if_url}x{/if_url}{/each_item}{/if_open}'],
            'the same block twice'        => ['{if_open}a{/if_open}{if_open}b{/if_open}{each_item}c{/each_item}{each_item}d{/each_item}'],
            'a field token'               => ['{fan_field:pet}'],
            'CSS braces'                  => ['<style>.x{color:red} .y{fan_nmae}</style><p style="a{b}">x</p>'],
            'a script'                    => ['<script>function f(){return{x}}</script>'],
            'an unknown token in a comment' => ['<!-- {fan_nmae} {if_x} -->'],
            // Blocks inside and around tags and words, written whole.
            'a word ending in a block'    => ['fan{if_open}s{/if_open}'],
            'a word after a hyphen'       => ['co-{if_open}owner{/if_open}'],
            'an attribute after the name' => ['<a{if_open} class="on"{/if_open} href="#">x</a><li{if_open} class="a"{/if_open}>y</li>'],
            'an attribute on its own'     => ['<input {if_open}checked{/if_open}><a {if_open}class="on"{/if_open} href="#">x</a>'],
            'a style value in a block'    => ['<div style="{if_open}color:red{/if_open}">x</div><div style={if_open}"color:red"{/if_open}>y</div>'],
            'a whole tag in a block'      => ['{if_open}<a href="#">x</a>{/if_open}'],
            'two values in one quote'     => ['<div title="{if_open}a{/if_open}{if_no_open}b{/if_no_open}">x</div>'],
            'an address in a row'         => ['{each_item}<a{if_url} href="{url}"{/if_url}>{name}</a>{/each_item}'],
            'a block inside CSS braces'   => ['<style>.a{{if_open}color:red{/if_open}}</style>'],
            'dashes either side'          => ['a -{if_open}-{/if_open} b <!-- c -->'],
            'a block in a closing-tag-like comment' => ['</{if_open}{/if_open} 3>'],
            // One condition is on or off for the whole page.
            'one condition twice in a tag' => ['{if_open}<b {/if_open}{if_open}title="a">x</b>{/if_open}'],
            'one condition twice in CSS'   => ['<style>.a{{if_open}title{/if_open}{if_open}:red{/if_open}}</style>'],
        ];
    }

    // ---------------------------------------------------------------------
    // Tokens
    // ---------------------------------------------------------------------

    public function testAnUnknownTokenShowsAsTypedWithASuggestion(): void
    {
        $finding = self::only(self::page(), '<p>{titel}</p>', 'unknown_token');

        self::assertSame(Finding::PROBLEM, $finding->level);
        self::assertSame('{titel}', $finding->text);
        self::assertSame(3, $finding->offset);
        self::assertSame('Did you mean {title}?', $finding->suggestion);
        self::assertSame("Fix or take out {titel}. Luster doesn't fill it in this template, so it shows on your page exactly as typed.", $finding->message);
    }

    public function testAnUnknownTokenWithNothingCloseHasNoSuggestion(): void
    {
        self::assertNull(self::only(self::page(), '{zzzzzz}', 'unknown_token')->suggestion);
    }

    public function testAKnownTokenIsStillCheckedInCss(): void
    {
        $finding = self::only(self::page(), '<p style="background:url({url})">x</p>', 'outside_loop');

        self::assertSame('{url}', $finding->text);
    }

    public function testARowTokenOutsideItsLoopIsAProblem(): void
    {
        $finding = self::only(self::page(), '{name}{each_item}{name}{/each_item}', 'outside_loop');

        self::assertSame(0, $finding->offset);
        self::assertSame('Move {name} inside {each_item}...{/each_item}. It isn\'t filled anywhere else, so here it shows on your page exactly as typed.', $finding->message);
    }

    public function testARowConditionOutsideItsLoopIsReportedOnce(): void
    {
        $finding = self::only(self::page(), '{if_url}x{/if_url}', 'outside_loop');

        self::assertSame('{if_url}', $finding->text);
        self::assertStringContainsString('never hides anything', $finding->message);
        self::assertCount(1, TemplateChecker::checkProfile(self::page(), '{if_url}x{/if_url}'));
    }

    public function testALoneClosingTagOfARowConditionIsReported(): void
    {
        self::assertSame(['problem outside_loop {/if_url}'], self::found(self::page(), 'x{/if_url}'));
    }

    public function testAnOuterLoopsTokensWorkInsideANestedLoop(): void
    {
        self::assertSame([], self::found(self::grouped(), '{site_name}{each_kim_listing}{listing_title}{each_kim_member}{member_name} {listing_title}{/each_kim_member}{/each_kim_listing}'));
    }

    public function testANestedLoopOutsideItsParentIsAProblem(): void
    {
        $found = self::found(self::grouped(), '{each_kim_member}{member_name}{/each_kim_member}');

        self::assertSame(['problem outside_loop {each_kim_member}', 'problem outside_loop {member_name}'], $found);
        self::assertStringStartsWith(
            'Move {each_kim_member} inside {each_kim_listing}...{/each_kim_listing}.',
            TemplateChecker::checkProfile(self::grouped(), '{each_kim_member}x{/each_kim_member}')[0]->message,
        );
    }

    public function testAnInnerLoopsTokensDontWorkInItsParent(): void
    {
        self::assertSame(
            ['problem outside_loop {member_name}'],
            self::found(self::grouped(), '{each_kim_listing}{member_name}{/each_kim_listing}'),
        );
    }

    // ---------------------------------------------------------------------
    // Modes
    // ---------------------------------------------------------------------

    public function testPageTokensInAFlatTemplateAreAProblem(): void
    {
        $found = TemplateChecker::checkProfile(self::owned(), '{total_count} {if_current_listings}x{/if_current_listings}{each_listing}{listing_title}{/each_listing}');

        self::assertSame(['page_token_mode', 'page_token_mode'], array_map(static fn(Finding $f): string => $f->code, $found));
        self::assertSame('Take out {total_count}. It\'s only filled when the template uses {each_current} or another section loop, so here it shows on your page exactly as typed.', $found[0]->message);
        self::assertSame('{if_current_listings}', $found[1]->text);
    }

    public function testTheSameTokensWorkInASectionedTemplate(): void
    {
        self::assertSame([], self::found(self::owned(), '{total_count} {if_current_listings}{each_current}{listing_title}{/each_current}{/if_current_listings}{each_past}{if_listing_image}i{/if_listing_image}{/each_past}'));
    }

    public function testALoopOfTheOtherModeIsAProblem(): void
    {
        $finding = self::only(self::owned(), '{each_current}{listing_title}{/each_current}{each_listing}{listing_title}{/each_listing}', 'loop_mode');

        self::assertSame('{each_listing}', $finding->text);
        self::assertSame("Take out {each_listing}: it isn't filled in a template that uses {each_current}. Here it doesn't repeat anything, and its tags show on your page exactly as typed.", $finding->message);
    }

    public function testARowTokenNamesTheLoopsOfItsOwnMode(): void
    {
        self::assertStringContainsString(
            'inside {each_current} or {each_past}',
            self::only(self::owned(), '{each_current}x{/each_current}{listing_title}', 'outside_loop')->message,
        );
        self::assertStringContainsString(
            'inside {each_listing}...{/each_listing}',
            self::only(self::owned(), '{each_listing}x{/each_listing}{listing_title}', 'outside_loop')->message,
        );
    }

    public function testWithoutItsLoopMembersRepeatsTheWholeTemplate(): void
    {
        $found = TemplateChecker::checkProfile(self::members(), '<p>{fan_name} {if_fan_url}x{/if_fan_url} {member_count}</p>');

        self::assertSame(['problem page_token_mode {member_count}', 'tip mode:legacy'], array_map(
            static fn(Finding $f): string => trim($f->level . ' ' . $f->code . ' ' . $f->text),
            $found,
        ));
        self::assertSame('The whole template repeats for each member.', $found[1]->message);
    }

    public function testASecondBlockOfAOnceOnlyLoopShowsAsTyped(): void
    {
        $found = self::found(self::members(), '{each_member}{fan_name}{/each_member}<hr>{each_member}{fan_name} {nope}{/each_member}');

        self::assertSame(['problem second_loop {each_member}'], $found);
    }

    // ---------------------------------------------------------------------
    // Blocks
    // ---------------------------------------------------------------------

    public function testAnUnknownBlockIsReportedOnceWithASuggestion(): void
    {
        $finding = self::only(self::page(), '{if_opn}x{/if_opn}', 'unknown_block');

        self::assertSame('{if_opn}', $finding->text);
        self::assertSame('Did you mean {if_open}?', $finding->suggestion);
        self::assertCount(1, TemplateChecker::checkProfile(self::page(), '{if_opn}x{/if_opn}'));
    }

    public function testAnUnknownLoopIsReported(): void
    {
        $finding = self::only(self::page(), '{each_items}{name}{/each_items}', 'unknown_block');

        self::assertSame('Did you mean {each_item}?', $finding->suggestion);
        self::assertStringContainsString("doesn't repeat anything", $finding->message);
    }

    public function testAnUnknownTypoDoesntAlsoLookLikeCrossedBlocks(): void
    {
        self::assertSame(['problem unknown_block {if_opn}'], self::found(self::page(), '{if_open}{if_opn}{/if_open}{/if_opn}'));
    }

    public function testAnUnclosedBlockShowsItsTagAndText(): void
    {
        $finding = self::only(self::page(), 'a {if_open}b', 'unclosed');

        self::assertSame(2, $finding->offset);
        self::assertSame('Add {/if_open} after {if_open}. Without it, this tag shows on your page, and so does the text it should hide.', $finding->message);
    }

    public function testAnUnclosedLoopIsAProblem(): void
    {
        self::assertSame(
            ['problem unclosed {each_item}'],
            self::found(self::page(), '{each_item}<p>x</p>'),
        );
    }

    public function testAStrayClosingTagIsAProblem(): void
    {
        self::assertSame(
            'Add {if_open} before {/if_open}, or take {/if_open} out. As it is, this tag shows on your page.',
            self::only(self::page(), 'x{/if_open}', 'stray_close')->message,
        );
        self::assertSame(['problem stray_close {/each_item}'], self::found(self::page(), 'x{/each_item}'));
    }

    /** A lone tag inside a comment stays hidden whatever the renderer does with it. */
    public function testALoneTagInACommentIsFine(): void
    {
        self::assertSame([], self::found(self::page(), '<!-- {if_open} -->x'));
        self::assertSame([], self::found(self::page(), '<!-- {/if_open} -->x'));
        self::assertSame([], self::found(self::page(), '<!-- {each_item} -->x'));
        self::assertSame(['problem unclosed {if_open}'], self::found(self::page(), '<!-- -->{if_open}x'));
    }

    public function testMembersOwnConditionsMayShowTheirTags(): void
    {
        $template = '{each_member}x{/each_member}{if_members}y';

        self::assertStringContainsString('may show on your page, and so may', self::only(self::members(), $template, 'unclosed')->message);
    }

    public function testTheSameBlockInsideItselfIsOneProblem(): void
    {
        self::assertSame(
            ['problem nested_same {if_open}'],
            self::found(self::page(), '{if_open}a{if_open}b{/if_open}c{/if_open}'),
        );
        self::assertSame(
            'Take this {if_open} out of the other {if_open}. The first {/if_open} ends the outer one, so a tag is left over and shows on your page.',
            self::only(self::page(), '{if_open}a{if_open}b{/if_open}c{/if_open}', 'nested_same')->message,
        );
    }

    public function testTheSameBlockInsideItselfWithoutClosersIsTwiceUnclosed(): void
    {
        self::assertSame(
            ['problem unclosed {if_open}', 'problem unclosed {if_open}'],
            self::found(self::page(), '{if_open}a{if_open}b'),
        );
    }

    public function testCrossedBlocksAreACheck(): void
    {
        $finding = self::only(self::page(), '{if_open}{each_item}{/if_open}{/each_item}', 'crossed');

        self::assertSame(Finding::CHECK, $finding->level);
        self::assertSame('{each_item}', $finding->text);
        self::assertSame('Close {/each_item} before {/if_open}. {each_item} starts inside {if_open} but ends after it, so tags may show on your page.', $finding->message);
    }

    // ---------------------------------------------------------------------
    // Needs
    // ---------------------------------------------------------------------

    public function testAMissingLoopIsReported(): void
    {
        $finding = self::only(self::owned(), '<p>{total_count}</p>', 'needs:list');

        self::assertNull($finding->offset);
        self::assertSame('Nothing is listed.', $finding->message);
    }

    #[DataProvider('loopsThatCount')]
    public function testOnlyAWorkingLoopCounts(string $template, bool $counts): void
    {
        $codes = array_map(static fn(Finding $f): string => $f->code, TemplateChecker::checkProfile(self::owned(), $template));

        self::assertSame(!$counts, in_array('needs:list', $codes, true), $template);
    }

    /** @return array<string, array{string, bool}> */
    public static function loopsThatCount(): array
    {
        return [
            'a flat loop'           => ['{each_listing}x{/each_listing}', true],
            'a section loop'        => ['{each_past}x{/each_past}', true],
            'an opening tag only'   => ['{each_listing}x', false],
            'a loop in a comment'   => ['<!-- {each_listing}x{/each_listing} -->', false],
        ];
    }

    public function testAHiddenTokenIsPointedOut(): void
    {
        $finding = self::only(self::form(), '{captcha_block}<!-- {submit_button} -->', 'needs:submit');

        self::assertSame(20, $finding->offset);
        self::assertSame('Nobody can send this form. ({submit_button} is inside an HTML comment, which hides it.)', $finding->message);
    }

    #[DataProvider('submitButtons')]
    public function testAHandWrittenButtonCounts(string $template, bool $counts): void
    {
        $codes = array_map(static fn(Finding $f): string => $f->code, TemplateChecker::checkProfile(self::form(), '{captcha_block}' . $template));

        self::assertSame(!$counts, in_array('needs:submit', $codes, true), $template);
    }

    /** @return array<string, array{string, bool}> */
    public static function submitButtons(): array
    {
        return [
            'the token'            => ['{submit_button}', true],
            'a button'             => ['<button class="b" type="submit">Join</button>', true],
            'an input'             => ["<input type='submit' value='Join'>", true],
            'a plain button'       => ['<button type="button">Join</button>', false],
            'a commented button'   => ['<!-- <button type="submit">Join</button> -->', false],
            'nothing'              => ['', false],
        ];
    }

    public function testANeedHasItsOwnLevel(): void
    {
        self::assertSame(Finding::CHECK, self::only(self::form(), '{submit_button}', 'needs:question')->level);
    }

    public function testANeedCanBeForOneModeOnly(): void
    {
        $profile = new TemplateProfile('t', 'T', values: ['a'], loops: [new LoopProfile('x')], modes: [
            new TemplateMode('looped', ['x'], ['x']),
            new TemplateMode('plain', [], []),
        ], needs: [new Need('a', ['{a}'], 'Needs {a}.', modes: ['looped'])]);

        self::assertSame(['problem needs:a'], self::found($profile, '{each_x}{/each_x}'));
        self::assertSame([], self::found($profile, 'plain'));
    }

    // ---------------------------------------------------------------------
    // Tips, PHP, invalid text
    // ---------------------------------------------------------------------

    public function testATokenTipIsGivenOnceOutsideComments(): void
    {
        $profile = self::page(tips: ['{title}' => 'Titles are short.']);

        self::assertSame(['tip token_tip {title}'], self::found($profile, '<!-- {title} --> {title} {title}'));
        self::assertSame(17, TemplateChecker::checkProfile($profile, '<!-- {title} --> {title} {title}')[0]->offset);
    }

    public function testPhpIsAProblem(): void
    {
        $finding = self::only(self::page(), "<p>\n<?php echo 'x'; ?></p>", 'php');

        self::assertSame(2, $finding->line);
        self::assertSame("Take out this PHP code. PHP doesn't run in templates, so it never runs.", $finding->message);
    }

    /** PHP a block takes out of a comment shows on the page, and is reported. */
    public function testPhpOutOfACommentIsAProblem(): void
    {
        $early = new TemplateProfile('t', 'T', earlyConditions: ['e']);

        self::assertSame(
            "Take out this PHP code. PHP doesn't run in templates, so it never runs. (This only happens when {if_e} is off.)",
            self::only($early, '{if_e}<!--{/if_e}<?php echo 1; ?>-->', 'php')->message,
        );
        self::assertSame(23, self::only(self::page(), '{if_open}<!--{/if_open}<?php echo 1; ?>-->', 'php')->offset);
        self::assertSame([], self::found(self::page(), '<!--<?php echo 1; ?>-->'));
    }

    public function testInvalidTextIsOneProblemAndNothingCanBeShown(): void
    {
        $found = TemplateChecker::checkProfile(self::page(), "\xFF {titel}");

        self::assertSame(['invalid_text', 'unknown_token'], array_map(static fn(Finding $f): string => $f->code, $found));
        self::assertNull($found[0]->offset);
        self::assertSame(1, $found[1]->line);
        self::assertNull($found[1]->start);
        self::assertIsString(json_encode(array_map(static fn(Finding $f): array => $f->toArray(), $found)));
    }

    // ---------------------------------------------------------------------
    // Order, limits, size
    // ---------------------------------------------------------------------

    public function testProblemsComeFirstThenChecksThenTips(): void
    {
        $profile = self::page(needs: [new Need('t', ['{title}'], 'No title.')], tips: ['{count}' => 'A tip.']);

        $found = self::found($profile, '{count} <div> {nope} {if_open}{each_item}{/if_open}{/each_item}');

        self::assertSame(['problem needs:t', 'problem unknown_token {nope}', 'check crossed {each_item}', 'tip token_tip {count}'], $found);
    }

    public function testFindingsStopAtTheLimit(): void
    {
        $found = TemplateChecker::checkProfile(self::page(), str_repeat('{nope} ', 250));

        self::assertCount(TemplateChecker::MAX_FINDINGS + 1, $found);
        self::assertSame('too_many', $found[TemplateChecker::MAX_FINDINGS]->code);
        self::assertSame('Fix these first, then press Check again: only the first 200 things found are listed.', $found[TemplateChecker::MAX_FINDINGS]->message);
    }

    public function testTheLargestTemplateIsCheckedQuickly(): void
    {
        $piece    = '{if_open}<div>{each_item}<span>{name} {titel} é😀</span>{/each_item}</div>{/if_open}' . "\r\n";
        $template = substr(str_repeat($piece, intdiv(65535, strlen($piece)) + 1), 0, 65535);

        $started = microtime(true);
        $found   = TemplateChecker::checkProfile(self::page(), $template);
        $took    = microtime(true) - $started;

        self::assertNotSame([], $found);
        self::assertLessThan(SpeedLimit::seconds(3.0), $took, 'a 64 KB template took ' . round($took, 2) . 's');
    }

    /**
     * 64 KB of tokens that twenty conditions each piece together: the first is found
     * quickly, and it's the only thing said.
     */
    public function testManyTokensLateCutsPutTogetherAreQuick(): void
    {
        $names = array_map(static fn(int $i): string => 'x' . $i, range(0, 19));
        $piece = '';
        foreach ($names as $name) {
            $piece .= "{ti{if_{$name}}{/if_{$name}}tle} ";
        }
        $profile  = new TemplateProfile('t', 'T', values: ['title'], conditions: $names);
        $template = str_repeat($piece, intdiv(65535, strlen($piece)));

        $started = microtime(true);
        $found   = self::found($profile, $template);
        $took    = microtime(true) - $started;

        self::assertLessThan(SpeedLimit::seconds(3.0), $took, 'took ' . round($took, 2) . 's');
        self::assertSame(['problem pieced {ti{if_x0}{/if_x0}tle}'], $found);
    }

    /**
     * 64 KB of blocks inside tags, beside words, dashes and tokens, none of them put
     * together: every way of filling them is walked quickly.
     */
    public function testManyBlocksBesideTagsAndTokensAreQuick(): void
    {
        $piece    = '<li{if_open} class="on"{/if_open}><a {if_no_open}href="#"{/if_no_open} style="{if_open}color:red{/if_open}">'
            . '{title}{if_open}-{/if_open}-{if_no_open}<b>{count}</b>{/if_no_open}</a></li>' . "\n";
        $template = str_repeat($piece, intdiv(65535, strlen($piece)));

        $started = microtime(true);
        $found   = self::found(self::page(), $template);
        $took    = microtime(true) - $started;

        self::assertSame([], $found);
        self::assertLessThan(SpeedLimit::seconds(3.0), $took, 'took ' . round($took, 2) . 's');
    }

    /**
     * With nothing to list, each loop the mode fills loses its blocks before anything
     * else, one loop after another in the profile's order, and no row is drawn: what
     * taking them out puts together is found where it's written, and what only rows
     * would put together isn't.
     */
    public function testLoopsWithNothingToListOnlyGo(): void
    {
        $profile = new TemplateProfile(
            't',
            'T',
            values: ['title'],
            conditions: ['rows', 'no_rows'],
            loops: [new LoopProfile('a'), new LoopProfile('b')],
            opposites: [['rows', 'no_rows']],
            earlyConditions: ['rows', 'no_rows'],
            rowsWhen: 'rows',
        );

        $pieced = self::only($profile, '{if_no_rows}{each_a}A{/each_a}{tit{each_b}B{/each_b}le}{/if_no_rows}', 'pieced');
        self::assertSame('{tit{each_b}B{/each_b}le}', $pieced->text);
        self::assertStringContainsString('Taking {each_b} out', $pieced->message);
        self::assertSame([], self::found($profile, '{if_no_rows}{each_a}A{/each_a}{each_b}le}{tit{/each_b}{/if_no_rows}'));
        // A loop's blocks all go at once, after the earlier loop's.
        $pieced = self::only($profile, '{if_no_rows}{each_a}A{/each_a}{each_b}B{/each_b}{tit{each_b}B{/each_b}le}{/if_no_rows}', 'pieced');
        self::assertSame('{tit{each_b}B{/each_b}le}', $pieced->text);
    }

    /**
     * A row means its list has something (LoopProfile::$listed): inside one, the list's
     * empty condition never shows, nor do the rows of a loop inside it. Their tokens,
     * tags and pieces aren't reported; the inner block gets a Check.
     *
     * @param list<string> $found
     */
    #[DataProvider('rowCases')]
    public function testARowMeansItsListHasSomething(string $template, array $found): void
    {
        $profile = new TemplateProfile(
            't',
            'T',
            values: ['title'],
            conditions: ['rows', 'no_rows'],
            loops: [new LoopProfile('item', ['name'], listed: ['rows'])],
            opposites: [['rows', 'no_rows']],
        );
        self::assertSame($found, self::found($profile, $template));
    }

    /** @return array<string, array{string, list<string>}> templates, and what the checker finds in them */
    /**
     * A list's condition that its parent loop's rows each decide: a row of the child loop
     * decides it for that parent row only.
     *
     * @param list<string> $found
     */
    #[DataProvider('parentRowCases')]
    public function testARowDecidesItsListForItsParentsRow(string $template, array $found): void
    {
        $profile = new TemplateProfile(
            't',
            'T',
            values: ['title'],
            loops: [new LoopProfile('group', ['group_name'], ['has', 'no_has']), new LoopProfile('item', ['name'], parent: 'group', listed: ['has'])],
            opposites: [['has', 'no_has']],
        );
        self::assertSame($found, self::found($profile, $template));
    }

    /**
     * @return array<string, array{string, list<string>}>
     */
    public static function parentRowCases(): array
    {
        return [
            'the empty block after, in one row'  => ['{each_group}<b>{each_item}{ti{/each_item}{if_no_has}tle}{/if_no_has}</b>{/each_group}', []],
            'the empty block first, in one row'  => ['{each_group}<b>{if_no_has}{ti{/if_no_has}{each_item}tle}{/each_item}</b>{/each_group}', []],
            // Each use of a loop has rows of its own: the last of one and the first of the next can differ.
            'the empty block in an earlier loop' => ['{each_group}{if_no_has}{ti{/if_no_has}{/each_group}{each_group}{each_item}tle}{/each_item}{/each_group}', ['problem pieced {ti{/if_no_has}{/each_group}{each_group}{each_item}tle}']],
            'the empty block in a later loop'    => ['{each_group}{each_item}{ti{/each_item}{/each_group}{each_group}{if_no_has}tle}{/if_no_has}{/each_group}', ['problem pieced {ti{/each_item}{/each_group}{each_group}{if_no_has}tle}']],
        ];
    }

    public static function rowCases(): array
    {
        return [
            'empty condition in a row'  => ['{each_item}{name}{if_no_rows}{typo}{/if_no_rows}{/each_item}', ['check never_shown {if_no_rows}']],
            'rows in the empty one'     => ['{if_no_rows}{each_item}{typo}{/each_item}{/if_no_rows}', ['check never_shown {each_item}']],
            'list condition in a row'   => ['{each_item}{if_rows}{typo}{/if_rows}{/each_item}', ['problem unknown_token {typo}']],
            'empty condition outside'   => ['{each_item}{name}{/each_item}{if_no_rows}{typo}{/if_no_rows}', ['problem unknown_token {typo}']],
            'a tag in a row'            => ['{each_item}{if_no_rows}<div>{/if_no_rows}{name}{/each_item}', ['check never_shown {if_no_rows}']],
            'a tag in rows never drawn' => ['{if_no_rows}{each_item}<div>{/each_item}{/if_no_rows}', ['check never_shown {each_item}']],
            'pieces in a row'           => ['{each_item}{if_no_rows}{ti{/if_no_rows}tle}{/each_item}', ['check never_shown {if_no_rows}']],
            'pieces in rows never drawn' => ['{if_no_rows}{each_item}title}{ti{/each_item}{/if_no_rows}', ['check never_shown {each_item}']],
            'a tag the list condition opens' => ['{each_item}{if_rows}<div>{/if_rows}{name}</div>{/each_item}', []],
            // A row means its list has something wherever the empty block is, before the loop or after it.
            'pieces beside a row, the empty block first' => ['{if_no_rows}{ti{/if_no_rows}{each_item}tle}{/each_item}', []],
            'pieces beside a row, the empty block after' => ['{each_item}{ti{/each_item}{if_no_rows}tle}{/if_no_rows}', []],
            'pieces a row and its list put together'     => ['{if_rows}{ti{/if_rows}{each_item}tle}{/each_item}', ['problem pieced {ti{/if_rows}{each_item}tle}']],
            // Not the other way round: a list with something can still have no rows here.
            'pieces the list puts together with no rows' => ['{if_rows}{ti{/if_rows}{each_item} {/each_item}tle}', ['problem pieced {ti{/if_rows}{each_item} {/each_item}tle}']],
        ];
    }

    /** Hand-written HTML inside a list's empty condition, inside a row, never does a need's job. */
    public function testARowsEmptyConditionMeetsNoNeed(): void
    {
        $profile = new TemplateProfile(
            't',
            'T',
            values: ['title', 'submit_button'],
            conditions: ['rows', 'no_rows'],
            loops: [new LoopProfile('item', ['name'], listed: ['rows'])],
            opposites: [['rows', 'no_rows']],
            needs: [new Need('submit', ['{submit_button}'], 'Nobody can send this form.', orHtml: '/<button\b/i')],
        );
        self::assertSame(
            ['problem needs:submit', 'check never_shown {if_no_rows}'],
            self::found($profile, '{each_item}{name}{if_no_rows}<button>Go</button>{/if_no_rows}{/each_item}'),
        );
        self::assertSame([], self::found($profile, '{each_item}{name}{if_rows}<button>Go</button>{/if_rows}{/each_item}'));
    }

    /**
     * A view settles the conditions it always has on after its own, the way a loose pair
     * goes: the off one's blocks, then the on one's tags (Members' country summary, which
     * is only drawn with members).
     */
    public function testAViewSettlesWhatItAlwaysHasOn(): void
    {
        $profile = new TemplateProfile(
            't',
            'T',
            values: ['title'],
            conditions: ['rows', 'no_rows'],
            loops: [new LoopProfile('item', ['name'], once: true, listed: ['rows'])],
            opposites: [['v', 'no_v'], ['rows', 'no_rows']],
            looseConditions: ['rows', 'no_rows'],
            earlyConditions: ['v', 'no_v'],
            view: new TemplateView('v', 'item', [], ['rows']),
        );
        $list = '{each_item}{name}{/each_item}';

        self::assertSame([], self::found($profile, $list . '{if_v}{if_no_rows}{typo}{/if_no_rows}{/if_v}'));
        $pieced = self::only($profile, $list . '{if_v}{ti{if_no_rows}x{/if_no_rows}{if_rows}{/if_rows}tle}{/if_v}', 'pieced');
        self::assertStringContainsString('Taking {if_rows} out', $pieced->message);
    }

    /**
     * 64 KB of blocks inside tags, of four conditions settled before anything else:
     * all on and all off are walked whole, then other ways only while the work lasts.
     */
    public function testManyEarlyBlocksInsideTagsAreQuick(): void
    {
        $profile  = new TemplateProfile('t', 'T', values: ['title'], conditions: ['a', 'b', 'e', 'f'], earlyConditions: ['a', 'b', 'e', 'f']);
        $piece    = '<div{if_a} class="on"{/if_a}{if_b} id="z"{/if_b}>{if_e}{title}{/if_e}{if_f}x{/if_f}</div>' . "\n";
        $template = str_repeat($piece, intdiv(65535, strlen($piece)));

        $started = microtime(true);
        $found   = self::found($profile, $template);
        $took    = microtime(true) - $started;

        self::assertSame(['tip size_limit'], $found);
        self::assertSame([], self::found($profile, str_repeat($piece, 20)));
        self::assertLessThan(SpeedLimit::seconds(3.0), $took, 'took ' . round($took, 2) . 's');
    }

    /**
     * 64 KB of block tags of sixteen conditions over and over inside one tag, between
     * two blocks of a condition that only going every way breaks the tag up with: the
     * walk that keeps what's decided stops once its steps are spent, what going every
     * way found is let go, and a Tip says the check stopped short. Every other check
     * still runs. A condition used twice that only going every way puts together, before
     * that much, is walked again only there, so it's ruled out quickly.
     */
    public function testManyDecisionsInOneTagAreQuick(): void
    {
        $names    = array_map(static fn(int $i): string => 'c' . $i, range(0, 15));
        $profile  = new TemplateProfile('t', 'T', values: ['title'], conditions: $names);
        $blocks   = implode('', array_map(static fn(string $name): string => '{if_' . $name . '}{/if_' . $name . '}', $names));
        $many     = str_repeat($blocks, intdiv(65000, strlen($blocks)));
        $quoted   = static fn(string $inside): string => '<b {if_c0}title="{/if_c0}' . $inside . '{if_c0}"{/if_c0} a=">">x</b>';
        $twice    = '<style>.a{{if_c0}title{/if_c0}{if_c0}:red{/if_c0}}</style>';

        $started = microtime(true);
        $found   = self::found($profile, $quoted($many));
        $took    = microtime(true) - $started;
        self::assertSame(['tip piece_limit'], $found);
        self::assertLessThan(SpeedLimit::seconds(3.0), $took, 'took ' . round($took, 2) . 's');

        self::assertSame(['problem unknown_token {typo}', 'tip piece_limit'], self::found($profile, '{typo}' . $quoted($many)));
        self::assertSame([], self::found($profile, $quoted($blocks)));

        $started = microtime(true);
        $found   = self::found($profile, $twice . '<b' . $many . ' a="v">x</b>');
        $took    = microtime(true) - $started;
        self::assertSame([], $found);
        self::assertLessThan(SpeedLimit::seconds(3.0), $took, 'took ' . round($took, 2) . 's');
    }

    /**
     * A token put together before that tag stands when the steps run out on the tag
     * after it: it's on every page, so it's the one Problem, with no Tip.
     */
    public function testAPieceFoundBeforeTheStepsRunOutStillStands(): void
    {
        $names   = array_map(static fn(int $i): string => 'c' . $i, range(0, 15));
        $profile = new TemplateProfile('t', 'T', values: ['title'], conditions: $names);
        $blocks  = implode('', array_map(static fn(string $name): string => '{if_' . $name . '}{/if_' . $name . '}', $names));
        $many    = str_repeat($blocks, intdiv(65000, strlen($blocks)));
        $tag     = '<b {if_c0}title="{/if_c0}' . $many . '{if_c0}"{/if_c0} a=">">x</b>';

        self::assertSame(['tip piece_limit'], self::found($profile, $tag));
        self::assertSame(['problem pieced {ti{if_c0}{/if_c0}tle}'], self::found($profile, '{ti{if_c0}{/if_c0}tle}' . $tag));
        self::assertSame(['problem pieced {ti{if_c0}{/if_c0}tle}'], self::found($profile, '{ti{if_c0}{/if_c0}tle}<b {if_c0}title="{/if_c0}' . $blocks . '{if_c0}"{/if_c0} a=">">x</b>'));
    }

    /**
     * Looking for close spellings stops once its work is spent: every unknown token is
     * still a Problem, the first ones get a suggestion, and a Tip says the rest don't.
     */
    public function testManyTyposOfLongSimilarNamesAreQuick(): void
    {
        [$prefix, $values, $template] = self::longTypos();

        $started = microtime(true);
        $found   = TemplateChecker::checkProfile(new TemplateProfile('t', 'T', values: $values), $template);
        $took    = microtime(true) - $started;

        self::assertLessThan(SpeedLimit::seconds(3.0), $took, 'took ' . round($took, 2) . 's');
        self::assertCount(201, $found);
        self::assertSame('suggest_limit', $found[200]->code);
        self::assertSame("Only the first tokens Luster doesn't know get a \"Did you mean\" suggestion: this template has a lot of them.", $found[200]->message);
        self::assertSame('Did you mean {' . $prefix . '050}?', $found[0]->suggestion);
        self::assertNull($found[199]->suggestion);
        // A few typos are nowhere near the limit.
        $five = array_filter(TemplateChecker::checkProfile(new TemplateProfile('t', 'T', values: $values), substr($template, 0, 5 * (strlen($prefix) + 5))),
            static fn(Finding $f): bool => $f->suggestion !== null);
        self::assertCount(5, $five);
        // A typo seen again once the work is spent keeps the suggestion it already has.
        $repeated = substr($template, 0, 100 * (strlen($prefix) + 5)) . '{' . $prefix . '150}' . substr($template, 100 * (strlen($prefix) + 5));
        $found    = TemplateChecker::checkProfile(new TemplateProfile('t', 'T', values: $values), $repeated);
        self::assertNull($found[99]->suggestion);
        self::assertSame('Did you mean {' . $prefix . '050}?', $found[100]->suggestion);
    }

    /** The Tip added once the list is made counts too, so the same text never has it new. */
    public function testTheSuggestionTipIsCountedWithTheRest(): void
    {
        [, $values, $template] = self::longTypos();
        [$found, $counts] = TemplateChecker::checkProfileCounted(new TemplateProfile('t', 'T', values: $values), $template);

        self::assertSame('suggest_limit', $found[200]->code);
        self::assertSame(1, $counts[$found[200]->signature()] ?? 0);
        foreach ($found as $finding) {
            self::assertArrayHasKey($finding->signature(), $counts, $finding->code);
        }
        $new = array_filter(TemplateCheck::markNew($found, $counts), static fn(Finding $f): bool => $f->new);
        self::assertSame([], $new);
    }

    /**
     * 150 values with one long shared start, and 200 typos of them filling a template
     * to the most Luster saves.
     *
     * @return array{0: string, 1: list<string>, 2: string}
     */
    private static function longTypos(): array
    {
        $prefix = 'fan_' . str_repeat('a', 49);
        $values = [];
        for ($i = 0; $i < 150; $i++) {
            $values[] = $prefix . sprintf('%03d', $i);
        }
        $template = '';
        for ($i = 150; $i < 350; $i++) {
            $template .= '{' . $prefix . sprintf('%03d', $i) . '}';
        }
        return [$prefix, $values, $template . str_repeat('x', 65535 - strlen($template))];
    }

    // ---------------------------------------------------------------------
    // Where a tag can be seen
    // ---------------------------------------------------------------------

    /** A tag nobody sees doesn't excuse its partner that shows. */
    #[DataProvider('hiddenPartners')]
    public function testATagWhosePartnerIsHiddenIsStillReported(string $template, array $expected): void
    {
        self::assertSame($expected, self::found(self::page(), $template));
    }

    /** @return array<string, array{string, list<string>}> */
    public static function hiddenPartners(): array
    {
        return [
            'unknown condition'         => ['<!-- {if_typo} -->{/if_typo}', ['problem unknown_block {/if_typo}']],
            'unknown loop'              => ['<!-- {each_typo} -->{/each_typo}', ['problem unknown_block {/each_typo}']],
            'row condition outside'     => ['<!-- {if_url} -->x{/if_url}', ['problem outside_loop {/if_url}']],
            'closing tag first'         => ['{/if_typo}x{if_typo}', ['problem unknown_block {/if_typo}', 'problem unknown_block {if_typo}']],
            'opening tag shown'         => ['{if_typo}x<!-- {/if_typo} -->', ['problem unknown_block {if_typo}']],
            'both shown'                => ['{if_typo}x{/if_typo}', ['problem unknown_block {if_typo}']],
            'closer in a dead block'    => ['{if_typo}x{each_item}{name}{/each_item}{/if_typo}', ['problem unknown_block {if_typo}']],
        ];
    }

    /** Scripts use braces of their own: a name Luster doesn't know isn't reported there, block-shaped or not. */
    public function testUnknownBlockNamesInCodeAreLeftAlone(): void
    {
        self::assertSame([], self::found(self::page(), '<script>if (ready){if_enabled} {each_x}</script>'));
        self::assertSame(['problem outside_loop {if_url}'], self::found(self::page(), '<script>var a = "{if_url}";</script>'));
    }

    /** Inside a block and its own opposite, nothing ever shows: one Check, and nothing in it is reported. */
    public function testABlockInsideItsOppositeNeverShows(): void
    {
        $found = TemplateChecker::checkProfile(self::page(), '{if_open}a{if_no_open}{typo} {name} <div>{/if_no_open}{/if_open}');

        self::assertSame(['check never_shown {if_no_open}'], array_map(static fn(Finding $f): string => trim($f->level . ' ' . $f->code . ' ' . $f->text), $found));
        self::assertSame('Take {if_no_open} out of {if_open}. In there, what it holds never shows.', $found[0]->message);
        self::assertSame(['check never_shown {if_no_url}'], self::found(self::page(), '{each_item}{if_url}{if_no_url}{nope}{/if_no_url}{/if_url}{/each_item}'));
    }

    /** "<!--" in an attribute is the attribute's text, and so is "<div>". */
    public function testAttributesDontHideTokensOrOpenTags(): void
    {
        self::assertSame(['problem unknown_token {typo}'], self::found(self::page(), '<div title="<!--">{typo}</div>'));
        self::assertSame([], self::found(self::page(), '<input value="<div>"><p style="content:\'>\'; color:red">x</p>'));
    }

    /** A block that may be removed and ends inside a comment takes the comment's start with it. */
    public function testABlockEndingInsideACommentCanShowWhatItHides(): void
    {
        $found = TemplateChecker::checkProfile(self::page(), '{if_open}<!--{/if_open}{typo}{if_open}-->{/if_open}');

        self::assertSame(['problem unknown_token {typo}', 'check comment_split {if_open}'], array_map(static fn(Finding $f): string => trim($f->level . ' ' . $f->code . ' ' . $f->text), $found));
        self::assertSame(0, $found[1]->offset);
        self::assertSame('Move {if_open} or {/if_open}, so the block is all inside or all outside an HTML comment. When {if_open} is off, the <!-- is removed with it, so what comes after {/if_open} shows on your page.', $found[1]->message);
    }

    public function testABlockStartingInsideACommentCanHideWhatFollows(): void
    {
        $finding = self::only(self::page(), '<!-- {if_open} -->x{/if_open}<p>after</p>', 'comment_split');

        self::assertSame('Move {if_open} or {/if_open}, so the block is all inside or all outside an HTML comment. When {if_open} is off, the --> is removed with it, so what comes after {/if_open} is hidden too.', $finding->message);
    }

    public function testALoopOrScriptCanBeSplitToo(): void
    {
        self::assertSame(
            ['problem unknown_token {typo}', 'check comment_split {each_item}'],
            self::found(self::page(), '{each_item}{name}<script>{/each_item}{typo}</script>'),
        );
        self::assertStringContainsString('When {each_item} has nothing to list, the <script> is removed with it', self::only(self::page(), '{each_item}<script>{/each_item}x</script>', 'comment_split')->message);
    }

    /** Commenting out a block's own tags is fine: whatever is removed, the comments stay comments. */
    public function testBlockTagsInTheirOwnCommentsAreFine(): void
    {
        self::assertSame([], self::found(self::page(), '<!-- {if_open} -->x<!-- {/if_open} -->'));
    }

    /** A block from a comment into a <script> takes the comment's end with it. */
    public function testABlockFromACommentIntoAScriptHidesWhatFollows(): void
    {
        $finding = self::only(self::page(), '<!--{if_open}--><script>{/if_open}</script><p>after</p>', 'comment_split');

        self::assertSame('Move {if_open} or {/if_open}, so the block is all inside or all outside an HTML comment. When {if_open} is off, the --> is removed with it, so what comes after {/if_open} is hidden too.', $finding->message);
        self::assertSame([], self::found(self::page(), '<script>a{if_open}</script>x<script>{/if_open}b</script>'));
    }

    /** A block from inside a text box to past it takes the box's end with it. */
    public function testABlockOutOfATextBoxIsACheck(): void
    {
        $finding = self::only(self::page(), '<textarea>{if_open}</textarea>{/if_open}<p>after</p>', 'comment_split');

        self::assertSame('Move {if_open} or {/if_open}, so the block is all inside or all outside a <textarea>. When {if_open} is off, the </textarea> is removed with it, so what comes after {/if_open} goes into the text box as text.', $finding->message);
    }

    /**
     * The second look, without the block that opens the comment, keeps that condition
     * off: what its other blocks hold is gone too, so it can't count or be reported.
     */
    public function testALookWithoutABlockKeepsItsConditionOff(): void
    {
        self::assertSame(
            ['problem needs:submit', 'check comment_split {if_open}'],
            self::found(self::form(), '{captcha_block}{if_open}<!--{/if_open}{if_open}<button type=submit>Send</button>{/if_open}-->'),
        );
        self::assertSame(['check comment_split {if_open}'], self::found(self::page(), '{if_open}<!--{/if_open}{if_open}{typo}{/if_open}-->'));
    }

    /** With a condition off its opposite is on, so in that look what the opposite holds always shows. */
    public function testALookWithoutABlockHasItsOppositeOn(): void
    {
        self::assertSame(['check comment_split {if_open}'], self::found(self::page(), '{if_open}<!--{/if_open}<div>{if_no_open}</div>{/if_no_open}-->'));
    }

    /**
     * What a template needs is asked once, of the template as a whole: a later look
     * without a block takes out more than it opens up.
     */
    public function testALaterLookDoesntAskForNeedsAgain(): void
    {
        self::assertSame(
            ['check comment_split {if_open}'],
            self::found(self::form(), '{captcha_block}{if_open}<button type=submit>Send</button>{/if_open}{if_open}<!--{/if_open}-->'),
        );
    }

    /**
     * Blocks that open up comments are taken out one at a time, so a typo shown with
     * only one of them gone is found (a condition and its opposite are never gone
     * together: testALookWithoutABlockHasItsOppositeOn).
     */
    public function testEachBlockThatOpensACommentIsTakenOutAlone(): void
    {
        $xy = new TemplateProfile('t', 'T', conditions: ['x', 'y']);

        self::assertContains('problem unknown_token {typo}', self::found($xy, '{if_x}<!--{/if_x}{if_y}{typo}{/if_y}-->{if_y}<!--{/if_y}ok-->'));
        // With {if_open} on, only {if_no_open}'s "<!--" goes, and {typo} shows.
        self::assertSame(
            ['problem unknown_token {typo}', 'check comment_split {if_open}', 'check comment_split {if_no_open}'],
            self::found(self::page(), '{if_open}<!--{/if_open}a-->{if_no_open}<!--{/if_no_open}{typo}-->'),
        );
    }

    /**
     * Each set of blocks gone at once is looked at once, whichever order they went in:
     * four blocks are sixteen sets, within the looks Luster takes (taken one path at a
     * time, they'd be sixty-five).
     */
    public function testEachSetOfBlocksIsLookedAtOnce(): void
    {
        $found = self::found(
            new TemplateProfile('t', 'T', conditions: ['a', 'b', 'c', 'd']),
            '{if_a}<!--{/if_a}a-->{if_b}<!--{/if_b}b-->{if_c}<!--{/if_c}c-->{if_d}<!--{/if_d}{typo}-->',
        );

        self::assertContains('problem unknown_token {typo}', $found);
        self::assertNotContains('tip look_limit', $found);
    }

    /** Each comment a block opens up is followed, however many there are in a row. */
    public function testChainedSplitsAreAllFollowed(): void
    {
        $names    = ['a', 'b', 'c', 'd', 'e'];
        $template = '';
        foreach ($names as $name) {
            $template .= "{if_{$name}}<!--{/if_{$name}}";
        }
        $found = self::found(new TemplateProfile('t', 'T', conditions: $names), $template . '{typo}');

        self::assertContains('problem unknown_token {typo}', $found);
        self::assertNotContains('tip look_limit', $found);
    }

    public function testTooManySplitsInARowGetATip(): void
    {
        $names    = array_map(static fn(int $n): string => 'c' . $n, range(1, 40));
        $template = '';
        foreach ($names as $name) {
            $template .= "{if_{$name}}<!--{/if_{$name}}";
        }

        self::assertContains('tip look_limit', self::found(new TemplateProfile('t', 'T', conditions: $names), $template . '{typo}'));
    }

    /** Comments end where a browser ends them, and a text box's inside is only text. */
    public function testCommentsAndTextBoxesAreReadTheBrowsersWay(): void
    {
        self::assertSame(['problem unknown_token {typo}'], self::found(self::page(), '<!-->{typo}'));
        self::assertSame(['problem unknown_token {typo}'], self::found(self::page(), '<!--->{typo}'));
        self::assertSame(['problem unknown_token {typo}'], self::found(self::page(), '<textarea><!--</textarea>{typo}'));
        self::assertSame(['problem unknown_token {typo}'], self::found(self::page(), '<textarea>{typo}</textarea>'));
        self::assertSame([], self::found(self::page(), '<textarea><div></textarea>'));
    }

    /** A loop that only works inside another is free in a mode that doesn't fill the other (Codes). */
    public function testALoopsParentOnlyCountsInAModeThatFillsIt(): void
    {
        $codes = new TemplateProfile(
            'codes_template',
            'Codes',
            loops: [new LoopProfile('size_group', ['group_size']), new LoopProfile('code', ['code_url'], parent: 'size_group')],
            modes: [new TemplateMode('grouped', ['size_group'], ['size_group', 'code']), new TemplateMode('flat', [], ['code'])],
        );

        self::assertSame([], self::found($codes, '{each_code}<img src="{code_url}">{/each_code}'));
        self::assertSame([], self::found($codes, '{each_size_group}{group_size}{each_code}{code_url}{/each_code}{/each_size_group}'));
        self::assertSame(
            ['problem outside_loop {each_code}', 'problem outside_loop {code_url}'],
            self::found($codes, '{each_size_group}{group_size}{/each_size_group}{each_code}{code_url}{/each_code}'),
        );
    }

    // ---------------------------------------------------------------------
    // Needs only count what can be seen
    // ---------------------------------------------------------------------

    #[DataProvider('unseenButtons')]
    public function testANeedIsOnlyMetWhereItCanBeSeen(string $template, string $why): void
    {
        $finding = self::only(self::form(), '{captcha_block}' . $template, 'needs:submit');

        self::assertSame('Nobody can send this form.' . $why, $finding->message);
    }

    /** @return array<string, array{string, string}> */
    public static function unseenButtons(): array
    {
        return [
            'the token in a script'   => ['<script>const s = "{submit_button}";</script>', ' ({submit_button} is inside a <script>, where it isn\'t shown.)'],
            'the token in a style'    => ['<p style="x:{submit_button}">', ' ({submit_button} is inside a style="" attribute, where it isn\'t shown.)'],
            'the token in a tag'      => ['<input value="{submit_button}">', ' ({submit_button} is inside an HTML tag, where it isn\'t shown.)'],
            'the token never shown'   => ['{if_open}{if_no_open}{submit_button}{/if_no_open}{/if_open}', ' ({submit_button} is inside blocks that never show.)'],
            'a button in a script'    => ['<script>const s = "<button type=submit>Send</button>";</script>', ''],
            'a button in an attribute' => ['<p title="<button type=submit>">', ''],
            'the token in a text box' => ['<textarea>{submit_button}</textarea>', ' ({submit_button} is inside a <textarea>, where it\'s only text in the box.)'],
            'a button in a text box'  => ['<textarea><button type=submit>Send</button></textarea>', ''],
            'a button in a bogus tag' => ['<!x <button type=submit>Send</button>', ''],
        ];
    }

    public function testALoopNeverShownDoesntCount(): void
    {
        $page = new TemplateProfile('t', 'T', conditions: ['open', 'no_open'], loops: [new LoopProfile('item')], opposites: [['open', 'no_open']], needs: [new Need('list', ['{each_item}'], 'Nothing is listed.')]);

        $codes = static fn(string $template): array => array_map(static fn(Finding $f): string => $f->code, TemplateChecker::checkProfile($page, $template));

        self::assertContains('needs:list', $codes('{if_open}{if_no_open}{each_item}x{/each_item}{/if_no_open}{/if_open}'));
        self::assertNotContains('needs:list', $codes('{if_open}{each_item}x{/each_item}{/if_open}'));
    }

    // ---------------------------------------------------------------------
    // Early conditions and modes
    // ---------------------------------------------------------------------

    public function testAnEarlyValueIsFilledInEveryMode(): void
    {
        self::assertSame([], self::found(self::owned(), '{site_name}{each_listing}{listing_title}{/each_listing}'));
        self::assertSame(['problem page_token_mode {total_count}'], self::found(self::owned(), '{total_count}{each_listing}{listing_title}{/each_listing}'));
    }

    public function testAnEarlyConditionWorksWithoutTheLoop(): void
    {
        self::assertSame(['tip mode:legacy'], self::found(self::members(), '{if_show_search}s{/if_show_search}{fan_name}'));
    }

    /** Members only takes a whole {each_member}...{/each_member} for its loop. */
    public function testAPairTriggerNeedsBothTags(): void
    {
        self::assertSame('legacy', self::members()->modeFor('{each_member}{fan_name}')->name);
        self::assertSame('loop', self::members()->modeFor('{each_member}{fan_name}{/each_member}')->name);
    }

    public function testAPatternPicksItsMode(): void
    {
        $profile = new TemplateProfile('rules', 'Rules', values: ['gate_button', 'gate_checkbox'], modes: [
            new TemplateMode('html', [], [], pattern: '/<\/?[a-zA-Z!]|\{gate_button\}/'),
            new TemplateMode('plain', [], [], false, 'when the text has HTML in it'),
        ]);

        self::assertSame('html', $profile->modeFor('<p>Rules</p>')->name);
        self::assertSame('html', $profile->modeFor('{gate_button}')->name);
        self::assertSame('plain', $profile->modeFor('1. Be nice')->name);
        self::assertSame(['problem page_token_mode {gate_checkbox}'], self::found($profile, 'Be nice {gate_checkbox}'));
    }

    /** A pattern is tested on the template as written, before any early condition is settled (Join Rules). */
    public function testAPatternIsTestedOnTheTemplateAsWritten(): void
    {
        $profile = new TemplateProfile('rules', 'Rules', values: ['gate_checkbox'], modes: [
            new TemplateMode('html', [], [], pattern: '/<\/?[a-zA-Z!]/'),
            new TemplateMode('plain', [], [], false, 'when the text has HTML in it'),
        ], earlyConditions: ['e']);

        self::assertSame([], self::found($profile, '{if_e}<p>Rules</p>{/if_e}{gate_checkbox}'));
    }

    /**
     * Each way the early conditions come out is checked as the renderer has it, and
     * what's wrong only some of the ways says when.
     */
    public function testEveryWayTheEarlyConditionsComeOutIsChecked(): void
    {
        $found = TemplateChecker::checkProfile(self::members(), '{if_show_search}{each_member}{fan_name}{/each_member}{/if_show_search}{member_count}');
        $byCode = [];
        foreach ($found as $finding) {
            $byCode[$finding->code] = $finding->message;
        }

        self::assertSame('Take out {member_count}. It\'s only filled when the template has an {each_member} loop, so here it shows on your page exactly as typed. (This only happens when {if_show_search} is off.)', $byCode['page_token_mode'] ?? null);
        self::assertSame('The whole template repeats for each member. (This only happens when {if_show_search} is off.)', $byCode['mode:legacy'] ?? null);
        self::assertArrayHasKey('mode_depends', $byCode);
    }

    /** A block's tags are paired in what the early conditions leave: two openers can share one body. */
    public function testLoopsArePairedAfterTheEarlyConditions(): void
    {
        self::assertSame([], self::found(self::members(), '{if_show_search}{each_member}{/if_show_search}{if_no_show_search}{each_member}{/if_no_show_search}{fan_name}{/each_member}'));
    }

    /** A Problem only one way says which, in the template's own words. */
    public function testWhenNamesTheConditionAsWritten(): void
    {
        $finding = self::only(self::members(), '{if_no_show_search}{each_member}{fan_name}{/each_member}{/if_no_show_search}{each_member}{fan_name}{/each_member}', 'second_loop');

        self::assertSame('Take out this second {each_member}...{/each_member}. Only the first one is filled, so this one shows on your page exactly as typed. (This only happens when {if_no_show_search} is on.)', $finding->message);
    }

    /** Inside an early block, a finding is there every way that keeps the block: no "When". */
    public function testAFindingInsideAnEarlyBlockNeedsNoWhen(): void
    {
        $finding = self::only(self::members(), '{if_show_search}{typo}{/if_show_search}', 'unknown_token');

        self::assertSame("Fix or take out {typo}. Luster doesn't fill it in this template, so it shows on your page exactly as typed.", $finding->message);
    }

    /** A token's Tip is given once, on its first use, whichever ways keep that use. */
    public function testATokenTipIsGivenOnceWhateverTheEarlyConditionsSay(): void
    {
        $profile = new TemplateProfile('t', 'T', values: ['title'], tokenTips: ['{title}' => 'Titles are short.'], earlyConditions: ['e']);

        $tips = array_values(array_filter(TemplateChecker::checkProfile($profile, '{if_e}{title}{/if_e} {title}'), static fn(Finding $f): bool => $f->code === 'token_tip'));

        self::assertCount(1, $tips);
        self::assertSame(6, $tips[0]->offset);
        // Only shown with {if_e} off, it still doesn't say when: it's about the token.
        self::assertSame('Titles are short.', self::only($profile, '{if_e}<!--{/if_e}{title}-->', 'token_tip')->message);
    }

    /** Up to MAX_EARLY early conditions every combination is checked; past that, the short way, with a Tip. */
    public function testMoreEarlyConditionsThanCanBeCombinedGetATip(): void
    {
        $check = static function (int $count): array {
            $names    = array_map(static fn(int $n): string => 'e' . $n, range(1, $count));
            $template = '';
            foreach ($names as $name) {
                $template .= "{if_{$name}}x{/if_{$name}}";
            }
            return self::found(new TemplateProfile('t', 'T', earlyConditions: $names), $template);
        };

        self::assertSame([], $check(4));
        self::assertSame(['tip early_limit'], $check(5));
    }

    public function testALoopThatAnEarlyConditionMayRemoveIsACheck(): void
    {
        $finding = self::only(self::members(), '{if_show_search}{each_member}{fan_name}{/each_member}{/if_show_search}', 'mode_depends');

        self::assertSame(Finding::CHECK, $finding->level);
        self::assertSame('Move {each_member}...{/each_member} outside {if_show_search}. When {if_show_search} is off, the template has no {each_member} left, so Luster draws it a different way.', $finding->message);
        self::assertSame([], self::found(self::members(), '{if_show_search}{each_member}{fan_name}{/each_member}{/if_show_search}{if_no_show_search}{each_member}{fan_name}{/each_member}{/if_no_show_search}'));
    }

    /** Loops in two early blocks: the mode only changes when both are gone, and the Check says so. */
    public function testModeDependsSaysWhichWaysLeaveNoLoop(): void
    {
        $finding = self::only(
            self::members(),
            '{if_show_search}{each_member}{fan_name}{/each_member}{/if_show_search}{if_sort_date}{each_member}{fan_name}{/each_member}{/if_sort_date}',
            'mode_depends',
        );

        self::assertSame('Move {each_member}...{/each_member} outside {if_show_search}. When {if_show_search} is off and {if_sort_date} is off, the template has no {each_member} left, so Luster draws it a different way.', $finding->message);
    }

    /**
     * Two early conditions that cross: settling one takes a tag of the other with it,
     * and that one's partner is left on the page.
     */
    public function testCrossedEarlyConditionsLeaveATag(): void
    {
        $profile = new TemplateProfile('t', 'T', earlyConditions: ['a', 'b']);

        self::assertSame(['problem early_left {/if_b}', 'check crossed {if_b}'], self::found($profile, '{if_a}{if_b}X{/if_a}Y{/if_b}'));
        self::assertSame(
            'Put {/if_b} and {if_b} both inside, or both outside, the block it crosses. As it is, that block takes one of them with it, so this tag shows on your page.',
            self::only($profile, '{if_a}{if_b}X{/if_a}Y{/if_b}', 'early_left')->message,
        );
        // Tags that don't pair as written are reported once, as written.
        self::assertSame(['problem unclosed {if_a}'], self::found($profile, '{if_a}x'));
        self::assertSame(['problem stray_close {/if_b}'], self::found($profile, 'x{/if_b}'));
        self::assertSame(['problem nested_same {if_a}'], self::found($profile, '{if_a}x{if_a}y{/if_a}{/if_a}'));
        // Left in an attribute or a text box, the tag is still there; in a comment, it's hidden.
        self::assertSame(['problem early_left {/if_b}', 'check crossed {if_b}'], self::found($profile, '<a title="{if_a}{if_b}X{/if_a}Y{/if_b}">z</a>'));
        self::assertSame(['problem early_left {/if_b}', 'check crossed {if_b}'], self::found($profile, '<textarea>{if_a}{if_b}X{/if_a}Y{/if_b}</textarea>'));
        self::assertSame(['check crossed {if_b}'], self::found($profile, '<!--{if_a}{if_b}X{/if_a}Y{/if_b}-->'));
    }

    /** A tag the early conditions leave inside a block that never shows isn't on the page either. */
    public function testALeftoverInsideABlockThatNeverShowsIsntReported(): void
    {
        $template = '{if_x}{if_no_x}{if_a}{if_b}X{/if_a}Y{/if_b}{/if_no_x}{/if_x}';
        foreach ([true, false] as $a) {
            foreach ([true, false] as $b) {
                foreach ([true, false] as $x) {
                    $early = TemplateEngine::conditionals($template, ['a' => $a, 'b' => $b]);
                    self::assertSame('', TemplateEngine::conditionals($early, ['x' => $x, 'no_x' => !$x]));
                }
            }
        }
        $profile = new TemplateProfile('t', 'T', conditions: ['x', 'no_x'], opposites: [['x', 'no_x']], earlyConditions: ['a', 'b']);

        self::assertSame(['check never_shown {if_no_x}', 'check crossed {if_b}'], self::found($profile, $template));
    }

    /**
     * A condition and its opposite are settled one at a time in the renderer's order,
     * as TemplateEngine::conditionals() takes them, so crossing each other they leave
     * a different tag depending on which comes first.
     */
    public function testOppositesAreSettledInTheRenderersOrder(): void
    {
        $template = '{if_a}{if_no_a}X{/if_a}Y{/if_no_a}';
        foreach ([['a', 'no_a'], ['no_a', 'a']] as $order) {
            $left = [];
            foreach ([true, false] as $a) {
                $conditions = [];
                foreach ($order as $name) {
                    $conditions[$name] = $name === 'a' ? $a : !$a;
                }
                preg_match_all('/\{\/?if_\w+\}/', TemplateEngine::conditionals($template, $conditions), $tags);
                array_push($left, ...$tags[0]);
            }
            $profile = new TemplateProfile('t', 'T', earlyConditions: $order, opposites: [['a', 'no_a']]);

            self::assertSame(['problem early_left ' . $left[0], 'check crossed {if_no_a}'], self::found($profile, $template), implode(', ', $order));
            self::assertCount(1, $left);
        }
    }

    /**
     * Early conditions settled the way TemplateEngine::conditionals() settles them, in
     * the profile's order, every way: a tag is left on the page exactly when the
     * checker reports something.
     */
    #[DataProvider('earlyEngineCases')]
    public function testEarlyConditionsAgreeWithTheEngine(string $template, bool $broken): void
    {
        $leftOver = false;
        foreach ([[true, true], [true, false], [false, true], [false, false]] as [$a, $b]) {
            $leftOver = $leftOver || self::showsATag(TemplateEngine::conditionals($template, ['a' => $a, 'b' => $b]));
        }
        $flagged = array_filter(
            TemplateChecker::checkProfile(new TemplateProfile('t', 'T', earlyConditions: ['a', 'b']), $template),
            static fn(Finding $f): bool => $f->level !== Finding::TIP,
        );

        self::assertSame($broken, $leftOver, 'the engine');
        self::assertSame($broken, $flagged !== [], 'the checker');
    }

    /** @return array<string, array{string, bool}> */
    public static function earlyEngineCases(): array
    {
        return [
            'apart'                    => ['{if_a}x{/if_a}{if_b}y{/if_b}', false],
            'one inside'               => ['{if_a}{if_b}x{/if_b}{/if_a}', false],
            'crossed'                  => ['{if_a}{if_b}X{/if_a}Y{/if_b}', true],
            'crossed, b first'         => ['{if_b}{if_a}X{/if_b}Y{/if_a}', true],
            'unclosed'                 => ['{if_a}x', true],
            'stray'                    => ['x{/if_b}', true],
            'stray in a comment'       => ['<!-- {/if_b} -->x', false],
            'nested same'              => ['{if_a}x{if_a}y{/if_a}{/if_a}', true],
        ];
    }

    /**
     * Anything a block's removal puts together from the pieces around it, or an HTML
     * tag it breaks up, is the one thing the check says, whichever block does it (early,
     * late, or a loop with nothing to list or with rows) and whether or not the renderer
     * happens to fill what it made.
     */
    #[DataProvider('piecedCases')]
    public function testWhatABlockPutsTogetherIsAllThatsSaid(string $template, string $text, string $message): void
    {
        $found = TemplateChecker::checkProfile(self::piecing(), $template);

        self::assertSame(['problem pieced ' . $text], array_map(static fn(Finding $f): string => $f->level . ' ' . $f->code . ' ' . $f->text, $found));
        self::assertSame($message, $found[0]->message);
    }

    /** @return array<string, array{string, string, string}> */
    public static function piecedCases(): array
    {
        $put   = static fn(string $how, string $read): string => "Write \"{$read}\" in one piece, then press Check again. {$how} puts it "
            . "together from the pieces around it, so Luster can't check the rest of this template yet.";
        $puts  = static fn(string $block, string $read): string => $put("Taking {$block} out", $read);
        $broke = static fn(string $block, string $how): string => "Put this whole HTML tag inside {$block}, or keep {$block} out of it, then "
            . "press Check again. {$how} breaks the tag up, so Luster can't check the rest of this template yet.";
        $tag   = static fn(string $block): string => $broke($block, "Taking {$block} out");
        $rows  = 'Repeating {each_item} for each row';
        return [
            // Early: settled before anything else.
            'an early value'            => ['{ti{if_a}{/if_a}tle}', '{ti{if_a}{/if_a}tle}', $puts('{if_a}', '{title}')],
            'an early typo'             => ['{titel{if_a}{/if_a}}', '{titel{if_a}{/if_a}}', $puts('{if_a}', '{titel}')],
            'an early tag'              => ['{if_{if_a}{/if_a}b}X{/if_{if_a}{/if_a}b}', '{if_{if_a}{/if_a}b}', $puts('{if_a}', '{if_b}')],
            'an early opening tag'      => ['{if_{if_a}{/if_a}b}X{/if_b}', '{if_{if_a}{/if_a}b}', $puts('{if_a}', '{if_b}')],
            'an early closing tag'      => ['{if_b}X{/if_{if_a}{/if_a}b}', '{/if_{if_a}{/if_a}b}', $puts('{if_a}', '{/if_b}')],
            'its own tag'               => ['{if_{if_a}{/if_a}a}X{/if_a}', '{if_{if_a}{/if_a}a}', $puts('{if_a}', '{if_a}')],
            'a chain'                   => ['{if_{if_{if_a}{/if_a}b}{/if_{if_a}{/if_a}b}c}X', '{if_{if_a}{/if_a}b}', $puts('{if_a}', '{if_b}')],
            'after an earlier turn'     => ['{if_a}x{/if_a}{ti{if_b}{/if_b}tle}', '{ti{if_b}{/if_b}tle}', $puts('{if_b}', '{title}')],
            'an early comment start'    => ['<!{if_a}{/if_a}-- {typo} -->', '<!{if_a}{/if_a}--', $puts('{if_a}', '<!--')],
            'an early split tag'        => ['{if_a}<a {/if_a}href="#">x</a>', '<a {/if_a}href="#">', $tag('{if_a}')],
            // Late: the order the renderer fills things in decides what this shows.
            'a late value'              => ['{ti{if_x}{/if_x}tle}', '{ti{if_x}{/if_x}tle}', $puts('{if_x}', '{title}')],
            'a late typo'               => ['{titel{if_x}{/if_x}}', '{titel{if_x}{/if_x}}', $puts('{if_x}', '{titel}')],
            'a value with a block inside' => ['{ti{if_x}tle{/if_x}}', '{ti{if_x}tle{/if_x}}', $puts('{if_x}', '{title}')],
            'a value cut short'         => ['{ti{if_x} {/if_x}}', '{ti{if_x} {/if_x}}', $puts('{if_x}', '{ti}')],
            'two blocks in one token'   => ['{ti{if_x}{/if_x}t{if_y}{/if_y}le}', '{ti{if_x}{/if_x}t{if_y}{/if_y}le}', $puts('{if_x}', '{title}')],
            'a late condition tag'      => ['{if_{if_x}{/if_x}y}V{/if_y}', '{if_{if_x}{/if_x}y}', $puts('{if_x}', '{if_y}')],
            'an early tag by a late cut' => ['{if_{if_x}<!--{/if_x}a}<!--{/if_{if_x}<!--{/if_x}a}{typo}-->', '{if_{if_x}<!--{/if_x}a}', $puts('{if_x}', '{if_a}')],
            'a token in a comment'      => ['<!-- {ti{if_x}{/if_x}tle} -->', '{ti{if_x}{/if_x}tle}', $puts('{if_x}', '{title}')],
            'a comment start'           => ['<!-{if_x}{/if_x}- {typo} -->', '<!-{if_x}{/if_x}-', $puts('{if_x}', '<!--')],
            'a comment end'             => ['<!--a-{if_x}{/if_x}->{typo}-->', '-{if_x}{/if_x}->', $puts('{if_x}', '-->')],
            'an empty comment'          => ['<!--{if_x}x{/if_x}>{typo}', '<!--{if_x}x{/if_x}>', $puts('{if_x}', '<!-->')],
            'a shorter one'             => ['<!--{if_x}x{/if_x}->{typo}', '<!--{if_x}x{/if_x}->', $puts('{if_x}', '<!--->')],
            'a comment end with a !'    => ['<!-- a --{if_x}x{/if_x}!> {typo}', '--{if_x}x{/if_x}!>', $puts('{if_x}', '--!>')],
            'a bogus comment'           => ['<{if_x}{/if_x}!x> {typo}', '<{if_x}{/if_x}!', $puts('{if_x}', '<!')],
            'a tag'                     => ['<{if_x}{/if_x}div>x</div>', '<{if_x}{/if_x}div', $puts('{if_x}', '<div')],
            'a closing tag'             => ['<div>x</{if_x}div{/if_x}>', '</{if_x}div', $puts('{if_x}', '</div')],
            'a bogus closing tag'       => ['x<{if_x}{/if_x}/ 3>', '<{if_x}{/if_x}/ ', $puts('{if_x}', '</ ')],
            'a counted name made'       => ['<ta{if_x}{/if_x}ble>', '<ta{if_x}{/if_x}ble', $puts('{if_x}', '<table')],
            'a counted name grown'      => ['<div{if_x}x{/if_x}>y</div>', '<div{if_x}x', $puts('{if_x}', '<divx')],
            'a script end'              => ['<script>a</script{if_x}x{/if_x}>', '</script{if_x}x', $puts('{if_x}', '</scriptx')],
            'PHP'                       => ['<?{if_x}{/if_x}php echo 1; ?>', '<?{if_x}{/if_x}php', $puts('{if_x}', '<?php')],
            'short PHP'                 => ['<?{if_x}{/if_x}= 1 ?>', '<?{if_x}{/if_x}=', $puts('{if_x}', '<?=')],
            'a PHP start'               => ['<{if_x}{/if_x}?xml ?>', '<{if_x}{/if_x}?', $puts('{if_x}', '<?')],
            'a PHP start, then PHP'     => ['<?{if_x}{/if_x}php ?>', '<?{if_x}{/if_x}php', $puts('{if_x}', '<?php')],
            'at the very end'           => ['x<{if_x}{/if_x}!', '<{if_x}{/if_x}!', $puts('{if_x}', '<!')],
            'a late value, then an early block' => ['{ti{if_x}{/if_x}tle}{if_a}A{/if_a}B', '{ti{if_x}{/if_x}tle}', $puts('{if_x}', '{title}')],
            // Broken up.
            'a tag a block starts in'   => ['<div {if_x}>{/if_x}y</div>', '<div {if_x}>', $tag('{if_x}')],
            'a tag a block ends in'     => ['{if_x}<a {/if_x}href="#">x</a>', '<a {/if_x}href="#">', $tag('{if_x}')],
            'a quote'                   => ['<div title={if_x}"{/if_x}{if_y}"{/if_y}>x</div>', '<div title={if_x}"{/if_x}{if_y}"{/if_y}>', $tag('{if_x}')],
            'a style name'              => ['<div st{if_x}y{/if_x}le="color:red">x</div>', '<div st{if_x}y{/if_x}le="color:red">', $tag('{if_x}')],
            'a style name taken out'    => ['<div {if_x}style{/if_x}="color:red">x</div>', '<div {if_x}style{/if_x}="color:red">', $tag('{if_x}')],
            'a name running on'         => ['<b{if_x}{/if_x}title="a>b">x</b>', '<b{if_x}{/if_x}title="a>b">', $tag('{if_x}')],
            'a name running on to a >'  => ['<b{if_x}{/if_x}a="x>', '<b{if_x}{/if_x}a="x>', $tag('{if_x}')],
            'two blocks out make a style name' => ['<b st{if_x}x{/if_x}{if_y}x{/if_y}yle="a">z</b>', '<b st{if_x}x{/if_x}{if_y}x{/if_y}yle="a">', $tag('{if_x}')],
            'a quote left open'         => ['<b a="x{if_x}"{/if_x}>', '<b a="x{if_x}"{/if_x}>', $tag('{if_x}')],
            // Loops.
            'a row value'               => ['{na{each_item}{/each_item}me}', '{na{each_item}{/each_item}me}', $puts('{each_item}', '{name}')],
            'a tag a row starts'        => ['<{each_item}b>{name}</b>{/each_item}', '<{each_item}b', $puts('{each_item}', '<b')],
            'rows put a value together' => ['{each_item}tle}{ti{/each_item}', 'tle}{ti', $put($rows, '{title}')],
            'rows change a style value' => ['<div {each_item}style="a{/each_item}">x</div>', '<div {each_item}style="a{/each_item}">', $broke('{each_item}', $rows)],
            'rows, past a block'        => ['{each_item}tle}{ti{if_x}{/if_x}{/each_item}', 'tle}{ti', $put($rows, '{title}')],
            'rows from a tag end after it' => ['{each_item}<b{/each_item}{each_item} c>{/each_item}', '<b{/each_item}{each_item} c>', $broke('{each_item}', $rows)],
            'rows put a tag end after it' => ['{each_item}<b{/each_item}{each_item}>x{/each_item}', '<b{/each_item}{each_item}>', $broke('{each_item}', $rows)],
        ];
    }

    /**
     * Only the ways the renderer can fill the blocks are walked: a condition is on or
     * off for the whole page (its opposite the other way), and only a loop's own
     * conditions differ from row to row. Drawn through TemplateEngine every way, what
     * the check says is put together is what some page shows.
     */
    #[DataProvider('renderedCases')]
    public function testOnlyWaysTheRendererCanFillAreWalked(string $template, string $made, bool $shows): void
    {
        $pages = [];
        foreach ([true, false] as $open) {
            foreach ([[], [true], [false], [true, false], [false, true]] as $rows) {
                $pages[] = TemplateEngine::render(
                    $template,
                    conditions: ['open' => $open, 'no_open' => !$open],
                    loops: ['item' => [
                        'rows'  => $rows,
                        'rowFn' => static fn(string $inner, bool $hasUrl): string => TemplateEngine::render(
                            $inner,
                            conditions: ['url' => $hasUrl, 'no_url' => !$hasUrl],
                        ),
                    ]],
                );
            }
        }
        $found = array_map(static fn(Finding $f): string => $f->code, TemplateChecker::checkProfile(self::page(), $template));

        self::assertSame($shows, array_filter($pages, static fn(string $page): bool => str_contains($page, $made)) !== [], 'the engine');
        self::assertSame($shows ? ['pieced'] : [], $found, 'the checker');
    }

    /** @return array<string, array{string, string, bool}> */
    public static function renderedCases(): array
    {
        return [
            'one condition twice'          => ['<style>.a{{if_open}title{/if_open}{if_open}:red{/if_open}}</style>', '{title}', false],
            'a condition and its opposite' => ['{if_open}{ti{/if_open}{if_no_open}tle}{/if_no_open}', '{title}', false],
            'a page condition in each row' => ['{each_item}{if_open}me}{/if_open}{if_no_open}{na{/if_no_open}{/each_item}', '{name}', false],
            'a row condition, row by row'  => ['{each_item}{if_url}me}{/if_url}{if_no_url}{na{/if_no_url}{/each_item}', '{name}', true],
            'a loop used twice'            => ['{each_item}{ti{/each_item}{each_item} {/each_item}tle}', '{title}', false],
        ];
    }

    /**
     * What's decided is kept however many other decisions come between: {if_x} is the
     * same at both ends of eight blocks of four other conditions, so no page shows
     * {color}.
     */
    public function testEveryDecisionIsKeptHoweverManyComeBetween(): void
    {
        $middle   = '{if_a}/*a*/{/if_a}{if_b}/*b*/{/if_b}{if_c}/*c*/{/if_c}{if_d}/*d*/{/if_d}';
        $template = '<style>.foo {{if_x}color{/if_x}' . $middle . $middle . '{if_x}:red;{/if_x}}</style>';
        $names    = ['x', 'a', 'b', 'c', 'd'];
        for ($set = 0; $set < 2 ** count($names); $set++) {
            $conditions = [];
            foreach ($names as $i => $name) {
                $conditions[$name] = ($set >> $i & 1) === 1;
            }
            self::assertStringNotContainsString('{color}', TemplateEngine::render($template, conditions: $conditions));
        }

        self::assertSame([], TemplateChecker::checkProfile(new TemplateProfile('t', 'T', values: ['color'], conditions: $names), $template));
    }

    /** Early a and b, late x and y and their opposites, a loop. */
    private static function piecing(): TemplateProfile
    {
        return new TemplateProfile(
            't',
            'T',
            values: ['title'],
            conditions: ['x', 'no_x', 'y'],
            loops: [new LoopProfile('item', ['name'])],
            opposites: [['x', 'no_x']],
            earlyConditions: ['a', 'b'],
        );
    }

    /**
     * Nothing else is listed until it's fixed, not even a Problem before it or text
     * that isn't valid; the first one in the template is the one listed.
     */
    public function testAPiecedProblemIsTheOnlyOne(): void
    {
        self::assertSame(['problem pieced {ti{if_x}{/if_x}tle}'], self::found(self::piecing(), '{typo} {if_y}<div> {ti{if_x}{/if_x}tle} {titel{if_x}{/if_x}}'));

        $found = TemplateChecker::checkProfile(self::piecing(), "\xFF {ti{if_x}{/if_x}tle}");
        self::assertSame(['pieced'], array_map(static fn(Finding $f): string => $f->code, $found));
        self::assertSame(2, $found[0]->offset);
        self::assertNull($found[0]->start);

        // Found one way only, it's still the only thing said.
        self::assertSame(['problem pieced {ti{if_x}{/if_x}tle}'], self::found(self::piecing(), '{if_a}{typo}{/if_a}{if_b}{ti{if_x}{/if_x}tle}{/if_b}'));
        // The first by where it starts, early or late.
        self::assertSame(['problem pieced {if_{if_x}{/if_x}y}'], self::found(self::piecing(), '{if_{if_x}{/if_x}y}V{/if_y} {ti{if_a}{/if_a}tle}'));
        self::assertSame(['problem pieced {ti{if_a}{/if_a}tle}'], self::found(self::piecing(), '{ti{if_a}{/if_a}tle} {if_{if_x}{/if_x}y}V{/if_y}'));
        self::assertSame(['problem pieced {ti{if_a}{/if_a}tle}'], self::found(self::piecing(), '{ti{if_a}{/if_a}tle} {ti{if_b}{/if_b}tle}'));
        // Placed like any other finding.
        $finding = TemplateChecker::checkProfile(self::piecing(), "x\n é{ti{if_x}{/if_x}tle}")[0];
        self::assertSame(2, $finding->line);
        self::assertSame(2, $finding->start - 2);
        self::assertSame(strlen('{ti{if_x}{/if_x}tle}'), $finding->span);
    }

    /**
     * A token a late cut puts together is filled only if the renderer gets to it after
     * the cut, which depends on the order it fills things in: why Luster can't tell
     * what such a template shows.
     */
    public function testWhatALateCutPutsTogetherDependsOnTheOrder(): void
    {
        $template = '{if_{if_x}{/if_x}y}V{/if_{if_x}{/if_x}y}';
        foreach ([[['x', 'y'], false], [['y', 'x'], true]] as [$order, $shows]) {
            $left = false;
            foreach ([true, false] as $x) {
                foreach ([true, false] as $y) {
                    $values = ['x' => $x, 'y' => $y];
                    $left   = $left || self::showsATag(TemplateEngine::render($template, conditions: [$order[0] => $values[$order[0]], $order[1] => $values[$order[1]]]));
                }
            }
            self::assertSame($shows, $left, implode(', ', $order));
        }
        self::assertSame(['problem pieced {if_{if_x}{/if_x}y}'], self::found(self::piecing(), $template));
    }

    /**
     * A comment a block opens up is looked at again without it (looks()), and what that
     * look's own blocks put together or break up is said the same way.
     */
    public function testALookThatPutsSomethingTogetherSaysOnlyThat(): void
    {
        self::assertSame(
            ['problem pieced <a title={if_y}"{/if_y}>x</a> -->'],
            self::found(self::piecing(), '{if_x}<!--{/if_x} <a title={if_y}"{/if_y}>x</a> -->'),
        );
        self::assertSame(['check comment_split {if_x}'], self::found(self::piecing(), '{if_x}<!--{/if_x} <a {if_y}title=""{/if_y}>x</a> -->'));
    }

    /**
     * Early blocks cross or not as the renderer meets them, at the first one's turn,
     * after the cuts before it: a crossing every way's cuts mend isn't reported, and one
     * a cut makes is, with the tag it leaves.
     */
    public function testACrossingIsJudgedAtItsTurn(): void
    {
        $mended  = '{if_a}{if_no_a}{if_b}{if_c}X{/if_b}Y{/if_c}{/if_no_a}{/if_a}';
        $made    = '{if_b}{if_c}X{if_a}{/if_c}{/if_a}Y{/if_b}Z{/if_c}';
        $loses   = '{if_b}{if_c}X{if_a}{/if_b}{/if_a}Y{/if_c}{/if_b}';
        $profile = new TemplateProfile('t', 'T', opposites: [['a', 'no_a']], earlyConditions: ['a', 'no_a', 'b', 'c']);
        $shows   = ['mended' => false, 'made' => false];
        foreach ([true, false] as $a) {
            foreach ([true, false] as $b) {
                foreach ([true, false] as $c) {
                    $values = ['a' => $a, 'no_a' => !$a, 'b' => $b, 'c' => $c];
                    $shows['mended'] = $shows['mended'] || self::showsATag(TemplateEngine::conditionals($mended, $values));
                    $shows['made']   = $shows['made'] || self::showsATag(TemplateEngine::conditionals($made, $values));
                }
            }
        }
        self::assertSame(['mended' => false, 'made' => true], $shows);

        self::assertSame([], self::found($profile, $mended));
        // With a off, {if_c} pairs with the last {/if_c}, across {/if_b}; as written it doesn't.
        self::assertSame(['problem stray_close {/if_c}', 'check crossed {if_c}', 'check crossed {if_a}'], self::found($profile, $made));
        $crossed = array_values(array_filter(TemplateChecker::checkProfile($profile, $made), static fn(Finding $f): bool => $f->text === '{if_c}'));
        self::assertSame(
            'Close {/if_c} before {/if_b}. {if_c} starts inside {if_b} but ends after it, so tags may show on your page.',
            $crossed[0]->message,
        );
        self::assertSame(
            'Put {/if_c} and {if_c} both inside, or both outside, the block it crosses. As it is, that block takes one of them with it, so this tag shows on your page.',
            self::only($profile, $loses, 'early_left')->message,
        );
    }

    /**
     * A tag without a partner as written stays reported when not every way was tried,
     * even if none of the ways tried leaves it: here only a and e on with c and d off do.
     */
    public function testAnUnpairedTagStaysReportedWhenNotEveryWayWasTried(): void
    {
        $profile  = new TemplateProfile('t', 'T', opposites: [['c', 'no_c'], ['d', 'no_d']], earlyConditions: ['a', 'b', 'c', 'no_c', 'd', 'no_d', 'e']);
        $template = '{if_a}{if_e}{if_no_c}{if_no_d}{/if_b}{/if_no_d}{/if_no_c}{/if_e}{/if_a}';

        $early = TemplateEngine::conditionals($template, ['a' => true, 'b' => false, 'c' => false, 'no_c' => true, 'd' => false, 'no_d' => true, 'e' => true]);
        self::assertSame('{/if_b}', $early);
        self::assertSame(['problem stray_close {/if_b}', 'tip early_limit'], self::found($profile, $template));
    }

    /**
     * An early tag that never had a partner, hidden in a comment until a block takes the
     * comment away (the comment_split Check says which), says so, not that it crosses.
     */
    public function testAnUnpairedEarlyTagALookUncoversHasNoPartner(): void
    {
        $profile = new TemplateProfile('t', 'T', conditions: ['open'], earlyConditions: ['a']);

        self::assertSame(['problem early_left {if_a}', 'check comment_split {if_open}'], self::found($profile, '{if_open}<!--{/if_open}{if_a}-->'));
        self::assertSame(
            'Add {/if_a} after {if_a}. Without it, this tag shows on your page.',
            self::only($profile, '{if_open}<!--{/if_open}{if_a}-->', 'early_left')->message,
        );
        self::assertSame(
            'Add {if_a} before {/if_a}, or take {/if_a} out. As it is, this tag shows on your page.',
            self::only($profile, '{if_open}<!--{/if_open}{/if_a}-->', 'early_left')->message,
        );
    }

    /** A long template is checked all on and all off, then only while the work lasts, with a Tip. */
    public function testALongTemplateIsCheckedFewerWays(): void
    {
        $profile = new TemplateProfile('t', 'T', earlyConditions: ['p', 'q', 'r']);
        $head    = '{if_p}a{/if_p}{if_q}b{/if_q}{if_r}c{/if_r}';

        self::assertSame(['tip size_limit'], self::found($profile, $head . str_repeat('x', 65000)));
        self::assertSame([], self::found($profile, $head . str_repeat('x', 8000)));
        // All on and all off come first, so what only shows then is still found.
        self::assertSame(
            ['problem unknown_token {typo}', 'tip size_limit'],
            self::found($profile, '{if_p}{if_q}{if_r}{typo}{/if_r}{/if_q}{/if_p}' . $head . str_repeat('x', 65000)),
        );
        // Both ends: with these opposites, the ways are counted from {if_no_p} and the others.
        $opposites = new TemplateProfile('t', 'T', earlyConditions: ['p', 'no_p', 'q', 'no_q', 'r', 'no_r'], opposites: [['p', 'no_p'], ['q', 'no_q'], ['r', 'no_r']]);
        $noHead    = '{if_no_p}a{/if_no_p}{if_no_q}b{/if_no_q}{if_no_r}c{/if_no_r}';
        foreach (['{if_p}{if_q}{if_r}{typo}{/if_r}{/if_q}{/if_p}', '{if_no_p}{if_no_q}{if_no_r}{typo}{/if_no_r}{/if_no_q}{/if_no_p}'] as $only) {
            self::assertSame(['problem unknown_token {typo}', 'tip size_limit'], self::found($opposites, $noHead . $only . str_repeat('x', 65000)));
        }
    }

    /**
     * Out of some of the ways only, a "When" doesn't name conditions: one that matches
     * those ways may not be the one that counts.
     */
    public function testWhenOnlyNamesConditionsIfEveryWayWasChecked(): void
    {
        $profile  = new TemplateProfile('t', 'T', earlyConditions: ['p', 'no_p', 'q', 'r'], opposites: [['p', 'no_p']]);
        $template = '{if_no_p}<!--{/if_no_p}{typo}-->{if_q}b{/if_q}{if_r}c{/if_r}';

        self::assertSame(
            "Fix or take out {typo}. Luster doesn't fill it in this template, so it shows on your page exactly as typed. (This only happens when {if_no_p} is off.)",
            self::only($profile, $template . str_repeat('x', 8000), 'unknown_token')->message,
        );
        self::assertSame(
            "Fix or take out {typo}. Luster doesn't fill it in this template, so it shows on your page exactly as typed. (This only happens sometimes, depending on {if_no_p}, {if_q} and {if_r}.)",
            self::only($profile, $template . str_repeat('x', 65000), 'unknown_token')->message,
        );
    }

    /**
     * Looks stop once the bytes are spent, but all on and all off always get their
     * first look, and a way whose looks were cut doesn't make a finding say "When".
     */
    public function testLooksStopWhenTheBytesAreSpent(): void
    {
        $names   = ['a', 'b', 'c', 'd', 'e'];
        $profile = new TemplateProfile('t', 'T', conditions: $names, earlyConditions: ['p']);
        $chain   = '';
        foreach ($names as $name) {
            $chain .= "{if_{$name}}<!--{/if_{$name}}";
        }
        $template = '{if_p}{typo}{/if_p}' . str_repeat('x', 65000) . $chain;

        self::assertSame(
            ['problem unknown_token {typo}', 'check comment_split {if_a}', 'check comment_split {if_b}', 'check comment_split {if_c}',
             'check comment_split {if_d}', 'check comment_split {if_e}', 'tip look_limit'],
            self::found($profile, $template),
        );
        $last = array_values(array_filter(
            TemplateChecker::checkProfile($profile, $template),
            static fn(Finding $f): bool => $f->text === '{if_e}',
        ));
        self::assertSame(
            'Move {if_e} or {/if_e}, so the block is all inside or all outside an HTML comment. When {if_e} is off, the <!-- is removed with it, so what comes after {/if_e} shows on your page.',
            $last[0]->message,
        );
    }

    /**
     * A finding over pieces an early condition or a later look takes out covers them
     * too, as written, so Show selects the whole of it.
     */
    public function testAFindingCoversWhatWasTakenOutOfIt(): void
    {
        $tag     = '<div{if_e} title="é"{/if_e}>';
        $finding = self::only(new TemplateProfile('t', 'T', earlyConditions: ['e']), $tag, 'html_left_open');

        self::assertSame(0, $finding->offset);
        self::assertSame($tag, $finding->text);
        self::assertSame(mb_strlen($tag, 'UTF-8'), $finding->span);

        $finding = self::only(self::page(), '{if_open}<!--{/if_open}<div{if_no_open} class="x"{/if_no_open}>-->', 'html_left_open');

        self::assertSame(23, $finding->offset);
        self::assertSame('<div{if_no_open} class="x"{/if_no_open}>', $finding->text);
    }

    /** Past MAX_EARLY early conditions, blocks are compared two at a time. */
    public function testManyEarlyConditionsAreComparedBlockByBlock(): void
    {
        $names   = array_map(static fn(int $n): string => 'e' . $n, range(1, 10));
        $profile = new TemplateProfile('t', 'T', loops: [new LoopProfile('item', ['name'], once: true)], earlyConditions: $names);
        $template = '';
        foreach ($names as $name) {
            $template .= "{if_{$name}}{each_item}{name}{/each_item}{/if_{$name}}";
        }

        $found = array_values(array_filter(TemplateChecker::checkProfile($profile, $template), static fn(Finding $f): bool => $f->code === 'second_loop'));

        self::assertCount(9, $found);
        self::assertSame('Take out this second {each_item}...{/each_item}. Only the first one is filled, so this one shows on your page exactly as typed. (This only happens sometimes.)', $found[8]->message);
        self::assertNotContains('problem outside_loop {name}', self::found($profile, $template));
    }

    /**
     * Each template drawn through the real MembersTemplateRenderer with Search on and
     * off, sorted by date or not: it leaves a tag on the page exactly when the checker
     * reports a Problem.
     */
    #[DataProvider('membersCases')]
    public function testTheCheckerAgreesWithTheMembersRenderer(string $template, bool $broken, bool $pieced = false): void
    {
        $members = [
            Member::fromRow(['email' => 'a@example.test', 'name' => 'Ann', 'country' => '', 'url' => 'https://a.example', 'pending' => 0, 'password' => '', 'showurl' => 1, 'added' => '2024-01-02']),
            Member::fromRow(['email' => 'b@example.test', 'name' => 'Bob', 'country' => '', 'url' => '', 'pending' => 0, 'password' => '', 'showurl' => 1, 'added' => '2024-01-03']),
        ];
        $leftOver = false;
        foreach ([true, false] as $search) {
            foreach ([true, false] as $dateSort) {
                $html     = MembersTemplateRenderer::render($template, $members, [], '/join', 2, showSearch: $search, isDateSort: $dateSort);
                $leftOver = $leftOver || self::showsATag($html);
            }
        }

        $found    = TemplateChecker::checkProfile(self::members(), $template);
        $problems = array_filter($found, static fn(Finding $f): bool => $f->level === Finding::PROBLEM);

        self::assertSame($broken, $leftOver, 'the renderer');
        if ($pieced) {
            self::assertSame(['pieced'], array_map(static fn(Finding $f): string => $f->code, $found), 'the checker');
            return;
        }
        self::assertSame($broken, $problems !== [], 'the checker');
    }

    /** @return array<string, array{0: string, 1: bool, 2?: bool}> */
    public static function membersCases(): array
    {
        return [
            'one loop'                        => ['{each_member}{fan_name}{/each_member}', false],
            'a loop for each search'          => ['{if_show_search}{each_member}{fan_name}{/each_member}{/if_show_search}{if_no_show_search}{each_member}<b>{fan_name}</b>{/each_member}{/if_no_show_search}', false],
            'two loops'                       => ['{each_member}{fan_name}{/each_member}{each_member}{fan_name}{/each_member}', true],
            'one shown with the search'       => ['{if_show_search}{each_member}a{/each_member}{/if_show_search}{each_member}{fan_name}{/each_member}', true],
            'the old style'                   => ['{if_show_search}s{/if_show_search}{fan_name}', false],
            'the loop only with search'       => ['{if_show_search}{each_member}{fan_name}{/each_member}{/if_show_search}', false],
            'a page token, old style'         => ['{fan_name} {member_count}', true],
            'a page token when the loop goes' => ['{if_show_search}{each_member}{fan_name}{/each_member}{/if_show_search}{member_count}', true],
            'two openers, one body'           => ['{if_show_search}{each_member}{/if_show_search}{if_no_show_search}{each_member}{/if_no_show_search}{fan_name}{/each_member}', false],
            'a stray search tag'              => ['{each_member}{fan_name}{/each_member}{/if_show_search}', true],
            'Search and Date crossed'         => ['{if_show_search}{if_sort_date}X{/if_show_search}Y{/if_sort_date}{fan_name}', true],
            // A tag a cut puts together is the one thing said, whether this renderer
            // happens to fill it (the off side's blocks go first, Search before Date
            // Sort, a row's address before its name) or not.
            'a tag the Search cut joins'      => ['{if_show_search}{if_show{if_no_show_search}{/if_no_show_search}_search}{/if_show_search}{fan_name}', false, true],
            'a tag the no-Search cut joins'   => ['{if_no_show_search}{if_no_show{if_show_search}{/if_show_search}_search}{/if_no_show_search}{fan_name}', false, true],
            'Date put together by Search'     => ['{if_sort_{if_show_search}{/if_show_search}date}X{/if_sort_{if_show_search}{/if_show_search}date}{fan_name}', false, true],
            'Date opened by Search'           => ['{if_sort_{if_show_search}{/if_show_search}date}X{/if_sort_date}{fan_name}', false, true],
            'Search put together by Date'     => ['{if_show_{if_sort_date}{/if_sort_date}search}X{/if_show_{if_sort_date}{/if_sort_date}search}{fan_name}', true, true],
            'Search put together by an address' => ['{each_member}{if_show_{if_fan_url}{/if_fan_url}search}V{/if_show_{if_fan_url}{/if_fan_url}search}{/each_member}', true, true],
            'a name put together by an address' => ['{each_member}{fan_{if_fan_url}{/if_fan_url}name}{/each_member}', false, true],
        ];
    }

    /**
     * Whether drawn HTML shows a {...} tag outside comments, comments ending where a
     * browser ends them ("<!-->" and "<!--->" are empty; one never closed runs on).
     */
    private static function showsATag(string $html): bool
    {
        return preg_match('/\{\/?[a-z_]+\}/', (string) preg_replace('/<!--(?:>|->|.*?(?:--!?>|$))/s', '', $html)) === 1;
    }

    // ---------------------------------------------------------------------
    // The checker agrees with TemplateEngine
    // ---------------------------------------------------------------------

    /**
     * Each template drawn through the real TemplateEngine, with the page profile's
     * condition on and off and two rows (one with an address, one without): a clean
     * template never leaves a tag on the page, and a template the checker flags does.
     */
    #[DataProvider('engineCases')]
    public function testTheCheckerAgreesWithTheEngine(string $template, bool $broken, bool $pieced = false): void
    {
        $leftOver = false;
        foreach ([true, false] as $open) {
            $html = TemplateEngine::render(
                $template,
                escaped: ['title' => 'T', 'count' => '2'],
                conditions: ['open' => $open, 'no_open' => !$open],
                loops: ['item' => [
                    'rows'  => [true, false],
                    'rowFn' => static fn(string $inner, bool $hasUrl): string => TemplateEngine::render(
                        $inner,
                        escaped: ['name' => 'N', 'url' => $hasUrl ? 'u' : ''],
                        conditions: ['url' => $hasUrl, 'no_url' => !$hasUrl],
                    ),
                ]],
            );
            $leftOver = $leftOver || self::showsATag($html);
        }

        // Everything but Tips and the two Checks about text that's hidden or shown, which
        // leave no tag of their own.
        $found   = TemplateChecker::checkProfile(self::page(), $template);
        $flagged = array_filter(
            $found,
            static fn(Finding $f): bool => $f->level !== Finding::TIP && !in_array($f->code, ['never_shown', 'comment_split'], true),
        );

        self::assertSame($broken, $leftOver, 'the engine');
        if ($pieced) {
            self::assertSame(['pieced'], array_map(static fn(Finding $f): string => $f->code, $found), 'the checker');
            return;
        }
        self::assertSame($broken, $flagged !== [], 'the checker');
    }

    /** @return array<string, array{0: string, 1: bool, 2?: bool}> */
    public static function engineCases(): array
    {
        return [
            'clean'                => ['{if_open}{title}{/if_open}{if_no_open}x{/if_no_open}{each_item}{name}{if_url}{url}{/if_url}{if_no_url}-{/if_no_url}{/each_item}', false],
            'page tokens in rows'  => ['{each_item}{title} {count}{if_open}o{/if_open}{/each_item}', false],
            'different names nest' => ['{if_open}{each_item}{if_url}u{/if_url}{/each_item}{/if_open}', false],
            'unclosed condition'   => ['{if_open}x', true],
            'stray closer'         => ['x{/if_open}', true],
            'nested same'          => ['{if_open}a{if_open}b{/if_open}c{/if_open}', true],
            'unknown value'        => ['{titel}', true],
            'unknown condition'    => ['{if_opn}x{/if_opn}', true],
            'unknown loop'         => ['{each_items}x{/each_items}', true],
            'row value outside'    => ['{name}', true],
            'row condition outside' => ['{if_url}x{/if_url}', true],
            'unclosed loop'        => ['{each_item}{name}', true],
            'loop crosses a condition' => ['{if_open}{each_item}{/if_open}{/each_item}', true],
            'nested same loop'     => ['{each_item}a{each_item}b{/each_item}c{/each_item}', true],
            'a hidden opening tag' => ['<!-- {if_typo} -->{/if_typo}', true],
            'inside its opposite'  => ['{if_open}{if_no_open}{typo}{/if_no_open}{/if_open}', false],
            'a comment split'      => ['{if_open}<!--{/if_open}{typo}{if_open}-->{/if_open}', true],
            'a comment kept whole' => ['{if_open}<!--{/if_open}{if_open}-->{/if_open}{title}', false],
            'commented block tags' => ['<!-- {if_open} -->{title}<!-- {/if_open} -->', false],
            'a reveal keeps it off' => ['{if_open}<!--{/if_open}{if_open}{typo}{/if_open}-->', false],
            'an empty comment'     => ['<!-->{typo}', true],
            'a shorter one'        => ['<!--->{typo}', true],
            'a comment into a script' => ['<!--{if_open}--><script>{/if_open}</script><p>{title}</p>', false],
            'chained splits'       => ['{if_open}<!--{/if_open}{if_open}<!--{/if_open}{typo}', true],
            // A loop's rows put a tag or a token together: the one thing said.
            'a loop body starting a tag' => ['<{each_item}b>{name}</b>{/each_item}', false, true],
            'a row value put together' => ['{na{each_item}{/each_item}me}', true, true],
        ];
    }
}
