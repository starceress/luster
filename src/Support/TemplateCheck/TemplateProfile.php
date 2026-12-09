<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Everything the Template Checker knows about one template: what its renderer fills,
 where, and what the template needs.
*/

declare(strict_types=1);

namespace Luster\Support\TemplateCheck;

/**
 * One template's profile, written from the code that draws it.
 *
 * Page values and page conditions are filled anywhere in the template, loop rows
 * included: every renderer either fills them before the loops run (while the loop
 * bodies are still in the template) or after the rows are drawn. A loop's own values
 * and conditions are only filled inside that loop (any depth, so a nested loop's rows
 * get them too).
 *
 * Early values and conditions are page tokens the renderer settles before it looks at
 * the template's loops at all (Members' {if_show_search}; {site_name} on the Owned
 * page), so they're filled whichever mode the template is drawn in, and a block of
 * an early condition that's removed takes its loops with it before any loop is
 * looked for: before the mode is picked, and before a once-only loop's first block
 * is found. One early condition can draw another view when it's on (TemplateView:
 * Members' country view), which works in its own order. Some early conditions are
 * always settled the same way ($fixed: a form's steps that no longer change).
 *
 * A form template also has a FormProfile: what its boxes send and what the form reads.
 */
final class TemplateProfile
{
    /** @var array<string, LoopProfile> */
    public readonly array $loops;

    /** @var array<string, string> each condition's opposite, both ways */
    private readonly array $oppositeOf;

    /** @var array<string, string> each condition that's another name for one ($derived with one name) => that one */
    private readonly array $aliasOf;

    /** @var list<array{0: string, 1: string}> the opposites as given, for with() */
    private readonly array $opposites;

    /**
     * @param list<string>              $values          page values, such as 'member_count'
     * @param list<string>              $conditions      page conditions, such as 'members'
     * @param list<LoopProfile>         $loops
     * @param list<TemplateMode>        $modes           empty for one mode: every loop, page tokens filled
     * @param list<array{0: string, 1: string}> $opposites conditions that are never both on, such as
     *                                                   ['affiliates', 'no_affiliates']
     * @param list<Need>                $needs
     * @param array<string, string>     $tokenTips       a Tip for a token as written, such as
     *                                                   '{fan_email}' => 'always blank on public pages'
     * @param list<string>              $looseConditions conditions the renderer removes with its own
     *                                                   code, which drops a stray tag in one state and
     *                                                   leaves it in the other (Members)
     * @param list<string>              $earlyValues     page values filled before the mode is picked
     * @param list<string>              $earlyConditions page conditions settled before the mode is picked
     *                                                   and before any loop is filled
     * @param TemplateView|null         $view            the view one early condition draws when it's on
     * @param string|null               $rowsWhen        the early condition that's on exactly when the loops
     *                                                   have rows (Codes' {if_codes}, from the same count):
     *                                                   off, nothing is listed, so the loops' blocks are
     *                                                   gone, nothing is needed, and the way the template
     *                                                   is drawn doesn't show
     * @param array<string, bool>       $fixed           early conditions the renderer always settles the
     *                                                   same way, on (true) or off, such as Update's
     *                                                   'signed_in' => false
     */
    public function __construct(
        /** The template's setting name, such as 'members_template'. */
        public readonly string $key,
        /** Its name on screen, such as 'Members List'. */
        public readonly string $label,
        public readonly array $values = [],
        public readonly array $conditions = [],
        array $loops = [],
        public readonly array $modes = [],
        array $opposites = [],
        public readonly array $needs = [],
        public readonly array $tokenTips = [],
        public readonly array $looseConditions = [],
        public readonly array $earlyValues = [],
        public readonly array $earlyConditions = [],
        public readonly ?TemplateView $view = null,
        public readonly ?string $rowsWhen = null,
        public readonly array $fixed = [],
        /** What a form template's boxes send and what the form reads; null for a page. */
        public readonly ?FormProfile $form = null,
        /**
         * Conditions the renderer works out from others: each is on exactly when any of
         * its list is on, such as Join's 'any_link' => ['update_url', 'lost_password_url'].
         * Only the ways that can happen are tried where conditions are tried together (a
         * form's needs). With one name, it's another name for that one: the same decision
         * everywhere (conditionKey()), such as Members' {if_fan_field:name} for a field
         * called name, which is settled from the same answer as {if_fan_name}. Neither it
         * nor its list is an early condition: those are settled one at a time, before
         * this is used.
         *
         * @var array<string, list<string>>
         */
        public readonly array $derived = [],
    ) {
        $byName = [];
        foreach ($loops as $loop) {
            $byName[$loop->name] = $loop;
        }
        $this->loops = $byName;

        $oppositeOf = [];
        foreach ($opposites as [$a, $b]) {
            $oppositeOf[$a] = $b;
            $oppositeOf[$b] = $a;
        }
        $this->oppositeOf = $oppositeOf;
        $this->opposites  = $opposites;

        $aliasOf = [];
        foreach ($derived as $name => $bases) {
            if (count($bases) === 1) {
                $aliasOf[$name] = $bases[0];
            }
        }
        $this->aliasOf = $aliasOf;
    }

    /**
     * The same profile with some of its parts given again, for a template checked where
     * more is known (TemplateCatalog::inContext(): a listing's own fields, its Country).
     *
     * @param list<LoopProfile>|null                  $loops
     * @param list<array{0: string, 1: string}>|null $opposites
     * @param list<Need>|null                         $needs
     * @param array<string, string>|null              $tokenTips
     * @param list<string>|null                       $looseConditions
     * @param array<string, list<string>>|null        $derived
     */
    public function with(
        ?array $loops = null,
        ?array $opposites = null,
        ?array $needs = null,
        ?array $tokenTips = null,
        ?array $looseConditions = null,
        ?FormProfile $form = null,
        ?array $derived = null,
    ): self {
        return new self(
            $this->key,
            $this->label,
            $this->values,
            $this->conditions,
            $loops ?? array_values($this->loops),
            $this->modes,
            $opposites ?? $this->opposites,
            $needs ?? $this->needs,
            $tokenTips ?? $this->tokenTips,
            $looseConditions ?? $this->looseConditions,
            $this->earlyValues,
            $this->earlyConditions,
            $this->view,
            $this->rowsWhen,
            $this->fixed,
            $form ?? $this->form,
            $derived ?? $this->derived,
        );
    }

    /** @return list<array{0: string, 1: string}> the conditions that are never both on, as given */
    public function opposites(): array
    {
        return $this->opposites;
    }

    /**
     * The mode a renderer picks: the first whose trigger is in the text, else the one
     * without triggers. Without modes: every loop, page tokens on.
     *
     * Trigger loops are looked for in $text, which for TemplateChecker is the template
     * once its early conditions are settled (Members looks for {each_member} after
     * its search blocks are gone); a pattern is tested on the template as written
     * ($asWritten, when that's different), as the Join Rules renderer tests it before
     * settling {if_gate_checkbox}.
     */
    public function modeFor(string $text, ?string $asWritten = null): TemplateMode
    {
        $fallback = null;
        foreach ($this->modes as $mode) {
            if ($mode->isFallback()) {
                $fallback ??= $mode;
                continue;
            }
            if ($this->modeMatches($mode, $text, $asWritten)) {
                return $mode;
            }
        }
        return $fallback ?? new TemplateMode('all', [], array_keys($this->loops));
    }

    /** Whether a mode's trigger is in this text, tested the way its renderer tests it (see modeFor()). */
    public function modeMatches(TemplateMode $mode, string $text, ?string $asWritten = null): bool
    {
        if ($mode->pattern !== null && preg_match($mode->pattern, $asWritten ?? $text) === 1) {
            return true;
        }
        foreach ($mode->triggers as $loop) {
            $found = $mode->triggerKind === TemplateMode::PAIR
                ? preg_match('/\{each_' . preg_quote($loop, '/') . '\}.*?\{\/each_' . preg_quote($loop, '/') . '\}/s', $text) === 1
                : str_contains($text, '{each_' . $loop . '}');
            if ($found) {
                return true;
            }
        }
        return false;
    }

    public function isPageValue(string $name): bool
    {
        return in_array($name, $this->values, true) || $this->isEarlyValue($name);
    }

    public function isPageCondition(string $name): bool
    {
        return in_array($name, $this->conditions, true) || $this->isEarlyCondition($name);
    }

    public function isEarlyValue(string $name): bool
    {
        return in_array($name, $this->earlyValues, true);
    }

    public function isEarlyCondition(string $name): bool
    {
        return in_array($name, $this->earlyConditions, true);
    }

    /**
     * Whether this way the early conditions come out (by key, as conditionKey() gives
     * them) is the profile's view: its condition is on.
     *
     * @param array<string, bool> $state
     */
    public function inView(array $state): bool
    {
        return $this->view !== null && $this->conditionIn($this->view->condition, $state) === true;
    }

    /**
     * Whether the loops list nothing this way the early conditions come out: $rowsWhen
     * is off.
     *
     * @param array<string, bool> $state
     */
    public function listsNothing(array $state): bool
    {
        return $this->rowsWhen !== null && $this->conditionIn($this->rowsWhen, $state) === false;
    }

    /**
     * A condition's value in a way the early conditions come out, or null when that way
     * doesn't say.
     *
     * @param array<string, bool> $state
     */
    public function conditionIn(string $condition, array $state): ?bool
    {
        [$key, $isKey] = $this->conditionKey($condition);
        return array_key_exists($key, $state) ? $state[$key] === $isKey : null;
    }

    /** Whether the renderer removes this condition's tags with its own code (see $looseConditions). */
    public function isLoose(string $name): bool
    {
        return in_array($name, $this->looseConditions, true);
    }

    /**
     * The loops whose rows fill a value.
     *
     * @return list<string>
     */
    public function loopsFillingValue(string $name): array
    {
        $loops = [];
        foreach ($this->loops as $loop) {
            if (in_array($name, $loop->values, true)) {
                $loops[] = $loop->name;
            }
        }
        return $loops;
    }

    /**
     * The loops whose rows decide a condition.
     *
     * @return list<string>
     */
    public function loopsDecidingCondition(string $name): array
    {
        $loops = [];
        foreach ($this->loops as $loop) {
            if (in_array($name, $loop->conditions, true)) {
                $loops[] = $loop->name;
            }
        }
        return $loops;
    }

    public function opposite(string $condition): ?string
    {
        return $this->oppositeOf[$condition] ?? null;
    }

    /**
     * One key for a condition and its opposite, and whether this condition is the key
     * itself (true) or its opposite (false): {if_x} on is the same as {if_no_x} off. A
     * condition that's another name for one ($derived) has that one's key, and so does
     * its opposite, the other way round.
     *
     * @return array{0: string, 1: bool}
     */
    public function conditionKey(string $condition): array
    {
        if (isset($this->aliasOf[$condition])) {
            return $this->conditionKey($this->aliasOf[$condition]);
        }
        $opposite = $this->opposite($condition);
        if ($opposite !== null && isset($this->aliasOf[$opposite])) {
            [$key, $isKey] = $this->conditionKey($this->aliasOf[$opposite]);
            return [$key, !$isKey];
        }
        return $opposite !== null && strcmp($opposite, $condition) < 0 ? [$opposite, false] : [$condition, true];
    }

    /**
     * Every token this template knows, as written, for spelling suggestions: values,
     * both tags of every condition, both tags of every loop.
     *
     * @return list<string>
     */
    public function knownTokens(): array
    {
        $tokens = [];
        foreach ([...$this->values, ...$this->earlyValues] as $value) {
            $tokens[] = '{' . $value . '}';
        }
        foreach ([...$this->conditions, ...$this->earlyConditions] as $condition) {
            $tokens[] = '{if_' . $condition . '}';
            $tokens[] = '{/if_' . $condition . '}';
        }
        foreach ($this->loops as $loop) {
            $tokens[] = '{each_' . $loop->name . '}';
            $tokens[] = '{/each_' . $loop->name . '}';
            foreach ($loop->values as $value) {
                $tokens[] = '{' . $value . '}';
            }
            foreach ($loop->conditions as $condition) {
                $tokens[] = '{if_' . $condition . '}';
                $tokens[] = '{/if_' . $condition . '}';
            }
        }

        return array_values(array_unique($tokens));
    }
}
