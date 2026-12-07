<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 One HTML tag the Template Checker counts when it looks for tags left open.
*/

declare(strict_types=1);

namespace Luster\Support\TemplateCheck;

final class HtmlTag
{
    public function __construct(
        /** Byte offset of the '<'. */
        public readonly int $offset,
        /** The tag as written, up to and including its '>'. */
        public readonly string $raw,
        /** Lower case: div, ul, ol, table, section, span or a. */
        public readonly string $name,
        public readonly bool $closing,
    ) {}
}
