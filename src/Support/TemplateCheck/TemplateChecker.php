<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Reads a template the way its renderer will and lists what would go wrong on the
 owner's page: tokens that show as typed, blocks that don't pair up, missing parts,
 tags left open. It never changes the template.
*/

declare(strict_types=1);

namespace Luster\Support\TemplateCheck;

/**
 * The checks, run against one template's profile. Pure: no database, no settings.
 *
 * What the renderers do, which these checks copy (Core\TemplateEngine and the
 * renderers that call it):
 * - each block name is paired on its own, lazily: an opening tag with the first
 *   closing tag of the same name after it. So the same block inside itself pairs
 *   wrongly, a tag without its partner is left on the page, and blocks of different
 *   names may nest;
 * - a name the renderer doesn't fill is never touched, so its tags are just text.
 *   Those tags ("not live" below) are reported once each and left out of the
 *   pairing, so one typo doesn't also look like crossed blocks;
 * - a loop's own tokens are only filled inside it; page tokens are filled anywhere,
 *   in the modes that fill them (TemplateProfile, TemplateMode);
 * - early conditions (TemplateProfile) are settled before anything else; in a view
 *   (TemplateView: Members' country view) the view's own condition only after the
 *   renderer's list has taken the loop's first block.
 *
 * So a template is checked as the renderer will have it: once for each way its early
 * conditions can come out, each time with them filled in the renderer's way (their
 * blocks removed or their tags taken out) before anything else is looked at. What's
 * found only some of those ways says when ("When {if_show_search} is off, ..."). A
 * template without early conditions is checked once, as written.
 *
 * In each, the blocks are paired before any token is judged, so a token is only
 * reported where it can show: not in a comment, not in a once-only loop's ignored
 * block, not inside a block and its own opposite. Where a block that may be removed
 * ends inside a comment (or a <script>, <style> or <textarea>), the rest of that
 * comment shows when it's gone, so the text is checked again without that block
 * (looks()).
 *
 * Before any of that, every way the blocks can be filled is walked for something
 * their removal puts together from the pieces around them, or an HTML tag it breaks
 * up (PieceCheck): a token, tag or comment marker that's only whole on the page.
 * Nothing else read from such a template can be trusted, so that's all the check
 * says until it's fixed.
 */
final class TemplateChecker
{
    /** The most findings one check lists; past it, a Tip says there's more. */
    public const MAX_FINDINGS = 200;

    /** The most early conditions tried in every combination; past it, the short way (earlyStates()). */
    private const MAX_EARLY = 4;

    /** The most times one template is checked, early states and looks together; past it, a Tip. */
    private const MAX_RUNS = 16;

    /** The most conditions a form's need is tried every way with; past it, any place it's met at will do, and a Tip. */
    private const MAX_NEED_KEYS = 10;

    /**
     * The most ways one tag is read, each a way the condition blocks inside it can come
     * out (four conditions' worth); past it, it's read as written, and a form tag gets a Tip.
     */
    private const MAX_TAG_WAYS = 16;

    /** HTML elements with no closing tag: nothing is ever inside one. */
    private const VOID = ['area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'param', 'source', 'track', 'wbr'];

    /** @var list<Finding> */
    private array $findings = [];

    private TemplateMode $mode;

    private TemplateScan $scan;

    /**
     * Each live loop's paired blocks, by loop name.
     *
     * @var array<string, list<array{0: ScannedToken, 1: ScannedToken}>>
     */
    private array $loopSpans = [];

    /**
     * Blocks of once-only loops after the first (every one, once a view's list took
     * the first): never filled, shown as typed. With the index of the opening tag.
     *
     * @var list<array{0: ScannedToken, 1: ScannedToken, 2: int}>
     */
    private array $deadSpans = [];

    /**
     * Each token's enclosing live loops, by the token's index in the scan.
     *
     * @var array<int, list<string>>
     */
    private array $enclosing = [];

    /**
     * Each live condition's paired blocks.
     *
     * @var list<array{0: ScannedToken, 1: ScannedToken}>
     */
    private array $conditionSpans = [];

    /** @var array<int, bool> tokens inside a dead block, by index */
    private array $inDeadSpan = [];

    /** @var array<int, bool> live block tags, by index */
    private array $live = [];

    /** @var array<int, bool> values that are filled where they are, by index */
    private array $filledValues = [];

    /** @var array<string, ?string> suggestions already worked out, by token */
    private array $suggestions = [];

    /** @var list<string>|null the profile's tokens, once asked for */
    private ?array $known = null;

    /** Whether any block failed to pair cleanly. */
    private bool $structureBroken = false;

    /**
     * The early conditions' paired blocks in the template as written, as [open, close].
     *
     * @var list<array{0: ScannedToken, 1: ScannedToken}>
     */
    private array $earlySpans = [];

    /** @var array<int, bool> tokens inside a block and its own opposite, which never show, by index */
    private array $impossible = [];

    /** @var array<string, true> blocks whose removal opens up a comment, by block key ('if:x', 'each:x') */
    private array $reveals = [];

    /** @var array<string, list<array{0: ScannedToken, 1: ScannedToken}>>|null the live blocks, by block key, once asked for (liveByKey()) */
    private ?array $byKey = null;

    /** @var array<string, list<ScannedToken>>|null the live condition tags left unpaired, by block key, once asked for (strayByKey()) */
    private ?array $strays = null;

    /** @var array<int, ScannedToken> unpaired tags a comment hides here, by offset: a block's removal can show them (without()) */
    private array $hidden = [];

    /** @var list<array{0: int, 1: string, 2: list<array{0: array<string, bool>, 1: array{0: string, 1: bool, 2: array<string, string>}|null, 2: string|null}>}>|null the HTML tags, once asked for (tags()) */
    private ?array $tagsRead = null;

    /** @var array{0: list<string>, 1: array<string, list<array{0: int, 1: int}>>}|null what disabled fieldsets turn off, once asked for (fieldsetsOff()) */
    private ?array $fieldsets = null;

    /**
     * @param array<string, true> $settled block keys ('if:x', 'each:x') already filled in
     *                                     before this text: what's left of their tags is
     *                                     the renderer's to leave, and was reported on
     *                                     the template as written
     * @param list<string>        $spent   loops whose first block a view's list took
     *                                     (TemplateView): every block of them left here
     *                                     shows as typed
     * @param bool                $empty   whether the loops list nothing here
     *                                     (TemplateProfile::$rowsWhen is off): their
     *                                     blocks are already gone, and nothing is needed
     * @param array<int, true>    $left    tags of settled blocks that the renderer leaves
     *                                     where they are, by offset here: a comment hid
     *                                     them so far, and each shows as typed wherever
     *                                     nothing hides it (without())
     */
    private function __construct(
        private readonly TemplateProfile $profile,
        private readonly string $text,
        private readonly array $settled = [],
        private readonly array $spent = [],
        private readonly bool $empty = false,
        private readonly array $left = [],
    ) {
        $this->scan = TemplateScanner::scan($text);
    }

    /**
     * Every finding for this template, Problems first, then Checks, then Tips, each in
     * the order it appears.
     *
     * @return list<Finding>
     */
    public static function checkProfile(TemplateProfile $profile, string $template): array
    {
        return self::checkProfileCounted($profile, $template)[0];
    }

    /**
     * checkProfile(), and how often each finding comes up in all (counts()): more than
     * the first MAX_FINDINGS it lists.
     *
     * @return array{0: list<Finding>, 1: array<string, int>}
     */
    public static function checkProfileCounted(TemplateProfile $profile, string $template): array
    {
        $text   = TextPositions::normalise($template);
        $pieces = new PieceCheck($profile);

        // The template as written: the early conditions' own tags.
        $written = new self($profile, $text);
        $keys    = $written->pairEarlyConditions();
        // A view is a way the page is drawn whether the template names its condition
        // or not; the keys stay in the profile's order.
        if ($profile->view !== null) {
            [$viewKey, $isKey] = $profile->conditionKey($profile->view->condition);
            $keys   += [$viewKey => [$profile->view->condition, $isKey]];
            $ordered = [];
            foreach ($profile->earlyConditions as $name) {
                $key = $profile->conditionKey($name)[0];
                if (isset($keys[$key])) {
                    $ordered[$key] = $keys[$key];
                }
            }
            $keys = $ordered;
        }
        // Conditions the renderer always settles the same way are only ever that way,
        // and never named in a finding's "When ...".
        $fixed = [];
        foreach ($profile->fixed as $name => $on) {
            [$key, $isKey] = $profile->conditionKey($name);
            if (isset($keys[$key])) {
                $fixed[$key] = $on === $isKey;
            }
        }
        [$states, $short] = self::earlyStates(array_keys(array_diff_key($keys, $fixed)));
        if ($fixed !== []) {
            $order  = array_fill_keys(array_keys($keys), false);
            $states = array_map(static fn(array $state): array => array_replace($order, $state, $fixed), $states);
        }
        $named = array_diff_key($keys, $fixed);
        // A view without its loop as written doesn't use the template: its page shows
        // something else, so nothing here is on it.
        if ($profile->view !== null && !$profile->view->usesTemplate($text)) {
            $states = array_values(array_filter($states, static fn(array $state): bool => !$profile->inView($state)));
        }

        // Every early condition's turn is over before anything else, even one without
        // a whole tag: one a later cut would put together is reported as such.
        $settled = [];
        foreach ($profile->earlyConditions as $name) {
            $settled['if:' . $name] = true;
        }

        // What a block's removal puts together or breaks up comes first, and alone:
        // each text once, all on and all off, then only while the work lasts (a way
        // not walked isn't checked at all).
        $budget = new WorkBudget();
        $pieced = [];
        $firsts = [];
        $modes   = [];
        $sames   = [];
        $drawn   = [];
        $emptied = [];
        foreach ($states as $s => $state) {
            $walk      = $s < 2 || $budget->pieces > 0;
            $drawn[$s] = self::settle($profile, $pieces, $text, $state, $walk ? $budget : null);
            [$stateText, $map, $notes] = $drawn[$s];
            array_push($pieced, ...$notes['pieced']);
            // A view picks its mode from the template as written, before it settles anything.
            $modes[$s] = $profile->inView($state) ? $profile->modeFor($text) : $profile->modeFor($stateText, $text);
            // Two ways that leave the same text are checked once.
            $nothing   = $profile->listsNothing($state);
            $sames[$s] = $modes[$s]->name . "\n" . implode(' ', $notes['spent']) . "\n" . ($nothing ? 'empty' : '') . "\n" . $stateText;
            $same      = $sames[$s];
            if ($walk && !isset($firsts[$same])) {
                $firsts[$same] = new self($profile, $stateText, $settled, $notes['spent']);
                $firsts[$same]->pairBlocks($modes[$s]);
                $budget->pieces -= strlen($stateText);
                $walked = $map;
                // With nothing to list, every block of a loop this mode fills is gone
                // (the renderer's loop with no rows) before anything else is looked at.
                // No row is ever drawn, so only taking them out can put anything
                // together; the walk then covers what's left.
                if ($nothing) {
                    [$hit, $emptied[$same]] = $firsts[$same]->withoutLoops($pieces, $map);
                    if ($hit !== null) {
                        $pieced[] = $hit;
                        continue;
                    }
                    [$emptyText, $walked] = $map->cut($stateText, $emptied[$same]);
                    $firsts[$same] = new self($profile, $emptyText, $settled, $notes['spent'], true);
                    $firsts[$same]->pairBlocks($modes[$s]);
                }
                $hit = $firsts[$same]->pieced($pieces);
                if ($hit !== null) {
                    $pieced[] = self::hitMapped($hit, $walked);
                }
            }
        }
        if ($pieced !== []) {
            $result = self::piecedResult($text, $pieced);
            return [$result, self::counts($result)];
        }
        $written->reportEarlyCrossings($drawn, $text, $short);
        $written->tipEarlyTags();
        $unmet = $written->checkWrittenNeeds();

        $runs    = 0;
        $cut     = false;
        $sized   = false;
        $checked = [];
        $maps    = [];
        $names   = [];
        $found   = [];
        $partial = [];
        $done    = [];
        $empty   = [];
        foreach ($states as $s => $state) {
            [$stateText, $map, $notes] = $drawn[$s];
            $mode = $modes[$s];
            $same = $sames[$s];
            if (isset($emptied[$same])) {
                [, $map]   = $map->cut($stateText, $emptied[$same]);
                $empty[$s] = true;
            }
            if (!isset($done[$same])) {
                // A long template is checked all on and all off, then only while the work lasts.
                if ($s >= 2 && ($budget->bytes <= 0 || !isset($firsts[$same]))) {
                    $sized = true;
                    continue;
                }
                $done[$same] = self::looks($profile, $pieces, $firsts[$same], $budget, $runs, $cut);
                if ($done[$same][2] !== null) {
                    $pieced[] = self::hitMapped($done[$same][2], $map);
                }
            }
            [$list, $whole] = $done[$same];
            if (!$whole) {
                $partial[$s] = true;
            }
            $checked[$s] = $state;
            $maps[$s]    = $map;
            $names[$s]   = $mode->name;
            $found[$s]   = array_map(static fn(Finding $finding): Finding => self::leftoverExplained(self::mapped($finding, $map, $text), $notes), $list);
        }
        if ($pieced !== []) {
            $result = self::piecedResult($text, $pieced);
            return [$result, self::counts($result)];
        }
        // Conditions are only named when every way they can come out was checked.
        $every = !$short && !$sized;
        // With nothing to list, the way a template is drawn doesn't show.
        $listing = array_filter($names, static fn(int $s): bool => !$profile->listsNothing($checked[$s]), ARRAY_FILTER_USE_KEY);
        if (count(array_unique($listing)) > 1) {
            $written->reportModeDepends(array_intersect_key($checked, $listing), $listing, $named, $every);
        }

        $merged   = self::withoutNeedsSaid($profile, $unmet, self::merged($found, $maps, $checked, $named, $partial, $every, $empty));
        $findings = [...$written->findings, ...$written->withoutExplainedLeftovers($merged)];
        if ($short) {
            $findings[] = new Finding(Finding::TIP, 'early_limit', 'This template uses more than ' . self::MAX_EARLY
                . ' conditions that are settled before anything else, so it was only checked with them all on, all off, '
                . 'and each one on or off by itself.');
        }
        if ($sized) {
            $findings[] = new Finding(Finding::TIP, 'size_limit', 'This template is long, so to keep the check quick, the '
                . 'conditions that are settled before anything else were only tried some of the ways they can come out, '
                . 'starting with all on and all off.');
        }
        if ($cut) {
            $findings[] = new Finding(Finding::TIP, 'look_limit', 'Blocks in this template open up more HTML comments '
                . 'than Luster follows, so some of what they would show wasn\'t checked.');
        }
        if ($pieces->ranOut()) {
            $findings[] = new Finding(Finding::TIP, 'piece_limit', 'This template has so many blocks in one place that, '
                . 'to keep the check quick, Luster didn\'t try every way they can be filled, so it may have missed a tag '
                . 'or token they put together.');
        }

        return $written->result($findings, $budget);
    }

    /**
     * Checks one text (its blocks already paired: $start), then again without each
     * block that opens up a comment (a condition that's off, a loop with nothing to
     * list: checkSplitComments()), one block at a time, so every set of them that can
     * be gone at once is looked at: each look settles what its blocks' removal
     * settles, until nothing more opens up. Past MAX_RUNS looks in all, or once the
     * work runs out, $cut. Findings come back at offsets in $start's text, with
     * whether every look was taken, and what a look's own blocks put together or
     * break up (PieceCheck) if one does: then nothing else counts.
     *
     * @return array{0: list<Finding>, 1: bool, 2: array{0: int, 1: int, 2: string}|null}
     */
    private static function looks(TemplateProfile $profile, PieceCheck $pieces, self $start, WorkBudget $budget, int &$runs, bool &$cut): array
    {
        $text  = $start->text;
        $found = [];
        $whole = true;
        // Each look to take: its text, map, settled keys, what it took out, its run once
        // there is one, and the tags its removals left (without()).
        $queue = [[$text, OffsetMap::identity(strlen($text)), $start->settled, [], $start, []]];
        $seen  = [];
        while ($queue !== []) {
            [$lookText, $map, $lookSettled, $removed, $run, $lookLeft] = array_shift($queue);
            if ($run === null && ($runs >= self::MAX_RUNS || $budget->bytes <= 0)) {
                $cut   = true;
                $whole = false;
                break;
            }
            $budget->bytes -= strlen($lookText);
            if ($run === null) {
                $run = new self($profile, $lookText, $lookSettled, $start->spent, $start->empty, $lookLeft);
                $run->pairBlocks($start->mode);
                $hit = $run->pieced($pieces);
                if ($hit !== null) {
                    return [[], false, self::hitMapped($hit, $map)];
                }
            }
            $run->runChecks($budget, $run === $start);
            $runs++;
            foreach ($run->findings as $finding) {
                $found[] = self::mapped($finding, $map, $text);
            }
            foreach (array_keys($run->reveals) as $key) {
                if (isset($lookSettled[$key])) {
                    continue;
                }
                $took = [...$removed, $run->removalId($key)];
                sort($took);
                $id = implode("\n", $took);
                if (isset($seen[$id])) {
                    continue;
                }
                $seen[$id] = true;
                [$nextText, $nextMap, $nextSettled, $nextLeft] = $run->without($key, $map, $lookSettled);
                $queue[] = [$nextText, $nextMap, $nextSettled, $took, null, $nextLeft];
            }
        }
        return [$found, $whole, null];
    }

    /**
     * A stretch of a cut-down copy (PieceCheck's [start, end, message]) over the same
     * stretch of the text it was cut from.
     *
     * @param array{0: int, 1: int, 2: string} $hit
     * @return array{0: int, 1: int, 2: string}
     */
    private static function hitMapped(array $hit, OffsetMap $map): array
    {
        return [$map->toSource($hit[0]), $map->toSource($hit[1] - 1) + 1, $hit[2]];
    }

    /**
     * What a block's removal puts together or breaks up, as the only finding: the
     * first one in the template.
     *
     * @param list<array{0: int, 1: int, 2: string}> $hits at offsets in $text
     * @return list<Finding>
     */
    private static function piecedResult(string $text, array $hits): array
    {
        usort($hits, static fn(array $a, array $b): int => $a[0] <=> $b[0]);
        [$start, $end, $message] = $hits[0];
        $finding = new Finding(Finding::PROBLEM, 'pieced', $message, null, $start, $end - $start, substr($text, $start, $end - $start));
        return TextPositions::place($text, [$finding], mb_check_encoding($text, 'UTF-8'));
    }

    /**
     * What filling this text's live blocks, any way, puts together or breaks up, or
     * null (PieceCheck). Once its blocks are paired.
     *
     * @return array{0: int, 1: int, 2: string}|null
     */
    private function pieced(PieceCheck $pieces): ?array
    {
        $listed = $this->listedSpans();
        $blocks = [];
        foreach ([$this->conditionSpans, ...array_values($this->loopSpans)] as $list) {
            foreach ($list as [$open, $close]) {
                $fixed = null;
                $also  = [];
                if ($open->block === ScannedToken::EACH) {
                    $parent = ($this->profile->loops[$open->name] ?? null)?->parent;
                    [$key, $on, $by] = ['each:' . $open->name, true, $parent === null ? [] : [$parent]];
                    // A row means its list has something, wherever else that's decided; inside a block
                    // that says the list has nothing, it never has a row.
                    foreach ($this->profile->loops[$open->name]->listed ?? [] as $condition) {
                        [$rowKey, $rowOn] = $this->profile->conditionKey($condition);
                        $also[] = ['if:' . $rowKey, $rowOn, $this->profile->loopsDecidingCondition($condition)];
                        foreach ($this->conditionSpans as [$outer, $end]) {
                            [$outerKey, $outerOn] = $this->profile->conditionKey($outer->name);
                            if ($outerKey === $rowKey && $outerOn !== $rowOn && $outer->offset < $open->offset && $close->offset < $end->offset) {
                                $fixed = false;
                            }
                        }
                    }
                } else {
                    [$condition, $on] = $this->profile->conditionKey($open->name);
                    [$key, $by] = ['if:' . $condition, $this->profile->loopsDecidingCondition($open->name)];
                    // Inside a row of a loop whose list it says has something, it's decided.
                    foreach ($listed as [$rows, $end, [$fixedKey, $fixedOn]]) {
                        if ($fixedKey === $condition && $rows->offset < $open->offset && $close->offset < $end->offset) {
                            $fixed = $fixedOn === $on;
                        }
                    }
                }
                $blocks[] = [
                    $open->offset,
                    $open->offset + $open->length(),
                    $close->offset,
                    $close->offset + $close->length(),
                    $open->raw,
                    $open->block === ScannedToken::EACH,
                    $key,
                    $on,
                    $by,
                    $fixed,
                    $also,
                ];
            }
        }
        return $blocks === [] ? null : $pieces->afterBlocks($this->text, $blocks, $this->scan->regions, $this->scan->markup);
    }

    /**
     * The live loop blocks whose rows each say their list has something
     * (LoopProfile::$listed), once for each such condition, as findImpossible()'s spans:
     * inside a row, the condition is on and its opposite off.
     *
     * @return list<array{0: ScannedToken, 1: ScannedToken, 2: array{0: string, 1: bool, 2: ScannedToken}}>
     */
    private function listedSpans(): array
    {
        $spans = [];
        foreach ($this->loopSpans as $name => $list) {
            foreach ($this->profile->loops[$name]->listed ?? [] as $condition) {
                [$key, $on] = $this->profile->conditionKey($condition);
                foreach ($list as [$open, $close]) {
                    $spans[] = [$open, $close, [$key, $on, $open]];
                }
            }
        }
        return $spans;
    }

    /**
     * A finding in a cut-down copy, over the same stretch of $source: from where its
     * first byte came from to where its last did, with $source's text there.
     */
    private static function mapped(Finding $finding, OffsetMap $map, string $source): Finding
    {
        if ($finding->offset === null) {
            return $finding;
        }
        $start = $map->toSource($finding->offset);
        $end   = $finding->length > 0 ? $map->toSource($finding->offset + $finding->length - 1) + 1 : $start;
        return $finding->spanning($start, $end - $start, substr($source, $start, $end - $start));
    }

    /**
     * Pairs this text's blocks, in the mode the renderer draws it in, reporting what
     * doesn't pair (and any PHP, as it may only come out of a comment in some texts).
     */
    private function pairBlocks(TemplateMode $mode): void
    {
        $this->mode = $mode;
        foreach ($this->scan->php as [$offset, $found]) {
            $this->add(Finding::PROBLEM, 'php', "PHP doesn't run in templates, so this code never runs.", null, $offset, $found);
        }
        $this->pairLoops();
        $this->findEnclosingLoops();
        $this->markLiveConditions();
        $this->pairConditions();
    }

    /**
     * Every other check on this text, once its blocks are paired (pairBlocks()). A
     * first look also checks what the template needs; a later look, without a block
     * that opens a comment up, is only about what that shows.
     */
    private function runChecks(WorkBudget $budget, bool $firstLook): void
    {
        $this->findImpossible();
        $this->reportEarlyLeftovers();
        $this->reportDeadBlocks();
        $this->checkTokens();
        $this->checkSplitComments();
        if ($firstLook) {
            $this->checkNeeds();
        }
        if ($this->profile->form !== null) {
            $this->checkForm($this->profile->form);
        }
        $this->addTips();
        if (!$this->structureBroken) {
            array_push($this->findings, ...HtmlBalance::check($this->profile, $this->scan->tags, $this->blocks(), $budget));
        }
    }

    /**
     * This text as the renderer leaves it once one block goes: a condition that's off
     * loses its blocks and its opposite's tags; a loop with nothing to list loses its
     * blocks. Only the live blocks this check paired; their names are settled after
     * that, so nothing pairs or takes them out again. What the renderer leaves of
     * them, an unpaired tag a comment hid here, comes back by where it is in the new
     * text: it's on the page as typed wherever nothing hides it, and a later look says
     * so (checkTokens()).
     *
     * @param array<string, true> $settled
     * @return array{0: string, 1: OffsetMap, 2: array<string, true>, 3: array<int, true>}
     */
    private function without(string $key, OffsetMap $map, array $settled): array
    {
        $goes = $this->goesWith($key);
        $cuts = $this->cutsFor($goes);
        foreach (array_keys($goes) as $gone) {
            $settled[$gone] = true;
        }
        $left = [];
        foreach ($this->hidden as $offset => $tag) {
            if (!isset($goes[$tag->blockKey()]) && !isset($this->left[$offset])) {
                continue;
            }
            $moved = self::afterCuts($offset, $tag->length(), $cuts);
            if ($moved !== null) {
                $left[$moved] = true;
            }
        }
        [$text, $newMap] = $map->cut($this->text, $cuts);
        return [$text, $newMap, $settled, $left];
    }

    /**
     * Where [offset, offset + length) is once these ranges are cut out, or null when
     * a cut takes any of it.
     *
     * @param list<array{0: int, 1: int}> $cuts [start, end), in any order; they may overlap
     */
    private static function afterCuts(int $offset, int $length, array $cuts): ?int
    {
        usort($cuts, static fn(array $a, array $b): int => $a[0] <=> $b[0]);
        $gone = 0;
        $pos  = 0;
        foreach ($cuts as [$from, $to]) {
            $from = max($from, $pos);
            if ($from >= $to) {
                continue;
            }
            if ($to <= $offset) {
                $gone += $to - $from;
                $pos   = $to;
                continue;
            }
            if ($from < $offset + $length) {
                return null;
            }
            break;
        }
        return $offset - $gone;
    }

    /**
     * Every block key one block's removal settles: its own (whose blocks go whole,
     * true) and its opposite's (whose tags go, false), and the same for every other
     * name of that decision in this text (TemplateProfile::conditionKey()), paired or
     * not: a field called name has {if_fan_name} and {if_fan_field:name}, and both go
     * at once.
     *
     * @return array<string, bool>
     */
    private function goesWith(string $key): array
    {
        $goes     = [$key => true];
        $opposite = $this->oppositeKey($key);
        if ($opposite !== null) {
            $goes[$opposite] = false;
        }
        [$block, $name] = explode(':', $key, 2);
        if ($block !== ScannedToken::IF) {
            return $goes;
        }
        [$decision, $isKey] = $this->profile->conditionKey($name);
        foreach (array_keys($this->liveByKey() + $this->strayByKey()) as $other) {
            [$otherBlock, $otherName] = explode(':', $other, 2);
            if ($otherBlock !== ScannedToken::IF || isset($goes[$other])) {
                continue;
            }
            [$otherDecision, $otherIsKey] = $this->profile->conditionKey($otherName);
            if ($otherDecision === $decision) {
                $goes[$other] = $otherIsKey === $isKey;
            }
        }
        return $goes;
    }

    /**
     * The live blocks this check paired, by block key.
     *
     * @return array<string, list<array{0: ScannedToken, 1: ScannedToken}>>
     */
    private function liveByKey(): array
    {
        if ($this->byKey === null) {
            $this->byKey = [];
            foreach ([$this->conditionSpans, ...array_values($this->loopSpans)] as $list) {
                foreach ($list as $span) {
                    $this->byKey[$span[0]->blockKey()][] = $span;
                }
            }
        }
        return $this->byKey;
    }

    /**
     * The live condition tags this check didn't pair, by block key.
     *
     * @return array<string, list<ScannedToken>>
     */
    private function strayByKey(): array
    {
        if ($this->strays === null) {
            $paired = [];
            foreach ($this->conditionSpans as [$open, $close]) {
                $paired[$open->offset]  = true;
                $paired[$close->offset] = true;
            }
            $this->strays = [];
            foreach ($this->scan->tokens as $i => $token) {
                if ($token->block === ScannedToken::IF && ($this->live[$i] ?? false) && !isset($paired[$token->offset])) {
                    $this->strays[$token->blockKey()][] = $token;
                }
            }
        }
        return $this->strays;
    }

    /**
     * What filling blocks takes out of this text (without()), as [start, end) ranges:
     * for each block key, its blocks whole (true) or only their tags (false). A loose
     * condition's tags go with its unpaired ones (the renderer replaces each tag on its
     * own); whole blocks go in pairs, so an unpaired tag stays.
     *
     * @param array<string, bool> $goes
     * @return list<array{0: int, 1: int}>
     */
    private function cutsFor(array $goes): array
    {
        $byKey = $this->liveByKey();
        $cuts  = [];
        foreach ($goes as $spanKey => $whole) {
            foreach ($byKey[$spanKey] ?? [] as [$open, $close]) {
                if ($whole) {
                    $cuts[] = [$open->offset, $close->offset + $close->length()];
                } else {
                    $cuts[] = [$open->offset, $open->offset + $open->length()];
                    $cuts[] = [$close->offset, $close->offset + $close->length()];
                }
            }
            if ($whole) {
                continue;
            }
            foreach ($this->strayByKey()[$spanKey] ?? [] as $tag) {
                if ($this->isLoose($tag)) {
                    $cuts[] = [$tag->offset, $tag->offset + $tag->length()];
                }
            }
        }
        return $cuts;
    }

    /** The block key of a condition's opposite ('if:no_x' for 'if:x'), or null. */
    private function oppositeKey(string $key): ?string
    {
        [$block, $name] = explode(':', $key, 2);
        $opposite       = $block === ScannedToken::IF ? $this->profile->opposite($name) : null;
        return $opposite === null ? null : 'if:' . $opposite;
    }

    /**
     * One name for a block going, the same for any that leaves the same text: {if_x}
     * off is {if_no_x} on.
     */
    private function removalId(string $key): string
    {
        [$block, $name] = explode(':', $key, 2);
        if ($block !== ScannedToken::IF) {
            return $key;
        }
        [$condition, $isKey] = $this->profile->conditionKey($name);
        return 'if:' . $condition . ($isKey ? ' off' : ' on');
    }

    /**
     * The findings as listed, and how often each comes up in all (counts()).
     *
     * @param list<Finding> $findings
     * @return array{0: list<Finding>, 1: array<string, int>}
     */
    private function result(array $findings, WorkBudget $budget): array
    {
        $valid = mb_check_encoding($this->text, 'UTF-8');
        if (!$valid) {
            $findings[] = new Finding(Finding::PROBLEM, 'invalid_text', "This template has characters that aren't valid text. Retype "
                . 'them, or paste the template again from a plain text editor.');
        }

        $listed = $this->withSuggestions(self::ordered($findings), $budget);
        $counts = self::counts($findings);
        // What the list gets once it's made (withSuggestions()'s Tip) counts as listed.
        $late = [];
        foreach ($listed as $finding) {
            $signature = $finding->signature();
            if (!isset($counts[$signature])) {
                $late[$signature] = ($late[$signature] ?? 0) + 1;
            }
        }
        return [TextPositions::place($this->text, $listed, $valid), $counts + $late];
    }

    // ---------------------------------------------------------------------
    // Early conditions
    // ---------------------------------------------------------------------

    /**
     * Pairs the early conditions' tags in the template as written (the renderer fills
     * them everywhere, comments included) and reports the ones that don't pair. Says
     * which early conditions the template has: by key (TemplateProfile::conditionKey()),
     * in the order the profile lists them, which is the order the renderer settles
     * them in, each with its first tag's name and whether that name is the key's "on".
     *
     * @return array<string, array{0: string, 1: bool}>
     */
    private function pairEarlyConditions(): array
    {
        $byName = [];
        $named  = [];
        foreach ($this->scan->tokens as $i => $token) {
            if ($token->block === ScannedToken::IF && $this->profile->isEarlyCondition($token->name)) {
                $byName[$token->name][$i] = $token;
                [$key, $on] = $this->profile->conditionKey($token->name);
                $named[$key] ??= [$token->name, $on];
            }
        }
        foreach ($byName as $tags) {
            array_push($this->earlySpans, ...$this->pair($tags, true));
        }

        $keys = [];
        foreach ($this->profile->earlyConditions as $name) {
            $key = $this->profile->conditionKey($name)[0];
            if (isset($named[$key])) {
                $keys[$key] = $named[$key];
            }
        }
        return $keys;
    }

    /**
     * An early condition's tag the renderer left in this text: mostly its partner went
     * with a block it crosses (reportEarlyCrossings() says which; leftoverExplained()
     * words the other ways it happens, once it's mapped back). Like a stray tag, it's on the
     * page wherever it is but in a comment (in an attribute or a script it's broken
     * text there), or inside a block and its own opposite, which never shows
     * (findImpossible()). One that doesn't pair as written was reported there
     * (withoutExplainedLeftovers()).
     */
    private function reportEarlyLeftovers(): void
    {
        foreach ($this->scan->tokens as $token) {
            if ($token->block !== ScannedToken::IF || !$this->profile->isEarlyCondition($token->name)
                || $token->where === ScannedToken::IN_COMMENT || $this->isImpossibleAt($token->offset)) {
                continue;
            }
            $this->add(Finding::PROBLEM, 'early_left', sprintf(
                '%s loses its %s to a block it crosses, so this tag shows on your page.',
                $token->raw,
                $token->kind === ScannedToken::OPEN ? $token->closeTag() : $token->openTag(),
            ), null, $token->offset, $token->raw);
        }
    }

    /**
     * A leftover early tag found in a settled text (mapped back onto the template),
     * told the way the renderer came to leave it in that way (settle()'s notes): its
     * block crossed another at the first one's turn, so its partner went with it;
     * otherwise it never had a partner (one a cut puts together is PieceCheck's).
     * Anything else as it is. A tag is known by where it starts: a cut takes a whole
     * tag whole or not at all.
     *
     * @param array{crossings: array<string, array{0: int, 1: int, 2: string, 3: string}>, crossed: array<int, true>, pieced: list<array{0: int, 1: int, 2: string}>, spent: list<string>} $notes
     */
    private static function leftoverExplained(Finding $finding, array $notes): Finding
    {
        if ($finding->code !== 'early_left' || $finding->offset === null || isset($notes['crossed'][$finding->offset])) {
            return $finding;
        }
        $tag  = $finding->seenText();
        $name = (string) preg_replace('/^\{\/?if_(.*)\}$/', '$1', $tag);
        return $finding->withMessage(str_starts_with($tag, '{/')
            ? sprintf('%s has no {if_%s} before it, so this tag shows on your page.', $tag, $name)
            : sprintf('%s has no {/if_%s} after it, so this tag shows on your page.', $tag, $name));
    }

    /**
     * Early blocks that cross, as the renderer meets them: at the turn of the first of
     * the two, after every cut before it (settle()), so a crossing a cut makes counts
     * and one a cut mends doesn't. Each pair once, on the one that starts inside, for
     * every way it happens in. Out of some of the ways only ($short), the crossings as
     * written count too: one that only happens in a way not tried may be among them.
     *
     * @param list<array{0: string, 1: OffsetMap, 2: array{crossings: array<string, array{0: int, 1: int, 2: string, 3: string}>, crossed: array<int, true>, pieced: list<array{0: int, 1: int, 2: string}>, spent: list<string>}}> $drawn
     */
    private function reportEarlyCrossings(array $drawn, string $source, bool $short): void
    {
        if ($short) {
            $this->reportCrossings($this->earlySpans);
        }
        $said = [];
        foreach ($this->findings as $finding) {
            $said[$finding->code . "\n" . $finding->offset . "\n" . $finding->message] = true;
        }
        foreach ($drawn as [, , $notes]) {
            foreach ($notes['crossings'] as [$start, $end, $inner, $outer]) {
                $message = sprintf(
                    '{if_%s} starts inside {if_%s} but ends after it. Close {/if_%s} before {/if_%s}, or tags may show on your page.',
                    $inner,
                    $outer,
                    $inner,
                    $outer,
                );
                $id = "crossed\n" . $start . "\n" . $message;
                if (isset($said[$id])) {
                    continue;
                }
                $said[$id] = true;
                $this->add(Finding::CHECK, 'crossed', $message, null, $start, substr($source, $start, $end - $start));
            }
        }
    }

    /**
     * These findings without leftover early tags of a condition whose tags this
     * template's own pairing already reported (stray, unclosed or nested).
     *
     * @param list<Finding> $findings
     * @return list<Finding>
     */
    private function withoutExplainedLeftovers(array $findings): array
    {
        $name   = static fn(string $tag): string => (string) preg_replace('/^\{\/?if_(.*)\}$/', '$1', $tag);
        $broken = [];
        foreach ($this->findings as $finding) {
            if (in_array($finding->code, ['stray_close', 'unclosed', 'nested_same'], true)) {
                $broken[$name($finding->text)] = true;
            }
        }
        return array_values(array_filter(
            $findings,
            static fn(Finding $finding): bool => $finding->code !== 'early_left' || !isset($broken[$name($finding->text)]),
        ));
    }

    /**
     * Every way the early conditions can come out, as [key => on]: every combination
     * up to MAX_EARLY of them; past that, all on, all off, and each one flipped from
     * those (and true for "short").
     *
     * @param list<string> $keys
     * @return array{0: list<array<string, bool>>, 1: bool}
     */
    private static function earlyStates(array $keys): array
    {
        if ($keys === []) {
            return [[[]], false];
        }
        if (count($keys) <= self::MAX_EARLY) {
            // All on and all off first, then the ways nearest them: a long template may
            // only get to the first few (checkProfile()).
            $states   = self::allStates($keys);
            $distance = static fn(array $state): int => min(count(array_filter($state)), count($state) - count(array_filter($state)));
            usort($states, static fn(array $a, array $b): int => $distance($a) <=> $distance($b));
            return [$states, false];
        }
        $states = [array_fill_keys($keys, true), array_fill_keys($keys, false)];
        foreach ($keys as $key) {
            $states[] = [$key => false] + array_fill_keys($keys, true);
            $states[] = [$key => true] + array_fill_keys($keys, false);
        }
        // In the keys' own order, as settle() takes them.
        foreach ($states as $s => $state) {
            $states[$s] = array_merge(array_fill_keys($keys, false), $state);
        }
        return [$states, true];
    }

    /**
     * Every combination of on and off for these keys.
     *
     * @param list<string> $keys
     * @return list<array<string, bool>>
     */
    private static function allStates(array $keys): array
    {
        $states = [];
        for ($mask = 0; $mask < (1 << count($keys)); $mask++) {
            $state = [];
            foreach ($keys as $bit => $key) {
                $state[$key] = ($mask & (1 << $bit)) !== 0;
            }
            $states[] = $state;
        }
        return $states;
    }

    /**
     * The template as the renderer has it once the early conditions come out this way,
     * one by one in the profile's order (the renderer's): one that's off loses its
     * blocks (the first closing tag after each opening tag, as a lazy pattern finds
     * them), one that's on loses its tags (only paired ones, as the engine does; every
     * one, for a condition the renderer removes with str_replace(), which also goes
     * together with its opposite, the off one first).
     *
     * In the profile's view (TemplateView), the conditions it never has on are off, and
     * its own condition's turn comes after the renderer's list has taken the loop's
     * first whole block: that block's body goes and its tags stay, so it's still the
     * loop's first block, unless the view's condition takes it out with the rest. Then
     * the conditions it always has on take their turn, on.
     *
     * With notes on how it went, all at offsets as written: the blocks that cross at
     * the turn of the first of them (crossings, by inner and outer opening tag: where
     * the inner one is, and both names), every tag of those blocks (crossed), the
     * first thing each turn puts together or breaks up (PieceCheck), if it does
     * (pieced: [start, end, message]), when there's a budget to walk it with, and the
     * view's loop if its condition took the list's block out (spent).
     *
     * @param array<string, bool> $state
     * @return array{0: string, 1: OffsetMap, 2: array{crossings: array<string, array{0: int, 1: int, 2: string, 3: string}>, crossed: array<int, true>, pieced: list<array{0: int, 1: int, 2: string}>, spent: list<string>}}
     */
    private static function settle(TemplateProfile $profile, PieceCheck $pieces, string $text, array $state, ?WorkBudget $budget): array
    {
        $map   = OffsetMap::identity(strlen($text));
        $notes = ['crossings' => [], 'crossed' => [], 'pieced' => [], 'spent' => []];
        $view  = $profile->inView($state) ? $profile->view : null;
        $order = $profile->earlyConditions;
        if ($view !== null) {
            foreach ($view->off as $off) {
                [$key, $isKey] = $profile->conditionKey($off);
                if (array_key_exists($key, $state)) {
                    $state[$key] = !$isKey;
                }
            }
            $viewKey = $profile->conditionKey($view->condition)[0];
            $last    = array_values(array_filter($order, static fn(string $name): bool => $profile->conditionKey($name)[0] === $viewKey));
            $after   = [];
            foreach ($view->on as $on) {
                [$key, $isKey] = $profile->conditionKey($on);
                $state[$key]   = $isKey;
                array_push($after, $on, ...array_filter([$profile->opposite($on)]));
            }
            // null: the list's turn.
            $order = [...array_values(array_diff($order, $last)), null, ...$last, ...$after];
        }
        $value = static fn(string $name): ?bool => $profile->conditionIn($name, $state);
        $list  = null;
        $done = [];
        foreach ($order as $name) {
            if ($name === null) {
                $block = $view?->firstBlock($text);
                if ($block !== null) {
                    $list = [$map->toSource($block[0]), $map->toSource($block[1] - 1)];
                    [$text, $map] = $map->cut($text, [[$block[2], $block[3]]]);
                }
                continue;
            }
            if (isset($done[$name]) || $value($name) === null) {
                continue;
            }
            // One the renderer strips with str_replace() goes with its opposite, the off
            // one's blocks first (MembersTemplateRenderer); any other goes by itself, in
            // the renderer's order, as TemplateEngine::conditionals() takes them.
            $names    = [$name];
            $opposite = $profile->opposite($name);
            if ($profile->isLoose($name) && $opposite !== null && in_array($opposite, $order, true)) {
                $names = $value($name) ? [$opposite, $name] : [$name, $opposite];
            }
            foreach ($names as $each) {
                $done[$each] = true;
                $blocks      = self::blockRanges($text, $each, false);
                if (self::holdsTags($text, $each, $blocks)) {
                    $later = array_filter($profile->earlyConditions, static fn(string $other): bool => !isset($done[$other]) && $value($other) !== null);
                    self::noteCrossings($text, $map, $each, $blocks, $later, $notes);
                }
                if (!$value($each)) {
                    $cuts = $blocks;
                } elseif ($profile->isLoose($each)) {
                    $cuts = self::tagRanges($text, $each);
                } else {
                    $open  = strlen('{if_' . $each . '}');
                    $close = strlen('{/if_' . $each . '}');
                    $cuts  = [];
                    foreach ($blocks as [$start, $end]) {
                        $cuts[] = [$start, $start + $open];
                        $cuts[] = [$end - $close, $end];
                    }
                }
                if ($budget !== null) {
                    $budget->pieces -= strlen($text);
                    $hit = $pieces->afterCuts($text, $cuts, '{if_' . $each . '}');
                    if ($hit !== null) {
                        $notes['pieced'][] = self::hitMapped($hit, $map);
                    }
                }
                [$text, $map] = $map->cut($text, $cuts);
            }
        }
        if ($view !== null && $list !== null && !($map->keeps($list[0]) && $map->keeps($list[1]))) {
            $notes['spent'][] = $view->loop;
        }
        return [$text, $map, $notes];
    }

    /**
     * The blocks of one early condition, at its turn, that cross a block of one whose
     * turn is still to come, both paired the way a lazy pattern pairs them in the text
     * as it is then (settle()'s notes).
     *
     * @param list<array{0: int, 1: int}> $blocks this condition's blocks, whole
     * @param array<int, string>          $later
     * @param array{crossings: array<string, array{0: int, 1: int, 2: string, 3: string}>, crossed: array<int, true>, pieced: list<array{0: int, 1: int, 2: string}>, spent: list<string>} $notes
     */
    private static function noteCrossings(string $text, OffsetMap $map, string $name, array $blocks, array $later, array &$notes): void
    {
        // [where it opens, where its closing tag starts]: in order, and apart.
        $mine = array_map(static fn(array $block): array => [$block[0], $block[1] - strlen('{/if_' . $name . '}')], $blocks);
        $last = count($mine) - 1;
        foreach ($later as $other) {
            // The block of mine each of their tags is in, if any: both only move on.
            $atOpen  = 0;
            $atClose = 0;
            foreach (self::lazyPairs($text, $other) as $theirs) {
                while ($atOpen <= $last && $mine[$atOpen][1] < $theirs[0]) {
                    $atOpen++;
                }
                if ($atOpen <= $last && $mine[$atOpen][0] < $theirs[0] && $mine[$atOpen][1] < $theirs[1]) {
                    self::noteCrossing($map, $theirs, $other, $mine[$atOpen], $name, $notes);
                }
                while ($atClose <= $last && $mine[$atClose][1] < $theirs[1]) {
                    $atClose++;
                }
                if ($atClose <= $last && $theirs[0] < $mine[$atClose][0] && $mine[$atClose][0] < $theirs[1]) {
                    self::noteCrossing($map, $mine[$atClose], $name, $theirs, $other, $notes);
                }
            }
        }
    }

    /**
     * Whether any of these blocks has a condition's tag inside it: without one, none
     * of them can cross anything.
     *
     * @param list<array{0: int, 1: int}> $blocks
     */
    private static function holdsTags(string $text, string $name, array $blocks): bool
    {
        $open  = strlen('{if_' . $name . '}');
        $close = strlen('{/if_' . $name . '}');
        foreach ($blocks as [$start, $end]) {
            $at = strpos($text, 'if_', $start + $open);
            if ($at !== false && $at < $end - $close) {
                return true;
            }
        }
        return false;
    }

    /**
     * One crossing for settle()'s notes: the block that starts inside the other, and
     * that other, each as [where it opens, where its closing tag starts] with its name.
     *
     * @param array{0: int, 1: int} $inner
     * @param array{0: int, 1: int} $outer
     * @param array{crossings: array<string, array{0: int, 1: int, 2: string, 3: string}>, crossed: array<int, true>, pieced: list<array{0: int, 1: int, 2: string}>, spent: list<string>} $notes
     */
    private static function noteCrossing(OffsetMap $map, array $inner, string $innerName, array $outer, string $outerName, array &$notes): void
    {
        $start = $map->toSource($inner[0]);
        $end   = $map->toSource($inner[0] + strlen('{if_' . $innerName . '}') - 1) + 1;
        $notes['crossings'][$start . "\n" . $map->toSource($outer[0])] = [$start, $end, $innerName, $outerName];
        foreach ([...$inner, ...$outer] as $at) {
            $notes['crossed'][$map->toSource($at)] = true;
        }
    }

    /**
     * Each {if_x}...{/if_x} the way a lazy pattern finds them (blockRanges()), as
     * [where it opens, where its closing tag starts].
     *
     * @return list<array{0: int, 1: int}>
     */
    private static function lazyPairs(string $text, string $name): array
    {
        $open  = '{if_' . $name . '}';
        $close = '{/if_' . $name . '}';
        $pairs = [];
        $at    = strpos($text, $open);
        while ($at !== false) {
            $end = strpos($text, $close, $at + strlen($open));
            if ($end === false) {
                break;
            }
            $pairs[] = [$at, $end];
            $at      = strpos($text, $open, $end + strlen($close));
        }
        return $pairs;
    }

    /**
     * Each {if_x}...{/if_x} the way a lazy pattern finds them: whole, or just their two
     * tags.
     *
     * @return list<array{0: int, 1: int}>
     */
    private static function blockRanges(string $text, string $name, bool $tagsOnly): array
    {
        $open  = '{if_' . $name . '}';
        $close = '{/if_' . $name . '}';
        if (preg_match_all('/' . preg_quote($open, '/') . '.*?' . preg_quote($close, '/') . '/s', $text, $matches, PREG_OFFSET_CAPTURE) === 0) {
            return [];
        }
        $ranges = [];
        foreach ($matches[0] as [$found, $start]) {
            $end = $start + strlen($found);
            if ($tagsOnly) {
                $ranges[] = [$start, $start + strlen($open)];
                $ranges[] = [$end - strlen($close), $end];
            } else {
                $ranges[] = [$start, $end];
            }
        }
        return $ranges;
    }

    /**
     * Every {if_x} and {/if_x}, paired or not.
     *
     * @return list<array{0: int, 1: int}>
     */
    private static function tagRanges(string $text, string $name): array
    {
        $ranges = [];
        foreach (['{if_' . $name . '}', '{/if_' . $name . '}'] as $tag) {
            for ($at = strpos($text, $tag); $at !== false; $at = strpos($text, $tag, $at + 1)) {
                $ranges[] = [$at, $at + strlen($tag)];
            }
        }
        return $ranges;
    }

    /**
     * A loop that picks the mode, inside an early block: some ways the template is
     * drawn one way, other ways another. A Check on the first one, as written, saying
     * which ways leave none of that mode's loops (when()).
     *
     * @param array<int, array<string, bool>>          $states the ways checked
     * @param array<int, string>                       $modes  the mode each of them was drawn in
     * @param array<string, array{0: string, 1: bool}> $keys   see pairEarlyConditions()
     */
    private function reportModeDepends(array $states, array $modes, array $keys, bool $every): void
    {
        $around = $this->around(array_map(static fn(array $span): array => [$span[0], $span[1], $span[0]], $this->earlySpans));
        foreach ($this->scan->tokens as $i => $token) {
            if ($token->block !== ScannedToken::EACH || $token->kind !== ScannedToken::OPEN || ($around[$i] ?? []) === []) {
                continue;
            }
            foreach ($this->profile->modes as $mode) {
                $without = array_keys(array_filter($modes, static fn(string $name): bool => $name !== $mode->name));
                if (!in_array($token->name, $mode->triggers, true) || $without === [] || count($without) === count($modes)) {
                    continue;
                }
                $outer = end($around[$i]);
                $this->add(Finding::CHECK, 'mode_depends', sprintf(
                    '%s is inside %s. %s, so Luster draws it a different way. Keep %s...%s outside %s.',
                    $token->raw,
                    $outer->raw,
                    self::prefixed(self::when($without, array_keys($states), $states, $keys, $every), 'the template has no ' . $token->raw . ' left'),
                    $token->raw,
                    $token->closeTag(),
                    $outer->raw,
                ), null, $token->offset, $token->raw);
                return;
            }
        }
    }

    /**
     * The findings of every way the early conditions come out, as one list. One found
     * only some of the ways its spot is left in says when. A way whose looks were cut
     * short ($partial) only counts where the finding was found: missing there, it may
     * just not have been looked for.
     *
     * @param array<int, list<Finding>>                 $found   by state, at offsets as written
     * @param array<int, OffsetMap>                     $maps    by state
     * @param array<int, array<string, bool>>           $states  the ways checked
     * @param array<string, array{0: string, 1: bool}>  $keys    see pairEarlyConditions()
     * @param array<int, true>                          $partial by state
     * @param bool                                      $every   whether every way was checked (when())
     * @param array<int, true>                          $empty   by state: the ways that list nothing, where
     *                                                           nothing is needed, so a need isn't said of them
     * @return list<Finding>
     */
    private static function merged(array $found, array $maps, array $states, array $keys, array $partial, bool $every, array $empty = []): array
    {
        $all = [];
        foreach ($found as $s => $list) {
            foreach ($list as $finding) {
                // A token's Tip is given once, on its first use in any of them.
                $id = $finding->code === 'token_tip'
                    ? "tip\n" . $finding->text
                    : implode("\n", [$finding->level, $finding->code, (string) $finding->offset, $finding->message]);
                if (!isset($all[$id]) || ($finding->code === 'token_tip' && $finding->offset < $all[$id]['finding']->offset)) {
                    $all[$id]['finding'] = $finding;
                }
                $all[$id]['states'][$s] = true;
            }
        }

        $result = [];
        foreach ($all as $entry) {
            $finding = $entry['finding'];
            // The HTML Tip is about the checking (the work runs out partway), not the template.
            if (count($states) > 1 && $finding->code !== 'token_tip' && $finding->code !== 'html_branch_limit') {
                $where = [];
                foreach (array_keys($states) as $s) {
                    if (isset($empty[$s]) && str_starts_with($finding->code, 'needs:')) {
                        continue;
                    }
                    $kept = $finding->offset === null || $maps[$s]->keeps($finding->offset);
                    if ($kept && (!isset($partial[$s]) || isset($entry['states'][$s]))) {
                        $where[] = $s;
                    }
                }
                $in = array_keys($entry['states']);
                sort($in);
                if (count($in) < count($where)) {
                    $finding = $finding->withMessage(self::prefixed(self::when($in, $where, $states, $keys, $every), $finding->message));
                }
            }
            $result[] = $finding;
        }
        return $result;
    }

    /**
     * "When {if_show_search} is off, ": the ways ($in) a finding is found, out of the
     * ways that leave its spot in ($where), in the template's own words: one condition,
     * or two together, or else just that it depends. Only when $every way was checked:
     * out of some of them, a condition that matches may not be the one that counts.
     *
     * @param list<int>                                $in
     * @param list<int>                                $where
     * @param array<int, array<string, bool>>          $states
     * @param array<string, array{0: string, 1: bool}> $keys
     */
    private static function when(array $in, array $where, array $states, array $keys, bool $every): string
    {
        $matches = static fn(callable $test): bool
            => array_values(array_filter($where, static fn(int $s): bool => $test($states[$s]))) === $in;
        $say = static fn(string $key, bool $value): string
            => '{if_' . $keys[$key][0] . '} is ' . ($value === $keys[$key][1] ? 'on' : 'off');

        $names = array_keys($keys);
        foreach ($every ? $names : [] as $key) {
            foreach ([true, false] as $value) {
                if ($matches(static fn(array $state): bool => $state[$key] === $value)) {
                    return 'When ' . $say($key, $value) . ', ';
                }
            }
        }
        foreach ($every ? $names : [] as $i => $a) {
            foreach (array_slice($names, $i + 1) as $b) {
                foreach ([[true, true], [true, false], [false, true], [false, false]] as [$va, $vb]) {
                    if ($matches(static fn(array $state): bool => $state[$a] === $va && $state[$b] === $vb)) {
                        return 'When ' . $say($a, $va) . ' and ' . $say($b, $vb) . ', ';
                    }
                }
            }
        }
        if (count($names) > self::MAX_EARLY) {
            return 'Sometimes, ';
        }
        $tags = array_map(static fn(string $key): string => '{if_' . $keys[$key][0] . '}', $names);
        $last = array_pop($tags);
        return 'Sometimes (it depends on ' . ($tags === [] ? $last : implode(', ', $tags) . ' and ' . $last) . '), ';
    }

    /** A message with "When ... , " in front, its first word in lower case unless it's a name. */
    private static function prefixed(string $when, string $message): string
    {
        if (preg_match('/^(?:Luster|PHP)\b/', $message) !== 1) {
            $message = lcfirst($message);
        }
        return $when . $message;
    }

    // ---------------------------------------------------------------------
    // Loops
    // ---------------------------------------------------------------------

    /**
     * Pairs the tags of every loop the renderer fills in this mode. A loop that only
     * works inside another is paired from the tags inside that loop's blocks, so its
     * parent is paired first; in a mode that doesn't fill the parent, it works
     * anywhere (Codes: {each_code} inside {each_size_group}, or alone). Records which
     * tags are live; a once-only loop's blocks after its first are dead (reportDeadBlocks()).
     */
    private function pairLoops(): void
    {
        $waiting = array_values(array_filter(
            $this->mode->loops,
            fn(string $name): bool => isset($this->profile->loops[$name]),
        ));

        // Each pass pairs the loops whose parent is done; a chain of parents takes one
        // pass per step, and a parent that's never filled leaves its children unpaired.
        $passes = count($waiting) + 1;
        for ($pass = 0; $pass < $passes && $waiting !== []; $pass++) {
            $stillWaiting = [];
            foreach ($waiting as $name) {
                $parent = $this->parentOf($name);
                if ($parent !== null && !isset($this->loopSpans[$parent])) {
                    $stillWaiting[] = $name;
                    continue;
                }
                $this->pairLoop($name, $parent);
            }
            $waiting = $stillWaiting;
        }
    }

    /** The loop this one has to be inside in this mode, or null. */
    private function parentOf(string $loop): ?string
    {
        $parent = $this->profile->loops[$loop]->parent;
        return $parent !== null && in_array($parent, $this->mode->loops, true) ? $parent : null;
    }

    private function pairLoop(string $name, ?string $parent): void
    {
        $tags = [];
        foreach ($this->scan->tokens as $i => $token) {
            if ($token->block !== ScannedToken::EACH || $token->name !== $name || isset($this->settled[$token->blockKey()])) {
                continue;
            }
            if ($parent !== null && !$this->isInside($token->offset, $this->loopSpans[$parent])) {
                continue;
            }
            $tags[$i] = $token;
            $this->live[$i] = true;
        }

        $spans = $this->pair($tags, false);
        // A once-only loop fills its first block only, and none once a view's list took it.
        $keep = in_array($name, $this->spent, true) ? 0 : ($this->profile->loops[$name]->once ? 1 : count($spans));
        if (count($spans) > $keep) {
            $indexOf = [];
            foreach ($tags as $i => $token) {
                $indexOf[$token->offset] = $i;
            }
            foreach (array_slice($spans, $keep) as [$open, $close]) {
                $this->deadSpans[] = [$open, $close, $indexOf[$open->offset]];
            }
            $spans = array_slice($spans, 0, $keep);
        }
        $this->loopSpans[$name] = $spans;
    }

    /**
     * What taking out every block of the loops this mode fills does, as the renderer's
     * loops with no rows do it: one loop after another, in the profile's order, each
     * one's blocks at once (a child's go with its parent's). The first thing that puts
     * together or breaks up (PieceCheck::afterCuts()), mapped through $map to the
     * template, or null; and the blocks taken out, as [start, end) ranges here.
     *
     * @return array{0: array{0: int, 1: int, 2: string}|null, 1: list<array{0: int, 1: int}>}
     */
    private function withoutLoops(PieceCheck $pieces, OffsetMap $map): array
    {
        $all = [];
        foreach ($this->loopSpans as $name => $spans) {
            foreach ($spans as [$open, $close]) {
                $all[] = [$open->offset, $close->offset + $close->length(), $name];
            }
        }
        $outer = array_filter($all, static function (array $block) use ($all): bool {
            foreach ($all as $other) {
                if ($other !== $block && $other[0] <= $block[0] && $block[1] <= $other[1]) {
                    return false;
                }
            }
            return true;
        });

        $text = $this->text;
        $gone = [];
        foreach (array_keys($this->profile->loops) as $name) {
            $earlier = $gone;
            $cuts    = [];
            foreach ($outer as [$start, $end, $loop]) {
                if ($loop !== $name) {
                    continue;
                }
                // Where it is once the earlier loops' blocks are gone.
                $before = 0;
                foreach ($earlier as [$from, $to]) {
                    $before += $to <= $start ? $to - $from : 0;
                }
                $cuts[] = [$start - $before, $end - $before];
                $gone[] = [$start, $end];
            }
            if ($cuts === []) {
                continue;
            }
            $hit = $pieces->afterCuts($text, $cuts, '{each_' . $name . '}');
            if ($hit !== null) {
                return [self::hitMapped($hit, $map), []];
            }
            [$text, $map] = $map->cut($text, $cuts);
        }
        return [null, array_map(static fn(array $block): array => [$block[0], $block[1]], array_values($gone))];
    }

    /**
     * A once-only loop fills its first block, wherever it is, and leaves the rest as
     * typed (all of them, once a view's list took the first): reported where they can
     * show.
     */
    private function reportDeadBlocks(): void
    {
        foreach ($this->deadSpans as [$open, $close, $i]) {
            if (!$this->canShow($i, $open)) {
                continue;
            }
            $this->add(Finding::PROBLEM, 'second_loop', sprintf(
                'Only the first %s...%s is filled. This second one shows on your page exactly as typed.',
                $open->raw,
                $close->raw,
            ), null, $open->offset, $open->raw);
        }
    }

    /**
     * Whether these blocks can all be left in at once (none is inside its own opposite).
     *
     * @param list<array{0: string, 1: bool, 2?: ScannedToken}> $around
     */
    private static function consistent(array $around): bool
    {
        $seen = [];
        foreach ($around as [$key, $on]) {
            if (isset($seen[$key]) && $seen[$key] !== $on) {
                return false;
            }
            $seen[$key] = $on;
        }
        return true;
    }

    /** @param list<array{0: ScannedToken, 1: ScannedToken}> $spans */
    private function isInside(int $offset, array $spans): bool
    {
        foreach ($spans as [$open, $close]) {
            if ($offset >= $open->offset + $open->length() && $offset < $close->offset) {
                return true;
            }
        }
        return false;
    }

    /**
     * For every token, the live loops around it (and whether it's in a once-only
     * loop's ignored block).
     */
    private function findEnclosingLoops(): void
    {
        $spans = [];
        foreach ($this->loopSpans as $name => $list) {
            foreach ($list as [$open, $close]) {
                $spans[] = [$open, $close, $name];
            }
        }
        foreach ($this->deadSpans as [$open, $close]) {
            $spans[] = [$open, $close, null];
        }

        foreach ($this->around($spans) as $i => $names) {
            $loops = [];
            foreach ($names as $name) {
                if ($name === null) {
                    $this->inDeadSpan[$i] = true;
                } else {
                    $loops[] = $name;
                }
            }
            $this->enclosing[$i] = $loops;
        }
    }

    /**
     * For every token, the blocks around it, outer before inner: what's given with each
     * block, for the blocks whose inside (after its opening tag, before its closing tag)
     * holds the token. A sweep in offset order, so it stays quick with thousands of
     * tokens.
     *
     * @template T
     * @param list<array{0: ScannedToken, 1: ScannedToken, 2: T}> $spans
     * @return array<int, list<T>> by the token's index, for every token
     */
    private function around(array $spans): array
    {
        usort($spans, static fn(array $a, array $b): int => $a[0]->offset <=> $b[0]->offset);

        $result = [];
        $next   = 0;
        $active = [];
        $count  = count($spans);
        foreach ($this->scan->tokens as $i => $token) {
            while ($next < $count && $spans[$next][0]->offset + $spans[$next][0]->length() <= $token->offset) {
                $active[] = $spans[$next];
                $next++;
            }
            $active = array_values(array_filter($active, static fn(array $span): bool => $span[1]->offset > $token->offset));
            $result[$i] = array_map(static fn(array $span): mixed => $span[2], $active);
        }
        return $result;
    }

    // ---------------------------------------------------------------------
    // Tokens: is each one filled where it is?
    // ---------------------------------------------------------------------

    /** A condition's tags are live where they're decided (conditionIsFilled()); early ones already are. */
    private function markLiveConditions(): void
    {
        foreach ($this->scan->tokens as $i => $token) {
            if ($token->block === ScannedToken::IF && !isset($this->settled[$token->blockKey()]) && $this->conditionIsFilled($i, $token)) {
                $this->live[$i] = true;
            }
        }
    }

    /**
     * Reports what can show as typed: values that aren't filled where they are, and
     * block tags that aren't live there (their tags are text). One finding per block,
     * on its opening tag; a closing tag gets one only when no opening tag of the same
     * block was reported before it. Nothing is reported where nobody sees it, or for
     * blocks settled before this text (their leftovers were reported as written),
     * except a tag their removal left that a comment hid until now (without()).
     */
    private function checkTokens(): void
    {
        /** @var array<string, int> $reportedOpeners reported opening tags per block not yet matched by a closing tag */
        $reportedOpeners = [];

        foreach ($this->scan->tokens as $i => $token) {
            if ($token->block === null) {
                $this->checkValue($i, $token);
                continue;
            }
            if (isset($this->left[$token->offset])) {
                if (!$this->canShow($i, $token)) {
                    $this->hidden[$token->offset] = $token;
                } elseif ($token->kind === ScannedToken::OPEN) {
                    $this->reportUnclosed($token, $token->block === ScannedToken::IF);
                } else {
                    $this->reportStray($token, $token->block === ScannedToken::IF);
                }
                continue;
            }
            if (($this->live[$i] ?? false) || isset($this->settled[$token->blockKey()])) {
                continue;
            }
            $key = $token->blockKey();
            if ($token->kind === ScannedToken::CLOSE && ($reportedOpeners[$key] ?? 0) > 0) {
                $reportedOpeners[$key]--;
                continue;
            }
            if (!$this->canShow($i, $token)) {
                continue;
            }
            // CSS and scripts have braces of their own; only names Luster knows count there.
            if ($token->where === ScannedToken::IN_CODE && !$this->isKnownBlock($token)) {
                continue;
            }
            if ($token->kind === ScannedToken::OPEN) {
                $reportedOpeners[$key] = ($reportedOpeners[$key] ?? 0) + 1;
            }
            $this->reportUnfilledBlockTag($i, $token);
        }
    }

    /**
     * Whether a token can be seen on the page: not in a comment, not in a once-only
     * loop's ignored block (that block has a finding of its own), not inside a block
     * and its own opposite.
     */
    private function canShow(int $i, ScannedToken $token): bool
    {
        return $token->where !== ScannedToken::IN_COMMENT
            && !($this->inDeadSpan[$i] ?? false)
            && !($this->impossible[$i] ?? false);
    }

    /** Whether this template has the condition or loop a block tag names, anywhere. */
    private function isKnownBlock(ScannedToken $token): bool
    {
        if ($token->block === ScannedToken::EACH) {
            return isset($this->profile->loops[$token->name]);
        }
        return $this->profile->isPageCondition($token->name)
            || $this->profile->loopsDecidingCondition($token->name) !== [];
    }

    private function checkValue(int $i, ScannedToken $token): void
    {
        $name     = $token->name;
        $loops    = $this->profile->loopsFillingValue($name);
        $isPage   = $this->profile->isPageValue($name);
        $enclosed = $this->enclosedBy($i, $loops);

        if (($isPage && ($this->mode->pageTokens || $this->profile->isEarlyValue($name))) || $enclosed) {
            $this->filledValues[$i] = true;
            return;
        }
        if (!$this->canShow($i, $token)) {
            return;
        }
        if ($isPage) {
            $this->add(Finding::PROBLEM, 'page_token_mode', sprintf(
                '%s is only filled %s, so here it shows on your page exactly as typed.',
                $token->raw,
                $this->pageTokensOnlyWhen(),
            ), null, $token->offset, $token->raw);
            return;
        }
        if ($loops !== []) {
            $this->add(Finding::PROBLEM, 'outside_loop', sprintf(
                '%s is only filled inside %s, so here it shows on your page exactly as typed.',
                $token->raw,
                $this->loopList($loops),
            ), null, $token->offset, $token->raw);
            return;
        }
        // CSS and scripts have braces of their own; only tokens Luster knows count there.
        if ($token->where === ScannedToken::IN_CODE) {
            return;
        }
        $this->add(
            Finding::PROBLEM,
            'unknown_token',
            sprintf("Luster doesn't fill %s in this template, so it shows on your page exactly as typed.", $token->raw),
            null,
            $token->offset,
            $token->raw,
        );
    }

    /** Whether a condition's tag is decided where it is: a page condition in a mode that fills them, or a row condition inside its loop. */
    private function conditionIsFilled(int $i, ScannedToken $token): bool
    {
        if ($this->profile->isPageCondition($token->name) && ($this->mode->pageTokens || $this->profile->isEarlyCondition($token->name))) {
            return true;
        }
        return $this->enclosedBy($i, $this->profile->loopsDecidingCondition($token->name));
    }

    /**
     * Whether a token is inside one of these loops, or the whole template is one of
     * their rows (Members without {each_member}).
     *
     * @param list<string> $loops
     */
    private function enclosedBy(int $i, array $loops): bool
    {
        if ($this->mode->rowOf !== null && in_array($this->mode->rowOf, $loops, true)) {
            return true;
        }
        return array_intersect($loops, $this->enclosing[$i] ?? []) !== [];
    }

    private function reportUnfilledBlockTag(int $i, ScannedToken $token): void
    {
        $isIf   = $token->block === ScannedToken::IF;
        $tag    = $token->raw;
        // What happens to the text inside, for the end of each message.
        $result = $token->kind === ScannedToken::CLOSE
            ? 'so it shows on your page exactly as typed.'
            : ($isIf
                ? 'so here it never hides anything, and its tags show on your page exactly as typed.'
                : "so here it doesn't repeat anything, and its tags show on your page exactly as typed.");

        if ($isIf) {
            $loops = $this->profile->loopsDecidingCondition($token->name);
            if ($this->profile->isPageCondition($token->name)) {
                $this->add(Finding::PROBLEM, 'page_token_mode', sprintf('%s only works %s, %s', $tag, $this->pageTokensOnlyWhen(), $result), null, $token->offset, $tag);
                return;
            }
            if ($loops !== []) {
                $this->add(Finding::PROBLEM, 'outside_loop', sprintf('%s only works inside %s, %s', $tag, $this->loopList($loops), $result), null, $token->offset, $tag);
                return;
            }
            $this->add(Finding::PROBLEM, 'unknown_block', sprintf("Luster doesn't know %s in this template, %s", $tag, $result), null, $token->offset, $tag);
            return;
        }

        $loop = $this->profile->loops[$token->name] ?? null;
        if ($loop === null) {
            $this->add(Finding::PROBLEM, 'unknown_block', sprintf("Luster doesn't know %s in this template, %s", $tag, $result), null, $token->offset, $tag);
            return;
        }
        if (!in_array($token->name, $this->mode->loops, true)) {
            $this->add(Finding::PROBLEM, 'loop_mode', sprintf('%s %s, %s', $tag, $this->loopModeReason($token->name), $result), null, $token->offset, $tag);
            return;
        }
        // In this mode, but its parent loop isn't around it.
        $this->add(Finding::PROBLEM, 'outside_loop', sprintf('%s only works inside %s, %s', $tag, $this->loopList([(string) $loop->parent]), $result), null, $token->offset, $tag);
    }

    /** "when the template has an {each_member} loop", from the mode, for page tokens it doesn't fill. */
    private function pageTokensOnlyWhen(): string
    {
        return $this->mode->pageTokensOnlyWhen !== '' ? $this->mode->pageTokensOnlyWhen : 'in another kind of template';
    }

    /** Why a loop this profile has isn't filled in the current mode. */
    private function loopModeReason(string $loop): string
    {
        foreach ($this->mode->triggers as $trigger) {
            if (str_contains($this->text, '{each_' . $trigger . '}')) {
                return "isn't filled in a template that uses {each_{$trigger}}";
            }
        }
        foreach ($this->profile->modes as $mode) {
            if ($mode->triggers !== [] && $mode->pattern === null && in_array($loop, $mode->loops, true)) {
                return 'only works in a template that also uses {each_' . $mode->triggers[0] . '}';
            }
        }
        return "isn't filled in this kind of template";
    }

    /**
     * "{each_member}...{/each_member}", or "{each_a}, {each_b} or {each_c}" for a
     * token several loops fill.
     *
     * @param list<string> $loops
     */
    private function loopList(array $loops): string
    {
        // The loops this mode fills say where to put it; the others would change the mode.
        $inMode = array_values(array_intersect($loops, $this->mode->loops));
        if ($inMode !== []) {
            $loops = $inMode;
        }
        if (count($loops) === 1) {
            return '{each_' . $loops[0] . '}...{/each_' . $loops[0] . '}';
        }
        $tags = array_map(static fn(string $loop): string => '{each_' . $loop . '}', $loops);
        $last = array_pop($tags);
        return implode(', ', $tags) . ' or ' . $last;
    }

    /**
     * "Did you mean...?" for the unknown tokens and blocks that made the list, from
     * each token as it was read (a finding's text may be a longer stretch of the
     * template: Finding::spanning()). Done after the list is cut at MAX_FINDINGS, so a
     * template full of typos only costs that many, and only while the suggestion work
     * lasts: past it, the rest go without, with a Tip.
     *
     * @param list<Finding> $findings
     * @return list<Finding>
     */
    private function withSuggestions(array $findings, WorkBudget $budget): array
    {
        $short = false;
        foreach ($findings as $i => $finding) {
            if ($finding->code !== 'unknown_token' && $finding->code !== 'unknown_block') {
                continue;
            }
            $raw = $finding->seenText();
            if (!array_key_exists($raw, $this->suggestions) && $budget->suggest <= 0) {
                $short = true;
                continue;
            }
            $findings[$i] = $finding->withSuggestion($this->suggest($raw, $budget));
        }
        if ($short) {
            $findings[] = new Finding(Finding::TIP, 'suggest_limit', "This template has a lot of tokens Luster doesn't know, "
                . 'so to keep the check quick, only the first ones get a "Did you mean" suggestion.');
        }
        return $findings;
    }

    /** Worked out once per token as read, however often it's repeated. */
    private function suggest(string $raw, WorkBudget $budget): ?string
    {
        if (!array_key_exists($raw, $this->suggestions)) {
            $this->known ??= $this->profile->knownTokens();
            $closest = Suggestions::closest($raw, $this->known, $budget);
            $this->suggestions[$raw] = $closest === null ? null : "Did you mean {$closest}?";
        }
        return $this->suggestions[$raw];
    }

    // ---------------------------------------------------------------------
    // Blocks: do the live tags pair up?
    // ---------------------------------------------------------------------

    /**
     * Pairs the live condition tags (loops were paired first), reports what doesn't
     * pair, then any two blocks that cross.
     */
    private function pairConditions(): void
    {
        $byBlock = [];
        foreach ($this->scan->tokens as $i => $token) {
            if ($token->block === ScannedToken::IF && ($this->live[$i] ?? false)) {
                $byBlock[$token->name][$i] = $token;
            }
        }
        foreach ($byBlock as $tags) {
            array_push($this->conditionSpans, ...$this->pair($tags, true));
        }

        $all = $this->conditionSpans;
        foreach ($this->loopSpans as $list) {
            array_push($all, ...$list);
        }
        $this->reportCrossings($all);
    }

    /**
     * Text inside a block and its own opposite ({if_x} inside {if_no_x}, or {if_x}
     * inside {if_x}'s opposite row condition) never shows. A loop's row counts as a
     * block of the conditions that say its list has something (LoopProfile::$listed),
     * so {if_no_members} inside {each_member} never shows, and neither do the rows of
     * {each_member} inside {if_no_members}. Their tokens aren't reported, and the inner
     * block gets a Check of its own.
     */
    private function findImpossible(): void
    {
        $spans = $this->listedSpans();
        $opens = [];
        foreach ($this->conditionSpans as [$open, $close]) {
            [$key, $on] = $this->profile->conditionKey($open->name);
            $spans[]    = [$open, $close, [$key, $on, $open]];
            $opens[$open->offset] = [[$key, $on]];
        }
        foreach ($spans as [$open, , $given]) {
            if ($open->block === ScannedToken::EACH) {
                $opens[$open->offset][] = [$given[0], $given[1]];
            }
        }

        foreach ($this->around($spans) as $i => $list) {
            if (!self::consistent($list)) {
                $this->impossible[$i] = true;
                continue;
            }
            $token = $this->scan->tokens[$i];
            if (!isset($opens[$token->offset]) || $token->kind !== ScannedToken::OPEN) {
                continue;
            }
            // A live opening tag inside blocks that can all show: is it their opposite?
            foreach ($opens[$token->offset] as [$key, $on]) {
                foreach (array_reverse($list) as [$outerKey, $outerOn, $outer]) {
                    if ($outerKey === $key && $outerOn !== $on) {
                        $this->add(Finding::CHECK, 'never_shown', sprintf(
                            '%s is inside %s, so what is inside it never shows.',
                            $token->raw,
                            $outer->raw,
                        ), null, $token->offset, $token->raw);
                        break 2;
                    }
                }
            }
        }
    }

    /**
     * Pairs one block's tags the way the renderer does, and reports the ones that
     * don't pair: an opening tag with the first closing tag after it; an opening tag
     * before that closing tag is inside its own block (reported, and the closing tag
     * it leaves over isn't reported again); a closing tag with nothing open, and an
     * opening tag never closed.
     *
     * @param array<int, ScannedToken> $tags one block's tags, in order
     * @return list<array{0: ScannedToken, 1: ScannedToken}>
     */
    private function pair(array $tags, bool $isCondition): array
    {
        $spans     = [];
        $open      = null;
        $inner     = [];
        $explained = 0;
        foreach ($tags as $tag) {
            if ($tag->kind === ScannedToken::OPEN) {
                if ($open === null) {
                    $open = $tag;
                } else {
                    $inner[] = $tag;
                }
                continue;
            }
            if ($open !== null) {
                $spans[] = [$open, $tag];
                foreach ($inner as $nested) {
                    $this->reportNested($nested);
                }
                $explained += count($inner);
                $open  = null;
                $inner = [];
                continue;
            }
            if ($explained > 0) {
                $explained--;
                continue;
            }
            $this->reportStray($tag, $isCondition);
        }
        if ($open !== null) {
            $this->reportUnclosed($open, $isCondition);
            foreach ($inner as $unclosed) {
                $this->reportUnclosed($unclosed, $isCondition);
            }
        }

        return $spans;
    }

    private function reportNested(ScannedToken $tag): void
    {
        $this->structureBroken = true;
        $this->add(Finding::PROBLEM, 'nested_same', sprintf(
            'This %s is inside another %s. The first %s ends the outer one, so a tag is left over and shows on your page.',
            $tag->raw,
            $tag->raw,
            $tag->closeTag(),
        ), null, $tag->offset, $tag->raw);
    }

    private function reportStray(ScannedToken $tag, bool $isCondition): void
    {
        // Inside a comment it stays hidden, whatever the renderer does with it, until a
        // block's removal opens the comment (without()).
        if ($tag->where === ScannedToken::IN_COMMENT) {
            $this->hidden[$tag->offset] = $tag;
            return;
        }
        $this->structureBroken = true;
        $shows = $isCondition && $this->isLoose($tag) ? 'may show' : 'shows';
        $this->add(Finding::PROBLEM, 'stray_close', sprintf(
            '%s has no %s before it, so this tag %s on your page.',
            $tag->raw,
            $tag->openTag(),
            $shows,
        ), null, $tag->offset, $tag->raw);
    }

    private function reportUnclosed(ScannedToken $tag, bool $isCondition): void
    {
        // Inside a comment it stays hidden, whatever the renderer does with it, until a
        // block's removal opens the comment (without()).
        if ($tag->where === ScannedToken::IN_COMMENT) {
            $this->hidden[$tag->offset] = $tag;
            return;
        }
        $this->structureBroken = true;
        if (!$isCondition) {
            $message = sprintf(
                '%s has no %s after it, so nothing is repeated: this tag shows on your page, with the tokens after it as typed.',
                $tag->raw,
                $tag->closeTag(),
            );
        } elseif ($this->isLoose($tag)) {
            $message = sprintf('%s has no %s after it, so this tag may show on your page, and so may the text it should hide.', $tag->raw, $tag->closeTag());
        } else {
            $message = sprintf('%s has no %s after it, so this tag shows on your page, and so does the text it should hide.', $tag->raw, $tag->closeTag());
        }
        $this->add(Finding::PROBLEM, 'unclosed', $message, null, $tag->offset, $tag->raw);
    }

    private function isLoose(ScannedToken $tag): bool
    {
        return in_array($tag->name, $this->profile->looseConditions, true);
    }

    /**
     * Two blocks cross when one starts inside the other and ends after it. Reported
     * once per pair, on the one that starts inside.
     *
     * @param list<array{0: ScannedToken, 1: ScannedToken}> $spans
     */
    private function reportCrossings(array $spans): void
    {
        usort($spans, static fn(array $a, array $b): int => $a[0]->offset <=> $b[0]->offset);
        $active = [];
        foreach ($spans as $span) {
            $start  = $span[0]->offset;
            $active = array_values(array_filter($active, static fn(array $a): bool => $a[1]->offset > $start));
            foreach ($active as $outer) {
                if ($outer[1]->offset < $span[1]->offset) {
                    $this->structureBroken = true;
                    $this->add(Finding::CHECK, 'crossed', sprintf(
                        '%s starts inside %s but ends after it. Close %s before %s, or tags may show on your page.',
                        $span[0]->raw,
                        $outer[0]->raw,
                        $span[1]->raw,
                        $outer[1]->raw,
                    ), null, $span[0]->offset, $span[0]->raw);
                }
            }
            $active[] = $span;
        }
    }

    /**
     * A block that may be removed (a condition that's off, a loop with nothing to
     * list) and that starts outside a comment but ends inside one takes the comment's
     * "<!--" with it: the rest of the comment shows. One that starts inside and ends
     * outside takes the "-->", so what follows is hidden, and so does one that ends in
     * another kind of place (a comment's "-->" and a <script>'s "<script>" both go).
     * The same goes for <script>, <style> and <textarea>; a block from one comment to
     * another (or one script to another) leaves one comment, which is fine, and so
     * does a comment whose start and end both go with blocks that are removed together
     * (only the first is reported: what was inside shows). Each gets a Check; the first
     * kind also means another look without the block (looks()).
     */
    private function checkSplitComments(): void
    {
        $all = $this->conditionSpans;
        foreach ($this->loopSpans as $list) {
            array_push($all, ...$list);
        }
        $splits = [];
        $opened = [];
        foreach ($all as [$open, $close]) {
            $start = $this->container($open->offset);
            $end   = $this->container($close->offset);
            if ($start === $end || ($start !== null && $end !== null && $start[3] === $end[3])) {
                continue;
            }
            // Blocks removed together: a condition and its opposite never are.
            $together = $open->block === ScannedToken::IF
                ? implode(':', $this->profile->conditionKey($open->name))
                : $open->blockKey();
            $splits[] = [$open, $close, $start, $end, $together];
            if ($start === null) {
                $opened[$together . "\n" . $end[0]] = true;
            }
        }

        foreach ($splits as [$open, $close, $start, $end, $together]) {
            if ($start !== null && isset($opened[$together . "\n" . $start[0]])) {
                continue;
            }
            $when = $open->block === ScannedToken::IF ? "When {$open->raw} is off" : "When {$open->raw} has nothing to list";

            if ($start === null) {
                $this->reveals[$open->blockKey()] = true;
                $message = sprintf(
                    '%s starts outside %s and ends inside it. %s, the %s is removed with it, so what comes after %s shows on your page.',
                    $open->raw,
                    self::placeName($end[3]),
                    $when,
                    self::placeOpens($end[3]),
                    $close->raw,
                );
            } else {
                $ends    = $end === null ? 'outside it' : 'inside ' . self::placeName($end[3]);
                $result  = $start[3] === 'textarea' ? 'goes into the text box as text' : 'is hidden too';
                $message = sprintf(
                    '%s starts inside %s and ends %s. %s, the %s is removed with it, so what comes after %s %s.',
                    $open->raw,
                    self::placeName($start[3]),
                    $ends,
                    $when,
                    self::placeCloses($start[3]),
                    $close->raw,
                    $result,
                );
            }
            $this->add(Finding::CHECK, 'comment_split', $message, null, $open->offset, $open->raw);
        }
    }

    /** "an HTML comment", "a <script>". */
    private static function placeName(string $what): string
    {
        return $what === 'comment' ? 'an HTML comment' : 'a <' . $what . '>';
    }

    private static function placeOpens(string $what): string
    {
        return $what === 'comment' ? '<!--' : '<' . $what . '>';
    }

    private static function placeCloses(string $what): string
    {
        return $what === 'comment' ? '-->' : '</' . $what . '>';
    }

    /**
     * The comment, <script>, <style> or <textarea> an offset is in (not a style=""
     * attribute), or null.
     *
     * @return array{0: int, 1: int, 2: string, 3: string}|null
     */
    private function container(int $offset): ?array
    {
        $region = $this->scan->regionAt($offset);
        return $region !== null && $region[3] !== 'attribute' ? $region : null;
    }

    // ---------------------------------------------------------------------
    // Needs, Tips
    // ---------------------------------------------------------------------

    private function checkNeeds(): void
    {
        if ($this->empty) {
            return;
        }
        foreach ($this->profile->needs as $need) {
            if ($need->asWritten || ($need->modes !== [] && !in_array($this->mode->name, $need->modes, true))) {
                continue;
            }
            if ($this->profile->form !== null) {
                $this->checkFormNeed($need);
                continue;
            }
            // One that's only needed when something else is there is said on that.
            $because = null;
            if ($need->isConditional()) {
                $because = $this->metAt($need->when, $need->whenHtml);
                if ($because === null) {
                    continue;
                }
            }
            if ($this->metAt($need->anyOf, $need->orHtml) === null) {
                $this->reportUnmet($need, $because);
            }
        }
    }

    /**
     * A need that isn't met: on a token that would have met it but is somewhere nobody
     * sees it, or else on what made it needed ($because), or else on the template.
     *
     * @param array{0: int, 1: string}|null $because
     */
    private function reportUnmet(Need $need, ?array $because): void
    {
        foreach ($this->scan->tokens as $i => $token) {
            $why = in_array($token->raw, $need->anyOf, true) ? $this->whyNotSeen($i, $token) : null;
            if ($why !== null) {
                $this->add($need->level, 'needs:' . $need->id, $need->message . ' ' . sprintf('(%s is %s.)', $token->raw, $why), null, $token->offset, $token->raw);
                return;
            }
        }
        if ($because !== null) {
            $this->add($need->level, 'needs:' . $need->id, $need->message, null, $because[0], $because[1]);
            return;
        }
        $this->add($need->level, 'needs:' . $need->id, $need->message);
    }

    /**
     * A need on a form, where what's around each place counts: a box inside
     * {if_update_url} is gone when that's off, one whose own tag says disabled only in
     * a block is turned off when that's on, and a box or button inside a disabled
     * <fieldset> sends nothing (for a need a hand-written box or button can meet).
     * Every way the conditions around those places can come out together is tried
     * (formStates()). A need that's met some ways and not others is said with when, on
     * the place that's gone then.
     */
    private function checkFormNeed(Need $need): void
    {
        $meets  = $this->places($need->anyOf, $need->orHtml, $need->orHtml !== null);
        $needed = $need->isConditional() ? $this->places($need->when, $need->whenHtml, $need->whenHtml !== null) : null;
        if ($needed === []) {
            return;
        }
        $keys   = self::keysOf([...$meets, ...($needed ?? [])]);
        $states = $this->formStates($keys);
        $in     = [];
        if ($states === null) {
            // Too many ways to try: any place it's met at will do.
            $this->tipFormLimit();
            $in = $meets === [] ? [0] : [];
        } else {
            foreach ($states as $s => $state) {
                if (($needed === null || self::sendsIn($needed, $state)) && !self::sendsIn($meets, $state)) {
                    $in[] = $s;
                }
            }
        }
        if ($in === []) {
            return;
        }
        if ($states !== null && count($in) < count($states)) {
            // The template's own conditions first: when() names the first that fits.
            $names = [];
            foreach (array_unique([...$keys, ...array_keys($states[0])]) as $key) {
                $names[$key] = $this->keyName($key);
            }
            [$offset, $text] = self::thereIn($meets, $states) ?? self::thereIn($needed ?? [], $states) ?? [null, ''];
            $message = self::prefixed(self::when($in, array_keys($states), $states, $names, true), $need->message);
            $this->add($need->level, 'needs:' . $need->id, $message, null, $offset, $text);
            return;
        }
        // Never sending, so one that's there some way is turned off by a disabled fieldset
        // every way it's there. One that's never there (only with conditions that can't
        // come out together) isn't, and doesn't count.
        $there = $states === null ? null : self::thereIn($meets, $states);
        if ($there !== null) {
            [$offset, $text] = $there;
            $this->add($need->level, 'needs:' . $need->id, $need->message . ' ' . sprintf(
                '(%s is inside a disabled <fieldset>, which turns off the boxes and buttons in it.)',
                $text,
            ), null, $offset, $text);
            return;
        }
        $this->reportUnmet($need, ($states === null ? null : self::thereIn($needed ?? [], $states)) ?? $needed[0] ?? null);
    }

    /**
     * Each place meetings() finds, with what has to be so for it to be there and do it
     * (the conditions of the blocks around it, and for a tag, of the blocks inside it,
     * as key => on) and, for a box or button ($control), the ways a disabled
     * <fieldset> turns it off (offAt()).
     *
     * @param list<string> $tokens
     * @return list<array{0: int, 1: string, 2: array<string, bool>, 3: array{0: list<string>, 1: array<string, true>}}>
     */
    private function places(array $tokens, ?string $html, bool $control): array
    {
        $places = [];
        foreach ($this->meetings($tokens, $html) as [$offset, $text, $own]) {
            $literals = self::both($this->conditionsAt($offset), $own);
            if ($literals !== null) {
                $places[] = [$offset, $text, $literals, $control ? $this->offAt($offset) : [[], []]];
            }
        }
        return $places;
    }

    /**
     * The first of these places that's there some way $states has (its conditions all
     * so in one of them), or null.
     *
     * @param list<array{0: int, 1: string, 2: array<string, bool>, 3: array{0: list<string>, 1: array<string, true>}}> $places
     * @param list<array<string, bool>> $states
     * @return array{0: int, 1: string, 2: array<string, bool>, 3: array{0: list<string>, 1: array<string, true>}}|null
     */
    private static function thereIn(array $places, array $states): ?array
    {
        foreach ($places as $place) {
            foreach ($states as $state) {
                if (self::holds($place[2], $state)) {
                    return $place;
                }
            }
        }
        return null;
    }

    /**
     * Every condition key these places depend on.
     *
     * @param list<array{0: int, 1: string, 2: array<string, bool>, 3: array{0: list<string>, 1: array<string, true>}}> $places
     * @return list<string>
     */
    private static function keysOf(array $places): array
    {
        $keys = [];
        foreach ($places as [, , $literals, [$offKeys]]) {
            $keys += $literals;
            foreach ($offKeys as $key) {
                $keys[$key] = true;
            }
        }
        return array_map('strval', array_keys($keys));
    }

    /**
     * Every way these condition keys can come out together, as key => on: each one the
     * renderer works out from others (TemplateProfile::$derived) follows them (which
     * are tried too), so a way that can't happen isn't. Null past $limit keys to try.
     *
     * @param list<string> $keys
     * @return list<array<string, bool>>|null
     */
    private function formStates(array $keys, int $limit = self::MAX_NEED_KEYS): ?array
    {
        $derived = [];
        foreach ($this->profile->derived as $name => $bases) {
            if (count($bases) === 1) {
                // Another name for one: conditionKey() already gives it that one's key.
                continue;
            }
            [$key, $isKey] = $this->profile->conditionKey($name);
            $derived[$key] = [$isKey, array_map(fn(string $base): array => $this->profile->conditionKey($base), $bases)];
        }
        $free = [];
        foreach ($keys as $key) {
            if (!isset($derived[$key])) {
                $free[$key] = true;
                continue;
            }
            foreach ($derived[$key][1] as [$base]) {
                $free[$base] = true;
            }
        }
        if (count($free) > $limit) {
            return null;
        }
        $states = [];
        foreach (self::allStates(array_map('strval', array_keys($free))) as $state) {
            foreach ($keys as $key) {
                if (isset($derived[$key])) {
                    [$isKey, $bases] = $derived[$key];
                    $any = false;
                    foreach ($bases as [$base, $baseIsKey]) {
                        $any = $any || $state[$base] === $baseIsKey;
                    }
                    $state[$key] = $any === $isKey;
                }
            }
            $states[] = $state;
        }
        return $states;
    }

    /** The Tip for a form with too many conditions around its boxes to try every way, once. */
    private function tipFormLimit(): void
    {
        foreach ($this->findings as $finding) {
            if ($finding->code === 'form_limit') {
                return;
            }
        }
        $this->add(Finding::TIP, 'form_limit', 'This form\'s boxes are inside so many conditions that, to keep the check '
            . 'quick, Luster didn\'t try every way they can come out, so it may have missed a box that\'s sometimes gone or turned off.');
    }

    /**
     * Whether any of these places is there and sends (no disabled fieldset turns it
     * off) when the conditions come out as $state has them.
     *
     * @param list<array{0: int, 1: string, 2: array<string, bool>, 3: array{0: list<string>, 1: array<string, true>}}> $places
     * @param array<string, bool> $state
     */
    private static function sendsIn(array $places, array $state): bool
    {
        foreach ($places as [, , $literals, [$offKeys, $off]]) {
            if (self::holds($literals, $state) && ($off === [] || !isset($off[self::wayCode($offKeys, $state)]))) {
                return true;
            }
        }
        return false;
    }

    /**
     * How these keys come out in $state, as one string ("1" on, "0" off, in their order).
     *
     * @param list<string>        $keys
     * @param array<string, bool> $state
     */
    private static function wayCode(array $keys, array $state): string
    {
        $code = '';
        foreach ($keys as $key) {
            $code .= $state[$key] ? '1' : '0';
        }
        return $code;
    }

    /**
     * @param array<string, bool> $literals
     * @param array<string, bool> $state
     */
    private static function holds(array $literals, array $state): bool
    {
        foreach ($literals as $key => $on) {
            if ($state[$key] !== $on) {
                return false;
            }
        }
        return true;
    }

    /**
     * Two sets of conditions that both have to be so, or null when they can't be (one
     * is null, or they want a key both ways).
     *
     * @param array<string, bool>|null $a
     * @param array<string, bool>      $b
     * @return array<string, bool>|null
     */
    private static function both(?array $a, array $b): ?array
    {
        if ($a === null) {
            return null;
        }
        foreach ($b as $key => $on) {
            if (isset($a[$key]) && $a[$key] !== $on) {
                return null;
            }
            $a[$key] = $on;
        }
        return $a;
    }

    /**
     * What has to be so for an offset to be drawn: each block around it, as its
     * condition's key => on (a loop's row counting as findImpossible() says), or null
     * when it can't be (it's inside a block and its own opposite).
     *
     * @return array<string, bool>|null
     */
    private function conditionsAt(int $offset): ?array
    {
        $spans = $this->listedSpans();
        foreach ($this->conditionSpans as [$open, $close]) {
            $spans[] = [$open, $close, $this->profile->conditionKey($open->name)];
        }
        $literals = [];
        foreach ($spans as [$open, $close, $given]) {
            if ($offset >= $open->offset + $open->length() && $offset < $close->offset) {
                if (isset($literals[$given[0]]) && $literals[$given[0]] !== $given[1]) {
                    return null;
                }
                $literals[$given[0]] = $given[1];
            }
        }
        return $literals;
    }

    /**
     * A condition key as when() says it: the name of a block of it written here, and
     * whether that name is the key itself.
     *
     * @return array{0: string, 1: bool}
     */
    private function keyName(string $key): array
    {
        foreach ($this->conditionSpans as [$open]) {
            [$openKey, $isKey] = $this->profile->conditionKey($open->name);
            if ($openKey === $key) {
                return [$open->name, $isKey];
            }
        }
        return [$key, true];
    }

    /**
     * The ways a disabled <fieldset> turns off a box or button at this offset (it's
     * inside one drawn disabled then, and not in that one's first <legend> child drawn
     * then), as the keys of those ways and each way as wayCode() writes it.
     *
     * @return array{0: list<string>, 1: array<string, true>}
     */
    private function offAt(int $offset): array
    {
        [$keys, $ways] = $this->fieldsetsOff();
        $off = [];
        foreach ($ways as $code => $stretches) {
            foreach ($stretches as [$start, $end]) {
                if ($offset >= $start && $offset < $end) {
                    $off[$code] = true;
                    break;
                }
            }
        }
        return $off === [] ? [[], []] : [$keys, $off];
    }

    /**
     * What disabled <fieldset>s turn off each way the conditions can come out that
     * decide which tags are drawn and what each is (the blocks around and inside every
     * tag that isn't void): those conditions' keys, and for each way (wayCode()), the
     * stretches turned off (turnedOff()). Nothing when no tag is ever a disabled
     * fieldset; past MAX_NEED_KEYS conditions, nothing either, and the Tip.
     *
     * @return array{0: list<string>, 1: array<string, list<array{0: int, 1: int}>>}
     */
    private function fieldsetsOff(): array
    {
        if ($this->fieldsets !== null) {
            return $this->fieldsets;
        }
        $this->fieldsets = [[], []];
        $disabled = false;
        $keys     = [];
        $shaping  = [];
        foreach ($this->tags() as [$offset, $tag, $ways]) {
            $shapes = false;
            foreach ($ways as [, $read]) {
                if ($read !== null) {
                    [$name, $closing, $attributes] = $read;
                    $disabled = $disabled || ($name === 'fieldset' && !$closing && isset($attributes['disabled']));
                    $shapes   = $shapes || $closing || !in_array($name, self::VOID, true);
                }
            }
            $at = $this->conditionsAt($offset);
            if (!$shapes || $at === null) {
                continue;
            }
            foreach ([$at, ...array_column($ways, 0)] as $set) {
                $keys += $set;
            }
            $shaping[] = [$offset, $tag, $ways, $at];
        }
        if (!$disabled) {
            return $this->fieldsets;
        }
        $keys   = array_map('strval', array_keys($keys));
        $states = $this->formStates($keys);
        if ($states === null) {
            $this->tipFormLimit();
            return $this->fieldsets;
        }
        $ways = [];
        foreach ($states as $state) {
            $ways[self::wayCode($keys, $state)] ??= self::turnedOff($shaping, $state, strlen($this->text));
        }
        $this->fieldsets = [$keys, $ways];
        return $this->fieldsets;
    }

    /**
     * The stretches disabled <fieldset>s turn off when the conditions come out as
     * $state has them: each one's inside, but for its first <legend> child's inside.
     * Read from the tags drawn then, in order, each as it's drawn then: a closing tag
     * closes the nearest open element of its name and every one opened since.
     *
     * @param list<array{0: int, 1: string, 2: list<array{0: array<string, bool>, 1: array{0: string, 1: bool, 2: array<string, string>}|null, 2: string|null}>, 3: array<string, bool>}> $tags
     *        each tag that isn't void, with the conditions of the blocks around it
     * @param array<string, bool> $state
     * @return list<array{0: int, 1: int}>
     */
    private static function turnedOff(array $tags, array $state, int $length): array
    {
        // Each fieldset: where its inside starts and ends, whether it's disabled, and its first legend child's inside.
        $sets = [];
        // Each open element: its name, its fieldset in $sets (or null), and the fieldset it's the first legend child of (or null).
        $stack = [];
        foreach ($tags as [$offset, $tag, $ways, $at]) {
            if (!self::holds($at, $state)) {
                continue;
            }
            $read = null;
            foreach ($ways as [$own, $wayRead]) {
                if (self::holds($own, $state)) {
                    $read = $wayRead;
                    break;
                }
            }
            if ($read === null) {
                continue;
            }
            [$name, $closing, $attributes] = $read;
            if (!$closing) {
                if (in_array($name, self::VOID, true)) {
                    continue;
                }
                $set    = null;
                $legend = null;
                $parent = $stack === [] ? null : $stack[array_key_last($stack)][1];
                if ($name === 'fieldset') {
                    $sets[] = [$offset + strlen($tag), $length, isset($attributes['disabled']), null];
                    $set    = array_key_last($sets);
                } elseif ($name === 'legend' && $parent !== null && $sets[$parent][3] === null) {
                    $sets[$parent][3] = [$offset + strlen($tag), $length];
                    $legend           = $parent;
                }
                $stack[] = [$name, $set, $legend];
                continue;
            }
            $open = null;
            foreach ($stack as $i => [$openName]) {
                if ($openName === $name) {
                    $open = $i;
                }
            }
            if ($open === null) {
                continue;
            }
            while (count($stack) > $open) {
                [, $set, $legend] = array_pop($stack);
                if ($set !== null) {
                    $sets[$set][1] = $offset;
                }
                if ($legend !== null) {
                    $sets[$legend][3][1] = $offset;
                }
            }
        }
        $off = [];
        foreach ($sets as [$start, $end, $disabled, $legend]) {
            if ($disabled) {
                array_push($off, ...($legend === null ? [[$start, $end]] : [[$start, $legend[0]], [$legend[1], $end]]));
            }
        }
        return $off;
    }

    /**
     * Whether a box at this offset sends some way the conditions can come out: it's
     * drawn (with $own, the way its own tag's blocks come out for it to be a box), and
     * no disabled fieldset turns it off.
     *
     * @param array<string, bool> $own
     */
    private function canSend(int $offset, array $own = []): bool
    {
        $places = $this->boxPlaces($offset, [$own]);
        return $places !== [] && $this->sendTogether([$places]);
    }

    /**
     * Whether some way the conditions can come out has all of these so (key => on),
     * with each one worked out from others following them (formStates()). Past
     * MAX_NEED_KEYS conditions to try, the Tip, and yes.
     *
     * @param array<string, bool> $literals
     */
    private function canHappen(array $literals): bool
    {
        $states = $this->formStates(array_map('strval', array_keys($literals)));
        if ($states === null) {
            $this->tipFormLimit();
            return true;
        }
        foreach ($states as $state) {
            if (self::holds($literals, $state)) {
                return true;
            }
        }
        return false;
    }

    /**
     * A box at this offset as places (places()), one for each way its own tag's blocks
     * come out for it to be that box ($owns) that can be drawn.
     *
     * @param list<array<string, bool>> $owns
     * @return list<array{0: int, 1: string, 2: array<string, bool>, 3: array{0: list<string>, 1: array<string, true>}}>
     */
    private function boxPlaces(int $offset, array $owns): array
    {
        $at     = $this->conditionsAt($offset);
        $off    = $this->offAt($offset);
        $places = [];
        foreach ($owns as $own) {
            $literals = self::both($at, $own);
            if ($literals !== null) {
                $places[] = [$offset, '', $literals, $off];
            }
        }
        return $places;
    }

    /**
     * Whether some way the conditions come out, each of these lists of places has one
     * that's there and sends. Past MAX_NEED_KEYS conditions to try, the Tip, and yes.
     *
     * @param list<list<array{0: int, 1: string, 2: array<string, bool>, 3: array{0: list<string>, 1: array<string, true>}}>> $groups
     */
    private function sendTogether(array $groups): bool
    {
        $states = $this->formStates(self::keysOf(array_merge(...$groups)));
        if ($states === null) {
            $this->tipFormLimit();
            return true;
        }
        foreach ($states as $state) {
            foreach ($groups as $places) {
                if (!self::sendsIn($places, $state)) {
                    continue 2;
                }
            }
            return true;
        }
        return false;
    }

    /**
     * Every HTML tag in this text (TemplateScan::$markup), as its offset, its text, and
     * each way it can be read (tagWays()): what has to be so for that way (key => on),
     * and the tag as TagReader reads and writes it that way (null for text that isn't a
     * tag). Which element it is can differ from way to way (<legend{if_x}-x{/if_x}>).
     *
     * @return list<array{0: int, 1: string, 2: list<array{0: array<string, bool>, 1: array{0: string, 1: bool, 2: array<string, string>}|null, 2: string|null}>}>
     */
    private function tags(): array
    {
        if ($this->tagsRead === null) {
            $this->tagsRead = [];
            foreach ($this->scan->markup as [$start, $end]) {
                $tag   = substr($this->text, $start, $end - $start);
                $tried = $this->tagWays($start, $end);
                $ways  = [];
                foreach ($tried ?? [[[], $tag]] as [$own, $text]) {
                    $read   = TagReader::read($text);
                    $ways[] = [$own, $read, $read === null ? null : TagReader::write($read)];
                }
                if ($tried === null && $this->profile->form !== null && in_array($ways[0][1][0] ?? '', FormProfile::ELEMENTS, true)) {
                    // Read as written: what its blocks do to it wasn't tried.
                    $this->tipFormLimit();
                }
                $this->tagsRead[] = [$start, $tag, $ways];
            }
        }
        return $this->tagsRead;
    }

    /**
     * A tag's text each way the condition blocks inside it can come out (formStates()),
     * as the renderer leaves it (a block that's off goes, one that's on loses its tags),
     * with that way (key => on, for those blocks' keys). Just its text, with [], when
     * there are none; null past MAX_TAG_WAYS ways, or too many conditions to try.
     *
     * @return list<array{0: array<string, bool>, 1: string}>|null
     */
    private function tagWays(int $start, int $end): ?array
    {
        $text   = substr($this->text, $start, $end - $start);
        $inside = [];
        foreach ($this->conditionSpans as [$open, $close]) {
            if ($open->offset > $start && $close->offset + $close->length() <= $end) {
                $inside[] = [$open, $close, $this->profile->conditionKey($open->name)];
            }
        }
        if ($inside === []) {
            return [[[], $text]];
        }
        $keys   = array_values(array_unique(array_map(static fn(array $span): string => $span[2][0], $inside)));
        $states = $this->formStates($keys);
        if ($states === null) {
            return null;
        }
        // Each way of the blocks' own keys once, however the conditions they're worked out from come out.
        $ways = [];
        foreach ($states as $full) {
            $state = array_intersect_key($full, array_flip($keys));
            $way   = json_encode($state, JSON_THROW_ON_ERROR);
            if (isset($ways[$way])) {
                continue;
            }
            if (count($ways) === self::MAX_TAG_WAYS) {
                return null;
            }
            $cuts = [];
            foreach ($inside as [$open, $close, [$key, $on]]) {
                $closeEnd = $close->offset + $close->length() - $start;
                if ($state[$key] === $on) {
                    $cuts[] = [$open->offset - $start, $open->offset + $open->length() - $start];
                    $cuts[] = [$close->offset - $start, $closeEnd];
                } else {
                    $cuts[] = [$open->offset - $start, $closeEnd];
                }
            }
            $ways[$way] = [$state, OffsetMap::identity(strlen($text))->cut($text, $cuts)[0]];
        }
        return array_values($ways);
    }

    /**
     * Needs the renderer decides on the template as written (Need::$asWritten), on the
     * template as written: any of their tokens anywhere will do. Says which aren't met.
     *
     * @return list<Need>
     */
    private function checkWrittenNeeds(): array
    {
        $unmet = [];
        foreach ($this->profile->needs as $need) {
            $found = array_filter($need->anyOf, fn(string $token): bool => str_contains($this->text, $token));
            if ($need->asWritten && $found === []) {
                $this->add($need->level, 'needs:' . $need->id, $need->message);
                $unmet[] = $need;
            }
        }
        return $unmet;
    }

    /**
     * These findings without the needs for the same tokens as a need decided as
     * written that isn't met: that one says it all (Codes: the template isn't used, so
     * it doesn't matter that nothing it lists shows).
     *
     * @param list<Need>    $unmet
     * @param list<Finding> $findings
     * @return list<Finding>
     */
    private static function withoutNeedsSaid(TemplateProfile $profile, array $unmet, array $findings): array
    {
        $tokens = static function (Need $need): array {
            $list = array_values(array_unique($need->anyOf));
            sort($list);
            return $list;
        };
        $said = [];
        foreach ($profile->needs as $need) {
            foreach ($unmet as $written) {
                if ($need !== $written && $tokens($need) === $tokens($written)) {
                    $said['needs:' . $need->id] = true;
                }
            }
        }
        return array_values(array_filter($findings, static fn(Finding $finding): bool => !isset($said[$finding->code])));
    }

    /**
     * Where one of these tokens, or a hand-written tag matching $html, is first in the
     * page's visible text (meetings()), as [offset, text], or null: what meets a need.
     *
     * @param list<string> $tokens tokens as written
     * @return array{0: int, 1: string}|null
     */
    private function metAt(array $tokens, ?string $html): ?array
    {
        $first = $this->meetings($tokens, $html)[0] ?? null;
        return $first === null ? null : [$first[0], $first[1]];
    }

    /**
     * Every place one of these tokens, or a hand-written tag matching $html, is in the
     * page's visible text (not in a comment, a script or style, an HTML tag's
     * attributes, or a block that never shows), as [offset, text, and what has to be so
     * inside the tag for it to match]: each token in turn, then the tags, each in
     * order. A loop counts where its opening tag is live. A tag is matched as
     * TagReader::written() puts it, each way the blocks inside it come out (tags()).
     *
     * @param list<string> $tokens tokens as written
     * @return list<array{0: int, 1: string, 2: array<string, bool>}>
     */
    private function meetings(array $tokens, ?string $html): array
    {
        $places = [];
        foreach ($tokens as $wanted) {
            if (str_starts_with($wanted, '{each_')) {
                $name = substr($wanted, 6, -1);
                foreach ($this->loopSpans[$name] ?? [] as [$open]) {
                    if ($this->isVisible($open) && !$this->isImpossibleAt($open->offset)) {
                        $places[] = [$open->offset, $open->raw, []];
                    }
                }
                continue;
            }
            foreach ($this->scan->tokens as $i => $token) {
                if ($token->raw === $wanted && ($this->filledValues[$i] ?? false) && $this->isVisible($token) && !($this->impossible[$i] ?? false)) {
                    $places[] = [$token->offset, $token->raw, []];
                }
            }
        }
        if ($html === null) {
            return $places;
        }
        foreach ($this->tags() as [$offset, $tag, $ways]) {
            if ($this->isImpossibleAt($offset)) {
                continue;
            }
            foreach ($ways as [$own, , $written]) {
                if ($written !== null && preg_match($html, $written) === 1) {
                    $places[] = [$offset, $tag, $own];
                }
            }
        }
        return $places;
    }

    /** In the page's text, between tags, and not inside a text box. */
    private function isVisible(ScannedToken $token): bool
    {
        return $token->where === ScannedToken::IN_TEXT && !$token->inTag && $this->scan->regionAt($token->offset) === null;
    }

    /** Whether an offset is inside a block and its own opposite (a loop's row counting as findImpossible() says). */
    private function isImpossibleAt(int $offset): bool
    {
        return $this->conditionsAt($offset) === null;
    }

    /** Why nobody sees this token, for a need's finding, or null when it's seen (or isn't filled at all). */
    private function whyNotSeen(int $i, ScannedToken $token): ?string
    {
        $region = $this->scan->regionAt($token->offset);
        return match (true) {
            $token->where === ScannedToken::IN_COMMENT => 'inside an HTML comment, which hides it',
            $region !== null && $region[3] === 'attribute' => 'inside a style="" attribute, where it isn\'t shown',
            $region !== null && $region[3] === 'textarea' => 'inside a <textarea>, where it\'s only text in the box',
            $region !== null => 'inside a <' . $region[3] . '>, where it isn\'t shown',
            $token->inTag => 'inside an HTML tag, where it isn\'t shown',
            $this->impossible[$i] ?? false => 'inside blocks that never show',
            default => null,
        };
    }

    // ---------------------------------------------------------------------
    // Forms
    // ---------------------------------------------------------------------

    /**
     * What a form template's own HTML does to the form: a <form> tag of its own (Luster
     * already puts the template inside one), two boxes that send the same name some way
     * the conditions come out (only the last one's answer is kept), and a hand-written
     * box the form never reads. Only
     * what fans' browsers read counts: nothing in a comment, a script or style, a text
     * box, or a block that never shows, and no box a disabled <fieldset> always turns off.
     */
    private function checkForm(FormProfile $form): void
    {
        // Every box, as [offset, text, the name it sends, where it's there (boxPlaces()),
        // whether a token draws it among boxes of its own, its kind (handWrittenBox())].
        $boxes = [];
        // Hand-written radio button groups so far, by name: one box, said unread once.
        $radios = [];
        foreach ($this->scan->tokens as $i => $token) {
            if ($token->block !== null || !($this->filledValues[$i] ?? false) || !$this->isVisible($token) || !$this->canSend($token->offset)) {
                continue;
            }
            $name = $form->boxes[$token->raw] ?? null;
            if ($name !== null) {
                $boxes[] = [$token->offset, $token->raw, $name, $this->boxPlaces($token->offset, [[]]), false, 'box'];
            }
            foreach (self::boxesDrawn($form->draws[$token->raw] ?? '') as $drawn => $kind) {
                $boxes[] = [$token->offset, $token->raw, (string) $drawn, $this->boxPlaces($token->offset, [[]]), true, $kind];
            }
        }
        foreach ($this->tags() as [$start, $tag, $ways]) {
            $at = $this->conditionsAt($start);
            if ($at === null) {
                continue;
            }
            // A form tag some way its blocks come out that can happen with the blocks around it.
            // A disabled fieldset doesn't change that: it turns off boxes, not a form.
            $asForm = [];
            foreach ($ways as [$own, $read]) {
                $literals = ($read[0] ?? null) === 'form' ? self::both($at, $own) : null;
                if ($literals !== null && $this->canHappen($literals)) {
                    $asForm[] = $read;
                }
            }
            if ($asForm !== []) {
                $this->add(Finding::PROBLEM, 'form_tag', $asForm[0][1]
                    ? 'Take out this </form> tag: it ends Luster\'s own form early, so nothing after it is sent.'
                    : 'Take out this <form> tag: Luster already puts the whole template inside a form of its own, so browsers ignore this one.', null, $start, $tag);
                continue;
            }
            // Each box it is some way the blocks inside it come out, once, with those ways.
            $found = [];
            foreach ($ways as [$own, $read]) {
                $box = $read === null ? null : self::handWrittenBox($read);
                if ($box !== null && $this->canSend($start, $own)) {
                    $found[implode("\n", $box)][0]   = $box;
                    $found[implode("\n", $box)][1][] = $own;
                }
            }
            foreach ($found as [[$name, $kind], $owns]) {
                $again = $kind === 'radio' && isset($radios[$name]);
                if ($kind === 'radio') {
                    $radios[$name] = true;
                }
                if (!$again && $kind !== 'hidden' && !$form->reads($name)) {
                    $this->add(Finding::CHECK, 'unread_box', sprintf(
                        'Luster doesn\'t read a box called "%s" on this form, so whatever fans put in it is lost.',
                        $name,
                    ), self::boxSuggestion($form, $name), $start, $tag);
                }
                $boxes[] = [$start, $tag, $name, $this->boxPlaces($start, $owns), false, $kind];
            }
        }

        // Two boxes of one name some way the conditions come out: said on the later one,
        // or on the hand-written one when a token draws the other. Lists (name="x[]") send
        // every answer, and radio buttons of one name are one box, so neither clashes with
        // its own kind; a list and a box of one name do (PHP keeps whichever comes last).
        // A radio group and a box are said once, on the first radio that clashes. A token
        // that draws several twice says the same thing in one place, which merged() says once.
        usort($boxes, static fn(array $a, array $b): int => $a[0] <=> $b[0]);
        $before = [];
        $said   = [];
        foreach ($boxes as [$offset, $text, $name, $places, $drawn, $kind]) {
            $self = $kind === 'radio' ? 'radio' : (string) $offset;
            foreach ($before[$name] ?? [] as [$earlierOffset, $earlierText, $earlierPlaces, $earlierDrawn, $earlierKind]) {
                if ($kind === $earlierKind && ($kind === 'list' || $kind === 'radio')) {
                    continue;
                }
                $pair = [$self, $earlierKind === 'radio' ? 'radio' : (string) $earlierOffset];
                sort($pair);
                $pair = implode(' ', $pair);
                if (isset($said[$name][$pair]) || !$this->sendTogether([$earlierPlaces, $places])) {
                    continue;
                }
                $said[$name][$pair] = true;
                [$at, $written, $message] = match (true) {
                    $drawn && $earlierDrawn => [$offset, $text, $text === $earlierText
                        ? sprintf('Take out one of the two %s: each draws the same boxes, and when a form has two boxes of one name, only what\'s in the last one is kept.', $text)
                        : sprintf('Take out %s or %s: both draw the same boxes, and when a form has two boxes of one name, only what\'s in the last one is kept.', $earlierText, $text)],
                    $drawn          => [$earlierOffset, $earlierText, sprintf('Take out this box: %s draws one called "%s" too, and when a form has two, only what\'s in the last one is kept.', $text, $name)],
                    $earlierDrawn   => [$offset, $text, sprintf('Take out this box: %s draws one called "%s" too, and when a form has two, only what\'s in the last one is kept.', $earlierText, $name)],
                    default         => [$offset, $text, sprintf('Take out one of the two boxes called "%s": when a form has two, only what\'s in the last one is kept.', $name)],
                };
                $this->add(Finding::CHECK, 'same_box', $message, null, $at, $written);
                break;
            }
            $before[$name][] = [$offset, $text, $places, $drawn, $kind];
        }
    }

    /**
     * The boxes in HTML a token draws (FormProfile::$draws), as name => kind
     * (handWrittenBox()), each name once.
     *
     * @return array<string, string>
     */
    private static function boxesDrawn(string $html): array
    {
        $boxes = [];
        if ($html === '') {
            return $boxes;
        }
        preg_match_all('/<[^<>]*>/', $html, $tags);
        foreach ($tags[0] as $tag) {
            $read = TagReader::read($tag);
            $box  = $read === null ? null : self::handWrittenBox($read);
            if ($box !== null) {
                $boxes[$box[0]] ??= $box[1];
            }
        }
        return $boxes;
    }

    /**
     * The name a hand-written <input>, <select> or <textarea> sends (without any "[]")
     * and what kind of box it is ('list' for name="x[]", 'radio', 'hidden' or 'box'), or
     * null for any other tag, a button, a disabled box (it sends nothing), or a box with
     * no name (or one made of tokens).
     *
     * @param array{0: string, 1: bool, 2: array<string, string>} $read the tag as TagReader::read() reads it
     * @return array{0: string, 1: string}|null
     */
    private static function handWrittenBox(array $read): ?array
    {
        [$element, $closing, $attributes] = $read;
        if ($closing || !in_array($element, ['input', 'select', 'textarea'], true)) {
            return null;
        }
        $type = strtolower($attributes['type'] ?? '');
        if (
            !isset($attributes['name']) || isset($attributes['disabled'])
            || ($element === 'input' && in_array($type, ['submit', 'button', 'reset', 'image'], true))
        ) {
            return null;
        }
        $written = trim($attributes['name']);
        $name    = (string) preg_replace('/\[.*$/s', '', $written);
        if ($name === '' || str_contains($written, '{')) {
            return null;
        }
        $kind = match (true) {
            $name !== $written => 'list',
            $type === 'radio'  => 'radio',
            $type === 'hidden' => 'hidden',
            default            => 'box',
        };
        return [$name, $kind];
    }

    /** "Did you mean ...?" for a box the form doesn't read: the closest name it does read, if one is close. */
    private static function boxSuggestion(FormProfile $form, string $name): ?string
    {
        $known   = array_map(static fn(string $read): string => '{' . $read . '}', $form->names());
        $closest = Suggestions::closest('{' . $name . '}', $known);
        if ($closest === null) {
            return null;
        }
        $read  = substr($closest, 1, -1);
        $token = $form->tokenFor($read);
        return $token === null
            ? sprintf('Did you mean "%s"?', $read)
            : sprintf('Did you mean "%s"? %s gives you that box.', $read, $token);
    }

    private function addTips(): void
    {
        if ($this->mode->tip !== '') {
            $this->add(Finding::TIP, 'mode:' . $this->mode->name, $this->mode->tip);
        }
        $tipped = [];
        foreach ($this->scan->tokens as $i => $token) {
            $tip = $this->profile->tokenTips[$token->raw] ?? null;
            if ($tip === null || isset($tipped[$token->raw]) || $token->where === ScannedToken::IN_COMMENT || $this->isEarlyTag($token)) {
                continue;
            }
            $tipped[$token->raw] = true;
            $this->add(Finding::TIP, 'token_tip', $tip, null, $token->offset, $token->raw);
        }
    }

    /**
     * The Tips for early conditions' tags, on the template as written: by the time the
     * rest is checked, the renderer has taken them out (a block that's always off goes
     * with everything in it).
     */
    private function tipEarlyTags(): void
    {
        $tipped = [];
        foreach ($this->scan->tokens as $token) {
            $tip = $this->profile->tokenTips[$token->raw] ?? null;
            if ($tip === null || isset($tipped[$token->raw]) || $token->where === ScannedToken::IN_COMMENT || !$this->isEarlyTag($token)) {
                continue;
            }
            $tipped[$token->raw] = true;
            $this->add(Finding::TIP, 'token_tip', $tip, null, $token->offset, $token->raw);
        }
    }

    private function isEarlyTag(ScannedToken $token): bool
    {
        return $token->block === ScannedToken::IF && $this->profile->isEarlyCondition($token->name);
    }

    // ---------------------------------------------------------------------
    // Results
    // ---------------------------------------------------------------------

    /**
     * Every live block, for HtmlBalance: from just after its opening tag to its closing tag.
     *
     * @return list<array{block: string, name: string, innerStart: int, innerEnd: int}>
     */
    private function blocks(): array
    {
        $blocks = [];
        foreach ($this->conditionSpans as [$open, $close]) {
            $blocks[] = ['block' => ScannedToken::IF, 'name' => $open->name, 'innerStart' => $open->offset + $open->length(), 'innerEnd' => $close->offset];
        }
        foreach ($this->loopSpans as $list) {
            foreach ($list as [$open, $close]) {
                $blocks[] = ['block' => ScannedToken::EACH, 'name' => $open->name, 'innerStart' => $open->offset + $open->length(), 'innerEnd' => $close->offset];
            }
        }
        return $blocks;
    }

    private function add(string $level, string $code, string $message, ?string $suggestion = null, ?int $offset = null, string $text = ''): void
    {
        $this->findings[] = new Finding($level, $code, $message, $suggestion, $offset, strlen($text), $text);
    }

    /**
     * Problems, then Checks, then Tips; within each, ones without a spot first, then
     * in the order they appear. Cut at MAX_FINDINGS, with a Tip saying so. EmailCheck
     * orders each box's with it too.
     *
     * @param list<Finding> $findings
     * @return list<Finding>
     */
    public static function ordered(array $findings): array
    {
        usort($findings, static fn(Finding $a, Finding $b): int =>
            [Finding::LEVEL_ORDER[$a->level], $a->offset ?? -1] <=> [Finding::LEVEL_ORDER[$b->level], $b->offset ?? -1]);

        if (count($findings) <= self::MAX_FINDINGS) {
            return $findings;
        }
        $findings   = array_slice($findings, 0, self::MAX_FINDINGS);
        $findings[] = self::tooMany();
        return $findings;
    }

    /**
     * How often each finding in $findings comes up (Finding::signature() => count), all
     * of them, with the Tip ordered() adds when it cuts the list. What's new since the
     * saved text is worked out from these (TemplateCheck::markNew()), so a finding the
     * saved text had past the cut isn't new just because this list shows it.
     *
     * @param list<Finding> $findings
     * @return array<string, int>
     */
    public static function counts(array $findings): array
    {
        if (count($findings) > self::MAX_FINDINGS) {
            $findings[] = self::tooMany();
        }
        $counts = [];
        foreach ($findings as $finding) {
            $signature          = $finding->signature();
            $counts[$signature] = ($counts[$signature] ?? 0) + 1;
        }
        return $counts;
    }

    private static function tooMany(): Finding
    {
        return new Finding(Finding::TIP, 'too_many', 'Only the first ' . self::MAX_FINDINGS
            . ' things found are listed. Fix these, then press Check again.');
    }
}
