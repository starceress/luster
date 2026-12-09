<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 What one check of one email found, in its subject and in its body.
*/

declare(strict_types=1);

namespace Luster\Support\TemplateCheck;

final class EmailReport
{
    /**
     * @param list<Finding> $subject what's in the subject (or about it), Problems first
     * @param list<Finding> $body    what's in the body (or about it), Problems first
     */
    public function __construct(
        /**
         * Where the checked email came from: Finding::IN_BOX, IN_GLOBAL or IN_BUILT_IN;
         * null when nothing was checked (it's switched off, or it hands on to nothing).
         */
        public readonly ?string $source,
        /** What a switched-off email or an empty subject means, said once above the findings; '' otherwise. */
        public readonly string $note,
        public readonly array $subject,
        public readonly array $body,
    ) {}

    /**
     * The report as the panel gets it.
     *
     * @return array{source: ?string, note: string, subject: list<array<string, mixed>>, body: list<array<string, mixed>>}
     */
    public function toArray(): array
    {
        $each = static fn(array $findings): array => array_map(static fn(Finding $finding): array => $finding->toArray(), $findings);
        return [
            'source'  => $this->source,
            'note'    => $this->note,
            'subject' => $each($this->subject),
            'body'    => $each($this->body),
        ];
    }
}
