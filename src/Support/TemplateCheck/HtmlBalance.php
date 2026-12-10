<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Finds HTML tags a template leaves open (or closes without opening), for each way
 its conditions can come out. A template goes into the middle of the owner's own
 page, so an unclosed <div> swallows the rest of that page.
*/

declare(strict_types=1);

namespace Luster\Support\TemplateCheck;

/**
 * Counts <div>, <ul>, <ol>, <table>, <section>, <span> and <a> (TemplateScanner's
 * list; <p> and <li> are left out because HTML closes them by itself).
 *
 * Counted per branch, not on the text as typed: "{if_x}<a href="...">{/if_x}text
 * {if_x}</a>{/if_x}" is fine with x on and with x off. Only conditions whose blocks
 * hold a counted tag change anything, so only they are tried. Opposites (a pair the
 * profile names, such as affiliates / no_affiliates) are tried as one, never both on.
 * Up to MAX_BRANCHED of them, every combination is tried; beyond that, all off, each
 * one on by itself, each one off by itself, and all on.
 *
 * A loop body is counted by itself, since it repeats: a <div> opened inside
 * {each_member} and closed after the loop leaves one open for every row after the
 * first. The text around the loop is counted without it. The conditions around a
 * loop are on (or off) for all of its rows, so its body is only counted that way.
 *
 * To stay quick on a long template: a block that's balanced however its own
 * conditions come out changes nothing, so it's left out (with its conditions); what
 * a block adds up to is remembered for each way its own conditions can come out; and
 * once the WorkBudget is spent (shared by every count in one check), the rest is
 * tried the shorter way above, with the same Tip.
 *
 * Only called on a template whose blocks are paired cleanly (nothing unclosed,
 * stray, nested in itself or crossing), so the blocks form a tree.
 */
final class HtmlBalance
{
    public const MAX_BRANCHED = 8;

    /** @var list<Finding> */
    private array $findings = [];

    private bool $limited = false;

    private int $work = 0;

    /** Steps spent trying combinations so far. */
    private int $spent = 0;

    private int $nextId = 0;

    /** @var array<int, bool> blocks balanced however they come out, by id */
    private array $neutral = [];

    /** @var array<int, list<string>> each block's own condition keys and those inside it, by id */
    private array $vars = [];

    /** @var array<int, int> each block's tags and blocks, at any depth outside loops, by id */
    private array $size = [];

    /** @var array<string, array<string, array{0: int, 1: int}>> what a block adds up to, by id and its keys' values */
    private array $memo = [];

    /** @var array<string, array{0: string, 1: bool}> TemplateProfile::conditionKey(), by condition */
    private array $keys = [];

    /**
     * @param list<HtmlTag> $tags
     * @param list<array{block: string, name: string, innerStart: int, innerEnd: int}> $blocks
     *        the paired blocks the renderer fills, each from just after its opening tag
     *        to its closing tag
     */
    private function __construct(
        private readonly TemplateProfile $profile,
        private readonly array $tags,
        private readonly array $blocks,
        private readonly WorkBudget $budget,
    ) {}

    /**
     * @param list<HtmlTag> $tags
     * @param list<array{block: string, name: string, innerStart: int, innerEnd: int}> $blocks
     * @param WorkBudget|null $budget what's left of this check's budget, used up as it counts
     * @return list<Finding>
     */
    public static function check(TemplateProfile $profile, array $tags, array $blocks, ?WorkBudget $budget = null): array
    {
        if ($tags === []) {
            return [];
        }
        $budget ??= new WorkBudget();
        $balance = new self($profile, $tags, $blocks, $budget);
        $root    = $balance->tree();
        $balance->prepare($root['items']);
        $budget->prepare = max(0, $budget->prepare - $balance->work);
        $balance->checkScope($root, []);
        $budget->work = max(0, $budget->work - $balance->spent);
        if ($balance->limited) {
            $balance->findings[] = new Finding(
                Finding::TIP,
                'html_branch_limit',
                'Check stopped short: this template has more than ' . self::MAX_BRANCHED . ' conditions around HTML tags, '
                    . 'or a great many of them, so tags left open were only checked with them all on, all off, and each one on '
                    . 'or off by itself.',
            );
        }

        return $balance->findings;
    }

    /**
     * The blocks as a tree, with each tag in the innermost block around it.
     *
     * @return array{id: int, block: string, name: string, items: list<mixed>}
     */
    private function tree(): array
    {
        $events = [];
        foreach ($this->blocks as $block) {
            $events[] = [$block['innerStart'], $block];
        }
        foreach ($this->tags as $tag) {
            $events[] = [$tag->offset, $tag];
        }
        usort($events, static fn(array $a, array $b): int => $a[0] <=> $b[0]);

        $next = 0;
        return ['id' => $this->nextId++, 'block' => 'root', 'name' => '', 'key' => '', 'on' => true, 'items' => $this->itemsBefore($events, $next, PHP_INT_MAX)];
    }

    /** @return array{0: string, 1: bool} */
    private function key(string $condition): array
    {
        return $this->keys[$condition] ??= $this->profile->conditionKey($condition);
    }

    /**
     * The tags and blocks from $events[$next] up to an offset, with each block's own
     * items inside it. Moves $next past everything it takes.
     *
     * @param list<array{0: int, 1: mixed}> $events in order
     * @return list<mixed>
     */
    private function itemsBefore(array $events, int &$next, int $end): array
    {
        $items = [];
        while ($next < count($events) && $events[$next][0] < $end) {
            $item = $events[$next][1];
            $next++;
            if ($item instanceof HtmlTag) {
                $items[] = $item;
                continue;
            }
            [$key, $on] = $item['block'] === ScannedToken::IF ? $this->key($item['name']) : ['', true];
            $items[]    = [
                'id'    => $this->nextId++,
                'block' => $item['block'],
                'name'  => $item['name'],
                'key'   => $key,
                'on'    => $on,
                'items' => $this->itemsBefore($events, $next, $item['innerEnd']),
            ];
        }
        return $items;
    }

    /**
     * Works out, inner blocks first, each condition block's keys and size, and which
     * blocks are balanced however their own conditions come out (left out from then
     * on). Loop bodies are done too, as the scopes they are.
     *
     * @param list<mixed> $items
     */
    private function prepare(array $items): void
    {
        foreach ($items as $item) {
            if ($item instanceof HtmlTag) {
                continue;
            }
            $this->prepare($item['items']);
            if ($item['block'] === ScannedToken::EACH) {
                continue;
            }

            $id   = $item['id'];
            $keys = [$item['key'] => true];
            $size = 1;
            foreach ($item['items'] as $inner) {
                if ($inner instanceof HtmlTag) {
                    $size++;
                } elseif ($inner['block'] !== ScannedToken::EACH && !$this->neutral[$inner['id']]) {
                    $keys += array_fill_keys($this->vars[$inner['id']], true);
                    $size += $this->size[$inner['id']];
                }
            }
            $this->vars[$id] = array_keys($keys);
            $this->size[$id] = $size;

            // Only the ways its inside can come out with it on; off, it adds nothing.
            $cost = (1 << (count($keys) - 1)) * $size;
            $this->neutral[$id] = count($keys) <= self::MAX_BRANCHED
                && $this->work + $cost <= $this->budget->prepare
                && $this->balancedEveryWay($item);
        }
    }

    /** @param array{id: int, block: string, name: string, key: string, on: bool, items: list<mixed>} $block */
    private function balancedEveryWay(array $block): bool
    {
        $own    = $block['key'];
        $others = array_values(array_diff($this->vars[$block['id']], [$own]));
        foreach ($this->assignments(count($others), true) as $assignment) {
            $state       = array_combine($others, $assignment) ?: [];
            $state[$own] = $block['on'];
            if (self::anyWrong($this->blockSum($block, $state))) {
                return false;
            }
        }
        return true;
    }

    /** @param array<string, array{0: int, 1: int}> $sum */
    private static function anyWrong(array $sum): bool
    {
        foreach ($sum as [$closes, $opens]) {
            if ($closes > 0 || $opens > 0) {
                return true;
            }
        }
        return false;
    }

    /**
     * Checks one scope (the whole template, or one loop's body, with the conditions
     * around it fixed) and every loop inside it.
     *
     * @param array{id: int, block: string, name: string, items: list<mixed>} $scope
     * @param array<string, bool>                                            $fixed
     */
    private function checkScope(array $scope, array $fixed): void
    {
        foreach ($this->loopsIn($scope['items'], $fixed) as [$loop, $around]) {
            $this->checkScope($loop, $around);
        }

        $variables = [];
        $size      = 0;
        $this->collectVariables($scope['items'], $variables, $fixed, $size);
        $keys = array_keys($variables);

        $full    = count($keys) <= self::MAX_BRANCHED && $this->spent + (1 << count($keys)) * max(1, $size) <= $this->budget->work;
        $before  = $this->work;
        $tried   = 0;
        $results = [];
        foreach ($this->assignments(count($keys), $full) as $assignment) {
            $tried++;
            $state = $fixed + (array_combine($keys, $assignment) ?: []);
            $sum   = $this->sum($scope['items'], $state);
            if (!self::anyWrong($sum)) {
                continue;
            }
            $wrong = null;
            foreach ($sum as $name => [$closes, $opens]) {
                foreach (['close:' . $name => $closes, 'open:' . $name => $opens] as $problem => $count) {
                    if ($count === 0) {
                        continue;
                    }
                    if (!isset($results[$problem])) {
                        $wrong ??= $this->unbalanced($scope['items'], $state);
                        $results[$problem] = ['tag' => $wrong[$problem], 'state' => $state, 'failures' => 0];
                    }
                    $results[$problem]['failures']++;
                }
            }
        }

        $this->spent += $this->work - $before;

        foreach ($results as $problem => $result) {
            $everyTime = $result['failures'] === $tried;
            $prefix    = $everyTime ? '' : $this->describe($variables, $result['state']);
            $this->findings[] = $this->finding($scope, $problem, $result['tag'], $prefix);
        }
    }

    /**
     * The loops directly in a scope (inside its conditions too, not inside other loops),
     * each with the conditions around it, and those its rows say are on
     * (LoopProfile::$listed). A loop inside a block and its own opposite never shows,
     * and one inside a block its rows say is off has no rows, so they're left out.
     *
     * @param list<mixed>         $items
     * @param array<string, bool> $around
     * @return list<array{0: array{id: int, block: string, name: string, items: list<mixed>}, 1: array<string, bool>}>
     */
    private function loopsIn(array $items, array $around): array
    {
        $loops = [];
        foreach ($items as $item) {
            if ($item instanceof HtmlTag) {
                continue;
            }
            if ($item['block'] === ScannedToken::EACH) {
                $rows = $around;
                foreach ($this->profile->loops[$item['name']]->listed ?? [] as $condition) {
                    [$key, $on] = $this->key($condition);
                    if (($rows[$key] ?? $on) !== $on) {
                        continue 2;
                    }
                    $rows[$key] = $on;
                }
                $loops[] = [$item, $rows];
                continue;
            }
            $key = $item['key'];
            if (($around[$key] ?? $item['on']) !== $item['on']) {
                continue;
            }
            array_push($loops, ...$this->loopsIn($item['items'], $around + [$key => $item['on']]));
        }
        return $loops;
    }

    /**
     * The conditions to try in a scope, by their key (one per pair of opposites), each
     * with the name it's shown by: those of the blocks that aren't balanced every way,
     * outer before inner, less the ones fixed around the scope. Adds up the scope's size.
     *
     * @param list<mixed>           $items
     * @param array<string, string> $variables key => name shown
     * @param array<string, bool>   $fixed
     */
    private function collectVariables(array $items, array &$variables, array $fixed, int &$size): void
    {
        foreach ($items as $item) {
            if ($item instanceof HtmlTag) {
                $size++;
                continue;
            }
            if ($item['block'] === ScannedToken::EACH || $this->neutral[$item['id']]) {
                continue;
            }
            $key = $item['key'];
            if (!array_key_exists($key, $fixed) && !array_key_exists($key, $variables)) {
                $variables[$key] = $item['name'];
            }
            $size++;
            $this->collectVariables($item['items'], $variables, $fixed, $size);
        }
    }

    /**
     * The combinations to try, fewest conditions on first: every one, or the shorter
     * way (all off, each on by itself, each off by itself, all on).
     *
     * @return list<list<bool>>
     */
    private function assignments(int $count, bool $full): array
    {
        if ($count === 0) {
            return [[]];
        }
        if ($full) {
            $masks = range(0, (1 << $count) - 1);
            usort($masks, static fn(int $a, int $b): int => [substr_count(decbin($a), '1'), $a] <=> [substr_count(decbin($b), '1'), $b]);
            return array_map(
                static fn(int $mask): array => array_map(static fn(int $i): bool => ($mask & (1 << $i)) !== 0, range(0, $count - 1)),
                $masks,
            );
        }

        $this->limited = true;
        $list = [array_fill(0, $count, false)];
        for ($i = 0; $i < $count; $i++) {
            $one       = array_fill(0, $count, false);
            $one[$i]   = true;
            $list[]    = $one;
        }
        for ($i = 0; $i < $count; $i++) {
            $one       = array_fill(0, $count, true);
            $one[$i]   = false;
            $list[]    = $one;
        }
        $list[] = array_fill(0, $count, true);

        return $list;
    }

    /**
     * What these items add up to with the conditions this way: for each tag name,
     * [closing tags with nothing open, opening tags left open] (both 0 when balanced).
     *
     * @param list<mixed>         $items
     * @param array<string, bool> $state
     * @return array<string, array{0: int, 1: int}>
     */
    private function sum(array $items, array $state): array
    {
        $total = [];
        foreach ($items as $item) {
            $this->work++;
            if ($item instanceof HtmlTag) {
                [$closes, $opens] = $total[$item->name] ?? [0, 0];
                if (!$item->closing) {
                    $opens++;
                } elseif ($opens > 0) {
                    $opens--;
                } else {
                    $closes++;
                }
                $total[$item->name] = [$closes, $opens];
                continue;
            }
            if ($item['block'] === ScannedToken::EACH || $this->neutral[$item['id']]
                || (isset($state[$item['key']]) && $state[$item['key']] !== $item['on'])) {
                continue;
            }
            foreach ($this->blockSum($item, $state) as $name => [$closes, $opens]) {
                [$beforeCloses, $beforeOpens] = $total[$name] ?? [0, 0];
                $matched      = min($beforeOpens, $closes);
                $total[$name] = [$beforeCloses + $closes - $matched, $beforeOpens - $matched + $opens];
            }
        }
        return $total;
    }

    /**
     * What a block's inside adds up to, remembered for each way its own keys come out.
     *
     * @param array{id: int, block: string, name: string, items: list<mixed>} $block
     * @param array<string, bool>                                            $state
     * @return array<string, array{0: int, 1: int}>
     */
    private function blockSum(array $block, array $state): array
    {
        // The id, then one digit per key: "1:11" and "11:1" never meet.
        $key = $block['id'] . ':';
        foreach ($this->vars[$block['id']] as $var) {
            $key .= ($state[$var] ?? true) ? '1' : '0';
        }
        return $this->memo[$key] ??= $this->sum($block['items'], $state);
    }

    /**
     * The tags this combination leaves wrong: for each tag name, the first one left
     * open ('open:div') or the first close with nothing open ('close:div').
     *
     * @param list<mixed>         $items
     * @param array<string, bool> $state
     * @return array<string, HtmlTag>
     */
    private function unbalanced(array $items, array $state): array
    {
        $open   = [];
        $extra  = [];
        $this->walk($items, $state, $open, $extra);

        $wrong = [];
        foreach ($open as $name => $stack) {
            if ($stack !== []) {
                $wrong['open:' . $name] = $stack[0];
            }
        }
        foreach ($extra as $name => $tag) {
            $wrong['close:' . $name] = $tag;
        }
        return $wrong;
    }

    /**
     * @param list<mixed>                   $items
     * @param array<string, bool>           $state
     * @param array<string, list<HtmlTag>>  $open
     * @param array<string, HtmlTag>        $extra
     */
    private function walk(array $items, array $state, array &$open, array &$extra): void
    {
        foreach ($items as $item) {
            $this->work++;
            if ($item instanceof HtmlTag) {
                if (!$item->closing) {
                    $open[$item->name][] = $item;
                } elseif (($open[$item->name] ?? []) !== []) {
                    array_pop($open[$item->name]);
                } else {
                    $extra[$item->name] ??= $item;
                }
                continue;
            }
            if ($item['block'] === ScannedToken::EACH || $this->neutral[$item['id']]
                || (isset($state[$item['key']]) && $state[$item['key']] !== $item['on'])) {
                continue;
            }
            $this->walk($item['items'], $state, $open, $extra);
        }
    }

    /**
     * Whether a condition is on in this combination. A key that isn't tried changes no
     * count, so what's inside it is counted.
     *
     * @param array<string, bool> $state
     */
    private function isOn(string $condition, array $state): bool
    {
        [$key, $on] = $this->key($condition);
        return !isset($state[$key]) || $state[$key] === $on;
    }

    /**
     * "With {if_x} on, " for a combination, naming every condition when there are
     * four or fewer, else the smaller side and "the others".
     *
     * @param array<string, string> $variables key => name shown
     * @param array<string, bool>   $state
     */
    private function describe(array $variables, array $state): string
    {
        $on  = [];
        $off = [];
        foreach ($variables as $key => $name) {
            $value = $this->isOn($name, $state);
            if ($value) {
                $on[] = '{if_' . $name . '}';
            } else {
                $off[] = '{if_' . $name . '}';
            }
        }

        if (count($variables) <= 4) {
            $parts = [];
            if ($on !== []) {
                $parts[] = self::listOf($on) . ' on';
            }
            if ($off !== []) {
                $parts[] = self::listOf($off) . ' off';
            }
            return 'With ' . implode(' and ', $parts) . ', ';
        }
        if ($on === []) {
            return 'With every condition off, ';
        }
        if ($off === []) {
            return 'With every condition on, ';
        }
        return count($on) <= count($off)
            ? 'With ' . self::listOf($on) . ' on and the others off, '
            : 'With ' . self::listOf($off) . ' off and the others on, ';
    }

    /** @param list<string> $names */
    private static function listOf(array $names): string
    {
        if (count($names) === 1) {
            return $names[0];
        }
        $last = array_pop($names);
        return implode(', ', $names) . ' and ' . $last;
    }

    /** @param array{id: int, block: string, name: string, items: list<mixed>} $scope */
    private function finding(array $scope, string $problem, HtmlTag $tag, string $prefix): Finding
    {
        $closing = str_starts_with($problem, 'close:');
        $element = $closing ? '</' . $tag->name . '>' : '<' . $tag->name . '>';
        $inLoop  = $scope['block'] === ScannedToken::EACH;
        $loop    = $inLoop ? '{each_' . $scope['name'] . '}...{/each_' . $scope['name'] . '}' : '';

        // What to do, then what happens: "With {if_x} on, " goes in front of the second.
        [$fix, $why] = match (true) {
            !$closing && !$inLoop => ["Close this {$element} with </{$tag->name}>.", "it's left open, so the rest of your own page ends up inside it."],
            !$closing             => ["Close this {$element} inside {$loop}.", "it's left open once for every row, so tags are left open on your page."],
            !$inLoop              => ["Take out this {$element}, or add <{$tag->name}> before it.", 'it has nothing to close, so it closes part of your own page early.'],
            default               => ["Take out this {$element}, or add <{$tag->name}> before it inside {$loop}.", 'it closes part of your own page early, once for every row.'],
        };
        $message = $fix . ' ' . ucfirst($prefix . $why);

        return new Finding(
            Finding::CHECK,
            $closing ? 'html_extra_close' : 'html_left_open',
            $message,
            null,
            $tag->offset,
            strlen($tag->raw),
            $tag->raw,
        );
    }
}
