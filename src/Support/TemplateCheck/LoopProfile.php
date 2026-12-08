<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 One {each_x} loop of a template, and what it fills for each row.
*/

declare(strict_types=1);

namespace Luster\Support\TemplateCheck;

final class LoopProfile
{
    /**
     * @param list<string> $values     names its rows fill, such as 'fan_name'
     * @param list<string> $conditions names of the conditions its rows decide
     * @param list<string> $listed     the page's conditions that are on whenever it has a
     *                                 row, such as 'members' for 'member': inside a row,
     *                                 they're on and their opposites off, whether the page
     *                                 decides them before the loop or after it
     */
    public function __construct(
        /** The loop's name without "each_", such as 'member'. */
        public readonly string $name,
        public readonly array $values = [],
        public readonly array $conditions = [],
        /**
         * The loop it only works inside, such as 'kim_listing' for 'kim_member' in
         * the grouped KIM list; null when it works anywhere.
         */
        public readonly ?string $parent = null,
        /** Only the first block is filled (Members and Affiliates); a second shows as typed. */
        public readonly bool $once = false,
        public readonly array $listed = [],
    ) {}
}
