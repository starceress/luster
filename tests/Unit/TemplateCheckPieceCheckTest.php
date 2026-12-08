<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Closure;
use Luster\Support\TemplateCheck\LoopProfile;
use Luster\Support\TemplateCheck\PieceCheck;
use Luster\Support\TemplateCheck\ScannedToken;
use Luster\Support\TemplateCheck\TemplateProfile;
use Luster\Support\TemplateCheck\TemplateScanner;
use PHPUnit\Framework\TestCase;

/**
 * PieceCheck's walks against every way of filling small made-up templates, taken one
 * at a time: what the walks find, some way shows, and what no way shows, they don't
 * find. And its reading of a tag against TemplateScanner's own.
 */
final class TemplateCheckPieceCheckTest extends TestCase
{
    /** What the made-up templates are made of, besides blocks: no "if_" or "each_" in any of it. */
    private const BITS = [
        '{', '}', '<', '>', '!', '-', '?', '/', '"', "'", '=', ' ', 'a', 'b', 'd', 'v', 's', 't', 'y', 'l', 'e', 'p', 'h',
        '{ti', 'tle}', 'style', '<a ', '<div', '="', 'php', '<!--', '-->', '<b', 'able', '<t', '<?', '<style>', '</style>',
    ];

    /**
     * The two ends of a made-up stretch of blocks, and what each of its blocks holds:
     * bits that put a token or tag together, or break it, or nothing.
     */
    private const ENDS  = [
        ['{', '}'], ['{ti', 'tle}'], ['<!', '-->'], ['<', 'b>'], ['-', '->'],
        ['<b', ' a="v">x'], ['<a ', '>x'], ['<b style="', '">x'], ['<b a=', '>x'], ['<b ', '>x<i>'],
    ];
    private const FILLS = ['', '', 'ti', 'tle', ' ', '-', '!', 'b', '"', "'", '=', '>', '}', '{'];

    /**
     * The most rows a loop is filled with here. Each row can take a tag's reading a step
     * on (a quote opened, then closed, then style=" opened, then filled), and six rows
     * reach every reading these templates can.
     */
    private const ROWS = 6;

    /**
     * What decides each block here, as TemplateChecker::pieced() gives it for this
     * test's profile: [decision, filled when it's on, the loops whose rows decide it].
     * {if_x} is {if_no_x}'s opposite; each row of {each_item} decides {if_z} again; a to e
     * are page conditions of their own.
     */
    private const DECIDES = [
        'x'    => ['if:no_x', false, []],
        'no_x' => ['if:no_x', true, []],
        'z'    => ['if:z', true, ['item']],
        'item' => ['each:item', true, []],
        'a'    => ['if:a', true, []],
        'b'    => ['if:b', true, []],
        'c'    => ['if:c', true, []],
        'd'    => ['if:d', true, []],
        'e'    => ['if:e', true, []],
    ];

    public function testTheWalksAgreeWithEveryWayOfFillingTheBlocks(): void
    {
        mt_srand(20261207);
        $pieces = new PieceCheck(new TemplateProfile(
            't',
            'T',
            values: ['title'],
            conditions: ['x', 'no_x'],
            loops: [new LoopProfile('item', conditions: ['z'])],
            opposites: [['x', 'no_x']],
        ));
        $seen = self::agree($pieces, static fn(): array => self::template(['x', 'no_x', 'item'], 3, 12), 3000);

        // The made-up templates have every kind, plenty of each.
        foreach ($seen as $kind => $count) {
            self::assertGreaterThan(100, $count, $kind);
        }
    }

    /**
     * The same with up to twelve blocks of five conditions in a row, between the two
     * ends of a token or tag, each condition often used more than once: a walk keeps
     * many decisions at once, and whether the ends meet often turns on one made blocks
     * before.
     */
    public function testTheWalksAgreeWithManyConditionsAtOnce(): void
    {
        mt_srand(20261208);
        $pieces = new PieceCheck(new TemplateProfile('t', 'T', values: ['title'], conditions: ['a', 'b', 'c', 'd', 'e']));
        $seen   = self::agree($pieces, static fn(): array => self::repeated(['a', 'b', 'c', 'd', 'e'], 12), 1500);

        foreach (['joined', 'broken', 'clean'] as $kind) {
            self::assertGreaterThan(100, $seen[$kind], $kind);
        }
    }

    /**
     * Made-up templates of these blocks, each checked by the walks and against every page
     * the renderer can make of it.
     *
     * @param Closure(): array{0: string, 1: list<array<int, mixed>>} $template
     * @return array<string, int> how many were put together, left to the comment checks, broken up, clean
     */
    private static function agree(PieceCheck $pieces, Closure $template, int $count): array
    {
        $call   = Closure::bind(static fn(string $method, mixed ...$args): mixed => $pieces->{$method}(...$args), null, PieceCheck::class);
        $static = Closure::bind(static fn(string $method, mixed ...$args): mixed => [PieceCheck::class, $method](...$args), null, PieceCheck::class);
        $fresh  = Closure::bind(static function () use ($pieces): void {
            $pieces->steps = PieceCheck::STEPS;
        }, null, PieceCheck::class);
        $seen   = ['joined' => 0, 'split' => 0, 'broken' => 0, 'clean' => 0];

        for ($n = 0; $n < $count; $n++) {
            [$text, $blocks] = $template();
            if ($blocks === []) {
                continue;
            }
            [$regions, $spans]               = TemplateScanner::html($text);
            [$jumps, $gone, $removed, $rules] = $static('blockJumps', $blocks);
            $hits   = [
                $call('joined', $text, $jumps, $gone, $regions, $rules),
                $call('splitTag', $spans, $removed, $jumps, $rules),
                $call('changedTag', $text, $spans, $jumps, $rules),
            ];
            $joined = $hits[0] !== null;
            $broken = $hits[1] !== null || $hits[2] !== null;

            // All three at once walk again only where going every way finds something,
            // and find the same first thing.
            $fresh();
            self::assertSame($static('earliest', $hits), $pieces->afterBlocks($text, $blocks, $regions, $spans), 'where: ' . $text);
            self::assertFalse($pieces->ranOut(), $text);

            $ways = self::pages($blocks, strlen($text));
            $wayJoined = false;
            $wayBroken = false;
            foreach ($ways as $way) {
                $wayJoined = $wayJoined || self::joinsAnyWhere($text, $way, $regions, $call);
                $wayBroken = $wayBroken || self::breaksATag($text, $way, $spans, $regions);
            }

            self::assertSame($wayJoined, $joined, 'put together: ' . $text);
            if ($wayJoined) {
                $seen['joined']++;
            } elseif (self::splitsAComment($blocks, $regions)) {
                // Then the page has its comments and scripts somewhere else, and what
                // that does to a tag is for the comment checks (comment_split) to say.
                $seen['split']++;
            } else {
                self::assertSame($wayBroken, $broken, 'broken up: ' . $text);
                $seen[$wayBroken ? 'broken' : 'clean']++;
            }
        }
        return $seen;
    }

    /**
     * The walk that keeps what's decided only runs once going every way finds something,
     * and only while its steps last: past them, what going every way found is let go,
     * and ranOut() says so.
     */
    public function testPastItsStepsWhatGoingEveryWayFoundIsLetGo(): void
    {
        $profile = new TemplateProfile('t', 'T', values: ['title'], conditions: ['x']);
        $text    = '<style>.a{{if_x}title{/if_x}{if_x}:red{/if_x}}</style>';
        $blocks  = self::blocksIn($text);
        [$regions, $spans] = TemplateScanner::html($text);
        $steps = Closure::bind(static function (PieceCheck $pieces, int $steps): void {
            $pieces->steps = $steps;
        }, null, PieceCheck::class);

        $pieces = new PieceCheck($profile);
        self::assertNull($pieces->afterBlocks($text, $blocks, $regions, $spans));
        self::assertFalse($pieces->ranOut());
        foreach ([0, 3] as $left) {
            $pieces = new PieceCheck($profile);
            $steps($pieces, $left);
            self::assertNull($pieces->afterBlocks($text, $blocks, $regions, $spans), $left . ' steps');
            self::assertTrue($pieces->ranOut(), $left . ' steps');
        }
        // What the walk finds stands when the steps run out after it, on a later tag: from
        // the first count of steps that finds it, every count does.
        $text = '{ti{if_x}{/if_x}tle}<b {if_x}title="{/if_x}{if_x}"{/if_x} a=">">x</b>';
        $kept = 0;
        $seen = false;
        for ($left = 0; $left <= 60; $left++) {
            $pieces = new PieceCheck($profile);
            $steps($pieces, $left);
            $hit = $pieces->afterBlocks($text, self::blocksIn($text), ...TemplateScanner::html($text));
            if ($hit === null) {
                self::assertFalse($seen, $left . ' steps');
                self::assertTrue($pieces->ranOut(), $left . ' steps');
                continue;
            }
            self::assertSame([0, 20], [$hit[0], $hit[1]], $left . ' steps');
            $seen = true;
            $kept += $pieces->ranOut() ? 1 : 0;
        }
        self::assertTrue($seen);
        self::assertGreaterThan(0, $kept, 'found, then out of steps on the tag');

        // An early condition's turn has nothing to decide: what it finds stands.
        $pieces = new PieceCheck($profile);
        $steps($pieces, 0);
        self::assertNotNull($pieces->afterCuts('{ti{if_a}{/if_a}tle}', [[3, 16]], '{if_a}'));
        self::assertFalse($pieces->ranOut());

        // Going every way finds nothing: nothing is there, whatever the steps.
        $pieces = new PieceCheck($profile);
        $steps($pieces, 0);
        self::assertNull($pieces->afterBlocks('<b {if_x}a{/if_x}>', self::blocksIn('<b {if_x}a{/if_x}>'), ...TemplateScanner::html('<b {if_x}a{/if_x}>')));
        self::assertFalse($pieces->ranOut());
    }

    /**
     * A block inside one of the same decision, filled the same way, is filled whenever
     * that one is, so it never goes by itself, even with a tag's start in it.
     */
    public function testABlockFilledByTheOneAroundItNeverGoesAlone(): void
    {
        $pieces = new PieceCheck(new TemplateProfile('t', 'T', conditions: ['x']));
        $text   = '{if_x}{if_x}<b {/if_x} d>{/if_x}';
        [$regions, $spans] = TemplateScanner::html($text);

        self::assertNull($pieces->afterBlocks($text, self::blocksIn($text), $regions, $spans));
    }

    /**
     * A block decided where it is (a list's own condition inside one of its rows) only
     * goes that way: one that's always gone is never walked into, or from inside, and
     * one that's always filled never goes whole.
     */
    public function testABlockDecidedWhereItIsOnlyGoesThatWay(): void
    {
        $profile = new TemplateProfile('t', 'T', values: ['title'], conditions: ['x']);
        // Whether something's found when the block goes either way, is always gone, is always filled.
        foreach ([
            'into it'          => ['{ti{if_x}tle}{/if_x}', [true, false, true]],
            'from inside it'   => ['{if_x}{ti{/if_x}tle}', [true, false, true]],
            'a tag it breaks'  => ['{if_x}<b {/if_x}a>', [true, true, false]],
        ] as $what => [$text, $found]) {
            foreach ([null, false, true] as $i => $fixed) {
                $blocks = array_map(static fn(array $block): array => [...$block, 'if:x', true, [], $fixed], self::blocksIn($text));
                $hit    = (new PieceCheck($profile))->afterBlocks($text, $blocks, ...TemplateScanner::html($text));
                self::assertSame($found[$i], $hit !== null, $what . ', ' . var_export($fixed, true));
            }
        }
    }

    /**
     * Going every way can find something in more than one place that's on no page,
     * before one that is: the walk that keeps what's decided goes back to each place.
     */
    public function testEveryPlaceGoingEveryWayFindsIsWalkedAgain(): void
    {
        $profile = new TemplateProfile('t', 'T', values: ['title'], conditions: ['x', 'y']);
        foreach ([
            'put together'         => ['<style>.a{{if_x}title{/if_x}{if_x}:red{/if_x}}</style>', '{ti{if_y}{/if_y}tle}'],
            'the start of a tag'   => ['{if_x}{if_x}<b {/if_x} d>{/if_x}', '{if_y}<i {/if_y}e>'],
            'where a tag ends'     => ['<b {if_x}title="{/if_x}{if_x}"{/if_x} a=">">x</b>', '<i {if_y}t="{/if_y} a=">">x</i>'],
        ] as $what => [$never, $shown]) {
            $text = $never . $never . $shown;
            $hit  = (new PieceCheck($profile))->afterBlocks($text, self::blocksIn($text), ...TemplateScanner::html($text));
            self::assertNull((new PieceCheck($profile))->afterBlocks($never, self::blocksIn($never), ...TemplateScanner::html($never)), $what);
            self::assertNotNull($hit, $what);
            self::assertGreaterThanOrEqual(2 * strlen($never), $hit[0], $what);
        }
    }

    /**
     * A walk forgets a decision once nothing from where it is, short of where the walk
     * stops, asks for it. Going every way, it keeps none.
     */
    public function testAWalkForgetsWhatNothingAheadAsksFor(): void
    {
        $pieces    = new PieceCheck(new TemplateProfile('t', 'T'));
        $forget    = Closure::bind(static fn(array $decisions, int $at, int $limit, array $rules): array => $pieces->forget($decisions, $at, $limit, $rules), null, PieceCheck::class);
        $rules     = ['inside' => [], 'scoped' => [], 'uses' => [[5, 50], [10], [60], [20, 70], [30], [40], [3]]];
        $decisions = [true, false, true, true, false, true, true];

        self::assertSame([0 => true, 2 => true, 3 => true, 4 => false, 5 => true], $forget($decisions, 12, 65, $rules));
        self::assertSame([3 => true, 4 => false, 5 => true], $forget($decisions, 12, 45, $rules));
        self::assertSame([0 => true, 1 => false, 3 => true, 4 => false, 6 => true], $forget($decisions, 3, 35, $rules));
        self::assertSame([], $forget($decisions, 12, 65, $rules + ['free' => true]));
    }

    /**
     * PieceCheck reads a tag the way TemplateScanner does, block tags and all: where it
     * ends, and which of it is a style="" value.
     */
    public function testTheTagReadingAgreesWithTheScanner(): void
    {
        mt_srand(7);
        $read  = Closure::bind(static fn(string $text, array $span): array => PieceCheck::read($text, $span), null, PieceCheck::class);
        $bits  = [' ', '  ', '/', '=', '"', "'", 'style', 'STYLE', 'title', 'st', 'yle', 'a', '>', '{if_x}', '{/if_x}', '{each_item}',
            '{title}', '{', '}', "\t", "\n", '<', 'x'];
        $names = ['a', 'div', 'b', 'style', '/a', '/div', 'x'];
        for ($n = 0; $n < 5000; $n++) {
            $text = '<' . $names[mt_rand(0, count($names) - 1)];
            for ($i = mt_rand(0, 14); $i > 0; $i--) {
                $text .= $bits[mt_rand(0, count($bits) - 1)];
            }
            [$regions, $spans] = TemplateScanner::html($text);
            $style = [];
            foreach ($regions as [$start, $end, , $what]) {
                if ($what === 'attribute') {
                    $style += array_fill_keys(range($start, $end - 1), true);
                }
            }
            foreach ($spans as $span) {
                [, $styles] = $read($text, $span);
                $end = $styles === [] ? strlen($text) : max(array_keys($styles)) + 1;
                self::assertSame($span[1], $end, 'where it ends: ' . $text);
                self::assertSame(
                    array_keys(array_filter(array_intersect_key($style, array_flip(range($span[0], $span[1] - 1))))),
                    array_keys(array_filter($styles)),
                    'style: ' . $text,
                );
            }
        }
    }

    /**
     * The blocks in a text whose blocks are each written whole, as PieceCheck takes them.
     *
     * @return list<array{0: int, 1: int, 2: int, 3: int, 4: string, 5: bool}>
     */
    private static function blocksIn(string $text): array
    {
        preg_match_all('/\{(\/?)(if|each)_(\w+)\}/', $text, $tags, PREG_OFFSET_CAPTURE | PREG_SET_ORDER);
        $open   = [];
        $blocks = [];
        foreach ($tags as [[$tag, $at], [$slash]]) {
            if ($slash === '') {
                $open[] = [$at, $at + strlen($tag), $tag];
                continue;
            }
            [$start, $inside, $opening] = array_pop($open);
            $blocks[] = [$start, $inside, $at, $at + strlen($tag), $opening, str_starts_with($opening, '{each_')];
        }
        return $blocks;
    }

    /**
     * A made-up template: up to $length bits of text with up to $most blocks of these
     * names, nested or apart, each pair of tags written whole, {if_z} only in
     * {each_item}, and no block inside one of the same name.
     *
     * @param list<string> $names
     *
     * @return array{0: string, 1: list<array{0: int, 1: int, 2: int, 3: int, 4: string, 5: bool, 6: string, 7: bool, 8: list<string>}>}
     */
    private static function template(array $names, int $most, int $length): array
    {
        $text   = '';
        $blocks = [];
        $open   = [];
        $count  = mt_rand(2, $length);
        for ($i = 0; $i < $count || $open !== []; $i++) {
            $roll = mt_rand(0, 99);
            $can  = [...$names, ...(in_array('item', array_column($open, 2), true) ? ['z'] : [])];
            $can  = array_values(array_diff($can, array_column($open, 2)));
            if ($i < $count && $roll < 18 && $can !== [] && count($blocks) + count($open) < $most) {
                $name  = $can[mt_rand(0, count($can) - 1)];
                $tag   = $name === 'item' ? '{each_item}' : '{if_' . $name . '}';
                $open[] = [strlen($text), strlen($text) + strlen($tag), $name, $tag];
                $text  .= $tag;
            } elseif ($open !== [] && ($roll < 36 || $i >= $count)) {
                [$start, $inside, $name, $tag] = array_pop($open);
                $close    = $name === 'item' ? '{/each_item}' : '{/if_' . $name . '}';
                $blocks[] = [$start, $inside, strlen($text), strlen($text) + strlen($close), $tag, $name === 'item', ...self::DECIDES[$name]];
                $text    .= $close;
            } else {
                $text .= self::BITS[mt_rand(0, count(self::BITS) - 1)];
            }
        }
        return [$text, $blocks];
    }

    /**
     * A made-up template: the two ends of a token or tag with two to $most blocks of
     * these names one after another between them, each holding a fill, and sometimes
     * a fill between two.
     *
     * @param list<string> $names
     * @return array{0: string, 1: list<array{0: int, 1: int, 2: int, 3: int, 4: string, 5: bool, 6: string, 7: bool, 8: list<string>}>}
     */
    private static function repeated(array $names, int $most): array
    {
        $fill   = static fn(): string => self::FILLS[mt_rand(0, count(self::FILLS) - 1)];
        [$open, $close] = self::ENDS[mt_rand(0, count(self::ENDS) - 1)];
        $text   = $open;
        $blocks = [];
        $order  = [];
        if (mt_rand(0, 2) === 0) {
            for ($i = mt_rand(2, $most); $i > 0; $i--) {
                $order[] = $names[mt_rand(0, count($names) - 1)];
            }
        } else {
            // One condition on both sides of the same round of others twice, so what's
            // decided before the rounds is asked again after them, with each of the
            // others decided and asked again in between.
            $first  = $names[mt_rand(0, count($names) - 1)];
            $others = array_values(array_diff($names, [$first]));
            shuffle($others);
            $size   = min(count($others), intdiv($most - 2, 2));
            $round  = array_slice($others, 0, mt_rand(0, 1) === 0 ? $size : mt_rand(1, $size));
            $order  = [$first, ...$round, ...$round, $first];
        }
        foreach ($order as $name) {
            $tag      = '{if_' . $name . '}';
            $start    = strlen($text);
            $text    .= $tag . $fill();
            $end      = '{/if_' . $name . '}';
            $blocks[] = [$start, $start + strlen($tag), strlen($text), strlen($text) + strlen($end), $tag, false, ...self::DECIDES[$name]];
            $text    .= $end . (mt_rand(0, 3) === 0 ? $fill() : '');
        }
        return [$text . $close, $blocks];
    }

    /**
     * Every page the renderer can make of this template, as the positions in the
     * template of what's left, in order: each page decision on or off, the same
     * everywhere.
     *
     * @param list<array{0: int, 1: int, 2: int, 3: int, 4: string, 5: bool, 6: string, 7: bool, 8: list<string>}> $blocks
     * @return list<list<int>>
     */
    private static function pages(array $blocks, int $length): array
    {
        $pages   = [];
        $parents = self::parents($blocks);
        foreach (self::settings($blocks, null) as $set) {
            foreach (self::ways($blocks, $parents, 0, $length, null, $set) as $way) {
                $pages[serialize($way)] = $way;
            }
        }
        return array_values($pages);
    }

    /**
     * Every way the decisions made once for the page ($loop null), or once for each
     * row of a loop, can be set.
     *
     * @param list<array{0: int, 1: int, 2: int, 3: int, 4: string, 5: bool, 6: string, 7: bool, 8: list<string>}> $blocks
     * @return list<array<string, bool>>
     */
    private static function settings(array $blocks, ?string $loop): array
    {
        $sets = [[]];
        foreach ($blocks as $block) {
            if ($loop === null ? $block[8] !== [] : !in_array($loop, $block[8], true)) {
                continue;
            }
            if (isset($sets[0][$block[6]])) {
                continue;
            }
            $more = [];
            foreach ($sets as $set) {
                $more[] = $set + [$block[6] => true];
                $more[] = $set + [$block[6] => false];
            }
            $sets = $more;
        }
        return $sets;
    }

    /**
     * Every way [from, to) can come out on the page with these decisions set: a
     * condition's block filled when its decision says so, a loop with up to ROWS rows
     * when it has any, each row deciding its own conditions.
     *
     * @param list<array{0: int, 1: int, 2: int, 3: int, 4: string, 5: bool, 6: string, 7: bool, 8: list<string>}> $blocks
     * @param array<int, ?int>    $parents
     * @param array<string, bool> $set
     * @return list<list<int>>
     */
    private static function ways(array $blocks, array $parents, int $from, int $to, ?int $parent, array $set): array
    {
        $children = [];
        foreach ($blocks as $i => $block) {
            if ($parents[$i] === $parent) {
                $children[$block[0]] = $i;
            }
        }
        ksort($children);
        $ways = [[]];
        $pos  = $from;
        foreach ($children as $i) {
            [$open, $inside, $close, $end, , $loop, $key, $on] = $blocks[$i];
            $ways    = self::then($ways, [$open > $pos ? range($pos, $open - 1) : []]);
            $options = [[]];
            if ($loop && $set[$key]) {
                $row = [];
                foreach (self::settings($blocks, substr($key, strlen('each:'))) as $rowSet) {
                    array_push($row, ...self::ways($blocks, $parents, $inside, $close, $i, $rowSet + $set));
                }
                $options = [];
                $rows    = [[]];
                for ($r = 1; $r <= self::ROWS; $r++) {
                    $rows = self::then($rows, $row);
                    array_push($options, ...$rows);
                }
            } elseif (!$loop && $set[$key] === $on) {
                $options = self::ways($blocks, $parents, $inside, $close, $i, $set);
            }
            $ways = self::then($ways, $options);
            $pos  = $end;
        }
        return self::then($ways, [$to > $pos ? range($pos, $to - 1) : []]);
    }

    /**
     * The innermost block each block is in, null for none.
     *
     * @param list<array{0: int, 1: int, 2: int, 3: int, 4: string, 5: bool, 6: string, 7: bool, 8: list<string>}> $blocks
     * @return array<int, ?int>
     */
    private static function parents(array $blocks): array
    {
        $parents = [];
        foreach ($blocks as $i => $block) {
            $inside = null;
            foreach ($blocks as $j => $other) {
                if ($j !== $i && $other[1] <= $block[0] && $block[3] <= $other[2] && ($inside === null || $blocks[$inside][1] <= $other[0])) {
                    $inside = $j;
                }
            }
            $parents[$i] = $inside;
        }
        return $parents;
    }

    /**
     * @param list<list<int>> $ways
     * @param list<list<int>> $options
     * @return list<list<int>>
     */
    private static function then(array $ways, array $options): array
    {
        if (count($options) === 1) {
            return array_map(static fn(array $way): array => [...$way, ...$options[0]], $ways);
        }
        if (count($ways) === 1) {
            return array_map(static fn(array $option): array => [...$ways[0], ...$option], $options);
        }
        $out = [];
        foreach ($ways as $way) {
            foreach ($options as $option) {
                $out[serialize([...$way, ...$option])] = [...$way, ...$option];
            }
        }
        return array_values($out);
    }

    /**
     * Whether, on this page, a match starts somewhere and is found across a gap: the
     * same steps PieceCheck takes, one page at a time.
     *
     * @param list<int>                                         $way
     * @param list<array{0: int, 1: int, 2: string, 3: string}> $regions
     */
    private static function joinsAnyWhere(string $text, array $way, array $regions, Closure $call): bool
    {
        $length = strlen($text);
        $count  = count($way);
        foreach ($way as $i => $at) {
            $c = $text[$at];
            if (!str_contains('{<-', $c)) {
                continue;
            }
            $region = self::regionAt($regions, $at);
            $state  = $call('first', $c, $region === null || $region[2] === ScannedToken::IN_TEXT);
            $crossed = false;
            for ($j = $i + 1; $state !== null; $j++) {
                $gap = $j === $count ? $way[$count - 1] + 1 !== $length : $way[$j] !== $way[$j - 1] + 1;
                if ($gap) {
                    $crossed = true;
                    $state   = $state[0] === 'n' ? substr_replace($state, '1', 3, 1) : $state;
                }
                if ($j === $count) {
                    if ($crossed && $call('endsHere', $state)) {
                        return true;
                    }
                    break;
                }
                [$state, $done] = $call('next', $state, $text[$way[$j]], $crossed);
                if ($done !== 0) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Whether, on this page, an HTML tag of the template as written (read with its block
     * tags left out) reads differently, as TemplateScanner reads the page. Each run of
     * its characters on the page has to start where the tag does and be whole copies of
     * it: each holding nothing else, ending the same way, with the same style="" value.
     * A run inside a script, or inside a comment that starts before it, is that
     * region's business, not this.
     *
     * @param list<int>                                         $way
     * @param list<array{0: int, 1: int}>                       $spans
     * @param list<array{0: int, 1: int, 2: string, 3: string}> $regions
     */
    private static function breaksATag(string $text, array $way, array $spans, array $regions): bool
    {
        $page = '';
        foreach ($way as $at) {
            $page .= $text[$at];
        }
        [$pageRegions, $pageSpans] = TemplateScanner::html($page);
        $styled     = self::styled($regions);
        $pageStyled = self::styled($pageRegions);
        $count = count($way);
        foreach ($spans as [$start, $end]) {
            $closed = self::closed($text, $start, $end);
            for ($i = 0; $i < $count; $i++) {
                if ($way[$i] < $start || $way[$i] >= $end) {
                    continue;
                }
                // A run of its characters on the page starts where the tag does
                $from = $i;
                while ($i + 1 < $count && $way[$i + 1] >= $start && $way[$i + 1] < $end) {
                    $i++;
                }
                if ($way[$from] !== $start) {
                    return true;
                }
                // and is copies of it, each whole, unless it's in a script, or in a
                // comment that starts before it.
                $skip = false;
                for ($k = $from; $k <= $i; $k++) {
                    if ($way[$k] === $start) {
                        $region = self::regionAt($pageRegions, $k);
                        $skip   = $region !== null && ($region[3] !== 'comment' || $region[0] < $k);
                    }
                    if ($skip) {
                        continue;
                    }
                    $span = self::spanAt($pageSpans, $k);
                    if ($span === null || $way[$span[0]] !== $start) {
                        return true;
                    }
                    if ($span[0] !== $k) {
                        continue;
                    }
                    // A copy holds nothing else, the same style="" value, and ends the same way.
                    for ($c = $span[0]; $c < $span[1]; $c++) {
                        if ($way[$c] < $start || $way[$c] >= $end || isset($styled[$way[$c]]) !== isset($pageStyled[$c])) {
                            return true;
                        }
                    }
                    if ($closed !== self::closed($page, $span[0], $span[1]) || ($closed && $way[$span[1] - 1] !== $end - 1)) {
                        return true;
                    }
                }
            }
        }
        return false;
    }

    /** Whether the tag at [start, end) ends at a '>', not at the end of the text: one more character doesn't move its end. */
    private static function closed(string $text, int $start, int $end): bool
    {
        foreach (TemplateScanner::html($text . 'Z')[1] as $span) {
            if ($span[0] === $start) {
                return $span[1] === $end;
            }
        }
        return false;
    }

    /**
     * @param list<array{0: int, 1: int, 2: string, 3: string}> $regions
     * @return array<int, true> the places in a style="" value
     */
    private static function styled(array $regions): array
    {
        $styled = [];
        foreach ($regions as [$start, $end, , $what]) {
            if ($what === 'attribute') {
                $styled += array_fill_keys(range($start, $end - 1), true);
            }
        }
        return $styled;
    }

    /**
     * Whether a block starts in one place and ends in another (outside and in a comment,
     * or in a comment and in a script), as TemplateChecker::checkSplitComments() finds.
     *
     * @param list<array{0: int, 1: int, 2: int, 3: int, 4: string, 5: bool}> $blocks
     * @param list<array{0: int, 1: int, 2: string, 3: string}>              $regions
     */
    private static function splitsAComment(array $blocks, array $regions): bool
    {
        foreach ($blocks as [$o1, , $c1]) {
            $start = self::regionAt($regions, $o1);
            $end   = self::regionAt($regions, $c1);
            $start = $start !== null && $start[3] !== 'attribute' ? $start : null;
            $end   = $end !== null && $end[3] !== 'attribute' ? $end : null;
            if ($start !== $end && ($start === null || $end === null || $start[3] !== $end[3])) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param list<array{0: int, 1: int}> $spans
     * @return array{0: int, 1: int}|null
     */
    private static function spanAt(array $spans, int $at): ?array
    {
        foreach ($spans as $span) {
            if ($at >= $span[0] && $at < $span[1]) {
                return $span;
            }
        }
        return null;
    }

    /**
     * @param list<array{0: int, 1: int, 2: string, 3: string}> $regions
     * @return array{0: int, 1: int, 2: string, 3: string}|null
     */
    private static function regionAt(array $regions, int $at): ?array
    {
        foreach ($regions as $region) {
            if ($at >= $region[0] && $at < $region[1]) {
                return $region;
            }
        }
        return null;
    }
}
