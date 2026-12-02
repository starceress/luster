<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 One page of a network's update feed, read: its posts, or why it couldn't be read.
*/

declare(strict_types=1);

namespace Luster\Support\NetworkUpdates;

/**
 * What FeedReader made of one page of a feed. A page that couldn't be read whole
 * has no posts at all: a feed cut off partway is never read as far as it goes,
 * because the posts it's missing would look like posts that scrolled off.
 */
final class FeedPage
{
    /** The feed ended before its closing </rss>: cut off on the way. */
    public const CUT_OFF = 'cut_off';

    /** Not a feed Luster can read: broken XML, a DOCTYPE, or no RSS channel. */
    public const UNREADABLE = 'unreadable';

    private const MESSAGES = [
        self::CUT_OFF    => 'The update feed arrived cut off partway.',
        self::UNREADABLE => 'The update feed couldn\'t be read.',
    ];

    /** @param list<UpdatePost> $posts */
    private function __construct(
        public readonly array $posts,
        /** '' when the page was read, or CUT_OFF / UNREADABLE. */
        public readonly string $problem,
    ) {}

    /** @param list<UpdatePost> $posts */
    public static function read(array $posts): self
    {
        return new self($posts, '');
    }

    public static function failed(string $problem): self
    {
        if (!isset(self::MESSAGES[$problem])) {
            throw new \InvalidArgumentException('Unknown feed problem: ' . $problem);
        }

        return new self([], $problem);
    }

    public function ok(): bool
    {
        return $this->problem === '';
    }

    /** The problem in plain words; '' when the page was read. */
    public function error(): string
    {
        return self::MESSAGES[$this->problem] ?? '';
    }

    /** When the page's oldest post was published, or null for a page with no posts. */
    public function oldestPublishedAt(): ?int
    {
        $oldest = null;
        foreach ($this->posts as $post) {
            if ($oldest === null || $post->publishedAt < $oldest) {
                $oldest = $post->publishedAt;
            }
        }

        return $oldest;
    }
}
