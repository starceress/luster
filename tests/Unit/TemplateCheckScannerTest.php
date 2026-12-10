<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Support\TemplateCheck\Finding;
use Luster\Support\TemplateCheck\ScannedToken;
use Luster\Support\TemplateCheck\Suggestions;
use Luster\Support\TemplateCheck\TemplateScanner;
use Luster\Support\TemplateCheck\TextPositions;
use Luster\Support\TemplateCheck\WorkBudget;
use Luster\Tests\Unit\Support\SpeedLimit;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The Template Checker's reading of a template: which {...} are tokens and where they
 * are, where findings sit for PHP and for the browser's textarea, and which token a
 * mistyped one was meant to be.
 */
final class TemplateCheckScannerTest extends TestCase
{
    // ---------------------------------------------------------------------
    // Tokens
    // ---------------------------------------------------------------------

    public function testValuesAndBlockTagsAreToldApart(): void
    {
        $scan = TemplateScanner::scan('{fan_name}{if_x}{/if_x}{each_member}{/each_member}{/fan_name}{if_}{fan_field:Pet name}{fan_field:pet}');

        $seen = array_map(
            static fn(ScannedToken $t): string => $t->kind . '|' . ($t->block ?? '-') . '|' . $t->name,
            $scan->tokens,
        );
        self::assertSame([
            'value|-|fan_name',
            'open|if|x',
            'close|if|x',
            'open|each|member',
            'close|each|member',
            'value|-|/fan_name',
            // "if_" with no name is no block tag
            'value|-|if_',
            // a space ends the name, so only the second one is a token
            'value|-|fan_field:pet',
        ], $seen);
    }

    public function testBlockPrefixesAreLowerCaseOnlyLikeTheEngine(): void
    {
        $scan = TemplateScanner::scan('{IF_x}{Each_member}');

        self::assertSame([ScannedToken::VALUE, ScannedToken::VALUE], array_map(static fn(ScannedToken $t): string => $t->kind, $scan->tokens));
    }

    #[DataProvider('notTokens')]
    public function testTextThatOnlyLooksLikeATokenIsSkipped(string $text): void
    {
        self::assertSame([], TemplateScanner::scan($text)->tokens);
    }

    /** @return array<string, array{string}> */
    public static function notTokens(): array
    {
        return [
            'spaces'           => ['{ color: red }'],
            'a space before'   => ['{ fan_name}'],
            'a space after'    => ['{fan_name }'],
            'a space inside'   => ['{fan name}'],
            'a number'         => ['{0}'],
            'empty'            => ['{}'],
            'a long name'      => ['{' . str_repeat('a', 65) . '}'],
            'a brace and text' => ['{fan_name'],
        ];
    }

    public function testDoubleBracesHoldOneToken(): void
    {
        $scan = TemplateScanner::scan('{{fan_name}}');

        self::assertCount(1, $scan->tokens);
        self::assertSame(1, $scan->tokens[0]->offset);
    }

    public function testCommentsAndCodeAreMarked(): void
    {
        $text = '<!-- {a} --><style>.x{b}</style><script>if(x){c}</script><p style="color:{d}">{e}</p>'
            . "<p style='{f}'>{g}</p><p style={h}>{i}</p><p data-style=\"{j}\">";
        $where = [];
        foreach (TemplateScanner::scan($text)->tokens as $token) {
            $where[$token->name] = $token->where;
        }

        self::assertSame([
            'a' => ScannedToken::IN_COMMENT,
            'b' => ScannedToken::IN_CODE,
            'c' => ScannedToken::IN_CODE,
            'd' => ScannedToken::IN_CODE,
            'e' => ScannedToken::IN_TEXT,
            'f' => ScannedToken::IN_CODE,
            'g' => ScannedToken::IN_TEXT,
            'h' => ScannedToken::IN_CODE,
            'i' => ScannedToken::IN_TEXT,
            // only an attribute called exactly style holds CSS
            'j' => ScannedToken::IN_TEXT,
        ], $where);
    }

    public function testAStyleInsideACommentIsPartOfTheComment(): void
    {
        $scan = TemplateScanner::scan('<!-- <style> -->{a}</style>');

        self::assertSame(ScannedToken::IN_TEXT, $scan->tokens[0]->where);
    }

    public function testAnUnclosedCommentOrStyleRunsToTheEnd(): void
    {
        self::assertSame(ScannedToken::IN_COMMENT, TemplateScanner::scan('<!-- open {a}')->tokens[0]->where);
        self::assertSame(ScannedToken::IN_CODE, TemplateScanner::scan('<STYLE type="text/css">{a}')->tokens[0]->where);
    }

    public function testCountedTagsSkipCommentsCodeAndLookalikes(): void
    {
        $scan = TemplateScanner::scan('<div><A href="x"><span/><abbr><article><aside><!-- <div> --><script>"<div>"</script></a></DIV><p><li>');

        $tags = array_map(static fn($t): string => ($t->closing ? '/' : '') . $t->name, $scan->tags);
        self::assertSame(['div', 'a', 'span', '/a', '/div'], $tags);
    }

    /** A browser reads a tag to the first '>' outside quotes, so what's in an attribute is only text. */
    public function testQuotedAttributesHideNothing(): void
    {
        $scan = TemplateScanner::scan('<div title="<!--">{a}</div><input value="<div>">' . "<p title='<span>'>");

        self::assertSame(ScannedToken::IN_TEXT, $scan->tokens[0]->where);
        self::assertFalse($scan->tokens[0]->inTag);
        $tags = array_map(static fn($t): string => ($t->closing ? '/' : '') . $t->name, $scan->tags);
        self::assertSame(['div', '/div'], $tags);
    }

    public function testAQuotedGreaterThanDoesNotEndAStyleAttribute(): void
    {
        $scan  = TemplateScanner::scan("<p style=\"content:'>'; color:{a}\" title=\"{b}\">{c}</p>");
        $where = array_map(static fn(ScannedToken $t): string => $t->where . ($t->inTag ? '+tag' : ''), $scan->tokens);

        self::assertSame([ScannedToken::IN_CODE . '+tag', ScannedToken::IN_TEXT . '+tag', ScannedToken::IN_TEXT], $where);
    }

    public function testOnlyItsOwnClosingTagEndsAScript(): void
    {
        $scan  = TemplateScanner::scan('<script>{a}</scripture>{b}</SCRIPT >{c}<style>{d}</style/>{e}');
        $where = array_map(static fn(ScannedToken $t): string => $t->where, $scan->tokens);

        self::assertSame([ScannedToken::IN_CODE, ScannedToken::IN_CODE, ScannedToken::IN_TEXT, ScannedToken::IN_CODE, ScannedToken::IN_TEXT], $where);
    }

    /**
     * Inside a tag, a block tag is read as if it weren't there: the tag's name ends at
     * it, and the attributes around it, and any style="" value, are what they'd be
     * without it.
     */
    public function testBlockTagsInsideATagAreReadAsIfTheyWerentThere(): void
    {
        $scan = TemplateScanner::scan('<a{if_x} class="on"{/if_x} href="#">x</a>');
        $tags = array_map(static fn($t): string => ($t->closing ? '/' : '') . $t->name, $scan->tags);
        self::assertSame(['a', '/a'], $tags);
        self::assertSame('<a{if_x} class="on"{/if_x} href="#">', $scan->tags[0]->raw);

        foreach ([
            '<p st{if_x}{/if_x}yle="{a}">',
            '<p {if_x}style{/if_x}="{a}">',
            '<p style{if_x}{/if_x} = {if_y}{/if_y}"{a}">',
            '<p{if_x} {/if_x}style={if_x}{/if_x}{a}>',
        ] as $text) {
            $scan = TemplateScanner::scan($text);
            self::assertSame(ScannedToken::IN_CODE, $scan->tokens[count($scan->tokens) - 1]->where, $text);
        }
    }

    public function testAnUnclosedQuoteRunsToTheEnd(): void
    {
        $scan = TemplateScanner::scan('<div title="x>{a}</div>');

        self::assertTrue($scan->tokens[0]->inTag);
        self::assertCount(1, $scan->tags);
        self::assertSame('<div title="x>{a}</div>', $scan->tags[0]->raw);
    }

    public function testTagStartsAreKnown(): void
    {
        $scan = TemplateScanner::scan('<p title="<b>">x</p>');

        self::assertTrue($scan->isTagStart(0));
        self::assertFalse($scan->isTagStart(10));
        self::assertTrue($scan->isTagStart(16));
    }

    /** "<!-->" and "<!--->" are whole comments in a browser, and "--!>" ends one too. */
    public function testShortCommentsEndWhereABrowserEndsThem(): void
    {
        $scan  = TemplateScanner::scan('<!-->{a}<!--->{b}<!-- {c} --!>{d}<!---->{e}');
        $where = array_map(static fn(ScannedToken $t): string => $t->where, $scan->tokens);

        self::assertSame([ScannedToken::IN_TEXT, ScannedToken::IN_TEXT, ScannedToken::IN_COMMENT, ScannedToken::IN_TEXT, ScannedToken::IN_TEXT], $where);
    }

    /** "<!x", "<?x" and "</" before anything but a letter hide what's up to the next '>', as in a browser. */
    public function testOtherMarkupBrowsersHideIsHidden(): void
    {
        $scan  = TemplateScanner::scan('<!DOCTYPE html>{a}<!x {b}>{c}<?xml {d}?>{e}</ 3 {f}>{g}</>{h}<div {i}>{j}<{k}');
        $where = [];
        foreach ($scan->tokens as $token) {
            $where[$token->name] = $token->where;
        }

        self::assertSame([
            'a' => ScannedToken::IN_TEXT,
            'b' => ScannedToken::IN_COMMENT,
            'c' => ScannedToken::IN_TEXT,
            'd' => ScannedToken::IN_COMMENT,
            'e' => ScannedToken::IN_TEXT,
            'f' => ScannedToken::IN_COMMENT,
            'g' => ScannedToken::IN_TEXT,
            'h' => ScannedToken::IN_TEXT,
            'i' => ScannedToken::IN_TEXT,
            'j' => ScannedToken::IN_TEXT,
            'k' => ScannedToken::IN_TEXT,
        ], $where);
        self::assertSame(['div'], array_map(static fn($t): string => $t->name, $scan->tags));
    }

    /** A <textarea> holds text: its tokens show in the box, but nothing in it is a tag or a comment. */
    public function testATextareaHoldsOnlyText(): void
    {
        $scan = TemplateScanner::scan('<textarea name="x"><!--<div>{a}<button type=submit></TEXTAREA>{b}<div></div>');

        self::assertSame([ScannedToken::IN_TEXT, ScannedToken::IN_TEXT], array_map(static fn(ScannedToken $t): string => $t->where, $scan->tokens));
        self::assertSame('textarea', $scan->regionAt($scan->tokens[0]->offset)[3] ?? null);
        self::assertNull($scan->regionAt($scan->tokens[1]->offset));
        self::assertSame(['div', '/div'], array_map(static fn($t): string => ($t->closing ? '/' : '') . $t->name, $scan->tags));
        self::assertFalse($scan->isTagStart(strpos('<textarea name="x"><!--<div>{a}<button', '<button')));
    }

    public function testPhpTagsOutsideCommentsAreFound(): void
    {
        $scan = TemplateScanner::scan('<?php echo 1; ?><?= $x ?><!-- <?php --><?xml version="1.0"?><?PHP');

        self::assertSame([[0, '<?php'], [16, '<?='], [60, '<?PHP']], $scan->php);
    }

    public function testInvalidUtf8NeverStopsTheScan(): void
    {
        $scan = TemplateScanner::scan("\xC3\x28 {fan_name} \xFF<div>");

        self::assertSame('fan_name', $scan->tokens[0]->name);
        self::assertCount(1, $scan->tags);
    }

    // ---------------------------------------------------------------------
    // Positions
    // ---------------------------------------------------------------------

    public function testLineBreaksAreNormalisedTheWayTheTextareaHasThem(): void
    {
        self::assertSame("a\nb\nc\n\nd", TextPositions::normalise("a\r\nb\rc\n\r\nd"));
    }

    /**
     * The browser selects by UTF-16 units. In "café 😀⏎{fan_nmae}" the typo is at
     * position 8 in the textarea: é is one unit, the emoji two, the line break one.
     */
    #[DataProvider('positions')]
    public function testFindingsArePlacedInUtf16Units(string $before, int $start, int $line): void
    {
        $text    = TextPositions::normalise($before . '{fan_nmae}');
        $offset  = strpos($text, '{fan_nmae}');
        $finding = new Finding(Finding::PROBLEM, 'x', 'm', null, $offset, 10, '{fan_nmae}');

        [$placed] = TextPositions::place($text, [$finding], true);

        self::assertSame($start, $placed->start);
        self::assertSame(10, $placed->span);
        self::assertSame($line, $placed->line);
    }

    /** @return array<string, array{string, int, int}> */
    public static function positions(): array
    {
        return [
            'plain'            => ['abc', 3, 1],
            'é'                => ['café', 4, 1],
            '中'               => ['中文', 2, 1],
            'emoji'            => ['😀', 2, 1],
            'the plan example' => ["café 😀\r\n", 8, 2],
            'lone \r'          => ["a\rb\r", 4, 3],
            'every kind'       => ["é\r\n中\n😀\r", 7, 4],
        ];
    }

    public function testAFindingsOwnLengthIsInUtf16UnitsToo(): void
    {
        $text    = 'x <a title="😀é">';
        $finding = new Finding(Finding::CHECK, 'x', 'm', null, 2, strlen('<a title="😀é">'), '<a title="😀é">');

        [$placed] = TextPositions::place($text, [$finding], true);

        self::assertSame(2, $placed->start);
        self::assertSame(15, $placed->span);
    }

    public function testManyFindingsArePlacedInAnyOrder(): void
    {
        $text = "😀{a}\n{b}\n中{c}";
        $make = static fn(string $t): Finding => new Finding(Finding::PROBLEM, 'x', 'm', null, strpos($text, $t), 3, $t);

        $placed = TextPositions::place($text, [$make('{c}'), $make('{a}'), $make('{b}')], true);

        self::assertSame([[3, 11, '{c}'], [1, 2, '{a}'], [2, 6, '{b}']], array_map(
            static fn(Finding $f): array => [$f->line, $f->start, $f->text],
            $placed,
        ));
    }

    public function testAFindingAtTheVeryEndIsPlaced(): void
    {
        $text = "é\n{x}";

        [$placed] = TextPositions::place($text, [new Finding(Finding::PROBLEM, 'x', 'm', null, strlen($text) - 3, 3, '{x}')], true);

        self::assertSame(2, $placed->line);
        self::assertSame(2, $placed->start);
        self::assertSame('{x}', $placed->quote);
    }

    public function testInvalidTextGetsLinesButNoBrowserPositions(): void
    {
        $text = "\xFF\n{x}";

        [$placed] = TextPositions::place($text, [new Finding(Finding::PROBLEM, 'x', 'm', null, 2, 3, '{x}')], false);

        self::assertSame(2, $placed->line);
        self::assertNull($placed->start);
        self::assertNull($placed->span);
    }

    public function testAFindingWithoutASpotIsLeftUnplaced(): void
    {
        [$placed] = TextPositions::place('abc', [new Finding(Finding::PROBLEM, 'x', 'm')], true);

        self::assertNull($placed->line);
        self::assertNull($placed->start);
        self::assertSame('', $placed->quote);
    }

    public function testUtf16LengthMatchesAConversion(): void
    {
        foreach (['', 'abc', 'café', '中文字', '😀😀', "a\u{10FFFF}b", 'é😀中x'] as $text) {
            self::assertSame(
                intdiv(strlen(mb_convert_encoding($text, 'UTF-16LE', 'UTF-8')), 2),
                TextPositions::utf16Length($text),
                $text,
            );
        }
    }

    public function testShortLinesAreQuotedWhole(): void
    {
        self::assertSame('<p>{fan_nmae}</p>', TextPositions::quote("first\n   <p>{fan_nmae}</p>  \nlast", 12, 10));
    }

    public function testLongLinesAreQuotedAroundTheFinding(): void
    {
        $line  = str_repeat('a', 100) . '{fan_nmae}' . str_repeat('b', 100);
        $quote = TextPositions::quote($line, 100, 10);

        self::assertSame('...' . str_repeat('a', 30) . '{fan_nmae}' . str_repeat('b', 30) . '...', $quote);
    }

    public function testLongQuotesAreCutBetweenCharacters(): void
    {
        $line  = str_repeat('é', 60) . '{x}' . str_repeat('中', 60);
        $quote = TextPositions::quote($line, 120, 3);

        self::assertTrue(mb_check_encoding($quote, 'UTF-8'));
        self::assertStringContainsString('{x}', $quote);
    }

    public function testAFindingOverTwoLinesIsQuotedFromItsFirstLine(): void
    {
        self::assertSame('x <div', TextPositions::quote("x <div\nclass=\"y\">", 2, 15));
    }

    // ---------------------------------------------------------------------
    // Finding
    // ---------------------------------------------------------------------

    public function testTheSignatureIgnoresWhereAFindingIs(): void
    {
        $here  = new Finding(Finding::PROBLEM, 'unknown_token', 'm', null, 3, 10, '{fan_nmae}');
        $there = new Finding(Finding::PROBLEM, 'unknown_token', 'other words', null, 90, 10, '{fan_nmae}', 7);
        $other = new Finding(Finding::PROBLEM, 'unknown_token', 'm', null, 3, 10, '{fan_nmea}');

        self::assertSame($here->signature(), $there->signature());
        self::assertNotSame($here->signature(), $other->signature());
        self::assertSame(hash('sha256', "unknown_token\n{fan_nmae}"), $here->signature());
    }

    public function testInvalidTextIsScrubbedForTheBrowser(): void
    {
        $finding = new Finding(Finding::PROBLEM, 'x', "bad \xFF", "Did you mean \xFE?", 0, 2, "\xFF{", 1, "\xFF{x}");

        $json = json_encode($finding->toArray());

        self::assertIsString($json);
        self::assertSame(['level', 'code', 'message', 'suggestion', 'line', 'quote', 'text', 'start', 'length', 'source', 'new'], array_keys($finding->toArray()));
    }

    // ---------------------------------------------------------------------
    // Suggestions
    // ---------------------------------------------------------------------

    private const KNOWN = ['{fan_name}', '{fan_url}', '{url}', '{if_fan_url}', '{/if_fan_url}', '{each_member}', '{/each_member}', '{site_name}', '{id}'];

    #[DataProvider('suggestions')]
    public function testTheClosestKnownTokenIsSuggested(string $typed, ?string $expected): void
    {
        self::assertSame($expected, Suggestions::closest($typed, self::KNOWN));
    }

    /** @return array<string, array{string, ?string}> */
    public static function suggestions(): array
    {
        return [
            'lower case first'              => ['{Fan_Name}', '{fan_name}'],
            'one letter swapped'            => ['{fan_nmae}', '{fan_name}'],
            'one letter missing'            => ['{fan_nam}', '{fan_name}'],
            'two edits on a long name'      => ['{site_nmea}', '{site_name}'],
            'three edits is too far'        => ['{stie_nmea}', null],
            'one edit on a short name'      => ['{uri}', '{url}'],
            'two edits on a short name'     => ['{xyz}', null],
            'no underscore'                 => ['{fanname}', '{fan_name}'],
            'a plural'                      => ['{fan_names}', '{fan_name}'],
            'a block tag'                   => ['{if_fan_ulr}', '{if_fan_url}'],
            'a loop'                        => ['{each_members}', '{each_member}'],
            'closers only suggest closers'  => ['{/if_fan_ulr}', '{/if_fan_url}'],
            'openers never suggest closers' => ['{each_membr}', '{each_member}'],
            'a closer that is far off'      => ['{/fan_name}', null],
            'nothing close'                 => ['{totally_else}', null],
        ];
    }

    #[DataProvider('distances')]
    public function testASwapIsOneEdit(string $a, string $b, int $edits): void
    {
        self::assertSame($edits, Suggestions::distance($a, $b));
    }

    /** @return array<string, array{string, string, int}> */
    public static function distances(): array
    {
        return [
            'same'          => ['title', 'title', 0],
            'a swap'        => ['titel', 'title', 1],
            'two swaps'     => ['fna_nmae', 'fan_name', 2],
            'a change'      => ['uri', 'url', 1],
            'one added'     => ['title', 'titles', 1],
            'one left out'  => ['tile', 'title', 1],
            'empty'         => ['', 'abc', 3],
            'all different' => ['abc', 'xyz', 3],
        ];
    }

    /**
     * The quick version (only the cells near the diagonal, stopping once past the
     * limit) gives the same answer as the whole grid, or limit + 1 when that's past
     * the limit.
     */
    public function testTheBandedDistanceMatchesTheWholeGrid(): void
    {
        mt_srand(20261206);
        $letters = 'aabbcd_';
        for ($n = 0; $n < 3000; $n++) {
            $a = '';
            $b = '';
            for ($i = mt_rand(0, 9); $i > 0; $i--) {
                $a .= $letters[mt_rand(0, 6)];
            }
            for ($i = mt_rand(0, 9); $i > 0; $i--) {
                $b .= $letters[mt_rand(0, 6)];
            }
            $whole = self::wholeGrid($a, $b);
            foreach ([1, 2] as $limit) {
                self::assertSame(min($whole, $limit + 1), Suggestions::distance($a, $b, $limit), "{$a} / {$b} within {$limit}");
            }
            self::assertSame($whole, Suggestions::distance($a, $b), "{$a} / {$b}");
        }
    }

    /** The optimal string alignment distance, written the plain way. */
    private static function wholeGrid(string $a, string $b): int
    {
        $d = [];
        for ($i = 0; $i <= strlen($a); $i++) {
            for ($j = 0; $j <= strlen($b); $j++) {
                if ($i === 0 || $j === 0) {
                    $d[$i][$j] = $i + $j;
                    continue;
                }
                $d[$i][$j] = min($d[$i - 1][$j] + 1, $d[$i][$j - 1] + 1, $d[$i - 1][$j - 1] + ($a[$i - 1] === $b[$j - 1] ? 0 : 1));
                if ($i > 1 && $j > 1 && $a[$i - 1] === $b[$j - 2] && $a[$i - 2] === $b[$j - 1]) {
                    $d[$i][$j] = min($d[$i][$j], $d[$i - 2][$j - 2] + 1);
                }
            }
        }
        return $d[strlen($a)][strlen($b)];
    }

    public function testManyDifferentTyposAreQuick(): void
    {
        $known = [];
        for ($i = 0; $i < 150; $i++) {
            $known[] = '{token_name_' . $i . '}';
        }
        $started = microtime(true);
        for ($i = 0; $i < 1000; $i++) {
            Suggestions::closest('{typo_' . $i . '_x}', $known);
        }
        $took = microtime(true) - $started;

        // The checker asks for at most TemplateChecker::MAX_FINDINGS of these at once.
        self::assertLessThan(SpeedLimit::seconds(2.0), $took, '1,000 typos took ' . round($took, 2) . 's');
    }

    /** Two substitutions and one swap both count 2 to levenshtein(); the swap is closer. */
    public function testASwapBeatsTwoChanges(): void
    {
        self::assertSame('{abcedf}', Suggestions::closest('{abcdef}', ['{abxyef}', '{abcedf}']));
    }

    /** The suggestion is always the closest known token by the swap-aware count, the earlier on a tie. */
    public function testTheClosestIsPickedByTheSwapAwareCount(): void
    {
        mt_srand(20261207);
        $letters = 'abcdes_';
        $loose   = static function (string $name): string {
            $name = str_replace('_', '', $name);
            return str_ends_with($name, 's') ? substr($name, 0, -1) : $name;
        };
        $word    = static function () use ($letters): string {
            $w = 'x';
            for ($i = mt_rand(2, 9); $i > 0; $i--) {
                $w .= $letters[mt_rand(0, 6)];
            }
            return $w;
        };
        for ($n = 0; $n < 400; $n++) {
            $typed = $word();
            $known = [];
            for ($k = 0; $k < 8; $k++) {
                $known[] = '{' . $word() . '}';
            }
            $limit    = strlen($typed) < 6 ? 1 : 2;
            $expected = null;
            $best     = PHP_INT_MAX;
            foreach ($known as $candidate) {
                $inner = substr($candidate, 1, -1);
                if ($candidate === '{' . $typed . '}') {
                    continue;
                }
                $cost = $loose($inner) === $loose($typed) ? 0 : self::wholeGrid($typed, $inner);
                if ($cost <= $limit && $cost < $best) {
                    $expected = $candidate;
                    $best     = $cost;
                }
            }
            self::assertSame($expected, Suggestions::closest('{' . $typed . '}', $known), $typed . ' in ' . implode(' ', $known));
        }
    }

    public function testTheSameTokenInLowerCaseBeatsAnEquallyCloseOne(): void
    {
        self::assertSame('{fan_name}', Suggestions::closest('{Fan_Name}', ['{fanname}', '{fan_name}']));
    }

    public function testTiesGoToTheEarlierToken(): void
    {
        self::assertSame('{ab}', Suggestions::closest('{ac}', ['{ab}', '{ad}']));
    }

    /**
     * Every comparison spends suggestion work by the two names' lengths, a name nothing
     * like the typo too, and the slower count spends more on top.
     */
    public function testEachComparisonSpendsSuggestionWork(): void
    {
        // 16 letters against 5 and 8: 1 + 80 / 64, then 1 + 128 / 64; a closing tag isn't compared.
        $budget = new WorkBudget(suggest: 1000);
        self::assertNull(Suggestions::closest('{zzzzzzzzzzzzzzzz}', ['{title}', '{fan_name}', '{/if_x}'], $budget));
        self::assertSame(1000 - 2 - 3, $budget->suggest);

        // 8 against 8 is 2, and the swap needs the slower count: 8 letters by 5 cells.
        $budget = new WorkBudget(suggest: 1000);
        self::assertSame('{fan_name}', Suggestions::closest('{fan_nmae}', ['{fan_name}'], $budget));
        self::assertSame(1000 - 2 - 40, $budget->suggest);
    }
}
