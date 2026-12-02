<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 One post from a network's update feed (TFL or TAFL), as the feed gave it.
*/

declare(strict_types=1);

namespace Luster\Support\NetworkUpdates;

/**
 * A post read from an update feed. Nothing here is checked or cleaned beyond what
 * FeedReader does; UpdatePostReader works out what the post says.
 */
final class UpdatePost
{
    /**
     * @param string       $network      'tfl' or 'tafl'.
     * @param int          $postId       The number in the post's guid (?p=104705).
     * @param int          $publishedAt  Unix time.
     * @param list<string> $categories   The post's RSS <category> values, as written.
     * @param string       $html         The post's body (<content:encoded>).
     */
    public function __construct(
        public readonly string $network,
        public readonly int $postId,
        public readonly string $title,
        public readonly string $url,
        public readonly int $publishedAt,
        public readonly array $categories,
        public readonly string $html,
    ) {}
}
