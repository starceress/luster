<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Support\TemplateCheck\Finding;
use Luster\Support\TemplateCheck\HtmlBalance;
use Luster\Support\TemplateCheck\LoopProfile;
use Luster\Support\TemplateCheck\TemplateChecker;
use Luster\Support\TemplateCheck\TemplateProfile;
use Luster\Tests\Unit\Support\SpeedLimit;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Tags a template leaves open, or closes without opening, for each way its
 * conditions can come out (HtmlBalance, through TemplateChecker).
 */
final class TemplateCheckHtmlBalanceTest extends TestCase
{
    /** Conditions a to l, with x / no_x as opposites, and one loop. */
    private static function profile(bool $withOpposites = true): TemplateProfile
    {
        return new TemplateProfile(
            'balance_template',
            'Balance',
            values: ['v'],
            conditions: ['a', 'b', 'c', 'd', 'e', 'f', 'g', 'h', 'i', 'j', 'k', 'l', 'x', 'no_x', 'empty'],
            loops: [new LoopProfile('row', ['name'], ['url'])],
            opposites: $withOpposites ? [['x', 'no_x']] : [],
        );
    }

    /** @return list<Finding> the HTML findings only */
    private static function html(string $template, ?TemplateProfile $profile = null): array
    {
        return array_values(array_filter(
            TemplateChecker::checkProfile($profile ?? self::profile(), $template),
            static fn(Finding $f): bool => str_starts_with($f->code, 'html_'),
        ));
    }

    /** @return list<string> "code text: message" for each HTML finding */
    private static function described(string $template, ?TemplateProfile $profile = null): array
    {
        return array_map(static fn(Finding $f): string => "{$f->code} {$f->text}: {$f->message}", self::html($template, $profile));
    }

    #[DataProvider('balanced')]
    public function testBalancedTemplatesAreFine(string $template): void
    {
        self::assertSame([], self::described($template));
    }

    /** @return array<string, array{string}> */
    public static function balanced(): array
    {
        return [
            'plain'                      => ['<div><ul><li>x</ul></div><table><tr><td>1</table><section><span><a href="#">a</a></span></section>'],
            'a link around text, twice'  => ['{if_a}<a href="{v}">{/if_a}text{if_a}</a>{/if_a}'],
            'opposites'                  => ['{if_x}<div class="on">{/if_x}{if_no_x}<div class="off">{/if_no_x}</div>'],
            'a loop that closes inside'  => ['<ul>{each_row}<li><a href="#">{name}</a></li>{/each_row}</ul>'],
            'nested conditions'          => ['{if_a}<div>{if_b}<span>b</span>{/if_b}</div>{/if_a}'],
            'p and li are not counted'   => ['<p><li><p>'],
            'tags in comments and code'  => ['<!-- <div> --><style>a{}</style><script>"<div>"</script><div></div>'],
            'a tag with a token inside'  => ['<div class="{v}"></div>'],
            'a conditional attribute'    => ['<div {if_a}class="x"{/if_a}></div>'],
            'conditions without tags'    => ['{if_a}x{/if_a}{if_b}y{/if_b}<div></div>'],
            'upper case'                 => ['<DIV></div>'],
        ];
    }

    public function testATagLeftOpenEveryTime(): void
    {
        $found = self::html('<div><span>{if_a}x{/if_a}</span>');

        self::assertCount(1, $found);
        self::assertSame(Finding::CHECK, $found[0]->level);
        self::assertSame('html_left_open', $found[0]->code);
        self::assertSame('<div>', $found[0]->text);
        self::assertSame(0, $found[0]->offset);
        self::assertSame('This <div> is never closed. Your template goes into the middle of your own page, so the rest of that page ends up inside it.', $found[0]->message);
    }

    public function testATagLeftOpenInOneBranchSaysWhich(): void
    {
        self::assertSame(
            ['html_left_open <div>: With {if_a} on, this <div> is never closed. Your template goes into the middle of your own page, so the rest of that page ends up inside it.'],
            self::described('{if_a}<div>{/if_a}text'),
        );
    }

    public function testAnExtraCloseInTheOtherBranch(): void
    {
        self::assertSame(
            ['html_extra_close </div>: With {if_a} off, this </div> has no <div> before it, so it closes part of your own page early.'],
            self::described('{if_a}<div>{/if_a}text</div>'),
        );
    }

    public function testAnExtraCloseEveryTime(): void
    {
        self::assertSame(
            ['html_extra_close </span>: This </span> has no <span> before it, so it closes part of your own page early.'],
            self::described('x</span><span>y</span>'),
        );
    }

    public function testOppositesAreNeverBothOn(): void
    {
        $template = '{if_x}<div class="on">{/if_x}{if_no_x}<div class="off">{/if_no_x}</div>';

        self::assertSame([], self::described($template));
        // Without knowing they're opposites, "both on" leaves one open and "both off"
        // closes one that isn't.
        self::assertSame(['html_left_open', 'html_extra_close'], array_map(
            static fn(Finding $f): string => $f->code,
            self::html($template, self::profile(withOpposites: false)),
        ));
    }

    public function testAnOppositeIsDescribedByTheNameInTheTemplate(): void
    {
        self::assertSame(
            ['html_left_open <div>: With {if_no_x} on, this <div> is never closed. Your template goes into the middle of your own page, so the rest of that page ends up inside it.'],
            self::described('{if_no_x}<div>{/if_no_x}'),
        );
        self::assertSame(
            ['html_left_open <div>: With {if_x} on, this <div> is never closed. Your template goes into the middle of your own page, so the rest of that page ends up inside it.'],
            self::described('{if_x}<div>{/if_x}'),
        );
    }

    public function testTwoConditionsTogether(): void
    {
        self::assertSame(
            ['html_left_open <div>: With {if_a} and {if_b} on, this <div> is never closed. Your template goes into the middle of your own page, so the rest of that page ends up inside it.'],
            self::described('{if_a}{if_b}<div>{/if_b}{/if_a}'),
        );
        self::assertSame([
            'html_left_open <div>: With {if_a} on and {if_b} off, this <div> is never closed. Your template goes into the middle of your own page, so the rest of that page ends up inside it.',
            'html_extra_close </div>: With {if_b} on and {if_a} off, this </div> has no <div> before it, so it closes part of your own page early.',
        ], self::described('{if_a}<div>{/if_a}{if_b}</div>{/if_b}'));
    }

    public function testALoopBodyIsCountedByItself(): void
    {
        self::assertSame([
            "html_left_open <div>: This <div> isn't closed inside {each_row}...{/each_row}. The loop repeats for every row, so tags are left open on your page.",
            'html_extra_close </div>: This </div> has no <div> before it, so it closes part of your own page early.',
        ], self::described('{each_row}<div>{name}{/each_row}</div>'));
    }

    public function testAnExtraCloseInsideALoop(): void
    {
        self::assertSame(
            ['html_extra_close </span>: This </span> has no <span> before it inside {each_row}...{/each_row}. The loop repeats for every row, so it closes parts of your own page early.'],
            self::described('{each_row}{name}</span>{/each_row}'),
        );
    }

    public function testConditionsInsideALoopAreTriedThere(): void
    {
        self::assertSame(
            ["html_left_open <a href=\"#\">: With {if_url} on, this <a> isn't closed inside {each_row}...{/each_row}. The loop repeats for every row, so tags are left open on your page."],
            self::described('{each_row}{if_url}<a href="#">{/if_url}{name}{/each_row}'),
        );
    }

    public function testAConditionTheRendererDoesntFillAlwaysShowsItsTags(): void
    {
        // {if_unknown} is never processed, so its <div> is always there.
        self::assertSame('html_left_open', self::html('{if_unknown}<div>{/if_unknown}')[0]->code);
        self::assertStringStartsWith('This <div>', self::html('{if_unknown}<div>{/if_unknown}')[0]->message);
    }

    public function testBrokenBlocksAreFixedFirst(): void
    {
        self::assertSame([], self::html('{if_a}<div>'));
        self::assertSame([], self::html('{if_a}{each_row}<div>{/if_a}{/each_row}'));
    }

    public function testUpToEightConditionsEveryCombinationIsTried(): void
    {
        // Only a, b and c all on leaves the <div> open. Each of d to h opens a <span> in
        // one block and closes it in another, so they're tried too.
        $template = '{if_a}{if_b}{if_c}<div>{/if_c}{/if_b}{/if_a}';
        foreach (['d', 'e', 'f', 'g', 'h'] as $name) {
            $template .= "{if_{$name}}<span>{/if_{$name}}{if_{$name}}</span>{/if_{$name}}";
        }

        $found = self::html($template);

        self::assertSame(['html_left_open'], array_map(static fn(Finding $f): string => $f->code, $found));
        self::assertSame('With {if_a}, {if_b} and {if_c} on and the others off, this <div> is never closed. Your template goes into the middle of your own page, so the rest of that page ends up inside it.', $found[0]->message);
    }

    public function testMoreThanEightConditionsAreTriedTheShortWayWithATip(): void
    {
        $template = '';
        foreach (['a', 'b', 'c', 'd', 'e', 'f', 'g', 'h', 'i'] as $name) {
            $template .= "{if_{$name}}<span>{/if_{$name}}{if_{$name}}</span>{/if_{$name}}";
        }
        $template .= '{if_j}<div>{/if_j}';

        $found = array_values(array_filter(
            TemplateChecker::checkProfile(self::profile(), $template),
            static fn(Finding $f): bool => $f->code === 'html_left_open' || $f->code === 'html_branch_limit',
        ));

        self::assertSame(['html_left_open', 'html_branch_limit'], array_map(static fn(Finding $f): string => $f->code, $found));
        self::assertSame('With {if_j} on and the others off, this <div> is never closed. Your template goes into the middle of your own page, so the rest of that page ends up inside it.', $found[0]->message);
        self::assertSame(Finding::TIP, $found[1]->level);
        self::assertSame('This template has more than 8 conditions around HTML tags, or a great many of them, so tags left open were only checked with them all on, all off, and each one on or off by itself.', $found[1]->message);
    }

    public function testConditionsWithoutTagsDontCountTowardsTheEight(): void
    {
        $template = '';
        foreach (['a', 'b', 'c', 'd', 'e', 'f', 'g', 'h', 'i', 'j', 'k'] as $name) {
            $template .= "{if_{$name}}{v}{/if_{$name}}";
        }
        $template .= '{if_l}<div></div>{/if_l}';

        self::assertSame([], self::html($template));
    }

    public function testEachLoopHasItsOwnEight(): void
    {
        // Each condition opens a <span> in one block and closes it in another, so each is tried.
        $inside = '';
        foreach (['a', 'b', 'c', 'd', 'e'] as $name) {
            $inside .= "{if_{$name}}<span>{/if_{$name}}{if_{$name}}</span>{/if_{$name}}";
        }
        $outside = '';
        foreach (['f', 'g', 'h', 'i', 'j'] as $name) {
            $outside .= "{if_{$name}}<span>{/if_{$name}}{if_{$name}}</span>{/if_{$name}}";
        }

        self::assertSame([], self::html($outside . '{each_row}' . $inside . '{/each_row}'));
    }

    public function testNothingToCountMeansNothingToTry(): void
    {
        self::assertSame([], HtmlBalance::check(self::profile(), [], []));
    }

    public function testATagLeftOpenWhateverTheConditionsSayNamesNone(): void
    {
        $found = self::html('{if_a}<div>{/if_a}{if_no_x}<span></span>{/if_no_x}<div>');

        self::assertCount(1, $found);
        self::assertStringStartsWith('This <div> is never closed.', $found[0]->message);
    }

    /** The conditions around a loop are the same for all its rows: inside {if_x}, {if_no_x} is off. */
    public function testALoopKeepsTheConditionsAroundIt(): void
    {
        self::assertSame([], self::described('{if_x}{each_row}{if_no_x}<div>{/if_no_x}{name}{/each_row}{/if_x}'));
        // Only the loop's own condition is named; {if_x} is on for every row there is.
        self::assertSame(
            ["html_left_open <div>: With {if_a} on, this <div> isn't closed inside {each_row}...{/each_row}. The loop repeats for every row, so tags are left open on your page."],
            self::described('{if_x}{each_row}{if_a}<div>{/if_a}{if_no_x}</div>{/if_no_x}{name}{/each_row}{/if_x}'),
        );
    }

    public function testANestedLoopKeepsTheConditionsAroundItsParent(): void
    {
        $profile = new TemplateProfile(
            'nested',
            'Nested',
            conditions: ['x', 'no_x'],
            loops: [new LoopProfile('row', ['name']), new LoopProfile('cell', ['value'], ['full', 'no_full'], parent: 'row')],
            opposites: [['x', 'no_x'], ['full', 'no_full']],
        );

        self::assertSame([], self::described('{if_x}{each_row}{each_cell}{if_no_x}<div>{/if_no_x}{/each_cell}{/each_row}{/if_x}', $profile));
        self::assertSame([], self::described('{each_row}{each_cell}{if_full}{if_no_full}<div>{/if_no_full}{/if_full}{/each_cell}{/each_row}', $profile));
    }

    public function testABlockInsideItsOppositeLeavesNothingOpen(): void
    {
        self::assertSame([], self::described('{if_x}{if_no_x}<div>{/if_no_x}{/if_x}'));
        self::assertSame([], self::described('{if_x}{if_no_x}{each_row}<div>{name}{/each_row}{/if_no_x}{/if_x}'));
    }

    /** With {if_x} off, the <!-- goes, so the <div> is on the page. */
    public function testTagsAfterASplitCommentAreCounted(): void
    {
        self::assertSame(['html_left_open'], array_map(static fn(Finding $f): string => $f->code, self::html('{if_x}<!--{/if_x}<div>{if_x}-->{/if_x}')));
    }

    /**
     * What a block adds up to is remembered by block and by how its conditions come
     * out: block 1 with two conditions on and block 11 with one never share a memory.
     */
    public function testBlocksPastTheTenthAreRememberedApart(): void
    {
        $template = '{if_a}{if_b}<div>{/if_b}{/if_a}' . str_repeat('{if_c}<span></span>{/if_c}', 8) . '{if_c}</a>{/if_c}';

        self::assertSame([
            'html_left_open <div>: With {if_a} and {if_b} on and {if_c} off, this <div> is never closed. Your template goes into the middle of your own page, so the rest of that page ends up inside it.',
            'html_extra_close </a>: With {if_c} on and {if_a} and {if_b} off, this </a> has no <a> before it, so it closes part of your own page early.',
        ], self::described($template));
    }

    /** A block balanced every way is left out, and doesn't hide a tag left open around it. */
    public function testBalancedBlocksDontHideOthers(): void
    {
        self::assertSame(
            ['html_left_open <div>: This <div> is never closed. Your template goes into the middle of your own page, so the rest of that page ends up inside it.'],
            self::described('{if_a}<a></a>{/if_a}<div>{if_b}<span></span>{/if_b}'),
        );
    }

    /**
     * The longest template allowed, with eight conditions around tags over and over:
     * balanced blocks, blocks only balanced together, loop bodies of eight, and eight
     * nested blocks that each leave a tag for later.
     */
    #[DataProvider('longBranchyTemplates')]
    public function testLongTemplatesWithManyConditionsAreQuick(string $piece): void
    {
        $template = str_repeat($piece, intdiv(65535, strlen($piece)));

        $started = microtime(true);
        TemplateChecker::checkProfile(self::profile(), $template);
        $took = microtime(true) - $started;

        self::assertLessThan(SpeedLimit::seconds(2.0), $took, round($took, 2) . 's');
    }

    /** Past a set amount of work, the rest is tried the short way, with the Tip. */
    public function testAVeryLongBranchyTemplateIsTriedTheShortWay(): void
    {
        $piece = '';
        foreach (['a', 'b', 'c', 'd', 'e', 'f', 'g', 'h'] as $name) {
            $piece .= "{if_{$name}}<div>{/if_{$name}}{if_{$name}}</div>{/if_{$name}}";
        }

        self::assertSame(['html_branch_limit'], array_map(static fn(Finding $f): string => $f->code, self::html(str_repeat($piece, 200))));
        self::assertSame([], self::html(str_repeat($piece, 4)));
    }

    /**
     * The work is shared by every way the early conditions come out, so four ways
     * take no longer than one: what one check fits, four don't. The Tip is about the
     * checking, so it doesn't say when.
     */
    public function testTheWorkIsSharedByEveryWayTheTemplateIsChecked(): void
    {
        $names = ['a', 'b', 'c', 'd', 'e', 'f', 'g', 'h'];
        $piece = '';
        foreach ($names as $name) {
            $piece .= "{if_{$name}}<div>{/if_{$name}}{if_{$name}}</div>{/if_{$name}}";
        }
        $template = str_repeat($piece, 25);
        $early    = new TemplateProfile('t', 'T', conditions: $names, earlyConditions: ['p', 'q']);

        self::assertSame([], self::html($template, new TemplateProfile('t', 'T', conditions: $names)));
        $found = self::html('{if_p}<b>p</b>{/if_p}{if_q}<i>q</i>{/if_q}' . $template, $early);
        self::assertSame(['html_branch_limit'], array_map(static fn(Finding $f): string => $f->code, $found));
        self::assertStringStartsWith('This template has more than', $found[0]->message);
    }

    /**
     * Finding the blocks that are balanced every way is shared too: blocks of eight
     * conditions each, balanced only as a whole, sixteen conditions in all.
     */
    public function testFindingBalancedBlocksIsSharedToo(): void
    {
        $names = array_map(static fn(int $n): string => 'k' . $n, range(1, 16));
        $piece = static function (array $set): string {
            $outer = array_shift($set);
            $block = "{if_{$outer}}";
            foreach ($set as $name) {
                $block .= "{if_{$name}}<div>{/if_{$name}}{if_{$name}}</div>{/if_{$name}}";
            }
            return $block . "{/if_{$outer}}";
        };
        $template = str_repeat($piece(array_slice($names, 0, 8)) . $piece(array_slice($names, 8)), 16);
        $early    = new TemplateProfile('t', 'T', conditions: $names, earlyConditions: ['p', 'q']);

        self::assertSame([], self::html($template, new TemplateProfile('t', 'T', conditions: $names)));
        $found = self::html('{if_p}<b>p</b>{/if_p}{if_q}<i>q</i>{/if_q}' . $template, $early);
        self::assertSame(['html_branch_limit'], array_map(static fn(Finding $f): string => $f->code, $found));
    }

    /** @return array<string, array{string}> */
    public static function longBranchyTemplates(): array
    {
        $names    = ['a', 'b', 'c', 'd', 'e', 'f', 'g', 'h'];
        $balanced = '';
        $split    = '';
        $loop     = '{each_row}';
        $nested   = '';
        foreach ($names as $name) {
            $balanced .= "{if_{$name}}<a></a>{/if_{$name}}";
            $split    .= "{if_{$name}}<div>{/if_{$name}}{if_{$name}}</div>{/if_{$name}}";
            $loop     .= "{if_{$name}}<a>{/if_{$name}}{name}{if_{$name}}</a>{/if_{$name}}";
            $nested   .= "{if_{$name}}<div>";
        }
        foreach (array_reverse($names) as $name) {
            $nested .= "{/if_{$name}}</div>";
        }

        return [
            'balanced blocks'      => [$balanced],
            'balanced only in pairs' => [$split],
            'loop bodies of eight' => [$loop . '{/each_row}'],
            'nested'               => [$nested],
        ];
    }
}
