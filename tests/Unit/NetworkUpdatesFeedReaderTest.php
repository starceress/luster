<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Support\NetworkUpdates\FeedPage;
use Luster\Support\NetworkUpdates\FeedReader;
use PHPUnit\Framework\TestCase;

/**
 * Reading a page of a network's update feed. The fixtures copy the real feeds'
 * structure (WordPress RSS 2.0, read Dec 1 2026) with made-up subjects.
 */
final class NetworkUpdatesFeedReaderTest extends TestCase
{
    private const FIXTURES = __DIR__ . '/fixtures/network-updates/';

    public function testReadsEveryPostWithItsNumberTitleDateAndCategories(): void
    {
        $page = FeedReader::parse('tfl', (string) file_get_contents(self::FIXTURES . 'tfl-page.xml'));

        self::assertTrue($page->ok());
        self::assertSame('', $page->error());
        self::assertSame([900101, 900102, 900103, 900104, 900105], array_map(static fn($p) => $p->postId, $page->posts));

        $actors = $page->posts[3];
        self::assertSame('tfl', $actors->network);
        self::assertSame("Actors \u{2013} Finished", $actors->title);
        self::assertSame('https://thefanlistings.org/updates/2026/11/900104/', $actors->url);
        self::assertSame(strtotime('2026-11-23 18:48:34 UTC'), $actors->publishedAt);
        self::assertSame(['Actors', 'General'], $actors->categories, 'every category, as written');
        self::assertStringContainsString('Quill, Rosalind', $actors->html);

        self::assertSame(strtotime('2026-11-20 12:00:00 UTC'), $page->oldestPublishedAt());
    }

    public function testTheBodyComesFromContentEncodedWithItsMarkup(): void
    {
        $page = FeedReader::parse('tafl', (string) file_get_contents(self::FIXTURES . 'tafl-page.xml'));

        self::assertTrue($page->ok());
        self::assertCount(4, $page->posts);
        self::assertStringContainsString('<b>Closed:</b> (<i>OPEN</i> for application)', $page->posts[0]->html);
        self::assertSame(['Characters 0-M'], $page->posts[0]->categories);
    }

    public function testAFeedCutOffPartwayIsRefusedWhole(): void
    {
        $xml = (string) file_get_contents(self::FIXTURES . 'tfl-page.xml');
        $cut = substr($xml, 0, (int) strpos($xml, '<title>Games: Overdue</title>'));

        $page = FeedReader::parse('tfl', $cut);

        self::assertFalse($page->ok());
        self::assertSame(FeedPage::CUT_OFF, $page->problem);
        self::assertSame([], $page->posts, 'the posts before the cut are not read either');
        self::assertNotSame('', $page->error());
        self::assertNull($page->oldestPublishedAt());
    }

    public function testSpacesAfterTheClosingTagAreFine(): void
    {
        $xml = rtrim((string) file_get_contents(self::FIXTURES . 'tfl-page.xml')) . "\n\n  \r\n";

        self::assertTrue(FeedReader::parse('tfl', $xml)->ok());
    }

    public function testBrokenXmlIsUnreadable(): void
    {
        $page = FeedReader::parse('tfl', '<rss version="2.0"><channel><item><title>Oops</item></channel></rss>');

        self::assertSame(FeedPage::UNREADABLE, $page->problem);
        self::assertSame([], $page->posts);
    }

    public function testSomethingThatIsNotAnRssFeedIsUnreadable(): void
    {
        self::assertSame(FeedPage::UNREADABLE, FeedReader::parse('tfl', '<rss version="2.0"></rss>')->problem);
        self::assertSame(FeedPage::UNREADABLE, FeedReader::parse('tfl', '<html><body></body></html><!-- </rss>')->problem);
    }

    public function testAnExternalEntityIsNeverRead(): void
    {
        $secret = tempnam(sys_get_temp_dir(), 'lstr-xxe-');
        file_put_contents($secret, 'TOP-SECRET-FROM-DISK');

        try {
            $uri = 'file:///' . ltrim(str_replace('\\', '/', $secret), '/');
            $xml = '<?xml version="1.0"?>'
                . '<!DOCTYPE rss [<!ENTITY xxe SYSTEM "' . $uri . '">]>'
                . '<rss version="2.0" xmlns:content="http://purl.org/rss/1.0/modules/content/"><channel><item>'
                . '<title>&xxe;</title><guid>https://thefanlistings.org/updates/?p=1</guid>'
                . '<pubDate>Sun, 22 Nov 2026 20:10:46 +0000</pubDate>'
                . '<content:encoded>&xxe;</content:encoded></item></channel></rss>';

            $page = FeedReader::parse('tfl', $xml);

            self::assertSame(FeedPage::UNREADABLE, $page->problem, 'a feed with a DOCTYPE is refused before parsing');
            self::assertSame([], $page->posts);
        } finally {
            unlink($secret);
        }
    }

    public function testAnEntityDeclarationWithoutADoctypeLineIsRefusedToo(): void
    {
        $xml = '<rss version="2.0"><!ENTITY x "y"><channel></channel></rss>';

        self::assertSame(FeedPage::UNREADABLE, FeedReader::parse('tfl', $xml)->problem);
    }

    public function testAnItemWithoutAPostNumberOrADateIsSkipped(): void
    {
        $xml = '<rss version="2.0" xmlns:content="http://purl.org/rss/1.0/modules/content/"><channel>'
            . '<item><title>No number</title><guid>https://thefanlistings.org/updates/hello</guid><link>https://thefanlistings.org/updates/hello/</link>'
            . '<pubDate>Sun, 22 Nov 2026 20:10:46 +0000</pubDate><content:encoded>x</content:encoded></item>'
            . '<item><title>No date</title><guid>https://thefanlistings.org/updates/?p=7</guid>'
            . '<pubDate>someday</pubDate><content:encoded>x</content:encoded></item>'
            . '<item><title>Number from the link</title><guid>abc</guid><link>https://www.animefanlistings.com/updates/2026/12/19989/</link>'
            . '<pubDate>Tue, 01 Dec 2026 18:13:06 +0000</pubDate><description>plain body</description></item>'
            . '</channel></rss>';

        $page = FeedReader::parse('tafl', $xml);

        self::assertTrue($page->ok());
        self::assertCount(1, $page->posts);
        self::assertSame(19989, $page->posts[0]->postId);
        self::assertSame('plain body', $page->posts[0]->html, 'the description when there is no content:encoded');
        self::assertSame([], $page->posts[0]->categories);
    }

    public function testAnUnknownNetworkThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        FeedReader::parse('other', '<rss></rss>');
    }

    public function testAnUnknownProblemThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        FeedPage::failed('nonsense');
    }
}
