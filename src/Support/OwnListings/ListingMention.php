<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 A stored mention that may be about one of the owner's listings, with its post.
*/

declare(strict_types=1);

namespace Luster\Support\OwnListings;

final class ListingMention
{
    /**
     * @param list<string> $spellings  Other spellings merged into it (subject_spellings).
     * @param list<string> $categories The post's categories, as the feed gives them.
     */
    public function __construct(
        public readonly int $id,
        public readonly int $postRef,
        public readonly int $postId,
        public readonly string $network,
        public readonly string $status,
        public readonly string $subject,
        public readonly array $spellings,
        /** SubjectName::address() of its link, '' when it has none. */
        public readonly string $linkNorm,
        public readonly string $groupLabel,
        public readonly string $groupNorm,
        public readonly string $section,
        public readonly ?string $deadline,
        public readonly array $categories,
        public readonly int $publishedAt,
        public readonly string $postUrl,
        public readonly string $postTitle,
        /** Its link as written, '' when it has none; a relative one has no $linkNorm but is still a link. */
        public readonly string $linkUrl = '',
    ) {}
}
