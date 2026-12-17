<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Support\WebLink;
use PHPUnit\Framework\TestCase;

/** Which saved websites may be linked and saved (S5 of the Code Categories & Donors plan). */
final class WebLinkTest extends TestCase
{
    public function testWebsitesAreKeptAsTheyAre(): void
    {
        foreach ([
            'https://example.com',
            'http://example.com/fan/',
            'HTTPS://EXAMPLE.COM/Page?x=1&y=2#top',
            'https://café.example/ñ',
            'http://user@example.com:8080/',
            'http://[::1]/', 'https://xn--caf-dma.example/', 'http://192.168.0.1/', 'https://my_host.example/',
            'https://example.com./', 'https://例え.テスト/', "https://cafe\u{0301}.example/", 'https://उदाहरण.भारत/',
            'https://l·l.cat/', 'https://example。com/', 'https://ex%61mple.com/', 'https://ｅｘａｍｐｌｅ.com/', 'https://１２３.example/',
            "https://a\u{200B}b.example/", 'https://ｶﾌｪ.example/', 'https://ｎ/', 'https://a！b.example/',
        ] as $url) {
            self::assertSame($url, WebLink::http($url), $url);
        }
    }

    public function testAnythingElseIsNull(): void
    {
        foreach ([
            null, '', 'javascript:alert(1)', 'JaVaScRiPt:alert(1)', 'data:text/html,<b>x</b>', 'ftp://example.com/',
            'example.com', '//example.com/', 'http:/example.com', 'http://', 'https:example.com',
            ' https://example.com', "https://exa mple.com", "java\tscript:alert(1)", "https://example.com/\n",
            "https://example.com\x00", 'mailto:a@example.com', 'http:///path',
            'https://%', 'http://[not-ipv6]/', 'https://exa<mple.com/', "https://\xff.example/", "https://\u{0301}cafe.example/",
            "https://a.\u{0301}b.example/", 'https://%3C.example/', 'https://a%25b.example/', 'https://a|b.example/', 'https://a^b.example/',
            'https://a／b.example/', 'https://a＠b.example/', 'https://a＃b.example/', 'https://a﹫b.example/', 'https://a：b.example/',
            "https://\u{200B}/", "https://\u{FEFF}\u{00AD}/x", 'https://./', 'https://。．/', 'https://a︓b.example/', 'https://a℅b.example/',
            'https://a＼b.example/', 'https://a｜b.example/',
        ] as $url) {
            self::assertNull(WebLink::http($url), var_export($url, true));
        }
    }

    public function testTheReportLine(): void
    {
        self::assertNull(WebLink::notKept(0, 'donor website', 'donor websites'));
        self::assertSame("1 donor website wasn't kept: it doesn't start with http:// or https://.", WebLink::notKept(1, 'donor website', 'donor websites'));
        self::assertSame("3 donor websites weren't kept: they don't start with http:// or https://.", WebLink::notKept(3, 'donor website', 'donor websites'));
    }
}
