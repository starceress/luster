<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 What UpdatePostReader made of one post.
*/

declare(strict_types=1);

namespace Luster\Support\NetworkUpdates;

final class PostReading
{
    /**
     * @param list<UpdateMention> $mentions      Every listing the post names under a heading Luster knows,
     *                                           one per mentionKey().
     * @param list<string>        $unrecognised  Headings Luster doesn't know, as written. The subjects
     *                                           under them weren't read.
     */
    public function __construct(
        public readonly array $mentions,
        public readonly array $unrecognised,
    ) {}
}
