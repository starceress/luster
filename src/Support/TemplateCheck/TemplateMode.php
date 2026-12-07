<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 One way a renderer can draw a template, picked by which loops the template has.
*/

declare(strict_types=1);

namespace Luster\Support\TemplateCheck;

/**
 * Some renderers draw a template differently depending on what's in it. The Owned page
 * is "sectioned" when the template has {each_current} (or another status loop), and
 * then fills page tokens like {total_count}; otherwise it's "flat", and only fills
 * {each_listing}. Members without a whole {each_member}...{/each_member} repeats the
 * whole template once per member. A Join Rules text with no HTML in it is read as
 * plain lines. Each renderer's own test picks the mode, and so does the checker
 * (TemplateProfile::modeFor(), TemplateChecker for conditions settled first).
 */
final class TemplateMode
{
    /** A trigger loop counts when its opening tag is anywhere (str_contains(), as Owned and Joined do). */
    public const OPENER = 'opener';

    /** A trigger loop counts only as a whole {each_x}...{/each_x} (preg_match(), as Members does). */
    public const PAIR = 'pair';

    /**
     * @param list<string> $triggers loop names that pick this mode (see $triggerKind); empty,
     *                               with no $pattern, for the mode used when no other is picked
     * @param list<string> $loops    the loops this mode fills
     */
    public function __construct(
        public readonly string $name,
        public readonly array $triggers,
        public readonly array $loops,
        /** Whether page values and page conditions are filled (early ones always are, see TemplateProfile). */
        public readonly bool $pageTokens = true,
        /**
         * Without page tokens: when they are filled, for the finding's wording, such as
         * 'when the template has an {each_member} loop'.
         */
        public readonly string $pageTokensOnlyWhen = '',
        /** The loop whose rows the whole template is, when it has none (Members' old style). */
        public readonly ?string $rowOf = null,
        /** A Tip given whenever a template is drawn this way, or ''. */
        public readonly string $tip = '',
        /** OPENER or PAIR: how a trigger loop has to be there. */
        public readonly string $triggerKind = self::OPENER,
        /** Or a pattern that picks this mode when the template matches it, as written. */
        public readonly ?string $pattern = null,
    ) {}

    /** Whether this is the mode used when no other is picked. */
    public function isFallback(): bool
    {
        return $this->triggers === [] && $this->pattern === null;
    }
}
