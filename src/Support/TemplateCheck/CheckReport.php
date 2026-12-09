<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 What one check of one box found, and which text it checked.
*/

declare(strict_types=1);

namespace Luster\Support\TemplateCheck;

final class CheckReport
{
    /**
     * @param list<Finding> $findings Problems first, then Checks, then Tips
     */
    public function __construct(
        /**
         * Where the checked text came from: Finding::IN_BOX, IN_GLOBAL or IN_BUILT_IN; null
         * when nothing was checked (an empty box whose page draws Luster's own layout, or
         * nothing at all).
         */
        public readonly ?string $source,
        /** What an empty box means for fans, said once above the findings; '' for a box with text. */
        public readonly string $note,
        public readonly array $findings,
    ) {}

    /**
     * The report as the panel gets it.
     *
     * @return array{source: ?string, note: string, findings: list<array<string, mixed>>}
     */
    public function toArray(): array
    {
        return [
            'source'   => $this->source,
            'note'     => $this->note,
            'findings' => array_map(static fn(Finding $finding): array => $finding->toArray(), $this->findings),
        ];
    }
}
