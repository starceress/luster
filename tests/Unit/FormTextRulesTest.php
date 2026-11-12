<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Core\Config;
use Luster\Core\Database;
use Luster\Repositories\SiteSettingsRepo;
use Luster\Support\FormTextRules;
use Luster\Tests\Unit\Support\TracingPdo;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * Blocked words and the link limit (FormTextRules): the whole-word match, the
 * address-based link count from the plan's table, and the limit's settings.
 */
final class FormTextRulesTest extends TestCase
{
    private TracingPdo $pdo;
    private SiteSettingsRepo $settings;

    protected function setUp(): void
    {
        $this->pdo = TracingPdo::memory();
        $this->pdo->exec('CREATE TABLE lstr_site_settings (setting_key TEXT NOT NULL PRIMARY KEY, setting_value TEXT NULL)');

        $cfg = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lstr_text_rules_cfg_' . uniqid('', true) . '.php';
        file_put_contents($cfg, '<?php return [];');
        $db = new Database(new Config($cfg));
        unlink($cfg);
        (new ReflectionProperty(Database::class, 'pdo'))->setValue($db, $this->pdo);
        $this->settings = new SiteSettingsRepo($db);
    }

    private function save(string $key, ?string $value): void
    {
        $this->pdo->prepare('INSERT OR REPLACE INTO lstr_site_settings (setting_key, setting_value) VALUES (?, ?)')->execute([$key, $value]);
    }

    // ------------------------------------------------------------------
    // Counting links (the plan's table, §4)
    // ------------------------------------------------------------------

    /** @return array<string, array{0: string, 1: int}> */
    public static function linkTable(): array
    {
        return [
            'a bare address'                         => ['https://www.example.com', 1],
            'a link showing its own address'          => ['<a href="https://www.example.com">https://www.example.com</a>', 1],
            '[url=] showing its own address'          => ['[url=https://www.example.com]https://www.example.com[/url]', 1],
            '[url] around an address'                 => ['[url]www.example.com[/url]', 1],
            'an unclosed <a>'                         => ['<a href="https://example.com">https://example.com', 1],
            'an unclosed [url=]'                      => ['[url=https://example.com]https://example.com', 1],
            'capitals, no closing tag'                => ['<A HREF="https://a.test">', 1],
            'a link, then an address'                 => ['<a href="https://a.test">click here</a> https://b.test', 2],
            'words before its own address'            => ['<a href="https://a.test">Visit https://a.test</a> https://b.test', 2],
            '[url=] words before its own address'     => ['[url=https://a.test]Visit https://a.test[/url] https://b.test', 2],
            'its own address, written differently'    => ['<a href="https://a.test">https://WWW.a.test/</a>', 1],
            'other addresses in the label'            => ['<a href="https://x.test">https://1.test https://2.test</a>', 3],
            'a link with no address'                  => ['<a href="/about">About</a>', 0],
            'joined by commas'                        => ['www.a.test,www.b.test,www.c.test', 3],
            'capitals and a lone www.'                => ['HTTPS://a.test and www.b.test', 2],
            'a redirect'                              => ['https://a.test/?go=https://b.test', 2],
            'a redirect in an href'                   => ['<a href="https://a.test/?go=https://b.test">click here</a>', 2],
            'a redirect in [url=]'                    => ['[url=https://a.test/?go=https://b.test]click[/url]', 2],
            'a redirect, label showing where it goes' => ['<a href="https://a.test/?go=https://b.test">https://b.test</a>', 2],
            'two redirects in an href'                => ['<a href="https://a.test/?go=https://b.test&to=https://c.test">go</a>', 3],
            'www. inside a word'                      => ['awww.test', 0],
            'three bare addresses'                    => ['See https://a.test, https://b.test and www.c.test today.', 3],
        ];
    }

    /** @dataProvider linkTable */
    public function testEachLinkCountsOnce(string $text, int $links): void
    {
        self::assertSame($links, FormTextRules::countLinks($text));
    }

    public function testALongMessageIsCountedInOnePass(): void
    {
        // 3,000 links, each showing an address of its own: 6,000 addresses in about 140 KB.
        // Comparing every address with every link took seconds on this; one pass takes
        // a few milliseconds, so a second is room to spare on any machine.
        $text = '';
        for ($n = 0; $n < 3000; $n++) {
            $text .= '<a href="https://a.test/' . $n . '">https://b.test/' . $n . '</a> ';
        }
        self::assertGreaterThan(100000, strlen($text));

        $started = microtime(true);
        self::assertSame(6000, FormTextRules::countLinks($text));
        self::assertLessThan(1.0, microtime(true) - $started);

        // And it still knows which link a label belongs to, all the way down.
        self::assertSame(3000, FormTextRules::countLinks(str_replace('https://b.test/', 'https://a.test/', $text)));
    }

    public function testABoxBeyondAnyFormsLengthIsTurnedAwayUnscanned(): void
    {
        // Before the settings are even read: a failed read would throw.
        $this->pdo->failOn = '/lstr_site_settings/';

        $huge = str_repeat('https://a.test ', 3000);
        self::assertSame(FormTextRules::TOO_LONG_MESSAGE, FormTextRules::problem(['send_info' => $huge], [], $this->settings));
        self::assertSame(FormTextRules::TOO_LONG_MESSAGE, FormTextRules::problem([], [$huge], $this->settings));
        self::assertSame(FormTextRules::TOO_LONG_MESSAGE, FormTextRules::problem(['likes' => ['ok', $huge]], [], $this->settings));
    }

    public function testThingsThatArentLinks(): void
    {
        self::assertSame(0, FormTextRules::countLinks('Try https:// sometime, or www. on its own.'), 'A scheme or www. with nothing after it');
        self::assertSame(0, FormTextRules::countLinks('I love the site! See you soon.'));
        self::assertSame(1, FormTextRules::countLinks("Bad bytes \xFF then https://a.test"), "Text that isn't valid UTF-8 is still counted");
    }

    // ------------------------------------------------------------------
    // Blocked words
    // ------------------------------------------------------------------

    /** @return array<string, array{0: string, 1: string, 2: bool}> */
    public static function blockedWords(): array
    {
        return [
            'a word, any capitals'       => ['Cheap SEO tips here', 'seo', true],
            'not inside another word'    => ['I live in Seoul', 'seo', false],
            'vpn not in AuroraVpn'       => ['Try AuroraVpn today', 'vpn', false],
            'the whole name blocks it'   => ['Try AuroraVpn today', 'auroravpn', true],
            'a phrase'                   => ['Buy  now: best deal', 'best deal', true],
            'a domain'                   => ['my page linktr.ee/spam', 'linktr.ee', true],
            'a domain, not a longer one' => ['visit notlinktr.ee', 'linktr.ee', false],
            'an accented word'           => ['Un CAFÉ gratuit', 'café', true],
            'next to punctuation'        => ['(seo)!', 'seo', true],
            'digits count as the word'   => ['seo2go', 'seo', false],
        ];
    }

    /** @dataProvider blockedWords */
    public function testBlockedWordsMatchWholeWordsOnly(string $text, string $word, bool $blocked): void
    {
        self::assertSame($blocked, FormTextRules::containsWord($text, $word));
    }

    public function testTheSavedListIsReadOnePerLine(): void
    {
        self::assertSame(['seo', 'Cheap Pills', 'linktr.ee'], FormTextRules::parseBlockedWords("  seo \r\n\r\nCheap Pills\nSEO\nlinktr.ee\n"));
        self::assertSame([], FormTextRules::parseBlockedWords(''));
    }

    // ------------------------------------------------------------------
    // problem(): what the forms call
    // ------------------------------------------------------------------

    public function testABlockedWordInAnyBoxGivenIsRefused(): void
    {
        $this->save(FormTextRules::BLOCKED_WORDS_KEY, "seo\nauroravpn");

        self::assertSame(FormTextRules::BLOCKED_MESSAGE, FormTextRules::problem(['name' => 'A Fan', 'url' => 'https://auroravpn.test/'], [], $this->settings));
        self::assertSame(FormTextRules::BLOCKED_MESSAGE, FormTextRules::problem(['field_likes' => ['Cats', 'SEO']], [], $this->settings), 'Inside a list of checkbox answers');
        self::assertNull(FormTextRules::problem(['name' => 'A Fan from Seoul', 'count' => 7, 'none' => null], [], $this->settings));
    }

    public function testWithNothingSavedTheLimitIsTwo(): void
    {
        self::assertNull(FormTextRules::problem([], ['https://a.test and https://b.test'], $this->settings));
        self::assertSame('Please include no more than 2 links.', FormTextRules::problem([], ['https://a.test https://b.test https://c.test'], $this->settings));
        self::assertSame(2, FormTextRules::linkLimit(null));
    }

    public function testTheLimitAsSaved(): void
    {
        $three = ['https://a.test https://b.test https://c.test'];

        $this->save(FormTextRules::LINK_LIMIT_KEY, '');
        self::assertNull(FormTextRules::problem([], $three, $this->settings), 'Blank: no limit');

        $this->save(FormTextRules::LINK_LIMIT_KEY, '0');
        self::assertSame("Links aren't allowed here.", FormTextRules::problem([], ['www.a.test'], $this->settings));
        self::assertNull(FormTextRules::problem([], ['No links at all'], $this->settings));

        $this->save(FormTextRules::LINK_LIMIT_KEY, '1');
        self::assertSame('Please include no more than 1 link.', FormTextRules::problem([], ['https://a.test https://b.test'], $this->settings));

        $this->save(FormTextRules::LINK_LIMIT_KEY, '3');
        self::assertNull(FormTextRules::problem([], $three, $this->settings));
    }

    public function testOnlyTheMessageBoxesHaveTheirLinksCounted(): void
    {
        $this->save(FormTextRules::LINK_LIMIT_KEY, '0');

        self::assertNull(FormTextRules::problem(['url' => 'https://fan.test/', 'message' => 'Hi'], ['Hi'], $this->settings), 'A website box can hold an address');
        self::assertNotNull(FormTextRules::problem([], ['Hi', 'and https://a.test'], $this->settings), 'Every message box given counts');
    }

    public function testAFailedSettingsReadThrows(): void
    {
        $this->pdo->failOn = '/lstr_site_settings/';

        $this->expectException(\PDOException::class);
        FormTextRules::problem(['name' => 'A Fan'], [], $this->settings);
    }
}
