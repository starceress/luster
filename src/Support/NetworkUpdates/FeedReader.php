<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Reads one page of a network's update feed (WordPress RSS 2.0) into posts.
 Fetching the page is GuardedFetch's job; this only reads what came back.
*/

declare(strict_types=1);

namespace Luster\Support\NetworkUpdates;

/**
 * RSS → UpdatePost list.
 *
 * Safe XML reading: a feed with a DOCTYPE or an entity declaration is refused
 * before it's parsed (an update feed never has one), and the parser runs with
 * LIBXML_NONET (no network) and never LIBXML_NOENT (entities are never expanded
 * from outside).
 *
 * A body that doesn't end with </rss> was cut off on the way and is refused whole.
 * An item without a post number or a readable date is skipped: it can't be stored
 * or placed in time.
 */
final class FeedReader
{
    public const NETWORKS = ['tfl', 'tafl'];

    private const CONTENT_NAMESPACE = 'http://purl.org/rss/1.0/modules/content/';

    public static function parse(string $network, string $xml): FeedPage
    {
        if (!in_array($network, self::NETWORKS, true)) {
            throw new \InvalidArgumentException('Unknown network: ' . $network);
        }

        if (preg_match('#</rss>\s*\z#i', $xml) !== 1) {
            return FeedPage::failed(FeedPage::CUT_OFF);
        }

        if (preg_match('/<!(?:DOCTYPE|ENTITY)/i', $xml) === 1) {
            return FeedPage::failed(FeedPage::UNREADABLE);
        }

        $previous = libxml_use_internal_errors(true);
        try {
            $rss = simplexml_load_string($xml, \SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        if ($rss === false || $rss->getName() !== 'rss' || !isset($rss->channel)) {
            return FeedPage::failed(FeedPage::UNREADABLE);
        }

        $posts = [];
        foreach ($rss->channel->item as $item) {
            $post = self::post($network, $item);
            if ($post !== null) {
                $posts[] = $post;
            }
        }

        return FeedPage::read($posts);
    }

    private static function post(string $network, \SimpleXMLElement $item): ?UpdatePost
    {
        $link   = trim((string) $item->link);
        $postId = self::postId(trim((string) $item->guid), $link);
        if ($postId === null) {
            return null;
        }

        $publishedAt = strtotime(trim((string) $item->pubDate));
        if ($publishedAt === false) {
            return null;
        }

        $categories = [];
        foreach ($item->category as $category) {
            $category = trim((string) $category);
            if ($category !== '') {
                $categories[] = $category;
            }
        }

        $content = $item->children(self::CONTENT_NAMESPACE);
        $html    = isset($content->encoded) ? (string) $content->encoded : (string) $item->description;

        return new UpdatePost($network, $postId, trim((string) $item->title), $link, $publishedAt, $categories, $html);
    }

    /** WordPress's guid is "...?p=104705"; its link ends in the same number ("/2026/12/104705/"). */
    private static function postId(string $guid, string $link): ?int
    {
        if (preg_match('/[?&]p=(\d{1,10})\b/', $guid, $m) === 1 || preg_match('#/(\d{1,10})/?\z#', $link, $m) === 1) {
            $id = (int) $m[1];

            return $id > 0 ? $id : null;
        }

        return null;
    }
}
