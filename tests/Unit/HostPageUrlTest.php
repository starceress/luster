<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use DOMDocument;
use DOMXPath;
use Luster\Support\HostPageUrl;
use Luster\Support\PublicCategoryPresenter;
use Luster\Tests\Unit\Support\RunsMemberAuthHarness;
use PHPUnit\Framework\TestCase;

/**
 * A site that picks its page or listing from the address (index.php?view=members
 * &listing=moon) lost those values on the first sort, country, page or category
 * click: the embeds' links kept only the page's path. HostPageUrl keeps the page's
 * own query and replaces only the embed's parameters.
 */
final class HostPageUrlTest extends TestCase
{
    use RunsMemberAuthHarness;

    private const PAGE = '/index.php?view=members&listing=moon&sort=name';

    private static function xpath(string $html): DOMXPath
    {
        $doc      = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="UTF-8"><div>' . $html . '</div>');
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return new DOMXPath($doc);
    }

    /** @return array<string, mixed> the query of $url */
    private static function queryOf(string $url): array
    {
        $params = [];
        parse_str((string) parse_url(html_entity_decode($url), PHP_URL_QUERY), $params);

        return $params;
    }

    // --- The helper

    public function testThePagesOwnQueryStaysAndTheEmbedsIsReplaced(): void
    {
        $url = HostPageUrl::to(self::PAGE, ['sort', 'country', 'page'], ['sort' => 'added']);

        self::assertSame('/index.php', parse_url($url, PHP_URL_PATH));
        self::assertSame(['view' => 'members', 'listing' => 'moon', 'sort' => 'added'], self::queryOf($url));
    }

    public function testAPageWithNoQueryGetsJustTheEmbedsParameters(): void
    {
        self::assertSame('/members.php?sort=added', HostPageUrl::to('/members.php', ['sort'], ['sort' => 'added']));
        self::assertSame('/members.php', HostPageUrl::to('/members.php?sort=name', ['sort']));
        self::assertSame('/', HostPageUrl::to('', ['sort']));
    }

    public function testLustersOwnOneOffParametersArentCarried(): void
    {
        $url = HostPageUrl::to('/p.php?view=x&_luster_update_sign_out=1&luster_img=a.png&_luster_cu_token=t', ['cat'], ['cat' => 'all']);

        self::assertSame(['view' => 'x', 'cat' => 'all'], self::queryOf($url));
    }

    public function testAGetFormGetsThePathAndTheQueryAsEscapedHiddenFields(): void
    {
        [$path, $fields] = HostPageUrl::forForm('/p.php?view=a"b&tags[]=1&tags[]=2&cat=old', ['cat']);

        self::assertSame('/p.php', $path);
        $x    = self::xpath('<form>' . $fields . '</form>');
        $sent = [];
        foreach ($x->query('//input[@type="hidden"]') as $input) {
            $sent[] = [$input->getAttribute('name'), $input->getAttribute('value')];
        }
        self::assertSame([['view', 'a"b'], ['tags[0]', '1'], ['tags[1]', '2']], $sent, 'cat is the form\'s own field');
        self::assertStringNotContainsString('a"b', $fields, 'escaped');
    }

    // --- The category navigator (Owned and Joined)

    public function testJoinedCategoryLinksAndDropdownKeepThePagesQuery(): void
    {
        $action = HostPageUrl::to('/index.php?view=joined&cat=Anime', ['cat']);

        $list = PublicCategoryPresenter::renderJoined(['Anime', 'Games'], ['Anime' => 2, 'Games' => 1], 3, '', $action, true, false)['html'];
        foreach (self::xpath($list)->query('//a[@href]') as $link) {
            self::assertSame('joined', self::queryOf($link->getAttribute('href'))['view'] ?? null, $link->getAttribute('href'));
        }

        $dropdown = PublicCategoryPresenter::renderJoined(['Anime', 'Games'], ['Anime' => 2, 'Games' => 1], 3, 'Anime', $action, false, false)['html'];
        $x        = self::xpath($dropdown);
        self::assertSame('/index.php', $x->query('//form')->item(0)?->getAttribute('action'));
        self::assertSame('joined', $x->query('//form//input[@type="hidden"][@name="view"]')->item(0)?->getAttribute('value'));
        self::assertSame(0, $x->query('//form//input[@type="hidden"][@name="cat"]')->length, 'the dropdown sends its own cat');
    }

    public function testOwnedCategoryLinksKeepThePagesQuery(): void
    {
        $cats   = [['id' => 4, 'name' => 'Anime', 'slug' => 'anime', 'source' => 'custom', 'parent_id' => null, 'parent_name' => null, 'listing_count' => 2]];
        $action = HostPageUrl::to('/index.php?view=owned', ['cat']);

        $list = PublicCategoryPresenter::renderOwned($cats, 0, $action, false, true, false, false, 2)['html'];
        $hrefs = [];
        foreach (self::xpath($list)->query('//a[@href]') as $link) {
            $hrefs[] = $link->getAttribute('href');
            self::assertSame('owned', self::queryOf($link->getAttribute('href'))['view'] ?? null, $link->getAttribute('href'));
        }
        self::assertContains('/index.php?view=owned&cat=anime', $hrefs);
    }

    // --- The members list, drawn for real

    public function testMemberListLinksKeepThePagesQuery(): void
    {
        $r = $this->runOne([
            'layout'  => 'owned',
            'members' => [
                ['email' => 'a@x.test', 'name' => 'Ann', 'country' => 'Canada', 'listing' => 1],
                ['email' => 'b@x.test', 'name' => 'Bo', 'country' => 'Japan', 'listing' => 1],
            ],
            'steps'   => [
                ['do' => 'embed', 'embed' => 'members', 'url' => 'https://fans.test' . self::PAGE],
                ['do' => 'embed', 'embed' => 'members', 'url' => 'https://fans.test/index.php?view=members&listing=moon&sort=country'],
                ['do' => 'embed', 'embed' => 'members', 'url' => 'https://fans.test/index.php?view=members&listing=moon&sort=name', 'vars' => ['luster_per_page' => 1]],
            ],
        ]);

        self::assertNull($r['error']);
        $seen = 0;
        foreach ($r['embeds'] as $embed) {
            foreach (self::xpath($embed['html'])->query('//a[@href]') as $link) {
                $href = $link->getAttribute('href');
                if (!str_contains($href, 'sort=') && !str_contains($href, 'page=')) {
                    continue; // the members' own website links
                }
                $query = self::queryOf($href);
                self::assertSame('members', $query['view'] ?? null, $href);
                self::assertSame('moon', $query['listing'] ?? null, $href);
                $seen++;
            }
        }
        self::assertGreaterThanOrEqual(5, $seen, 'sort links, country links and page links were all checked');

        $countryLinks = [];
        foreach (self::xpath($r['embeds'][1]['html'])->query('//a[contains(@href, "country=")]') as $link) {
            $countryLinks[] = self::queryOf($link->getAttribute('href'))['country'] ?? null;
        }
        self::assertSame(['Canada', 'Japan'], $countryLinks);

        $pageLinks = self::xpath($r['embeds'][2]['html'])->query('//a[contains(@href, "page=2")]');
        self::assertGreaterThan(0, $pageLinks->length, 'one member a page makes a second page');
        self::assertSame('name', self::queryOf($pageLinks->item(0)?->getAttribute('href') ?? '')['sort'] ?? null);
    }
}
