<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Finds what filling a template's blocks puts together from the pieces around them,
 or breaks up.
*/

declare(strict_types=1);

namespace Luster\Support\TemplateCheck;

use OverflowException;

/**
 * Whether filling blocks can leave the page something the template as written doesn't
 * have, so nothing the checker reads from it can be trusted.
 *
 * Put together: a token ({ti{if_x}{/if_x}tle}; in a comment, a script or a style, only
 * one Luster fills, since braces mean other things there); the start of an HTML tag,
 * comment or PHP (<{if_x}{/if_x}div>, <!-{if_x}{/if_x}->, <?{if_x}{/if_x}php); a
 * comment's end (-{if_x}{/if_x}->); the name of a tag the checker counts, made or
 * grown (<ta{if_x}{/if_x}ble>, <div{if_x}x{/if_x}>). Broken up: an HTML tag a block
 * starts or ends inside ({if_x}<a {/if_x}href>), or one a block inside changes: where
 * it ends, or which of it is a style="" value (<div title={if_x}"{/if_x}>). Block tags
 * inside a tag are read as if they weren't there (TemplateScanner), so
 * <li{if_x} class="on"{/if_x}> is fine.
 *
 * The text is walked every way the page can get it: at a block's opening tag, on into
 * it (only its tags go) or on past its closing tag (it goes whole); at a loop's closing
 * tag, also back into it (the next row). No way is walked twice from the same place in
 * the same state. First each block is decided on its own, which goes more ways than any
 * page has: when that finds nothing, nothing is there. When it finds something, the
 * text is walked again keeping what's decided on the way, so it only goes the ways the
 * renderer can: a condition is on or off for every block of it (and its opposite the
 * other way), a loop has rows or none wherever it's used (any number of them), a row
 * means the conditions that say its list has something are on (LoopProfile::$listed;
 * not the other way round), and only a loop's own conditions (and loops inside it) can
 * differ from row to row (each use of a loop has rows of its own). That walk forgets a decision once nothing ahead asks for
 * it, and stops after STEPS, so it stays quick however many blocks there are: then what
 * it found by then stands, and what the first walk found that it hadn't checked yet may
 * be on no page, so nothing is said of it (ranOut()).
 */
final class PieceCheck
{
    /** Ends a tag's name, as TemplateScanner reads it. */
    private const NAME_END = " \t\n\x0B\f\r/>{";

    /** Space inside a tag, as TemplateScanner reads it. */
    private const SPACE = " \t\n\f";

    /** The longest stretch, as written, from where a match starts to its first gap. */
    private const REACH = 68;

    /**
     * Every way, each block decided on its own: more ways than any page has. And an
     * early condition's turn, which has one way and nothing to decide.
     */
    private const FREE = ['inside' => [], 'scoped' => [], 'uses' => [], 'free' => true];

    /**
     * How many steps the walks that keep decisions may take, over one check. Past that,
     * what going every way found that they hadn't checked yet is let go (ranOut()).
     */
    private const STEPS = 50000;

    /**
     * The tokens Luster fills, as a tree of their characters: node => [character => node].
     *
     * @var list<array<string, int>>
     */
    private array $trie = [[]];

    /** @var array<int, true> nodes where a token ends */
    private array $ends = [];

    /** @var array<string, true> the tag names that mean something to the checker */
    private array $names = [];

    /**
     * What afterCuts() found, by text and cuts: every way the early conditions come out
     * takes the same first turns as others.
     *
     * @var array<string, array{0: int, 1: int, 2: string}|null>
     */
    private array $cutsFound = [];

    /**
     * The last few texts' comments, code and tags, by text.
     *
     * @var array<string, array{0: list<array{0: int, 1: int, 2: string, 3: string}>, 1: list<array{0: int, 1: int}>}>
     */
    private array $read = [];

    /**
     * For the walks going on (one set of blocks), where each decision is last asked for
     * before a limit, by limit (lastAsked()).
     *
     * @var array<int, array<int, int>>
     */
    private array $lastAsked = [];

    /** Steps left for walks that keep decisions (STEPS). */
    private int $steps = self::STEPS;

    /** Steps left in the walk going on, when it keeps decisions; null when it doesn't. */
    private ?int $left = null;

    /** Whether going every way found something the steps ran out before checking. */
    private bool $ranOut = false;

    public function __construct(TemplateProfile $profile)
    {
        foreach ($profile->knownTokens() as $token) {
            $node = 0;
            foreach (str_split($token) as $c) {
                if (!isset($this->trie[$node][$c])) {
                    $this->trie[]          = [];
                    $this->trie[$node][$c] = count($this->trie) - 1;
                }
                $node = $this->trie[$node][$c];
            }
            $this->ends[$node] = true;
        }
        foreach (TemplateScanner::knownNames() as $name) {
            $this->names[$name] = true;
        }
    }

    /**
     * Whether, past STEPS, something filling the blocks may put together or break up was
     * let go unchecked: what found nothing then may have missed it.
     */
    public function ranOut(): bool
    {
        return $this->ranOut;
    }

    /**
     * What one early condition's turn does to this text by taking these ranges out, or
     * null when it leaves everything as it was.
     *
     * @param list<array{0: int, 1: int}> $cuts [start, end), in any order
     * @return array{0: int, 1: int, 2: string}|null [start, end, message] in $text
     */
    public function afterCuts(string $text, array $cuts, string $tag): ?array
    {
        usort($cuts, static fn(array $a, array $b): int => $a[0] <=> $b[0]);
        $merged = [];
        foreach ($cuts as [$start, $end]) {
            $last = count($merged) - 1;
            if ($last >= 0 && $start <= $merged[$last][1]) {
                $merged[$last][1] = max($merged[$last][1], $end);
            } elseif ($end > $start) {
                $merged[] = [$start, $end];
            }
        }
        $key = $tag . ' ' . implode(',', array_merge(...$merged)) . "\n" . $text;
        if (array_key_exists($key, $this->cutsFound)) {
            return $this->cutsFound[$key];
        }
        $how   = 'Taking ' . $tag . ' out';
        $jumps = [];
        foreach ($merged as [$start, $end]) {
            $jumps[$start] = [[$end, $how]];
        }
        $removed = array_map(static fn(array $cut): array => [$cut[0], $cut[1], $how], $merged);
        if (!isset($this->read[$text])) {
            if (count($this->read) >= 16) {
                $this->read = [];
            }
            $this->read[$text] = TemplateScanner::html($text);
        }
        [$regions, $spans] = $this->read[$text];
        if (count($this->cutsFound) >= 64) {
            $this->cutsFound = [];
        }
        return $this->cutsFound[$key] = $this->found($text, $jumps, $merged, $removed, $regions, $spans, self::FREE);
    }

    /**
     * What filling these blocks, every way the renderer can, does to this text, or null
     * when every way leaves everything as it was.
     *
     * @param list<array{0: int, 1: int, 2: int, 3: int, 4: string, 5: bool, 6?: string, 7?: bool, 8?: list<string>, 9?: bool|null, 10?: list<array{0: string, 1: bool, 2: list<string>}>}> $blocks
     *        each as [where its opening tag starts, ends, where its closing tag starts, ends, its opening tag, whether
     *        it's a loop, what decides it ('if:' and a condition, 'each:' and a loop; its own name when not given),
     *        whether it's filled when that's on (an opposite's block isn't; true when not given), the loops whose rows
     *        each decide it again (none when not given), whether it's always filled (true) or always gone (false)
     *        where it is, such as a list's own condition inside one of its rows (either way when null or not given),
     *        and for a loop, what each of its rows decides too: [what decides it, which way, the loops whose rows each
     *        decide it again], such as its list's own condition being on (none when not given)]
     * @param list<array{0: int, 1: int, 2: string, 3: string}> $regions the text's comments, code and text boxes
     *                                                                    (TemplateScan::$regions)
     * @param list<array{0: int, 1: int}>                       $spans   its HTML tags (TemplateScan::$markup)
     * @return array{0: int, 1: int, 2: string}|null [start, end, message] in $text
     */
    public function afterBlocks(string $text, array $blocks, array $regions, array $spans): ?array
    {
        [$jumps, $tags, $removed, $rules] = self::blockJumps($blocks);
        return $this->found($text, $jumps, $tags, $removed, $regions, $spans, $rules);
    }

    /**
     * The ways these blocks can be filled, for found(): the jumps, the tags (in order),
     * each block as what goes when it isn't filled, and the rules a walk keeps to
     * (decided()).
     *
     * A jump is [where it goes, what took it there, the decision it makes (or null),
     * that decision, the loop whose row it starts (or null), whether it's the way the
     * template reads as written, the decisions that row makes too ([decision, which way])].
     *
     * @param list<array{0: int, 1: int, 2: int, 3: int, 4: string, 5: bool, 6?: string, 7?: bool, 8?: list<string>, 9?: bool|null, 10?: list<array{0: string, 1: bool, 2: list<string>}>}> $blocks
     * @return array{0: array<int, list<array{0: int, 1: string, 2?: ?int, 3?: ?bool, 4?: ?int, 5?: bool, 6?: list<array{0: int, 1: bool}>}>>, 1: list<array{0: int, 1: int}>, 2: list<array{0: int, 1: int, 2: string, 3?: int, 4?: bool}>, 3: array{inside: list<array{0: int, 1: int, 2: int, 3: bool}>, scoped: array<int, array<int, true>>, uses: array<int, list<int>>, free?: true}}
     */
    private static function blockJumps(array $blocks): array
    {
        $info = [];
        foreach ($blocks as $i => $block) {
            [$open, $inside, $close, $end, $tag, $loop] = $block;
            $name     = $loop ? substr($tag, strlen('{each_'), -1) : substr($tag, strlen('{if_'), -1);
            $info[$i] = [
                $open, $inside, $close, $end, $tag, $loop, $name,
                $block[6] ?? (($loop ? 'each:' : 'if:') . $name),
                $block[7] ?? true,
                $block[8] ?? [],
                $block[9] ?? null,
                $block[10] ?? [],
            ];
        }

        // In order of where they start, each block's decision: its key, once for each loop
        // whose rows decide it again (the innermost such loop around it).
        $order = array_keys($info);
        usort($order, static fn(int $a, int $b): int => $info[$a][0] <=> $info[$b][0]);
        $active   = [];
        $ids      = [];
        $id       = [];
        $uses     = [];
        $scoped   = [];
        $aroundOf = [];
        $asked    = [];
        foreach ($order as $i) {
            [$open, , , $end, , , , $key, , $by] = $info[$i];
            $around = [];
            foreach ($active as $k => $j) {
                if ($info[$j][2] < $open) {
                    unset($active[$k]);
                } elseif ($info[$j][1] <= $open && $end <= $info[$j][2]) {
                    $around[] = $j;
                }
            }
            $scope = self::scope($info, $around, $by);
            $loops = [];
            foreach ($around as $j) {
                if ($info[$j][5]) {
                    $loops[] = $info[$j][2];
                }
            }
            $id[$i] = $ids[$key . '@' . $scope] ??= count($ids);
            $uses[$id[$i]] ??= [];
            // Asked for at its opening tag, and at each loop around it that can take a walk back there.
            $asked[$i] = [$open, ...$loops];
            array_push($uses[$id[$i]], ...$asked[$i]);
            if ($scope >= 0) {
                $scoped[$scope][$id[$i]] = true;
            }
            $aroundOf[$i] = $around;
            $active[]     = $i;
        }

        // What a loop's row decides too, where a block asks for it: asked for where the loop's
        // own decision is. A next row needs nothing more: the walk is in a row already.
        $also = [];
        foreach ($info as $i => $block) {
            foreach ($block[11] as [$key, $on, $by]) {
                $each = $ids[$key . '@' . self::scope($info, $aroundOf[$i], $by)] ?? null;
                if ($each !== null) {
                    $also[$i][] = [$each, $on];
                    array_push($uses[$each], ...$asked[$i]);
                }
            }
        }

        $jumps   = [];
        $tags    = [];
        $removed = [];
        $inside  = [];
        foreach ($info as $i => [$open, $into, $close, $end, $tag, $loop, , , $on, , $fixed]) {
            $how           = 'Taking ' . $tag . ' out';
            $ways          = [[$into, $how, $id[$i], $on, $loop ? $i : null, true, $also[$i] ?? []], [$end, $how, $id[$i], !$on, null, false]];
            $jumps[$open]  = $fixed === null ? $ways : [$ways[$fixed ? 0 : 1]];
            $jumps[$close] = [[$end, $how, null, null, null, true]];
            if ($loop) {
                $jumps[$close][] = [$into, 'Repeating ' . $tag . ' for each row', null, null, $i, false];
            }
            $tags[]   = [$open, $into];
            $tags[]   = [$close, $end];
            $inside[] = [$into, $close, $id[$i], $on];
            foreach ($also[$i] ?? [] as [$each, $value]) {
                $inside[] = [$into, $close, $each, $value];
            }
            // A block that's always gone is never on the page; one that's always filled never goes whole.
            if ($fixed === false) {
                $tags[] = [$open, $end];
            }
            if ($fixed !== true) {
                $removed[] = [$open, $end, $how, $id[$i], $on];
            }
        }
        usort($tags, static fn(array $a, array $b): int => $a[0] <=> $b[0]);
        usort($inside, static fn(array $a, array $b): int => $a[0] <=> $b[0]);
        foreach ($uses as $each => $places) {
            $places = array_unique($places);
            sort($places);
            $uses[$each] = $places;
        }
        return [$jumps, $tags, $removed, ['inside' => $inside, 'scoped' => $scoped, 'uses' => $uses]];
    }

    /**
     * The innermost of these blocks around one that's a loop whose rows each decide it again
     * (one of $by), or -1: where the decision is the same for every block.
     *
     * @param array<int, array{0: int, 1: int, 2: int, 3: int, 4: string, 5: bool, 6: string, 7: string, 8: bool, 9: list<string>, 10: bool|null, 11: list<array{0: string, 1: bool, 2: list<string>}>}> $info
     * @param list<int>    $around
     * @param list<string> $by
     */
    private static function scope(array $info, array $around, array $by): int
    {
        $scope = -1;
        foreach ($around as $j) {
            if ($info[$j][5] && in_array($info[$j][6], $by, true) && ($scope < 0 || $info[$j][1] > $info[$scope][1])) {
                $scope = $j;
            }
        }
        return $scope;
    }

    /**
     * The decisions a walk has made, once it goes this way past a gap: null when the way
     * goes against one of them. A loop's next row decides its own conditions again, and
     * what a row decides too is decided with it; a decision nothing ahead of it and
     * before $limit asks for is forgotten (forget()).
     *
     * @param array{0: int, 1: string, 2?: ?int, 3?: ?bool, 4?: ?int, 5?: bool, 6?: list<array{0: int, 1: bool}>} $way
     * @param array<int, bool>                                                $decisions
     * @param array{inside: list<array{0: int, 1: int, 2: int, 3: bool}>, scoped: array<int, array<int, true>>, uses: array<int, list<int>>, free?: true} $rules
     * @return array<int, bool>|null
     */
    private function decided(array $way, array $decisions, array $rules, int $limit = PHP_INT_MAX): ?array
    {
        if (isset($rules['free'])) {
            return $decisions;
        }
        $id = $way[2] ?? null;
        if ($id !== null) {
            if (isset($decisions[$id]) && $decisions[$id] !== $way[3]) {
                return null;
            }
            $decisions[$id] = (bool) $way[3];
        }
        $row = $way[4] ?? null;
        if ($row !== null && isset($rules['scoped'][$row])) {
            $decisions = array_diff_key($decisions, $rules['scoped'][$row]);
        }
        foreach ($way[6] ?? [] as [$each, $value]) {
            if (isset($decisions[$each]) && $decisions[$each] !== $value) {
                return null;
            }
            $decisions[$each] = $value;
        }
        return $this->forget($decisions, $way[0], $limit, $rules);
    }

    /**
     * These decisions, without the ones nothing from $at on and before $limit asks for.
     * None, going every way (FREE).
     *
     * @param array<int, bool> $decisions
     * @param array{inside: list<array{0: int, 1: int, 2: int, 3: bool}>, scoped: array<int, array<int, true>>, uses: array<int, list<int>>, free?: true} $rules
     * @return array<int, bool>
     */
    private function forget(array $decisions, int $at, int $limit, array $rules): array
    {
        if (isset($rules['free'])) {
            return [];
        }
        $last = $this->lastAsked[$limit] ??= self::lastAsked($rules['uses'], $limit);
        foreach ($decisions as $id => $on) {
            if ($last[$id] < $at) {
                unset($decisions[$id]);
            }
        }
        return $decisions;
    }

    /**
     * Where each decision is last asked for before $limit (-1 when it isn't).
     *
     * @param array<int, list<int>> $uses in order
     * @return array<int, int>
     */
    private static function lastAsked(array $uses, int $limit): array
    {
        $last = [];
        foreach ($uses as $id => $places) {
            $found = -1;
            $low   = 0;
            $high  = count($places) - 1;
            while ($low <= $high) {
                $mid = intdiv($low + $high, 2);
                if ($places[$mid] < $limit) {
                    $found = $places[$mid];
                    $low   = $mid + 1;
                } else {
                    $high = $mid - 1;
                }
            }
            $last[$id] = $found;
        }
        return $last;
    }

    /**
     * One more step of a walk that keeps decisions: past the steps left, the walk stops.
     *
     * @throws OverflowException
     */
    private function spend(): void
    {
        if ($this->left !== null && --$this->left < 0) {
            throw new OverflowException('Out of steps.');
        }
    }

    /**
     * What a walk from $at starts out knowing: every block it's inside is filled. Null
     * when no page has it (inside a block and its opposite). Called with $at never
     * going back, so the blocks around it are found in one sweep.
     *
     * @param list<array{0: int, 1: int, 2: int, 3: bool}> $inside [where its inside starts, where its closing tag
     *                                                             starts, its decision, which way], by where it starts
     * @param list<array{0: int, 1: int, 2: int, 3: bool}> $active
     * @return array<int, bool>|null
     */
    private static function around(array $inside, int $at, int &$next, array &$active): ?array
    {
        while ($next < count($inside) && $inside[$next][0] <= $at) {
            $active[] = $inside[$next];
            $next++;
        }
        $decisions = [];
        foreach ($active as $k => [, $close, $id, $on]) {
            if ($close < $at) {
                unset($active[$k]);
                continue;
            }
            if (isset($decisions[$id]) && $decisions[$id] !== $on) {
                return null;
            }
            $decisions[$id] = $on;
        }
        return $decisions;
    }

    /**
     * A walk's decisions as part of a key.
     *
     * @param array<int, bool> $decisions
     */
    private static function code(array $decisions): string
    {
        if ($decisions === []) {
            return '';
        }
        ksort($decisions);
        return json_encode($decisions, JSON_THROW_ON_ERROR);
    }

    /**
     * The first thing found, by where it starts.
     *
     * @param array<int, list<array{0: int, 1: string, 2?: ?int, 3?: ?bool, 4?: ?int, 5?: bool, 6?: list<array{0: int, 1: bool}>}>> $jumps where the walk
     *        can't go on as written: where it goes instead, and what took it there (blockJumps())
     * @param list<array{0: int, 1: int}>                       $gone    what's never on the page, in order
     * @param list<array{0: int, 1: int, 2: string, 3?: int, 4?: bool}> $removed [from, to, how, the decision that
     *        takes it out (none for a cut, which always goes), which way that is when it's filled]: what may go whole
     * @param list<array{0: int, 1: int, 2: string, 3: string}> $regions
     * @param list<array{0: int, 1: int}>                       $spans
     * @param array{inside: list<array{0: int, 1: int, 2: int, 3: bool}>, scoped: array<int, array<int, true>>, uses: array<int, list<int>>, free?: true} $rules
     * @return array{0: int, 1: int, 2: string}|null
     */
    private function found(string $text, array $jumps, array $gone, array $removed, array $regions, array $spans, array $rules): ?array
    {
        if ($jumps === []) {
            return null;
        }
        if ($rules['uses'] === []) {
            // Nothing to decide: every way is a way the page can have.
            return self::earliest([
                $this->joined($text, $jumps, $gone, $regions, $rules),
                $this->splitTag($spans, $removed, $jumps, $rules),
                $this->changedTag($text, $spans, $jumps, $rules),
            ]);
        }
        // Every way first: when that finds nothing, no page has anything. A page can only
        // have something where going every way finds it, so that marks the places.
        $joined  = [];
        $split   = [];
        $changed = [];
        $every   = [
            $this->joined($text, $jumps, $gone, $regions, self::FREE, $joined),
            $this->splitTag($spans, $removed, $jumps, self::FREE, $split),
            $this->changedTag($text, $spans, $jumps, self::FREE, $changed),
        ];
        if (self::earliest($every) === null) {
            return null;
        }
        // Then only the ways the renderer can fill the blocks, there, while the steps last.
        // What a walk finds is on a page, so it stands even if the steps run out after it.
        // Past them, what going every way found that's not checked yet may be on no page:
        // it's let go.
        if ($this->steps <= 0) {
            $this->ranOut = true;
            return null;
        }
        $this->left = $this->steps;
        $hits       = [];
        try {
            if ($joined !== []) {
                $hits[] = $this->joined($text, $jumps, $gone, $regions, $rules, only: $joined);
            }
            if ($split !== []) {
                $hits[] = $this->splitTag($spans, $removed, $jumps, $rules, only: $split);
            }
            if ($changed !== []) {
                $hits[] = $this->changedTag($text, $spans, $jumps, $rules, only: $changed);
            }
        } catch (OverflowException) {
            $this->ranOut = true;
        } finally {
            $this->steps = max(0, $this->left);
            $this->left  = null;
        }
        return self::earliest($hits);
    }

    /**
     * The first of these, by where it starts.
     *
     * @param list<array{0: int, 1: int, 2: string}|null> $hits
     * @return array{0: int, 1: int, 2: string}|null
     */
    private static function earliest(array $hits): ?array
    {
        $hits = array_filter($hits);
        if ($hits === []) {
            return null;
        }
        usort($hits, static fn(array $a, array $b): int => $a[0] <=> $b[0]);
        return $hits[0];
    }

    // ---------------------------------------------------------------------
    // Put together
    // ---------------------------------------------------------------------

    /**
     * The first match some way of walking puts together across a gap: from each place
     * one can start that has a gap close enough after it, every way on, each state once.
     *
     * @param array<int, list<array{0: int, 1: string, 2?: ?int, 3?: ?bool, 4?: ?int, 5?: bool, 6?: list<array{0: int, 1: bool}>}>> $jumps
     * @param list<array{0: int, 1: int}>                       $gone
     * @param list<array{0: int, 1: int, 2: string, 3: string}> $regions
     * @param array{inside: list<array{0: int, 1: int, 2: int, 3: bool}>, scoped: array<int, array<int, true>>, uses: array<int, list<int>>, free?: true} $rules
     * @param array<int, true>|null $marked when given, every place a match starts that's found, not only the first
     * @param array<int, true>|null $only   when given, only from these places
     * @return array{0: int, 1: int, 2: string}|null
     */
    private function joined(string $text, array $jumps, array $gone, array $regions, array $rules, ?array &$marked = null, ?array $only = null): ?array
    {
        $this->lastAsked = [];
        $stops = array_keys($jumps);
        sort($stops);
        if (preg_match_all('/[{<\-]/', $text, $matches, PREG_OFFSET_CAPTURE) === 0) {
            return null;
        }
        $length = strlen($text);
        $seen   = [];
        $stop   = 0;
        $skip   = 0;
        $last   = count($stops) - 1;
        $count  = count($gone);
        $region = 0;
        $places = count($regions);
        $next   = 0;
        $active = [];
        $first  = null;
        foreach ($matches[0] as [$c, $at]) {
            if ($only !== null && !isset($only[$at])) {
                continue;
            }
            while ($stop <= $last && $stops[$stop] <= $at) {
                $stop++;
            }
            if ($stop > $last) {
                break;
            }
            if ($stops[$stop] - $at > self::REACH) {
                continue;
            }
            while ($skip < $count && $gone[$skip][1] <= $at) {
                $skip++;
            }
            if ($skip < $count && $gone[$skip][0] <= $at) {
                continue;
            }
            while ($region < $places && $regions[$region][1] <= $at) {
                $region++;
            }
            $inText = $region >= $places || $regions[$region][0] > $at || $regions[$region][2] === ScannedToken::IN_TEXT;
            $state  = $this->first($c, $inText);
            // Up to the first gap there's one way on, and nothing is found yet.
            $p = $at + 1;
            $gap = $stops[$stop];
            while ($state !== null && $p < $gap) {
                $state = $this->next($state, $text[$p], false)[0];
                $p++;
            }
            if ($state === null) {
                continue;
            }
            $decisions = self::around($rules['inside'], $at, $next, $active);
            if ($decisions === null) {
                continue;
            }
            $decisions = $this->forget($decisions, $gap, PHP_INT_MAX, $rules);
            $key       = $gap . ' ' . $state . ' 0 ' . self::code($decisions);
            if (isset($seen[$key])) {
                continue;
            }
            // Each step: where, the state, whether a gap was crossed, the step before, what
            // was done (a character, a stretch of them, or a way past a gap), what's decided.
            $nodes      = [[$gap, $state, false, -1, [$at, $gap], $decisions]];
            $seen[$key] = true;
            $fresh      = [$key];
            $hit        = null;
            // Ways as written first, then each way off it in turn: what's found takes as few
            // of those as it can, and is put down to the first.
            $todo  = [0];
            $later = [];
            $turn  = 0;
            while ($todo !== [] || $turn < count($later)) {
                $this->spend();
                $id = $todo !== [] ? array_pop($todo) : $later[$turn++];
                [$p, $st, $crossed, , , $decided] = $nodes[$id];
                if ($p >= $length) {
                    if ($crossed && $this->endsHere($st)) {
                        $hit = $this->joinFound($text, $nodes, $id, null);
                        break;
                    }
                    continue;
                }
                if (isset($jumps[$p])) {
                    $after = $st[0] === 'n' ? substr_replace($st, '1', 3, 1) : $st;
                    foreach ($jumps[$p] as $way) {
                        $then = $this->decided($way, $decided, $rules);
                        if ($then === null) {
                            continue;
                        }
                        $key = $way[0] . ' ' . $after . ' 1 ' . self::code($then);
                        if (!isset($seen[$key])) {
                            $seen[$key] = true;
                            $fresh[]    = $key;
                            $nodes[]    = [$way[0], $after, true, $id, $way, $then];
                            if ($way[5] ?? false) {
                                $todo[] = count($nodes) - 1;
                            } else {
                                $later[] = count($nodes) - 1;
                            }
                        }
                    }
                    continue;
                }
                [$after, $done] = $this->next($st, $text[$p], $crossed);
                if ($done !== 0) {
                    $hit = $this->joinFound($text, $nodes, $id, $done === 1 ? $p : null);
                    break;
                }
                if ($after === null) {
                    continue;
                }
                $key = ($p + 1) . ' ' . $after . ($crossed ? ' 1 ' : ' 0 ') . self::code($decided);
                if (!isset($seen[$key])) {
                    $seen[$key] = true;
                    $fresh[]    = $key;
                    $nodes[]    = [$p + 1, $after, $crossed, $id, $p, $decided];
                    $todo[]     = count($nodes) - 1;
                }
            }
            if ($hit === null) {
                // Every way on from here was walked: no other start needs to walk them again.
                continue;
            }
            if ($marked === null) {
                return $hit;
            }
            $marked[$at] = true;
            $first     ??= $hit;
            // Not every way on was walked: another start may need them.
            foreach ($fresh as $key) {
                unset($seen[$key]);
            }
        }
        return $first;
    }

    /**
     * A match found: the stretch its characters come from (a loop's next row can take
     * it back to before where it started), what it reads on the page, and what took
     * the walk off the template as written first (else the first block it went past).
     *
     * @param list<array{0: int, 1: string, 2: bool, 3: int, 4: int|array{0: int, 1: int}|array{0: int, 1: string, 2?: ?int, 3?: ?bool, 4?: ?int, 5?: bool, 6?: list<array{0: int, 1: bool}>}, 5: array<int, bool>}> $nodes
     *        each step's [where, state, crossed, step before, what was done: a character, a stretch [from, to) or a
     *        way past a gap, decisions]
     * @return array{0: int, 1: int, 2: string}
     */
    private function joinFound(string $text, array $nodes, int $id, ?int $also): array
    {
        $read  = $also === null ? '' : $text[$also];
        $from  = $also ?? PHP_INT_MAX;
        $to    = $also ?? -1;
        $first = '';
        $off   = null;
        for ($i = $id; $i >= 0; $i = $nodes[$i][3]) {
            $did = $nodes[$i][4];
            if (is_int($did)) {
                $did = [$did, $did + 1];
            }
            if (is_string($did[1])) {
                $first = $did[1];
                $off   = ($did[5] ?? false) ? $off : $did[1];
                continue;
            }
            $read = substr($text, $did[0], $did[1] - $did[0]) . $read;
            $from = min($from, $did[0]);
            $to   = max($to, $did[1] - 1);
        }
        $how = $off ?? $first;
        return [$from, $to + 1, sprintf(
            'Write "%s" in one piece, then press Check again. %s puts it together from the pieces around it, so Luster '
            . 'can\'t check the rest of this template yet.',
            $read,
            $how,
        )];
    }

    /**
     * The state after a match's first character, or null when nothing starts with it:
     * on the page, any token; elsewhere, only one Luster fills.
     */
    private function first(string $c, bool $inText): ?string
    {
        return match ($c) {
            '{'     => $inText ? 'g:' : (isset($this->trie[0]['{']) ? 'k' . $this->trie[0]['{'] : null),
            '<'     => 'l',
            default => 'd',
        };
    }

    /**
     * One step of a match: the state after this character (null when no match goes on),
     * and whether the match is found: 1 with this character, 2 just before it. A match
     * is only found with a gap crossed ($crossed); one that's whole as written isn't.
     *
     * The states: g: "{", g/ "{/" and g<n> a token n characters into its name, and
     * k<node> one Luster fills; l "<"; b "<!", e "<!-", c "<!--", f "<!---"; q "<?",
     * r "<?p", h "<?ph"; s "</"; d "-", m "--", x "--!"; and n a tag's name. The digit
     * after b, e, q, r, h and s says whether the start ("<!", "<?" or "</") was put together; a
     * name's three digits say whether its start was, whether a gap came between two of
     * its characters, and whether one came since its last.
     *
     * @return array{0: ?string, 1: int}
     */
    private function next(string $st, string $c, bool $crossed): array
    {
        $now = $crossed ? 1 : 0;
        switch ($st[0]) {
            case 'k':
                $node = $this->trie[(int) substr($st, 1)][$c] ?? null;
                if ($node === null) {
                    return [null, 0];
                }
                return isset($this->ends[$node]) ? [null, $now] : ['k' . $node, 0];
            case 'g':
                if ($st[1] === ':' || $st[1] === '/') {
                    if ($c === '/' && $st[1] === ':') {
                        return ['g/', 0];
                    }
                    return ctype_alpha($c) || $c === '_' ? ['g1', 0] : [null, 0];
                }
                if ($c === '}') {
                    return [null, $now];
                }
                $k = (int) substr($st, 1);
                return $k < 64 && (ctype_alnum($c) || str_contains('_:.-', $c)) ? ['g' . ($k + 1), 0] : [null, 0];
            case 'l':
                if ($c === '!' || $c === '?') {
                    return [($c === '!' ? 'b' : 'q') . $now, 0];
                }
                if ($c === '/') {
                    return ['s' . $now, 0];
                }
                return ctype_alpha($c) ? ['n' . $now . '00' . strtolower($c), 0] : [null, 0];
            case 'b':
                return $c === '-' ? ['e' . $st[1], 0] : [null, $st[1] === '1' ? 2 : 0];
            case 'e':
                if ($c === '-') {
                    return $crossed ? [null, 1] : ['c', 0];
                }
                return [null, $st[1] === '1' ? 2 : 0];
            case 'c':
                if ($c === '-') {
                    return ['f', 0];
                }
                return [null, $c === '>' ? $now : 0];
            case 'f':
                return [null, $c === '>' ? $now : 0];
            case 'q':
                if ($c === '=') {
                    return [null, $now];
                }
                return $c === 'p' || $c === 'P' ? ['r' . $st[1], 0] : [null, $st[1] === '1' ? 2 : 0];
            case 'r':
                return $c === 'h' || $c === 'H' ? ['h' . $st[1], 0] : [null, $st[1] === '1' ? 2 : 0];
            case 'h':
                return [null, $c === 'p' || $c === 'P' ? $now : ($st[1] === '1' ? 2 : 0)];
            case 's':
                if ($c === '>') {
                    return [null, 0];
                }
                // A closing tag's name, or a comment to the next '>' either way.
                return ctype_alpha($c) ? ['n' . $now . '00' . strtolower($c), 0] : [null, $st[1] === '1' ? 1 : 0];
            case 'n':
                return $this->nameStep($st, $c);
            case 'd':
                return $c === '-' ? ['m', 0] : [null, 0];
            case 'm':
                if ($c === '!') {
                    return ['x', 0];
                }
                return [null, $c === '>' ? $now : 0];
            default:
                return [null, $c === '>' ? $now : 0];
        }
    }

    /**
     * A step in a tag's name: found when its start was put together, when a known name
     * grows past a gap (<div{if_x}x{/if_x}>), or when one is made across a gap
     * (<ta{if_x}{/if_x}ble>).
     *
     * @return array{0: ?string, 1: int}
     */
    private function nameStep(string $st, string $c): array
    {
        $name = substr($st, 4);
        if (str_contains(self::NAME_END, $c)) {
            return [null, $st[1] === '1' || ($st[2] === '1' && isset($this->names[$name])) ? 2 : 0];
        }
        if ($st[3] === '1' && isset($this->names[$name])) {
            return [null, 1];
        }
        $name .= strtolower($c);
        if (strlen($name) > 8) {
            // Longer than any name that counts: only a start put together still matters.
            return [null, $st[1] === '1' ? 1 : 0];
        }
        return ['n' . $st[1] . ($st[2] === '1' || $st[3] === '1' ? '1' : '0') . '0' . $name, 0];
    }

    /** Whether a match open at the end of the text is found there. */
    private function endsHere(string $st): bool
    {
        if ($st[0] === 'n') {
            return $st[1] === '1' || ($st[2] === '1' && isset($this->names[substr($st, 4)]));
        }
        return in_array($st[0], ['b', 'e', 'q', 'r', 'h'], true) && $st[1] === '1';
    }

    // ---------------------------------------------------------------------
    // Broken up
    // ---------------------------------------------------------------------

    /**
     * The first HTML tag whose start goes with a block, on a page where some of the rest
     * of it still shows ({if_x}<a {/if_x}href>; block tags never show). A block that
     * starts inside a tag and goes on past its end changes where it ends: changedTag()
     * finds that.
     *
     * @param list<array{0: int, 1: int}> $spans
     * @param list<array{0: int, 1: int, 2: string, 3?: int, 4?: bool}> $removed
     * @param array<int, list<array{0: int, 1: string, 2?: ?int, 3?: ?bool, 4?: ?int, 5?: bool, 6?: list<array{0: int, 1: bool}>}>> $jumps
     * @param array{inside: list<array{0: int, 1: int, 2: int, 3: bool}>, scoped: array<int, array<int, true>>, uses: array<int, list<int>>, free?: true} $rules
     * @param array<int, true>|null $marked when given, every such tag, by where it starts (not only the first)
     * @param array<int, true>|null $only   when given, only these tags, by where they start
     * @return array{0: int, 1: int, 2: string}|null
     */
    private function splitTag(array $spans, array $removed, array $jumps, array $rules, ?array &$marked = null, ?array $only = null): ?array
    {
        $this->lastAsked = [];
        $cuts = [];
        foreach ($removed as $cut) {
            $span = self::spanAt($spans, $cut[1] - 1);
            if ($span !== null && $cut[0] <= $span[0] && $cut[1] < $span[1]) {
                $cuts[] = [$cut, $span];
            }
        }
        usort($cuts, static fn(array $a, array $b): int => $a[0][1] <=> $b[0][1]);
        $hit    = null;
        $next   = 0;
        $active = [];
        foreach ($cuts as [$cut, $span]) {
            if (($only !== null && !isset($only[$span[0]])) || isset($marked[$span[0]])) {
                continue;
            }
            $decisions = self::around($rules['inside'], $cut[1], $next, $active);
            if ($decisions === null || ($marked === null && $hit !== null && $hit[0] <= $span[0])) {
                continue;
            }
            if (isset($cut[3])) {
                // Not inside a block that being filled fills this one too.
                if (($decisions[$cut[3]] ?? null) === $cut[4]) {
                    continue;
                }
                $decisions[$cut[3]] = !$cut[4];
            }
            if ($this->shows($jumps, $cut[1], $span[1], $decisions, $rules)) {
                if ($hit === null || $span[0] < $hit[0]) {
                    $hit = [$span[0], $span[1], self::broken($cut[2])];
                }
                if ($marked !== null) {
                    $marked[$span[0]] = true;
                }
            }
        }
        return $hit;
    }

    /**
     * The first HTML tag a block inside changes some way: where it ends, or which of
     * it is a style="" value. Each tag with a block tag inside is walked from just
     * after its name, every way the renderer can fill its blocks, to its end. A block
     * tag just after the name ends the name as read, but on the page the name runs on
     * into what follows (<b{if_x}{/if_x}title="a>b">), so that's walked as the page
     * reads it too. A loop that starts inside the tag and ends after it shows the rest
     * of the tag again after its end ({each_x}<b {/each_x}>), so the walk goes on after
     * the tag until no such loop can take it back.
     *
     * @param list<array{0: int, 1: int}> $spans
     * @param array<int, list<array{0: int, 1: string, 2?: ?int, 3?: ?bool, 4?: ?int, 5?: bool, 6?: list<array{0: int, 1: bool}>}>> $jumps
     * @param array{inside: list<array{0: int, 1: int, 2: int, 3: bool}>, scoped: array<int, array<int, true>>, uses: array<int, list<int>>, free?: true} $rules
     * @param array<int, true>|null $marked when given, every such tag, by where it starts (not only the first)
     * @param array<int, true>|null $only   when given, only these tags, by where they start
     * @return array{0: int, 1: int, 2: string}|null
     */
    private function changedTag(string $text, array $spans, array $jumps, array $rules, ?array &$marked = null, ?array $only = null): ?array
    {
        $this->lastAsked = [];
        $stops = array_keys($jumps);
        sort($stops);
        $count   = count($stops);
        $stop    = 0;
        $next    = 0;
        $active  = [];
        $repeats = [];
        $first   = null;
        foreach ($jumps as $at => $ways) {
            foreach ($ways as $way) {
                if (($way[2] ?? null) === null && ($way[4] ?? null) !== null) {
                    $repeats[] = [$way[0], $at];
                }
            }
        }
        foreach ($spans as $span) {
            while ($stop < $count && $stops[$stop] <= $span[0]) {
                $stop++;
            }
            if ($stop >= $count) {
                break;
            }
            if ($stops[$stop] >= $span[1] || ($only !== null && !isset($only[$span[0]]))) {
                continue;
            }
            $decisions = self::around($rules['inside'], $span[0], $next, $active);
            if ($decisions === null) {
                continue;
            }
            // The furthest a loop that starts inside the tag and ends after it ends.
            $back = -1;
            foreach ($repeats as [$into, $close]) {
                if ($into > $span[0] && $into < $span[1] && $close >= $span[1]) {
                    $back = max($back, $close);
                }
            }
            [, $styles, $opening, $closed] = self::read($text, $span);
            $at  = self::nameEnd($text, $span);
            $how = $this->changes($text, $jumps, $stops, $at, $decisions, $styles, $span, $opening, $closed, $rules, $back);
            if ($how === null) {
                continue;
            }
            $found = [$span[0], $span[1], self::broken($how === '' ? $jumps[$stops[$stop]][0][1] : $how)];
            if ($marked === null) {
                return $found;
            }
            $marked[$span[0]] = true;
            $first ??= $found;
        }
        return $first;
    }

    /**
     * Whether some way on from $from, with these decisions, shows a character before
     * $to. Back to before $from (a loop's next row) is another copy, not this one.
     *
     * @param array<int, list<array{0: int, 1: string, 2?: ?int, 3?: ?bool, 4?: ?int, 5?: bool, 6?: list<array{0: int, 1: bool}>}>> $jumps
     * @param array<int, bool> $decisions
     * @param array{inside: list<array{0: int, 1: int, 2: int, 3: bool}>, scoped: array<int, array<int, true>>, uses: array<int, list<int>>, free?: true} $rules
     */
    private function shows(array $jumps, int $from, int $to, array $decisions, array $rules): bool
    {
        $seen = [];
        $todo = [[$from, $this->forget($decisions, $from, $to, $rules)]];
        while ($todo !== []) {
            $this->spend();
            [$p, $decided] = array_pop($todo);
            $key = $p . ' ' . self::code($decided);
            if ($p < $from || $p >= $to || isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            if (!isset($jumps[$p])) {
                return true;
            }
            foreach ($jumps[$p] as $way) {
                $then = $this->decided($way, $decided, $rules, $to);
                if ($then !== null) {
                    $todo[] = [$way[0], $then];
                }
            }
        }
        return false;
    }

    private static function broken(string $how): string
    {
        // What took the walk there names its block: "Taking {if_x} out", "Repeating {each_x} for each row".
        $block = preg_match('/\{[^{}]*\}/', $how, $tag) === 1 ? $tag[0] : 'the block';
        return sprintf(
            'Put this whole HTML tag inside %1$s, or keep %1$s out of it, then press Check again. %2$s breaks the tag up, '
            . 'so Luster can\'t check the rest of this template yet.',
            $block,
            $how,
        );
    }

    /**
     * Whether a walk from just after a tag's name, every way, leaves the tag other than
     * as read: a character that's in a style="" value one way and not the other, or
     * another end, or after the tag's end, a way back into its middle before $back. If
     * it does, what took that way first off the template as written (a block left out,
     * or a loop's next row; '' when nothing did, as when the name runs on past a block
     * tag); null when no way does.
     *
     * @param array<int, list<array{0: int, 1: string, 2?: ?int, 3?: ?bool, 4?: ?int, 5?: bool, 6?: list<array{0: int, 1: bool}>}>> $jumps
     * @param list<int>             $stops     where the jumps are, in order
     * @param array<int, bool>      $decisions what the walk starts out knowing (around())
     * @param array<int, bool>      $styles    the tag as read: which characters are style
     * @param array{0: int, 1: int} $span      where the tag is as read
     * @param bool                  $closed    whether it ends at a '>' as read
     * @param array{inside: list<array{0: int, 1: int, 2: int, 3: bool}>, scoped: array<int, array<int, true>>, uses: array<int, list<int>>, free?: true} $rules
     */
    private function changes(
        string $text,
        array $jumps,
        array $stops,
        int $from,
        array $decisions,
        array $styles,
        array $span,
        bool $opening,
        bool $closed,
        array $rules,
        int $back,
    ): ?string {
        $end      = $span[1];
        $limit    = max($end, $back + 1);
        $seen     = [];
        $segments = [];
        // Each: where, the state, what's decided, what first went off as written. Ways as
        // written first, then each way off it in turn (as in joined()).
        $todo  = [[$from, 'T', $this->forget($decisions, $from, $limit, $rules), '']];
        $later = [];
        $turn  = 0;
        while ($todo !== [] || $turn < count($later)) {
            $this->spend();
            [$p, $st, $decided, $why] = $todo !== [] ? array_pop($todo) : $later[$turn++];
            $key = $p . ' ' . $st . ' ' . self::code($decided);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            if ($st !== 'O') {
                // Up to the next block tag, the reading is the same whatever's decided.
                [$at, $now] = $segments[$p . ' ' . $st] ??= self::segment($text, $jumps, $p, $st, $styles, $span, $opening, $closed);
                if ($at === null) {
                    if ($now === 'changed') {
                        return $why;
                    }
                    if ($now === 'ended' && $back >= $end) {
                        $todo[] = [$end, 'O', $decided, $why];
                    }
                    continue;
                }
                [$p, $st] = [$at, $now];
            } elseif (!isset($jumps[$p])) {
                // After the tag, only the next row of a loop that starts inside it takes
                // the page back, into its middle (a loop from before the tag would hold
                // that one, so it ends after $back).
                if ($p < $end) {
                    return $why;
                }
                $at = self::nextStop($stops, $p);
                if ($at > $back) {
                    continue;
                }
                $p = $at;
            }
            foreach ($jumps[$p] as $way) {
                $then = $this->decided($way, $decided, $rules, $limit);
                if ($then === null) {
                    continue;
                }
                if ($way[5] ?? false) {
                    $todo[] = [$way[0], $st, $then, $why];
                } else {
                    $later[] = [$way[0], $st, $then, $why !== '' ? $why : $way[1]];
                }
            }
        }
        return null;
    }

    /**
     * Reading a tag on from $p in state $st, as the page has it, up to the next block
     * tag: [where that is, the state there], or [null, how the tag came out]: 'changed'
     * (other than as read), 'ended' (where it ends as read), 'same' (running to the end
     * of the text, as it does as read).
     *
     * @param array<int, list<array{0: int, 1: string, 2?: ?int, 3?: ?bool, 4?: ?int, 5?: bool, 6?: list<array{0: int, 1: bool}>}>> $jumps
     * @param array<int, bool>      $styles
     * @param array{0: int, 1: int} $span
     * @return array{0: ?int, 1: string}
     */
    private static function segment(string $text, array $jumps, int $p, string $st, array $styles, array $span, bool $opening, bool $closed): array
    {
        $length = strlen($text);
        $end    = $span[1];
        while (true) {
            if ($p >= $end) {
                // On past where the tag ends as read, unless both run to the end of the text.
                return [null, $p === $length && !$closed ? 'same' : 'changed'];
            }
            if (isset($jumps[$p])) {
                return [$p, $st];
            }
            if ($p < $span[0]) {
                // What comes before the tag, read as part of it.
                return [null, 'changed'];
            }
            [$next, $style, $size] = self::step($st, $text, $p, $opening);
            for ($i = $p; $i < $p + $size; $i++) {
                if (($styles[$i] ?? false) !== $style) {
                    return [null, 'changed'];
                }
            }
            if ($next === 'E') {
                return [null, $p + 1 !== $end || !$closed ? 'changed' : 'ended'];
            }
            $p += $size;
            $st = $next;
        }
    }

    /**
     * The first of these places at or after $at, or PHP_INT_MAX.
     *
     * @param list<int> $stops in order
     */
    private static function nextStop(array $stops, int $at): int
    {
        $low  = 0;
        $high = count($stops) - 1;
        $found = PHP_INT_MAX;
        while ($low <= $high) {
            $mid = intdiv($low + $high, 2);
            if ($stops[$mid] >= $at) {
                $found = $stops[$mid];
                $high  = $mid - 1;
            } else {
                $low = $mid + 1;
            }
        }
        return $found;
    }

    /**
     * A tag as TemplateScanner reads it, with every block tag left out, from just after
     * its name: the state before each place, which characters are in a style="" value,
     * whether it's an opening tag, and whether it ends at a '>' (not at the end of the
     * text).
     *
     * @param array{0: int, 1: int} $span
     * @return array{0: array<int, string>, 1: array<int, bool>, 2: bool, 3: bool}
     */
    private static function read(string $text, array $span): array
    {
        $length  = strlen($text);
        $opening = ($text[$span[0] + 1] ?? '') !== '/';
        $p       = self::nameEnd($text, $span);
        $states  = [];
        $styles = [];
        $st     = 'B';
        while ($p < $length) {
            $states[$p] = $st;
            [$st, $style, $size] = self::step($st, $text, $p, $opening);
            for ($i = $p; $i < $p + $size; $i++) {
                $styles[$i] = $style;
            }
            $p += $size;
            if ($st === 'E') {
                break;
            }
        }
        return [$states, $styles, $opening, $st === 'E'];
    }

    /**
     * Just past a tag's name, as TemplateScanner reads it.
     *
     * @param array{0: int, 1: int} $span
     */
    private static function nameEnd(string $text, array $span): int
    {
        $p = $span[0] + (($text[$span[0] + 1] ?? '') === '/' ? 2 : 1);
        return min($span[1], $p + 1 + strcspn($text, self::NAME_END, $p + 1));
    }

    /**
     * One step through a tag, the way TemplateScanner::tagEnd() reads it: the state
     * after it, whether its characters are in a style="" value, and how many it takes
     * (a block tag outside a value is passed over whole).
     *
     * States: T still in the tag's own name; B before an attribute's name; N- in one,
     * or N1 to N5 in one that starts like "style"; A after it, V after its '=', Q in a
     * quoted value (with the quote) and U in an unquoted one, each with 1 when it's a
     * style value; E past the tag.
     *
     * @return array{0: string, 1: bool, 2: int}
     */
    private static function step(string $st, string $text, int $p, bool $opening): array
    {
        $kind = $st[0];
        if ($kind === 'T') {
            // Where the name ends, the tag reads on as from just after one.
            return str_contains(self::NAME_END, $text[$p]) ? self::step('B', $text, $p, $opening) : ['T', false, 1];
        }
        if ($kind !== 'Q' && $kind !== 'U') {
            $block = TemplateScanner::blockTagLength($text, $p);
            if ($block > 0) {
                return [$st, false, $block];
            }
        }
        $c     = $text[$p];
        $space = str_contains(self::SPACE, $c);
        switch ($kind) {
            case 'B':
                if ($space || $c === '/') {
                    return ['B', false, 1];
                }
                if ($c === '>') {
                    return ['E', false, 1];
                }
                return [$c === '=' ? 'A0' : self::nameStart($c), false, 1];
            case 'N':
                $style = $st === 'N5' && $opening ? '1' : '0';
                if ($space) {
                    return ['A' . $style, false, 1];
                }
                if ($c === '/' || $c === '>') {
                    return [$c === '/' ? 'B' : 'E', false, 1];
                }
                if ($c === '=') {
                    return ['V' . $style, false, 1];
                }
                $k = $st === 'N-' ? -1 : (int) $st[1];
                return [$k >= 0 && $k < 5 && strtolower($c) === 'style'[$k] ? 'N' . ($k + 1) : 'N-', false, 1];
            case 'A':
                if ($space) {
                    return [$st, false, 1];
                }
                if ($c === '=' || $c === '/' || $c === '>') {
                    return [$c === '=' ? 'V' . $st[1] : ($c === '/' ? 'B' : 'E'), false, 1];
                }
                return [self::nameStart($c), false, 1];
            case 'V':
                if ($space) {
                    return [$st, false, 1];
                }
                if ($c === '"' || $c === "'") {
                    return ['Q' . $c . $st[1], false, 1];
                }
                if ($c === '>') {
                    return ['E', false, 1];
                }
                return ['U' . $st[1], $st[1] === '1', 1];
            case 'U':
                if ($space || $c === '>') {
                    return [$space ? 'B' : 'E', false, 1];
                }
                return [$st, $st[1] === '1', 1];
            default:
                if ($c === $st[1]) {
                    return ['B', false, 1];
                }
                return [$st, $st[2] === '1', 1];
        }
    }

    private static function nameStart(string $c): string
    {
        return $c === 's' || $c === 'S' ? 'N1' : 'N-';
    }

    /**
     * The span holding an offset, from spans in order that never overlap.
     *
     * @param list<array{0: int, 1: int}> $spans
     * @return array{0: int, 1: int}|null
     */
    private static function spanAt(array $spans, int $offset): ?array
    {
        $low  = 0;
        $high = count($spans) - 1;
        $hit  = -1;
        while ($low <= $high) {
            $mid = intdiv($low + $high, 2);
            if ($spans[$mid][0] <= $offset) {
                $hit = $mid;
                $low = $mid + 1;
            } else {
                $high = $mid - 1;
            }
        }
        return $hit >= 0 && $offset < $spans[$hit][1] ? $spans[$hit] : null;
    }
}
