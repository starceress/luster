<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Import\FanaticallyTemplateTranslator;
use Luster\Import\TemplateAddresses as A;
use PHPUnit\Framework\TestCase;

/**
 * The addresses an owner wrote into their Fanatically templates (5C-4): what's
 * found, what's left out, the two marks, and the bounds.
 */
final class TemplateAddressesTest extends TestCase
{
    /** Each attribute a browser loads or follows, quoted with ", with ', or not at all. */
    public function testEachAttributeIsFoundQuotedEveryWay(): void
    {
        $html = '';
        $want = [];
        foreach (['src', 'href', 'action', 'background', 'poster'] as $attribute) {
            foreach (['"', "'", ''] as $i => $quote) {
                $address = $attribute . '-' . $i . '.png';
                $html   .= '<x ' . strtoupper($attribute[0]) . substr($attribute, 1) . ' = ' . $quote . $address . $quote . '>';
                $want[]  = $address;
            }
        }
        $html  .= '<img srcset="one.png 1x, two.png 2x,three.png">';
        $want   = array_merge($want, ['one.png', 'two.png', 'three.png']);
        $html  .= '<img data-src="not-this.png" data-href=\'nor-this.png\'>';

        [$found, $count] = self::find($html, 'display', []);
        self::assertSame(array_slice($want, 0, A::KEPT), $found);
        self::assertSame(count($want), $count);
    }

    /** url(...) in style attributes, <style> blocks and style.css, each way it can be written. */
    public function testUrlIsFoundInStyleAttributesStyleBlocksAndTheStylesheet(): void
    {
        $html = '<div style="background: url(\'a.png\')"></div><div style=\'background:url("b.png")\'></div>'
            . '<div style="background:URL( c.png )"></div><p>url(not-in-a-style.png)</p>'
            . '<STYLE type="text/css">.x { background: url(d.png) } .y { background: url("e.png") }</STYLE>';
        self::assertSame([['a.png', 'b.png', 'c.png', 'd.png', 'e.png'], 5], self::find($html, 'display', []));

        $css = 'body { background: url("/img/body.png"); } .a { background: url(\'a.png\') } .b{background:url(b.png)} .c{background:url()}';
        self::assertSame([['/img/body.png', 'a.png', 'b.png'], 3], self::find($css, 'style', []));
    }

    /**
     * Left out: empty values, anchors, mailto:, tel:, data: and javascript:, and a
     * token the file knows on its own (maybe with a ?query or #anchor). Listed: a
     * known token with a path after it, and any token the file doesn't know.
     */
    public function testWhatIsntAnAddressToKeepIsLeftOut(): void
    {
        $html = '<a href="">e</a><a href="#top">a</a><a href="mailto:me@site.net">m</a><a href="TEL:123">t</a>'
            . '<img src="data:image/png;base64,AAAA"><a href="javascript:void(0)">j</a>'
            . '<a href="{listing_url}">l</a><a href="{listing_url}#top">l</a><a href=" {listing_url}?x=1 ">l</a>'
            . '<img src="{listing_url}fanatically/images/banner.png"><img src="{some_unknown_token}/x.png"><a href="{title}">u</a>';

        self::assertSame(
            [['{listing_url}fanatically/images/banner.png', '{some_unknown_token}/x.png', '{title}'], 3],
            self::find($html, 'display', ['{listing_url}']),
        );
        self::assertSame(
            [['{listing_url}fanatically/images/banner.png', '{some_unknown_token}/x.png'], 2],
            self::find($html, 'display', ['{listing_url}', '{title}']),
        );
    }

    /** Comments are taken out first: Fanatically never showed them. One never closed hides the rest. */
    public function testWhatsInACommentIsLeftOut(): void
    {
        $html = '<!-- <img src="old.png"> --><img src="new.png"><style>/* url(old.css.png) */ a { background: url(new.css.png) }</style>'
            . '<!-- never closed <img src="hidden.png">';
        self::assertSame([['new.png', 'new.css.png'], 2], self::find($html, 'display', []));

        self::assertSame([['b.png'], 1], self::find('/* .a { background: url(a.png) } */ .b { background: url(b.png) } /* url(c.png)', 'style', []));
    }

    /** An email's links are its http:// and https:// ones, without the sentence's own punctuation. */
    public function testAnEmailsLinksAreFound(): void
    {
        $email = "Hi {name}!\nSee https://site.net/fanatically/banner.png. Or (http://site.net/{id}),\nand <a href=\"mailto:x@y\">me</a> or ftp://x.";
        self::assertSame([['https://site.net/fanatically/banner.png', 'http://site.net/{id}'], 2], self::find($email, 'email', []));
    }

    /**
     * The first KEPT different addresses are kept, in the order they're in the
     * file whatever kind they are, each cut to CHARS, with how many different ones
     * there were.
     */
    public function testTheFirstOnesAreKeptWithHowManyThereWere(): void
    {
        $html = '<div style="background:url(first.png)"></div>';
        for ($i = 1; $i <= 50; $i++) {
            $html .= '<img src="img-' . $i . '.png"><img src="img-' . $i . '.png">';
        }
        [$found, $count] = self::find($html, 'display', []);
        self::assertCount(A::KEPT, $found);
        self::assertSame('first.png', $found[0], 'In the file\'s order, whatever kind each is');
        self::assertSame('img-19.png', $found[A::KEPT - 1]);
        self::assertSame(51, $count, 'Each different one once');

        [$found] = self::find('<img src="' . str_repeat('é', 300) . '">', 'display', []);
        self::assertSame(A::CHARS, mb_strlen($found[0]));
        self::assertStringEndsWith('...', $found[0]);
    }

    /**
     * The two marks: in the Fanatically folder when a path part is its name (the
     * install root's last part; unknown for the top of the ZIP or no folder), and
     * relative with no scheme, no leading / and no token at the start.
     */
    public function testTheMarks(): void
    {
        foreach (['/fanatically/images/x.png', 'https://site.net/Fanatically/x.png', '{listing_url}fanatically/images/x.png', '../fanatically/x.png', '//cdn.site.net/fanatically/x'] as $inside) {
            self::assertTrue(A::marks($inside, 'fl/fanatically')['folder'], $inside);
        }
        foreach (['https://fanatically.site.net/x.png', 'https://fanatically/x.png', '//fanatically/x.png', '/fanatically-old/x.png', '/images/x.png?dir=fanatically', 'x.png#fanatically'] as $outside) {
            self::assertFalse(A::marks($outside, 'fl/fanatically')['folder'], $outside);
        }
        self::assertTrue(A::marks('/fanatically/x.png', 'fanatically')['folder']);
        self::assertFalse(A::marks('/fanatically/x.png', '')['folder'], 'The top of the ZIP is the folder: its name isn\'t known');
        self::assertFalse(A::marks('/fanatically/x.png', null)['folder'], 'No Fanatically folder');

        foreach (['images/x.png', '../x.png', 'x.png?a=1'] as $relative) {
            self::assertTrue(A::marks($relative, null)['relative'], $relative);
        }
        foreach (['/x.png', 'https://site.net/x.png', '//cdn/x.png', '{listing_url}x.png', '{some_unknown_token}/x.png', 'ftp://x'] as $notRelative) {
            self::assertFalse(A::marks($notRelative, null)['relative'], $notRelative);
        }
    }

    /**
     * A 512 KB file full of addresses, unclosed comments and unclosed style blocks
     * stays quick and small: each kind is one pass, and only a few are kept.
     */
    public function testA512KbFileOfAddressesStaysQuickAndSmall(): void
    {
        $html = '';
        for ($i = 0; strlen($html) < 512 * 1024 - 200; $i++) {
            $html .= match ($i % 6) {
                0       => '<img src="a/' . $i . '.png">',
                1       => '<a href=\'b/' . $i . '\'>',
                2       => '<div style="background:url(c/' . $i . '.png)">',
                3       => '<style>.x{background:url(d/' . $i . '.png)}',
                4       => '<img srcset="e/' . $i . '.png 1x, f/' . $i . '.png 2x">',
                default => '<a href="#x">/*',
            };
        }
        $html = substr($html, 0, 512 * 1024 - 100) . '<!--';
        if (function_exists('memory_reset_peak_usage')) {
            memory_reset_peak_usage();
        }
        $before = memory_get_peak_usage();
        $start  = microtime(true);

        [$found, $count] = self::find($html, 'display', []);
        self::assertSame('a/0.png', $found[0]);
        self::assertCount(A::KEPT, $found);
        self::assertGreaterThan(10000, $count, 'Every one is counted');
        self::assertLessThan(5.0, microtime(true) - $start);
        self::assertLessThan(48 * 1024 * 1024, memory_get_peak_usage() - $before);

        $start = microtime(true);
        self::find(str_repeat('<!--', 128 * 1024), 'display', []);
        self::find(str_repeat('/*', 256 * 1024), 'style', []);
        self::find(str_repeat('<style>', 70000), 'display', []);
        self::find(str_repeat('src="', 100000), 'display', []);
        self::find(str_repeat('"\\"\\\'', 100000) . 'url("', 'style', []);
        self::assertLessThan(5.0, microtime(true) - $start, 'Nothing unclosed takes long');
    }

    /**
     * An address keeps where it first appears, whichever kind of place meets it
     * first: a background first in a page, then twenty pictures, then a picture of
     * that same background, still lists the background first.
     */
    public function testAnAddressKeepsWhereItFirstAppears(): void
    {
        $html = '<div style="background:url(/fanatically/bg.png)"></div>';
        for ($i = 1; $i <= 20; $i++) {
            $html .= '<img src="img-' . $i . '.png">';
        }
        $html .= '<img src="/fanatically/bg.png">';

        [$found, $count] = self::find($html, 'display', []);
        self::assertSame('/fanatically/bg.png', $found[0]);
        self::assertSame('img-19.png', $found[A::KEPT - 1]);
        self::assertSame(21, $count);

        // One already kept moves to where it first appears.
        [$found] = self::find('<div style="background:url(x.png)"></div><img src="y.png"><img src="x.png">', 'display', []);
        self::assertSame(['x.png', 'y.png'], $found);

        // And the other way round: first in a picture, again later in a style.
        [$found] = self::find('<img src="a.png"><style>.x { background: url(b.png) } .y { background: url(a.png) }</style>', 'display', []);
        self::assertSame(['a.png', 'b.png'], $found);
    }

    /**
     * A CSS comment hides what's in it wherever the CSS is: a style attribute too,
     * so twenty commented-out backgrounds can't push a real one off the list. A /*
     * inside a quoted string is only text.
     */
    public function testACssCommentHidesWhatsInItInAStyleAttributeToo(): void
    {
        $style = '';
        for ($i = 1; $i <= 20; $i++) {
            $style .= '/* background: url(old-' . $i . '.png); */ ';
        }
        $html = '<div style="' . $style . 'background: url(/fanatically/live.png)"></div><div style=\'background: url("/*not-a-comment*/x.png")\'></div>';

        self::assertSame([['/fanatically/live.png', '/*not-a-comment*/x.png'], 2], self::find($html, 'display', []));
        self::assertSame([['b.png'], 1], self::find('.a { content: "/*"; background: url(b.png) } /* url(c.png) */', 'style', []));
    }

    /**
     * A CSS string is read with CSS's own escapes, both kinds of quote: an escaped
     * quote doesn't end it, so a comment after it still hides what's in it, and a
     * live background after a string with an escaped quote and a /* in it is still
     * there. \\ is one backslash, and a line break that isn't escaped ends a string.
     */
    public function testACssStringsEscapedQuotesDontEndIt(): void
    {
        foreach (["'Don\\'t'", '"Say \\"hi\\""'] as $string) {
            $css = '.a::before { content: ' . $string . '; }' . "\n" . '/* background: url(/fanatically/unused.png); */' . "\n" . '.b { background: url(/fanatically/live.png); }';
            self::assertSame([['/fanatically/live.png'], 1], self::find($css, 'style', []), $string);
            self::assertSame([['/fanatically/live.png'], 1], self::find('<style>' . $css . '</style>', 'display', []), $string . ' in a <style> block');
        }
        foreach (["'\\'/*'", '"\\"/*"'] as $string) {
            $css = '.a { content: ' . $string . ' } .b { background: url(/fanatically/live.png) } /*' . $string[0] . '*/';
            self::assertSame([['/fanatically/live.png'], 1], self::find($css, 'style', []), $string);
        }
        self::assertSame([['y.png'], 1], self::find('.a { content: "a\\\\" } /* url(x.png) */ .b { background: url(y.png) }', 'style', []), 'An escaped backslash');
        self::assertSame([['y.png'], 1], self::find(".a { content: \"never closed\n} /* url(x.png) */ .b { background: url(y.png) }", 'style', []), 'A line break ends a string');
    }

    /**
     * A url(...) string is read with its escapes too: an escaped quote doesn't end
     * it, and the address is read as a browser reads it, so its marks see the real
     * path.
     */
    public function testAUrlsEscapesAreRead(): void
    {
        [$found] = A::find('.a { background: url(\'it\\\'s.png\') } .b { background: url("/fanatic\\61 lly/x.png") } .c { background: url("say\\"hi.png") }', 'style', [], 'fanatically');

        self::assertSame(["it's.png", '/fanatically/x.png', 'say"hi.png'], array_column($found, 'address'));
        self::assertSame([false, true, false], array_column($found, 'folder'));
    }

    /**
     * A long quoted address, like an inline SVG picture, doesn't stop the addresses
     * after it: url(...) is read a step at a time, never by a pattern that could
     * run out of stack. In style.css, a <style> block and a style attribute.
     */
    public function testALongQuotedAddressDoesntStopTheOnesAfterIt(): void
    {
        $svg = 'data:image/svg+xml;utf8,<svg xmlns=\'http://www.w3.org/2000/svg\' width=\'10\' height=\'10\'>'
            . str_repeat('<circle cx=\'5\' cy=\'5\' r=\'4\' fill=\'%23ffccdd\'/>', 400) . '</svg>';
        self::assertGreaterThan(8400, strlen($svg));
        $css = '.a { background: url("' . $svg . '") } .b { background: url(/fanatically/live.png) }';

        self::assertSame([['/fanatically/live.png'], 1], self::find($css, 'style', []));
        self::assertSame([['/fanatically/live.png'], 1], self::find('<style>' . $css . '</style>', 'display', []));
        self::assertSame([['/fanatically/live.png'], 1], self::find('<div style="' . htmlspecialchars($css, ENT_QUOTES) . '"></div>', 'display', []));

        $long = 'https://site.net/' . str_repeat('a', 400 * 1024) . '.png';
        [$found, $count] = self::find('.a { background: url(\'' . $long . '\') } .b { background: url("' . str_repeat('\\61', 50000) . '.png") } .c { background: url(c.png) }', 'style', []);
        self::assertSame(3, $count);
        self::assertSame('c.png', $found[2]);
    }

    /**
     * A backslash before a line break continues the line, whichever line break it
     * is: CSS reads CRLF, a lone CR and a form feed each as one. And a line break
     * that isn't escaped ends a string, whichever it is.
     */
    public function testALineContinuesAfterABackslashWhicheverLineBreakItIs(): void
    {
        foreach (["\r\n" => 'CRLF', "\r" => 'CR', "\f" => 'form feed', "\n" => 'LF'] as $break => $name) {
            $css = '.b { background: url("/fanatic\\' . $break . 'ally/live.png") }';
            foreach ([[$css, 'style'], ['<style>' . $css . '</style>', 'display'], ['<div style=\'' . $css . '\'></div>', 'display']] as [$text, $category]) {
                [$found] = A::find($text, $category, [], 'fanatically');
                self::assertSame([['address' => '/fanatically/live.png', 'folder' => true, 'relative' => false]], $found, $name . ' in ' . $category);
            }
            self::assertSame([['y.png'], 1], self::find('.a { content: "never closed' . $break . '} /* url(x.png) */ .b { background: url(y.png) }', 'style', []), $name . ' ends a string');
        }
        [$found] = A::find(".a { background: url('/fanatic\\61\r\nlly/x.png') }", 'style', [], 'fanatically');
        self::assertSame('/fanatically/x.png', $found[0]['address'], 'A hex escape takes one CRLF after it as its space');
    }

    /**
     * An unquoted url(...) runs to a space or ")", a backslash escaping the next
     * character. A quote or "(" in it, or no ")" after it, makes a bad url, which a
     * browser loads nothing from.
     */
    public function testAnUnquotedUrlIsReadTheWayCssReadsIt(): void
    {
        self::assertSame([['a)b.png', 'c d.png', 'aab.png', 'ok.png'], 4], self::find('.a { background: url(a\\)b.png) } .b { background: url( c\\ d.png ) } .h { background: url(a\\61 b.png) } .c { background: url(ok.png) }', 'style', []));
        self::assertSame([[], 0], self::find(".a { background: url(a b.png) } .b { background: url(a\"b.png) } .c { background: url(a(b.png) } .e { background: url(a\\\nb.png) } .d { background: url(never-closed.png", 'style', []));
    }

    /**
     * When PCRE can't finish a pattern, the finder says so: it never takes that for
     * "no more addresses", which would quietly lose every one after it.
     *
     * @runInSeparateProcess
     */
    public function testAPatternPcreCantFinishIsNeverTakenForNoMore(): void
    {
        ini_set('pcre.jit', '0');
        ini_set('pcre.backtrack_limit', '1');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('couldn\'t read a template\'s addresses');
        A::find('See https://site.net/a.png and https://site.net/b.png', 'email', [], null);
    }

    /**
     * An address's marks come from all of it: one cut short for the page still has
     * its folder mark when the folder's name comes after the cut.
     */
    public function testAnAddressCutShortKeepsItsMarks(): void
    {
        $long = 'https://site.net/' . str_repeat('very-long-folder-name/', 10) . 'fanatically/images/banner.png';
        [$found] = A::find('<img src="' . $long . '">', 'display', [], 'fl/fanatically');

        self::assertSame(A::CHARS, mb_strlen($found[0]['address']));
        self::assertStringNotContainsString('fanatically', $found[0]['address'], 'The name is past the cut');
        self::assertTrue($found[0]['folder']);
        self::assertFalse($found[0]['relative']);
    }

    /**
     * An attribute is read as the browser reads it, with its entities decoded:
     * &#47; is a slash, and an encoded mailto: is still a mailto:. In a style
     * attribute too.
     */
    public function testAnAttributesEntitiesAreDecoded(): void
    {
        [$found] = A::find(
            '<img src="/fanatically&#47;images/banner.png"><a href="&#109;ailto:me@site.net">m</a><a href="a.php?x=1&amp;y=2">a</a>'
            . '<div style="background:url(&quot;/fanatically/bg.png&quot;)"></div>',
            'display',
            [],
            'fanatically',
        );

        self::assertSame(['/fanatically/images/banner.png', 'a.php?x=1&y=2', '/fanatically/bg.png'], array_column($found, 'address'));
        self::assertSame([true, false, true], array_column($found, 'folder'));
    }

    /**
     * A srcset is read picture by picture: an address runs to the next space, so a
     * data: address keeps its commas (and is left out whole), and a comma right
     * after an address ends it.
     */
    public function testASrcsetIsReadPictureByPicture(): void
    {
        self::assertSame(
            [['b.png', 'c.png', 'd.png', 'e(1).png'], 4],
            self::find('<img srcset="data:image/gif;base64,R0lGODlhAQABAAAAACw=,AAAA 1x, b.png 2x, c.png, d.png 3x,e(1).png">', 'display', []),
        );
        // With no space, a comma is part of the address, as in a browser.
        self::assertSame([['c.png,d.png'], 1], self::find('<img srcset="c.png,d.png 2x">', 'display', []));
        self::assertSame([['a.png', 'b.png'], 2], self::find('<img srcset="a.png 100w (min-width: 10px, 20px), b.png 200w">', 'display', []));
    }

    /** The tokens a file knows: its page's, its item's, and its thank-you words'. */
    public function testTheTokensAFileKnows(): void
    {
        self::assertContains('{listing_url}', FanaticallyTemplateTranslator::knownTokens('display', 'join.php'));
        self::assertContains('{affiliate_url}', FanaticallyTemplateTranslator::knownTokens('display', 'affiliate-item.php'));
        self::assertNotSame([], FanaticallyTemplateTranslator::knownTokens('email', 'join.txt'));
        self::assertSame([], FanaticallyTemplateTranslator::knownTokens('display', 'not-a-template.php'));
        self::assertSame([], FanaticallyTemplateTranslator::knownTokens('email', 'join.php'), 'An email by its own name only');
    }

    /**
     * The addresses found, as text, and how many there were.
     *
     * @param list<string> $known
     * @return array{0: list<string>, 1: int}
     */
    private static function find(string $text, string $category, array $known): array
    {
        [$found, $count] = A::find($text, $category, $known, null);

        return [array_column($found, 'address'), $count];
    }
}
