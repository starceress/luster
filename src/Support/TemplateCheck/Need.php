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
     */
    public function __construct(
        /** Part of the finding's code ('needs:' . $id), so keep it stable. */
        public readonly string $id,
        public readonly array $anyOf,
        public readonly string $message,
        public readonly string $level = Finding::PROBLEM,
        /** A pattern for hand-written HTML that does the same job, or null. */
        public readonly ?string $orHtml = null,
        public readonly array $modes = [],
    ) {}
}
