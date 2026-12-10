<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Support\TemplateCheck\TagReader;
use Luster\Tests\Unit\Support\SpeedLimit;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * One HTML tag read the way browsers read it (TagReader), and written the one way
 * Need::$orHtml patterns are matched against.
 */
final class TemplateCheckTagReaderTest extends TestCase
{
    /** @return array<string, array{string, string|null}> tag => as written() puts it */
    public static function tags(): array
    {
        return [
            'quoted three ways'          => ['<INPUT Type=text name=\'a\' VALUE="b">', '<input type="text" name="a" value="b">'],
            'no value'                   => ['<input disabled required=>', '<input disabled="" required="">'],
            'written twice: the first'   => ['<input name="a" name="b">', '<input name="a">'],
            'the first has no value'     => ['<input name name="b">', '<input name="">'],
            'spaces around ='            => ['<input name = "a" title = b>', '<input name="a" title="b">'],
            'a slash between'            => ['<input/name="a"/>', '<input name="a">'],
            'no space between'           => ['<input type="a"name="b">', '<input type="a" name="b">'],
            'a > in a quoted value'      => ['<input title="a>b" name="c">', '<input title="a&gt;b" name="c">'],
            'a name in another value'    => ['<input title=\' name="a"\'>', '<input title=" name=&quot;a&quot;">'],
            'character references'       => ['<input name="&#110;&#x61;m&#X65;" value="&lt;&amp;&quot;">', '<input name="name" value="&lt;&amp;&quot;">'],
            'a closing tag'              => ['</FORM class="a">', '</form>'],
            'not a tag'                  => ['<3 a>', null],
        ];
    }

    #[DataProvider('tags')]
    public function testATagIsWrittenOneWay(string $tag, ?string $written): void
    {
        self::assertSame($written, TagReader::written($tag));
    }

    public function testATagIsReadAsItsNameAndAttributes(): void
    {
        self::assertSame(['input', false, ['name' => 'a', 'disabled' => '']], TagReader::read('<Input NAME="a" disabled>'));
        self::assertSame(['form', true, []], TagReader::read('</form>'));
        self::assertNull(TagReader::read('text'));
    }

    /** @return array<string, array{string, string}> value => as read */
    public static function references(): array
    {
        return [
            'a number'                => ['em&#97;il', 'email'],
            'a hex number'            => ['em&#x61;il', 'email'],
            'a number without ;'      => ['em&#97il', 'email'],
            'a name'                  => ['a&amp;b', 'a&b'],
            'a name HTML doesn\'t know' => ['a&nothing;b', 'a&nothing;b'],
            'read once'               => ['&amp;lt;', '&lt;'],
            'no character'            => ['a&#0;b&#xD800;c&#99999999;', "a\u{FFFD}b\u{FFFD}c\u{FFFD}"],
            'nothing to read'         => ['a & b', 'a & b'],
        ];
    }

    #[DataProvider('references')]
    public function testCharacterReferencesAreRead(string $value, string $read): void
    {
        self::assertSame($read, TagReader::decoded($value));
    }

    public function testALongTagIsReadQuickly(): void
    {
        $start = microtime(true);
        $read  = TagReader::read('<input ' . str_repeat('data-a="b" ', 6000) . 'name="c" title="' . str_repeat('<input name=x ', 3000) . '">');
        self::assertSame('c', $read[2]['name'] ?? null);
        self::assertLessThan(SpeedLimit::seconds(3.0), microtime(true) - $start);
    }
}
