<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Something a template can't work without: a loop, a form's button, a box.
*/

declare(strict_types=1);

namespace Luster\Support\TemplateCheck;

final class Need
{
    /**
     * @param list<string> $anyOf tokens as written; any one of them is enough. A loop
     *                            counts only when both its tags are there and filled.
     * @param list<string> $modes the modes this applies in, by name; empty for all
     *                            (not for one decided as written)
     * @param list<string> $when  tokens as written: when any is there where it shows (or
     *                            $whenHtml is), and only then, this is needed. Empty
     *                            with no $whenHtml: always
     */
    public function __construct(
        /** Part of the finding's code ('needs:' . $id), so keep it stable. */
        public readonly string $id,
        public readonly array $anyOf,
        public readonly string $message,
        public readonly string $level = Finding::PROBLEM,
        /**
         * A pattern for a hand-written HTML tag that does the same job, or null: matched
         * against each tag as TagReader::written() puts it (its attributes read the way
         * browsers read them, each written once and one way).
         */
        public readonly ?string $orHtml = null,
        public readonly array $modes = [],
        /**
         * Whether the renderer decides it on the template as written, before it settles
         * anything, by looking for the text alone (Codes' str_contains()): any of $anyOf
         * anywhere will do, and it's said once, not for some of the ways the early
         * conditions come out.
         */
        public readonly bool $asWritten = false,
        public readonly array $when = [],
        /** A pattern for a hand-written HTML tag that makes this needed too, or null, matched like $orHtml. */
        public readonly ?string $whenHtml = null,
    ) {}

    /** Whether this is only needed when something else is there ($when, $whenHtml). */
    public function isConditional(): bool
    {
        return $this->when !== [] || $this->whenHtml !== null;
    }
}
