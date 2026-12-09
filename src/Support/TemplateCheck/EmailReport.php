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
     * The report as the Check panel shows it: the subject's findings, then the body's, each
     * saying which box it's in, how many there are of each level, and how many are new.
     *
     * @return array{source: ?string, note: string, findings: list<array<string, mixed>>, counts: array<string, int>, new: int}
     */
    public function panel(): array
    {
        $counts   = [Finding::PROBLEM => 0, Finding::CHECK => 0, Finding::TIP => 0];
        $new      = 0;
        $findings = [];
        foreach (['subject' => $this->subject, 'body' => $this->body] as $box => $found) {
            foreach ($found as $finding) {
                $counts[$finding->level]++;
                if ($finding->new) {
                    $new++;
                }
                $findings[] = $finding->toArray() + ['box' => $box];
            }
        }

        return [
            'source'   => $this->source,
            'note'     => $this->note,
            'findings' => $findings,
            'counts'   => $counts,
            'new'      => $new,
        ];
    }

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
