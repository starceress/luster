<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 What TemplateScanner found in one template.
*/

declare(strict_types=1);

namespace Luster\Support\TemplateCheck;

final class TemplateScan
{
    /**
     * @param list<ScannedToken>                                 $tokens  in order
     * @param list<HtmlTag>                                      $tags    the counted tags outside comments and
     *                                                                    code, in order
     * @param list<array{0: int, 1: int, 2: string, 3: string}>  $regions comments, code and text boxes as [start,
     *                                                                    end, kind, what] (what: 'comment',
     *                                                                    'script', 'style', 'attribute' or
     *                                                                    'textarea', whose kind is IN_TEXT),
     *                                                                    in order, never overlapping
     * @param list<array{0: int, 1: string}>                     $php     each "<?php" or "<?=" outside comments,
     *                                                                    as [offset, text]
     * @param list<array{0: int, 1: int}>                        $markup  every HTML tag's own text, from its '<'
     *                                                                    to just past its '>', in order; only
     *                                                                    tags outside $regions (a "<form>" in a
     *                                                                    comment or a <textarea> isn't a tag)
     */
    public function __construct(
        public readonly array $tokens,
        public readonly array $tags,
        public readonly array $regions,
        public readonly array $php,
        public readonly array $markup = [],
    ) {}

    /** Which kind of place an offset is in: ScannedToken::IN_TEXT, IN_COMMENT or IN_CODE. */
    public function whereAt(int $offset): string
    {
        return $this->regionAt($offset)[2] ?? ScannedToken::IN_TEXT;
    }

    /**
     * The comment, code or text box an offset is in, or null in the page's own text.
     *
     * @return array{0: int, 1: int, 2: string, 3: string}|null
     */
    public function regionAt(int $offset): ?array
    {
        return self::spanAt($this->regions, $offset);
    }

    /**
     * The HTML tag whose markup an offset is in (its name or attributes), or null.
     *
     * @return array{0: int, 1: int}|null
     */
    public function markupAt(int $offset): ?array
    {
        return self::spanAt($this->markup, $offset);
    }

    /** Whether an HTML tag starts at this offset. */
    public function isTagStart(int $offset): bool
    {
        return ($this->markupAt($offset)[0] ?? -1) === $offset;
    }

    /**
     * The span holding an offset, from spans in order that never overlap: a binary
     * search for the last one starting at or before it.
     *
     * @template T of array
     * @param list<T> $spans
     * @return T|null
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
