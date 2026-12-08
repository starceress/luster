<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 A page an early condition draws another way when it's on.
*/

declare(strict_types=1);

namespace Luster\Support\TemplateCheck;

/**
 * Members' country view (MembersTemplateRenderer::renderWithBody()): when the list is
 * sorted by country, the renderer draws the template another way than the member list.
 * It's a way the page is drawn whether the template names its condition or not.
 *
 * It only uses the template when the template as written has a whole
 * {each_LOOP}...{/each_LOOP}; without one, the page shows its own view instead. It
 * settles the other early conditions (those in $off always off), puts its own list in
 * place of the first whole block it then finds, and only after that settles this
 * condition, so a list inside the opposite's block goes with it, then those in $on,
 * which are always on here. The loop fills no rows, so every other block of it shows
 * as typed.
 */
final class TemplateView
{
    /**
     * @param list<string> $off early conditions that are always off in this view
     * @param list<string> $on  page conditions that are always on in this view, settled
     *                          after its own condition (with their opposites), such as
     *                          'members': the country view is only drawn with members
     */
    public function __construct(
        /** The early condition that's on in this view, such as 'country_sort'. */
        public readonly string $condition,
        /** The loop whose first block the renderer's own list takes, such as 'member'. */
        public readonly string $loop,
        public readonly array $off = [],
        public readonly array $on = [],
    ) {}

    /** Whether the template as written has a whole block of the loop, so this view uses it. */
    public function usesTemplate(string $text): bool
    {
        return preg_match($this->pattern(), $text) === 1;
    }

    /**
     * The first whole block of the loop in this text, as the renderer's lazy pattern
     * finds it: [start, end, where its body starts, where its body ends], or null.
     *
     * @return array{0: int, 1: int, 2: int, 3: int}|null
     */
    public function firstBlock(string $text): ?array
    {
        if (preg_match($this->pattern(), $text, $m, PREG_OFFSET_CAPTURE) !== 1) {
            return null;
        }
        $start = $m[0][1];
        $end   = $start + strlen($m[0][0]);
        return [$start, $end, $start + strlen('{each_' . $this->loop . '}'), $end - strlen('{/each_' . $this->loop . '}')];
    }

    private function pattern(): string
    {
        $name = preg_quote($this->loop, '/');
        return '/\{each_' . $name . '\}.*?\{\/each_' . $name . '\}/s';
    }
}
