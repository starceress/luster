<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Addons\Kim\KimGroupedList;
use Luster\Core\TemplateEngine;
use Luster\Import\FanaticallyTemplateTranslator;
use Luster\Import\TemplateContracts;
use PHPUnit\Framework\TestCase;

/**
 * Fanatically's KIM page (kim.php) and its row (kim-item.php) as Luster's KIM
 * Grouped View and KIM Subject View (FanaticallyTemplateTranslator::composeKim(),
 * unit 6-7 of the Fanatically audit's Phase 6).
 */
final class FanaticallyKimTemplatesTest extends TestCase
{
    /** Fanatically 1.2.3's templates/display/kim.php, as it ships. */
    private const PAGE = "<!--\nAVAILABLE TAGS\n\n{content}  - All keep-in-mind items, grouped under fanlisting headings\n"
        . "{no_items} - Message shown when the KIM list is empty\n-->\n<div class=\"fan-kim-page\">\n\n  {if_items}\n  {content}\n  {/if_items}\n\n"
        . "  {if_no_items}\n  {no_items}\n  {/if_no_items}\n\n</div>\n";

    /** Fanatically 1.2.3's templates/display/kim-item.php, as it ships. */
    private const ITEM = "<!--\n{name}       - Person / site name (linked to URL if available)\n-->\n<div class=\"fan-kim-item\">\n"
        . "  <span class=\"fan-kim-name\">\n    {if_url}<a href=\"{url}\" target=\"_blank\" rel=\"noopener\">{name}</a>{/if_url}\n"
        . "    {if_no_url}{name}{/if_no_url}\n  </span>\n  {if_notes}<span class=\"fan-kim-notes\">{notes}</span>{/if_notes}\n</div>\n";

    private function compose(string $view, ?string $page, ?string $item): \Luster\Import\TranslationResult
    {
        return (new FanaticallyTemplateTranslator())->composeKim($view, $page, $item);
    }

    /**
     * Two groups the way kim-list.php hands them over: the first capped (its "See all"
     * link set), with a sign-up that has a website and one that hasn't.
     *
     * @return list<array<string, mixed>>
     */
    private static function kimGroups(): array
    {
        $member = static fn(string $name, string $url): object => (object) ['name' => $name, 'url' => $url];

        return [
            ['title' => 'Moon Site', 'subject' => 'The Moon', 'subject_or_title' => 'The Moon', 'url' => 'https://moon.test/', 'count' => 51,
                'more_url' => 'kim.php?kim_id=1', 'members' => [$member('Alice', 'https://alice.test/'), $member('Bob', '')]],
            ['title' => 'Sun Site', 'subject' => 'The Sun', 'subject_or_title' => 'The Sun', 'url' => 'https://sun.test/', 'count' => 1,
                'more_url' => '', 'members' => [$member('Cara', '')]],
        ];
    }

    // -----------------------------------------------------------------------
    // Fanatically's defaults
    // -----------------------------------------------------------------------

    public function testFanaticallysDefaultsBecomeAGroupedViewThatDrawsLikeFanatically(): void
    {
        $r = $this->compose('kim_grouped', self::PAGE, self::ITEM);

        self::assertTrue($r->importable, (string) $r->manualOnlyReason);
        self::assertSame('collective_kim_list_grouped_template', $r->targetTemplateKey);
        self::assertTrue($r->commentsRemoved);
        self::assertSame(["the sign-up's notes"], $r->leftOut);
        self::assertStringContainsString('The page links ({pagination}) and each fanlisting\'s "See all" line were added', implode(' ', $r->notes));
        // Written into the template, where the owner sees them (the embed's own net is only for later).
        self::assertStringContainsString(
            "{/each_kim_member}\n{if_listing_kim_more}<p class=\"fl-kim-more\"><a href=\"{listing_kim_more_url}\">See all {listing_kim_count}</a></p>{/if_listing_kim_more}\n{/each_kim_listing}",
            $r->translatedContent,
        );
        self::assertStringEndsWith("</div>\n\n{pagination}", $r->translatedContent);

        $html = KimGroupedList::render($r->translatedContent, self::kimGroups(), '<nav>PAGES</nav>', 'Site');
        self::assertStringContainsString('<div class="fan-kim-page">', $html);
        self::assertStringContainsString('<h3 class="fan-kim-heading">The Moon</h3>', $html);
        self::assertStringContainsString('<h3 class="fan-kim-heading">The Sun</h3>', $html);
        self::assertStringContainsString('<a href="https://alice.test/" target="_blank" rel="noopener">Alice</a>', $html);
        self::assertSame(1, substr_count($html, '<a href="https://alice.test/"'), 'One link around the name, never a link inside a link');
        self::assertStringNotContainsString('<a href="">', $html);
        self::assertMatchesRegularExpression('/<span class="fan-kim-name">\s*Bob\s*<\/span>/', $html);
        self::assertStringContainsString('<p class="fl-kim-more"><a href="kim.php?kim_id=1">See all 51</a></p>', $html);
        self::assertSame(1, substr_count($html, 'See all'), 'Only the capped group');
        self::assertMatchesRegularExpression('#</div>\s*<nav>PAGES</nav>$#', $html, 'The page links after the page');
        self::assertDoesNotMatchRegularExpression('/\{\/?[a-z_]+\}/', $html, 'No token left');
    }

    public function testAnEmptyListShowsFanaticallysSentence(): void
    {
        $html = KimGroupedList::render($this->compose('kim_grouped', self::PAGE, self::ITEM)->translatedContent, [], '', 'Site');

        self::assertStringContainsString('<p>No items in the keep-in-mind list yet.</p>', $html);
        self::assertStringNotContainsString('fan-kim-heading', $html);
    }

    public function testTheSubjectViewHasItsPagesAfterTheList(): void
    {
        $r = $this->compose('kim_subject', self::PAGE, self::ITEM);

        self::assertTrue($r->importable, (string) $r->manualOnlyReason);
        self::assertSame('collective_kim_list_subject_template', $r->targetTemplateKey);
        self::assertStringContainsString("<h3 class=\"fan-kim-heading\">{listing_subject_or_title}</h3>\n{each_kim_member}", $r->translatedContent);
        self::assertStringContainsString("{/each_kim_member}\n{pagination}", $r->translatedContent);
        self::assertStringNotContainsString('{each_kim_listing}', $r->translatedContent);
        self::assertStringContainsString('The page links ({pagination}) were added after the list', implode(' ', $r->notes));
        self::assertNull(TemplateContracts::missing('collective_kim_list_subject_template', $r->translatedContent));

        // Drawn the way kim-list.php's subject view draws it.
        $member = static fn(string $name, string $url): object => (object) ['name' => $name, 'url' => $url];
        $tpl    = TemplateEngine::conditionals($r->translatedContent, ['has_kim_members' => true, 'no_kim_members' => false]);
        $tpl    = TemplateEngine::loop($tpl, 'kim_member', [$member('Alice', 'https://alice.test/'), $member('Bob', '')], static fn(string $inner, object $m): string
            => TemplateEngine::render($inner, ['member_name' => $m->name, 'member_url' => $m->url], [], ['member_url' => $m->url !== '', 'no_member_url' => $m->url === '']));
        $html   = TemplateEngine::tokens($tpl, ['listing_subject' => 'The Moon', 'listing_subject_or_title' => 'The Moon'], ['pagination' => '<nav>PAGES</nav>']);
        self::assertStringContainsString('<h3 class="fan-kim-heading">The Moon</h3>', $html);
        self::assertSame(1, substr_count($html, '<a href="https://alice.test/"'));
        self::assertMatchesRegularExpression('#Bob.*<nav>PAGES</nav>#s', $html);
    }

    /** A half the owner didn't send is Fanatically's own default. */
    public function testAMissingHalfIsFanaticallysDefault(): void
    {
        $onlyItem = $this->compose('kim_grouped', null, '<li class="mine">{name}</li>');
        self::assertTrue($onlyItem->importable, (string) $onlyItem->manualOnlyReason);
        self::assertStringContainsString('<div class="fan-kim-page">', $onlyItem->translatedContent);
        self::assertStringContainsString('<li class="mine">{if_member_url}', $onlyItem->translatedContent);

        $onlyPage = $this->compose('kim_grouped', '<section class="mine">{content}</section>', null);
        self::assertTrue($onlyPage->importable, (string) $onlyPage->manualOnlyReason);
        self::assertStringContainsString('<section class="mine">', $onlyPage->translatedContent);
        self::assertStringContainsString('<div class="fan-kim-item">', $onlyPage->translatedContent);
        self::assertStringNotContainsString('notes', $onlyPage->translatedContent);
    }

    // -----------------------------------------------------------------------
    // {name}: one link around the plain name (R4)
    // -----------------------------------------------------------------------

    public function testTheNameIsOneLinkAroundThePlainNameWhereverItIs(): void
    {
        $link = '<a href="{member_url}" target="_blank" rel="noopener">{member_name}</a>';
        $both = '{if_member_url}' . $link . '{/if_member_url}{if_no_member_url}{member_name}{/if_no_member_url}';
        $cases = [
            'in a link of its own'  => ['<a class="x" href="{url}">{name}</a>', '<a class="x" href="{member_url}">{member_name}</a>'],
            'anywhere else'         => ['<b>{name}</b>', '<b>' . $both . '</b>'],
            'inside {if_url}'       => ['{if_url}<i>{name}</i>{/if_url}', '{if_member_url}<i>' . $link . '</i>{/if_member_url}'],
            'inside {if_no_url}'    => ['{if_no_url}<i>{name}</i>{/if_no_url}', '{if_no_member_url}<i>{member_name}</i>{/if_no_member_url}'],
            'in a tag'              => ['<span title="{name}">x</span>', '<span title="{member_name}">x</span>'],
        ];
        foreach ($cases as $case => [$item, $row]) {
            $r = $this->compose('kim_subject', null, $item);
            self::assertTrue($r->importable, "{$case}: " . $r->manualOnlyReason);
            self::assertStringContainsString('{each_kim_member}' . $row . '{/each_kim_member}', $r->translatedContent, $case);
        }
    }

    public function testANameInAScriptCantComeOver(): void
    {
        $r = $this->compose('kim_grouped', null, '<script>var who = "{name}";</script>');

        self::assertFalse($r->importable);
        self::assertStringContainsString('{name} inside a script or style', (string) $r->manualOnlyReason);
    }

    // -----------------------------------------------------------------------
    // What has no Luster match
    // -----------------------------------------------------------------------

    public function testNotesAreLeftOutAndTheListingConditionsStay(): void
    {
        $r = $this->compose('kim_subject', null, '{name}{if_notes}<em>{notes}</em>{/if_notes}{if_fanlisting} for {fanlisting}{/if_fanlisting}{if_subject} ({subject}){/if_subject}');

        self::assertTrue($r->importable, (string) $r->manualOnlyReason);
        self::assertSame(["the sign-up's notes"], $r->leftOut);
        self::assertStringContainsString(
            '{/if_no_member_url}{if_listing_title} for {listing_title}{/if_listing_title}{if_listing_subject} ({listing_subject}){/if_listing_subject}{/each_kim_member}',
            $r->translatedContent,
        );
        self::assertStringNotContainsString('notes', $r->translatedContent);
    }

    /**
     * Unit 6-7's review: a Luster listing can have a title and no subject. Fanatically
     * then hid its {if_subject} blocks and headed the group with the title, and so do
     * both views.
     */
    public function testABlankSubjectHidesItsBlocksAndTheHeadingUsesTheTitle(): void
    {
        $item   = '{name}{if_subject}<span> for {subject}</span>{/if_subject}';
        $member = (object) ['name' => 'Alice', 'url' => ''];

        $grouped = KimGroupedList::render($this->compose('kim_grouped', null, $item)->translatedContent, [[
            'title' => 'Moon Site', 'subject' => '', 'subject_or_title' => 'Moon Site', 'url' => '#', 'count' => 1, 'more_url' => '', 'members' => [$member],
        ]], '', 'Site');
        self::assertStringContainsString('<h3 class="fan-kim-heading">Moon Site</h3>', $grouped);
        self::assertStringContainsString('Alice', $grouped);
        self::assertStringNotContainsString('<span> for', $grouped);

        // The subject view, drawn the way kim-list.php draws it.
        $tpl = TemplateEngine::conditionals($this->compose('kim_subject', null, $item)->translatedContent, [
            'has_kim_members' => true, 'no_kim_members' => false, 'listing_subject' => false, 'listing_title' => true,
        ]);
        $tpl = TemplateEngine::loop($tpl, 'kim_member', [$member], static fn(string $inner, object $m): string
            => TemplateEngine::render($inner, ['member_name' => $m->name, 'member_url' => $m->url], [], ['member_url' => false, 'no_member_url' => true]));
        $one = TemplateEngine::tokens($tpl, ['listing_subject' => '', 'listing_subject_or_title' => 'Moon Site'], ['pagination' => '']);
        self::assertStringContainsString('<h3 class="fan-kim-heading">Moon Site</h3>', $one);
        self::assertStringContainsString('Alice', $one);
        self::assertStringNotContainsString('<span> for', $one);
    }

    public function testNotesInsideATagCantComeOver(): void
    {
        $r = $this->compose('kim_grouped', null, '<span title="{notes}">{name}</span>');

        self::assertFalse($r->importable);
        self::assertStringContainsString("Luster can't show {notes}", (string) $r->manualOnlyReason);
    }

    public function testAnythingLusterHasNoMatchForStopsTheFile(): void
    {
        $cases = [
            'a token the item has no match for' => [null, '<p>{name} {email}</p>', '{email}'],
            'a token the page has no match for' => ['{content}{collective_name}', null, '{collective_name}'],
        ];
        foreach ($cases as $case => [$page, $item, $token]) {
            $r = $this->compose('kim_grouped', $page, $item);
            self::assertFalse($r->importable, $case);
            self::assertContains($token, $r->unmappedTokens, $case);
        }

        $refusals = [
            'PHP in the page'          => ['<?php echo 1; ?>{content}', null, null],
            'PHP in the item'          => [null, '<?php echo $name; ?>', 'has PHP in it'],
            'the list twice'           => ['{content}{content}', null, 'more than once'],
            'the list inside a tag'    => ['<div title="{content}"></div>', null, 'inside an HTML tag'],
            'no list at all'           => ['<p>Nothing</p>', null, 'with its own list block'],
            'a block left open'        => ['{if_items}{content}', null, "doesn't open and close in order"],
            'a block left open (item)' => [null, '{if_url}{name}', "doesn't open and close in order"],
        ];
        foreach ($refusals as $case => [$page, $item, $why]) {
            $r = $this->compose('kim_grouped', $page, $item);
            self::assertFalse($r->importable, $case);
            if ($why === null) {
                self::assertTrue($r->containsPhp, $case);
            } else {
                self::assertStringContainsString($why, (string) $r->manualOnlyReason, $case);
            }
        }
    }

    public function testAnItemThatWouldGrowTooBigStopsTheFile(): void
    {
        $r = $this->compose('kim_grouped', null, str_repeat('{name} ', 1500));

        self::assertFalse($r->importable);
        self::assertStringContainsString('more than the', (string) $r->manualOnlyReason);
    }

    // -----------------------------------------------------------------------
    // Where they're used
    // -----------------------------------------------------------------------

    /** The KIM files' tokens are known, so a link written with them isn't taken for an old address. */
    public function testTheKimFilesTokensAreKnown(): void
    {
        self::assertContains('{url}', FanaticallyTemplateTranslator::knownTokens('display', 'kim-item.php'));
        self::assertContains('{name}', FanaticallyTemplateTranslator::knownTokens('display', 'kim-item.php'));
        self::assertContains('{if_items}', FanaticallyTemplateTranslator::knownTokens('display', 'kim.php'));
    }

    /** One file on its own (a fanlisting folder's copy) has no destination: Luster has one of each. */
    public function testAKimFileOnItsOwnStaysAManualCopy(): void
    {
        $translator = new FanaticallyTemplateTranslator();
        foreach (['templates/display/kim.php' => self::PAGE, 'templates/display/kim-item.php' => self::ITEM] as $path => $content) {
            $r = $translator->translate($path, 'display', $content);
            self::assertFalse($r->importable, $path);
            self::assertNull($r->targetTemplateKey, $path);
        }
    }

    public function testBothViewsHaveAContractWithTheirRows(): void
    {
        self::assertTrue(TemplateContracts::has('collective_kim_list_grouped_template'));
        self::assertTrue(TemplateContracts::has('collective_kim_list_subject_template'));
        self::assertSame(['loop' => 'each_kim_member', 'inside' => 'each_kim_listing'], array_intersect_key(
            (array) TemplateContracts::rowTokens('collective_kim_list_grouped_template'),
            ['loop' => true, 'inside' => true],
        ));
        self::assertNull(TemplateContracts::rowTokens('collective_kim_list_subject_template')['inside'] ?? null);
    }
}
