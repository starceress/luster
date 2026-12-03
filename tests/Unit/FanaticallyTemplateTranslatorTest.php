<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Import\FanaticallyTemplateTranslator;
use Luster\Import\TemplateContracts;
use Luster\Import\TranslationResult;
use Luster\Repositories\SiteSettingsRepo;
use PHPUnit\Framework\TestCase;

/**
 * Tests for FanaticallyTemplateTranslator.
 *
 * Verifies token mapping, PHP detection, unsupported-structure detection, and
 * importability logic. No I/O — pure string transformation.
 */
final class FanaticallyTemplateTranslatorTest extends TestCase
{
    /** Luster's set-password sentence, which an imported approval email gets (Star's S3). */
    private const SET_PASSWORD = 'You can set or change your password here: {reset_url} It works for 3 days. After that, you can ask for a new one on the same page.';

    private FanaticallyTemplateTranslator $t;

    protected function setUp(): void
    {
        $this->t = new FanaticallyTemplateTranslator();
    }

    private function translate(string $path, string $category, string $content): TranslationResult
    {
        return $this->t->translate($path, $category, $content);
    }

    // -----------------------------------------------------------------------
    // Stats template
    // -----------------------------------------------------------------------

    public function testStatsTranslatesMemberCount(): void
    {
        $r = $this->translate('templates/display/stats.php', 'display', '{member_count} members');
        self::assertStringContainsString('{stat_approved}', $r->translatedContent);
        self::assertStringNotContainsString('{member_count}', $r->translatedContent);
    }

    public function testStatsTranslatesTitle(): void
    {
        $r = $this->translate('templates/display/stats.php', 'display', '<h1>{title}</h1>');
        self::assertStringContainsString('{listing_title}', $r->translatedContent);
    }

    public function testStatsSubjectBecomesTheSubjectOrTheTitle(): void
    {
        // Fanatically shows the title when a listing's subject is blank. A subject
        // can still be blank in Luster (an import that kept a listing as it was, or
        // a site-wide template), so this goes to the token that falls back to the
        // title when the page is drawn, never to the bare {listing_subject}.
        $r = $this->translate('templates/display/stats.php', 'display', 'Fanlisting for {subject}');
        self::assertTrue($r->importable);
        self::assertSame('Fanlisting for {listing_subject_or_title}', $r->translatedContent);
    }

    public function testStatsApprovedByBecomesTheLinkNotLustersAcronym(): void
    {
        // Fanatically's {approved_by} is a link with the network's full name; Luster's
        // {approved_by} is an acronym. Same name, different meaning, so it goes to
        // Luster's {approved_by_link}, never to its {approved_by}.
        $r = $this->translate('templates/display/stats.php', 'display', 'Network: {approved_by}');
        self::assertTrue($r->importable);
        self::assertSame('Network: {approved_by_link}', $r->translatedContent);
    }

    public function testStatsApprovedByConditionStillMaps(): void
    {
        $r = $this->translate('templates/display/stats.php', 'display', '{if_approved_by}Approved{/if_approved_by}');
        self::assertTrue($r->importable);
        self::assertSame('{if_approved_by}Approved{/if_approved_by}', $r->translatedContent);
    }

    /** @dataProvider statsCollectiveTokens */
    public function testStatsCollectiveLineBecomesTheSettingsOne(string $token, string $luster): void
    {
        // The stats page fills Settings > General's Website Name, Website Public URL
        // and Display Name, which mean the same as Fanatically's collective settings.
        $r = $this->translate('templates/display/stats.php', 'display', '<p>' . $token . '</p>');
        self::assertTrue($r->importable);
        self::assertSame('<p>' . $luster . '</p>', $r->translatedContent);
    }

    /** @return array<string, array{string, string}> */
    public static function statsCollectiveTokens(): array
    {
        return [
            'owner name'      => ['{owner_name}', '{owner_name}'],
            'collective name' => ['{collective_name}', '{site_name}'],
            'collective url'  => ['{collective_url}', '{site_url}'],
        ];
    }

    public function testStatsImportableWhenAllTokensMapped(): void
    {
        $content = '<p>{member_count} / {pending_count} / {countries_count}</p>';
        $r = $this->translate('templates/display/stats.php', 'display', $content);
        self::assertTrue($r->importable);
        self::assertEmpty($r->unmappedTokens);
        self::assertSame('stats_template', $r->targetTemplateKey);
    }

    public function testStatsNotImportableWithUnmappedToken(): void
    {
        // A token Fanatically's stats page doesn't have either.
        $r = $this->translate('templates/display/stats.php', 'display', '<p>{member_total_ever}</p>');
        self::assertFalse($r->importable);
        self::assertContains('{member_total_ever}', $r->unmappedTokens);
    }

    public function testStatsTotalAndAffiliateCountCarryOver(): void
    {
        // Fanatically's total is approved + pending, and its affiliate count is the
        // listing's own approved affiliates: Luster's {stat_total} and {stat_affiliates}.
        $r = $this->translate(
            'templates/display/stats.php',
            'display',
            '<p>{total_count} fans</p>{if_affiliates}<p>{affiliate_count} affiliates</p>{/if_affiliates}',
        );

        self::assertTrue($r->importable);
        self::assertEmpty($r->unmappedTokens);
        self::assertSame(
            '<p>{stat_total} fans</p>{if_stat_affiliates}<p>{stat_affiliates} affiliates</p>{/if_stat_affiliates}',
            $r->translatedContent,
        );
    }

    public function testTheCollectiveAffiliateCountStillMeansTheSiteWideOnes(): void
    {
        // Only the listing stats page's {affiliate_count} changed.
        $r = $this->translate('templates/display/collective-stats.php', 'display', '{affiliate_count}{if_affiliates}x{/if_affiliates}');
        self::assertSame('{affiliates_sitewide}{if_affiliates_sitewide}x{/if_affiliates_sitewide}', $r->translatedContent);
    }

    // -----------------------------------------------------------------------
    // Collective stats template
    // -----------------------------------------------------------------------

    public function testCollectiveStatsTranslatesOwnedCount(): void
    {
        $r = $this->translate('templates/display/collective-stats.php', 'display', '{owned_count}');
        self::assertStringContainsString('{owned_active}', $r->translatedContent);
    }

    public function testCollectiveStatsTranslatesAffiliatesToSitewide(): void
    {
        $r = $this->translate('templates/display/collective-stats.php', 'display', '{affiliate_count}');
        self::assertStringContainsString('{affiliates_sitewide}', $r->translatedContent);
    }

    public function testCollectiveStatsTargetKey(): void
    {
        $r = $this->translate('templates/display/collective-stats.php', 'display', '{owned_count}');
        self::assertSame('collective_stats_template', $r->targetTemplateKey);
    }

    /**
     * The tokens and conditions the old map pointed at names collective-stats.php
     * never fills.
     *
     * @dataProvider collectiveStatsCorrections
     */
    public function testCollectiveStatsMapsToTokensThePageFills(string $source, string $expected): void
    {
        $r = $this->translate('templates/display/collective-stats.php', 'display', $source);
        self::assertSame($expected, $r->translatedContent);
        self::assertTrue($r->importable);
    }

    /** @return array<string, array{string, string}> */
    public static function collectiveStatsCorrections(): array
    {
        return [
            'newest owned'     => ['{newest_owned_url}', '{owned_newest_url}'],
            'random owned'     => ['{random_owned_url}', '{owned_random_url}'],
            'upcoming'       => ['{if_upcoming}{owned_upcoming}{/if_upcoming}', '{if_owned_upcoming}{owned_upcoming}{/if_owned_upcoming}'],
            'pending members'  => ['{if_pending_members}{pending_members}{/if_pending_members}', '{if_pending}{members_pending}{/if_pending}'],
            'collective name'  => ['{collective_name}', '{site_name}'],
        ];
    }

    /** @dataProvider collectiveStatsWithNoLusterMatch */
    public function testCollectiveStatsTokensWithNoLusterMatchAreNotImportable(string $token): void
    {
        // Anything not mapped and not on the left-out list still stops the file, so a
        // typo is never quietly removed.
        $r = $this->translate('templates/display/collective-stats.php', 'display', $token . 'x' . str_replace('{', '{/', $token));
        self::assertFalse($r->importable);
        self::assertContains($token, $r->unmappedTokens);
    }

    /** @return array<string, array{string}> */
    public static function collectiveStatsWithNoLusterMatch(): array
    {
        return [
            'a typo of a left-out condition' => ['{if_newest_owner}'],
            'an unknown condition'           => ['{if_featured}'],
        ];
    }

    /**
     * Fanatically's newest/random owned "name" is the subject, or the title when the
     * subject is blank. Luster's {owned_*_subject} is blank then, so a listing called
     * Moon with no subject would show an empty link. The name stays a manual copy;
     * the real-database TemplateContractsCheck draws both kinds of listing.
     *
     * @dataProvider ownedListingNames
     */
    public function testNewestAndRandomOwnedNamesStayManualCopies(string $name, string $url, string $lusterUrl): void
    {
        $r = $this->translate('templates/display/collective-stats.php', 'display', '<a href="' . $url . '">' . $name . '</a>');
        self::assertFalse($r->importable);
        self::assertSame([$name], $r->unmappedTokens);
        self::assertStringNotContainsString('_subject}', $r->translatedContent);
        self::assertStringNotContainsString('_title}', $r->translatedContent);

        // The address on its own still comes over.
        $alone = $this->translate('templates/display/collective-stats.php', 'display', '<a href="' . $url . '">x</a>');
        self::assertTrue($alone->importable);
        self::assertSame('<a href="' . $lusterUrl . '">x</a>', $alone->translatedContent);
    }

    /** @return array<string, array{string, string, string}> */
    public static function ownedListingNames(): array
    {
        return [
            'newest' => ['{newest_owned_name}', '{newest_owned_url}', '{owned_newest_url}'],
            'random' => ['{random_owned_name}', '{random_owned_url}', '{owned_random_url}'],
        ];
    }

    // -----------------------------------------------------------------------
    // Owned listings template
    // -----------------------------------------------------------------------

    /** @dataProvider ownedCounts */
    public function testOwnedListingsCountsMapToTheSectionCounts(string $source, string $expected): void
    {
        $r = $this->translate('templates/display/owned-listings.php', 'display', $source);
        self::assertSame($expected, $r->translatedContent);
    }

    /** @return array<string, array{string, string}> */
    public static function ownedCounts(): array
    {
        return [
            'current'     => ['{current_count}', '{current_owned_count}'],
            'pending'     => ['{pending_count}', '{pending_owned_count}'],
            'upcoming'    => ['{upcoming_count}', '{upcoming_owned_count}'],
            'closed'      => ['{closed_count}', '{closed_owned_count}'],
            'adopted out' => ['{adopted_out_count}', '{adopted_out_owned_count}'],
        ];
    }

    public function testOwnedListingsWithoutAListBlockIsAManualCopy(): void
    {
        // Every token maps, but the owned page only shows a template that has one of its
        // list loops, so saving this would change nothing anyone sees.
        $r = $this->translate('templates/display/owned-listings.php', 'display',
            '{if_current_listings}<h2>{current_count} fanlistings</h2>{/if_current_listings}');
        self::assertSame([], $r->unmappedTokens);
        self::assertFalse($r->importable);
        self::assertNotNull($r->manualOnlyReason);
        self::assertStringContainsString('list', $r->manualOnlyReason);
    }

    public function testOwnedListingsTargetKey(): void
    {
        $r = $this->translate('templates/display/owned-listings.php', 'display', '{content}');
        self::assertSame('owned_template', $r->targetTemplateKey);
        self::assertSame('past_owned_template', $this->translate('templates/display/owned-listings-past.php', 'display', '{content}')->targetTemplateKey);
        self::assertSame('owned_template', $this->translate('templates/display/owned-listing-item.php', 'display', '<b>{listing_title}</b>')->targetTemplateKey);
    }

    // -----------------------------------------------------------------------
    // Owned pages: the item in a loop per status (5B-4a)
    // -----------------------------------------------------------------------

    private const OWNED_ITEM = '<p>{listing_subject}{if_current} {member_count}{/if_current}{if_not_current} ({status_label}, {status}){/if_not_current}</p>';

    /** The item's copy for one status, as composeOwned() should make it. */
    private static function ownedCopy(string $status, string $label): string
    {
        return $status === 'current'
            ? '<p>{listing_subject_or_title} {member_count}</p>'
            : '<p>{listing_subject_or_title} (' . $label . ', ' . $status . ')</p>';
    }

    /**
     * {content} is every status's loop, each with its own copy of the item: Luster
     * draws one view's listings at a time (All Listings has every status), and
     * Fanatically's {content} was the view's. Only the current loop is
     * Fanatically's current section, and each copy has its status and label.
     */
    public function testOwnedContentIsALoopPerStatusWithTheItemWorkedOutForEach(): void
    {
        $r = $this->t->composeOwned('owned', '<div class="mine">{content}</div>', self::OWNED_ITEM);

        self::assertTrue($r->importable, (string) $r->manualOnlyReason);
        $loops = '';
        foreach (['current' => 'Current', 'pending' => 'Pending', 'upcoming' => 'Upcoming', 'closed' => 'Closed', 'adopted_out' => 'Adopted Out'] as $status => $label) {
            $loops .= '{each_' . $status . '}' . self::ownedCopy($status, $label) . '{/each_' . $status . '}';
        }
        self::assertSame('<div class="mine">' . $loops . '</div>', $r->translatedContent);
        self::assertStringNotContainsString('no place for', implode(' ', $r->notes));
    }

    public function testThePastPagesContentIsClosedThenAdoptedOut(): void
    {
        $r = $this->t->composeOwned('past', '<div>{content}</div>', self::OWNED_ITEM);

        self::assertTrue($r->importable, (string) $r->manualOnlyReason);
        self::assertSame('past_owned_template', $r->targetTemplateKey);
        self::assertSame('<div>{each_closed}' . self::ownedCopy('closed', 'Closed') . '{/each_closed}'
            . '{each_adopted_out}' . self::ownedCopy('adopted_out', 'Adopted Out') . '{/each_adopted_out}</div>', $r->translatedContent);
    }

    /** Each section's block is that status's loop; what the page has no place for is said. */
    public function testEachSectionIsItsOwnLoopAndWhatsMissingIsSaid(): void
    {
        $page = '{if_current_listings}<h2>{current_count}</h2>{current_content}{/if_current_listings}'
            . '{if_pending_listings}<h2>Pending</h2>{pending_content}{/if_pending_listings}<p>{count} shown</p>';
        $r = $this->t->composeOwned('owned', $page, self::OWNED_ITEM);

        self::assertTrue($r->importable, (string) $r->manualOnlyReason);
        self::assertSame('{if_current_listings}<h2>{current_owned_count}</h2>{each_current}' . self::ownedCopy('current', 'Current') . '{/each_current}{/if_current_listings}'
            . '{if_pending_listings}<h2>Pending</h2>{each_pending}' . self::ownedCopy('pending', 'Pending') . '{/each_pending}{/if_pending_listings}<p>{total_count} shown</p>', $r->translatedContent);
        $notes = implode(' ', $r->notes);
        self::assertStringContainsString('Your page has no place for upcoming, closed or adopted-out fanlistings.', $notes);
        self::assertStringContainsString('so a heading of yours inside {if_pending_listings} or {if_upcoming_listings} shows under it', $notes);
        self::assertStringContainsString('Fanatically grouped your fanlistings under category headings', $notes);

        $past = $this->t->composeOwned('past', '{closed_content}', self::OWNED_ITEM);
        self::assertStringContainsString("Your past page has no place for adopted-out fanlistings, so Luster's Past view won't show them.", implode(' ', $past->notes));
    }

    /**
     * Fanatically's picture is a whole tag. Its own item guards it with {if_image},
     * so a condition is added only where a copy isn't already inside one: adding it
     * again would be the same condition inside itself, which is refused.
     */
    public function testThePictureGetsAConditionOnlyWhereItHasNone(): void
    {
        $img  = '<img src="{listing_image_url}" alt="{listing_subject_or_title}" style="max-width:300px; height:auto; display:block;">';
        $item = '{if_image}<a href="{listing_url}">{listing_image}</a>{/if_image}<i>{listing_image}</i>';
        $r    = $this->t->composeOwned('owned', '{current_content}', $item);

        self::assertTrue($r->importable, (string) $r->manualOnlyReason);
        self::assertSame('{each_current}{if_listing_image}<a href="{listing_url}">' . $img . '</a>{/if_listing_image}<i>{if_listing_image}' . $img . '{/if_listing_image}</i>{/each_current}', $r->translatedContent);

        $inTag = $this->t->composeOwned('owned', '{content}', '<a title="{listing_image}">x</a>');
        self::assertFalse($inTag->importable);
        self::assertStringContainsString('has {listing_image} inside an HTML tag', (string) $inTag->manualOnlyReason);
    }

    /** Every item token becomes one Luster's owned loops fill for each listing. */
    public function testEveryOwnedItemTokenIsOneTheLoopsFill(): void
    {
        foreach (FanaticallyTemplateTranslator::ownedItemMap() as $source => $luster) {
            self::assertTrue(TemplateContracts::acceptsRow('owned_template', $luster), $source . ' -> ' . $luster);
            self::assertTrue(TemplateContracts::acceptsRow('past_owned_template', $luster), $source . ' -> ' . $luster);
        }
    }

    /** What Luster can't show is left out and named; anything else stops the file, naming the half. */
    public function testOwnedLeftOutsAndRefusals(): void
    {
        $page = '{if_category_nav}{category_nav}{/if_category_nav}{content}{if_no_listings}{no_listings}{/if_no_listings}<p>{affiliate_count}</p>';
        $item = '<b>{listing_title}</b>{if_last_updated}<i>{last_updated}</i>{/if_last_updated}{if_screenshot}{screenshot}{/if_screenshot}';
        $r    = $this->t->composeOwned('owned', $page, $item);
        self::assertTrue($r->importable, (string) $r->manualOnlyReason);
        self::assertStringNotContainsString('last_updated', $r->translatedContent);
        self::assertStringContainsString('<p></p>', $r->translatedContent, 'A value left out leaves its text around it');
        foreach (['the category menu (Luster draws its own above the list)', 'the "no fanlistings" message (Luster shows its own when there are none)', 'the affiliate counts', 'the last-updated date', 'the screenshot'] as $what) {
            self::assertContains($what, $r->leftOut);
        }

        $cases = [
            'an unknown page token'   => [['{content}{if_no_category_selected}x{/if_no_category_selected}', null], '{if_no_category_selected}'],
            'an unknown item token'   => [['{content}', '<b>{listing_email}</b>'], 'The site-wide owned-listing-item.php uses {listing_email}, which Luster has no match for.'],
            'a block twice'           => [['{current_content}{current_content}', null], 'Your page has {current_content} more than once'],
            'a block in a tag'        => [['<div title="{content}">x</div>', null], 'Your page has {content} inside an HTML tag'],
            'no list at all'          => [['<p>{count}</p>', null], 'Luster lists your owned fanlistings with its own list blocks'],
            'item PHP'                => [['{content}', '<?php echo 1; ?>'], 'The site-wide owned-listing-item.php has PHP in it'],
            'item conditions crossed' => [['{content}', '{if_url}{if_image}x{/if_url}{/if_image}'], 'In the site-wide owned-listing-item.php: '],
        ];
        foreach ($cases as $what => [[$p, $i], $reason]) {
            $r = $this->t->composeOwned('owned', $p, $i, 'the site-wide owned-listings.php', 'the site-wide owned-listing-item.php');
            self::assertFalse($r->importable, $what);
            self::assertStringContainsString($reason, (string) $r->manualOnlyReason . ' ' . implode(' ', $r->unmappedTokens), $what);
        }
    }

    /**
     * A missing half is Luster's own: its owned page's one loop split into a loop per
     * status (the past page's into closed and adopted out), and its row when there's
     * no item of the owner's.
     */
    public function testAMissingHalfIsLustersOwn(): void
    {
        $r = $this->t->composeOwned('owned', null, self::OWNED_ITEM);
        self::assertTrue($r->importable, (string) $r->manualOnlyReason);
        self::assertStringNotContainsString('{each_listing}', $r->translatedContent);
        foreach (['current', 'pending', 'upcoming', 'closed', 'adopted_out'] as $status) {
            self::assertSame(1, substr_count($r->translatedContent, '{each_' . $status . '}'), $status);
        }
        self::assertStringStartsWith('<div class="fl-listing-list">', $r->translatedContent);

        $past = $this->t->composeOwned('past', null, self::OWNED_ITEM);
        self::assertStringNotContainsString('{each_past}', $past->translatedContent);
        self::assertSame(1, substr_count($past->translatedContent, '{each_closed}'));
        self::assertSame(1, substr_count($past->translatedContent, '{each_adopted_out}'));

        $noItem = $this->t->composeOwned('owned', '<div>{current_content}</div>', null);
        self::assertTrue($noItem->importable, (string) $noItem->manualOnlyReason);
        self::assertStringContainsString('{each_current}' . "\n\n" . '<div class="fl-listing-item">', $noItem->translatedContent, "Luster's own row");
    }

    /**
     * Each copy of the item counts towards the size, worked out before the page is
     * built: an item that fits once may not fit five times.
     */
    public function testEveryCopyOfTheItemCountsTowardsTheSize(): void
    {
        $item = str_repeat('<b>{listing_title}</b>', 700); // 15.4 KB, 15.4 KB translated
        self::assertTrue($this->t->composeOwned('owned', '{current_content}', $item)->importable);

        $r = $this->t->composeOwned('owned', '{content}', $item);
        self::assertFalse($r->importable);
        // Five copies of 15,400 bytes, and the loops' own tags.
        self::assertStringContainsString('Translated, this page would be 77,153 bytes', (string) $r->manualOnlyReason);
        self::assertSame('{content}', $r->translatedContent, 'Refused: the owner\'s own text');
    }

    /** Fanatically 1.2.3's own owned files, with a line of the owner's, come over. Needs fanatically.zip. */
    public function testFanaticallysOwnOwnedPagesComeOver(): void
    {
        $zipPath = dirname(__DIR__, 2) . '/fanatically.zip';
        if (!is_file($zipPath) || !class_exists(\ZipArchive::class)) {
            self::markTestSkipped('Needs the Fanatically download as fanatically.zip in the checkout.');
        }
        $zip   = new \ZipArchive();
        self::assertTrue($zip->open($zipPath));
        $files = [];
        foreach (['owned-listings.php', 'owned-listings-past.php', 'owned-listing-item.php'] as $name) {
            $files[$name] = $zip->getFromName('admin/default-templates/display/' . $name);
            if ($files[$name] === false) {
                $files[$name] = $zip->getFromName('templates/display/' . $name);
            }
            self::assertIsString($files[$name], $name);
        }
        $zip->close();
        $item = $files['owned-listing-item.php'] . "\n<small>{listing_title}</small>";

        foreach (['owned' => 'owned-listings.php', 'past' => 'owned-listings-past.php'] as $view => $page) {
            $r = $this->t->composeOwned($view, $files[$page] . "\n<p class=\"mine\">Mine.</p>", $item);
            self::assertTrue($r->importable, $view . ': ' . implode(', ', $r->unmappedTokens) . ' ' . $r->manualOnlyReason);
            self::assertTrue($r->commentsRemoved);
            self::assertStringContainsString('<p class="mine">Mine.</p>', $r->translatedContent);
            self::assertStringContainsString('<small>{listing_title}</small>', $r->translatedContent);
            self::assertStringNotContainsString('{if_listing_image}{if_listing_image}', $r->translatedContent);
            preg_match_all('/\{\/?\w+\}/', $r->translatedContent, $m);
            foreach (array_unique($m[0]) as $token) {
                $loop = preg_match('/^\{\/?each_(\w+)\}$/', $token) === 1;
                self::assertTrue($loop || TemplateContracts::accepts($r->targetTemplateKey, $token) || TemplateContracts::acceptsRow($r->targetTemplateKey, $token), $view . ': ' . $token);
            }
        }
    }

    // -----------------------------------------------------------------------
    // The joined page: its lists become Luster's (5B-4b)
    // -----------------------------------------------------------------------

    /** Luster's built-in joined list, in the loop a grouped Joined template uses. */
    private static function joinedList(): string
    {
        return str_replace(['{each_joined}', '{/each_joined}'], ['{each_current_joined}', '{/each_current_joined}'], SiteSettingsRepo::collectiveDefaults()['joined_template']);
    }

    /**
     * {content} is Luster's own joined list. {if_listings} was always the current
     * section's; {if_no_listings} becomes Luster's own empty state, since Luster
     * always draws this template, and {no_listings} its words.
     */
    public function testJoinedContentBecomesLustersJoinedList(): void
    {
        $page = '<div class="mine">{if_listings}{content}{/if_listings}{if_no_listings}{no_listings}{/if_no_listings}<p>{current_count}</p></div>';
        $r    = $this->translate('templates/display/joined.php', 'display', $page);

        self::assertTrue($r->importable, (string) $r->manualOnlyReason);
        self::assertSame('joined_template', $r->targetTemplateKey);
        self::assertSame('<div class="mine">{if_current_listings}' . self::joinedList() . '{/if_current_listings}'
            . '{if_no_current_listings}<p class="fl-empty">No listings to display.</p>{/if_no_current_listings}<p>{current_count}</p></div>', $r->translatedContent);
        self::assertStringContainsString('Fanatically grouped your joined fanlistings under category headings', implode(' ', $r->notes));
    }

    /**
     * Fanatically's lists were nothing with no listings, so each goes inside
     * {if_current_listings}, unless the page already put it there: the same
     * condition inside itself is refused. {content_list} is a plain list of links.
     */
    public function testJoinedListsAreGuardedOnlyWhereThePageDidntGuardThem(): void
    {
        $links = '<ul>{each_current_joined}<li><a href="{listing_url}" target="_blank" rel="noopener">{listing_subject}</a></li>{/each_current_joined}</ul>';

        $bare = $this->t->composeJoined('<h2>Joined</h2>{content_list}');
        self::assertTrue($bare->importable, (string) $bare->manualOnlyReason);
        self::assertSame('<h2>Joined</h2>{if_current_listings}' . $links . '{/if_current_listings}', $bare->translatedContent);

        $guarded = $this->t->composeJoined('{if_current_listings}{current_content}{/if_current_listings}<hr>{if_listings}{current_content_list}{/if_listings}');
        self::assertTrue($guarded->importable, (string) $guarded->manualOnlyReason);
        self::assertSame('{if_current_listings}' . self::joinedList() . '{/if_current_listings}<hr>{if_current_listings}' . $links . '{/if_current_listings}', $guarded->translatedContent);
    }

    /** The pending section and the menus are left out and named; anything else stops the page. */
    public function testJoinedLeftOutsAndRefusals(): void
    {
        $page = '{if_category_nav}{category_nav}{/if_category_nav}{content}'
            . '{if_pending_listings}<h2>Pending ({pending_count})</h2>{pending_content}{/if_pending_listings}<p>{category_dropdown}</p>';
        $r = $this->t->composeJoined($page);
        self::assertTrue($r->importable, (string) $r->manualOnlyReason);
        self::assertStringNotContainsString('Pending', $r->translatedContent);
        self::assertStringContainsString('<p></p>', $r->translatedContent, 'A value left out leaves its text around it');
        self::assertContains('the category menu (Luster draws its own above the list)', $r->leftOut);
        self::assertContains('the pending section (Luster lists them in its own Pending view, with this template)', $r->leftOut);

        $cases = [
            'an unknown token' => ['{content}{if_category_selected}x{/if_category_selected}', '{if_category_selected}'],
            'a block twice'    => ['{content}{content}', 'Your page has {content} more than once'],
            'a block in a tag' => ['<div title="{no_listings}">x</div>{content}', 'Your page has {no_listings} inside an HTML tag'],
            'no list at all'   => ['<p>{current_count}</p>', 'Luster lists your joined fanlistings with its own list block'],
            'PHP'              => ['{content}<?php echo 1; ?>', ''],
            'crossed'          => ['{if_listings}{if_no_listings}{content}{/if_listings}{/if_no_listings}', "doesn't open and close in order"],
        ];
        foreach ($cases as $what => [$p, $reason]) {
            $refused = $this->t->composeJoined($p);
            self::assertFalse($refused->importable, $what);
            self::assertStringContainsString($reason, (string) $refused->manualOnlyReason . ' ' . implode(' ', $refused->unmappedTokens), $what);
        }
        self::assertTrue($this->t->composeJoined('{content}<?php echo 1; ?>')->containsPhp);
    }

    /** Fanatically 1.2.3's own joined.php, with a line of the owner's, comes over. Needs fanatically.zip. */
    public function testFanaticallysOwnJoinedPageComesOver(): void
    {
        $page = self::fanaticallyFiles(['joined.php'])['joined.php'] . "\n<p class=\"mine\">Mine.</p>";
        $r    = $this->t->composeJoined($page);

        self::assertTrue($r->importable, implode(', ', $r->unmappedTokens) . ' ' . $r->manualOnlyReason);
        self::assertTrue($r->commentsRemoved);
        self::assertStringContainsString('<p class="mine">Mine.</p>', $r->translatedContent);
        self::assertMatchesRegularExpression('#\{if_no_current_listings\}\s*<p class="fl-empty">No listings to display\.</p>\s*\{/if_no_current_listings\}#', $r->translatedContent);
        self::assertStringNotContainsString('pending', strtolower($r->translatedContent));
        self::assertSame(1, substr_count($r->translatedContent, '{each_current_joined}'));
        self::assertEveryTokenIsFilled('joined_template', $r->translatedContent);
    }

    // -----------------------------------------------------------------------
    // The wishlist: Luster's sections with the item in each (5B-4b)
    // -----------------------------------------------------------------------

    private const WISHLIST_ITEM = '<p class="w-{type}">{subject} ({type_label}){if_granted} done{/if_granted}</p>';

    /**
     * {content} is Luster's built-in wishlist, a section per kind of entry, each with
     * its own copy of the item: {type}, {type_label} and {if_granted} are the same for
     * every entry of a section, so each copy has them worked out.
     */
    public function testWishlistContentIsLustersSectionsWithTheItemInEach(): void
    {
        $page = '<div class="mine">{if_items}{content}{/if_items}{if_no_items}{no_items}{/if_no_items}</div>';
        $r    = $this->t->composeWishlist($page, self::WISHLIST_ITEM);

        self::assertTrue($r->importable, (string) $r->manualOnlyReason);
        self::assertSame('wishlist_template', $r->targetTemplateKey);
        self::assertStringStartsWith('<div class="mine">{if_has_items}{if_has_top}', $r->translatedContent);
        self::assertStringEndsWith('{/if_has_items}{if_no_items}<p class="fl-empty">No wishlist entries yet.</p>{/if_no_items}</div>', $r->translatedContent);
        foreach (['top' => 'Top Priority', 'wanted' => 'Wanted'] as $type => $label) {
            self::assertStringContainsString('{each_wishlist_item_' . $type . '}<p class="w-' . $type . '">{item_subject} (' . $label . ')</p>{/each_wishlist_item_' . $type . '}', $r->translatedContent);
        }
        self::assertStringContainsString('{each_wishlist_item_granted}<p class="w-granted">{item_subject} (Granted) done</p>{/each_wishlist_item_granted}', $r->translatedContent);
        // Luster's own section headings stay; its page heading doesn't, the page has its own.
        self::assertStringContainsString('<h3 class="fl-wishlist-group-label">Top Wanted</h3>', $r->translatedContent);
        self::assertStringNotContainsString('fl-heading', $r->translatedContent);
        $notes = implode(' ', $r->notes);
        self::assertStringContainsString('Luster shows 25 wishlist entries a page', $notes);
        self::assertStringContainsString("If Luster's Wishlist add-on isn't turned on, this is saved for when it is.", $notes);
    }

    /** Fanatically's picture is a whole tag, given its condition only where it has none. */
    public function testTheWishlistPictureGetsAConditionOnlyWhereItHasNone(): void
    {
        $img  = '<img src="{item_image_url}" alt="{item_subject}">';
        $r    = $this->t->composeWishlist(null, '{if_image}<a href="{url}">{image}</a>{/if_image}<i>{image}</i>');

        self::assertTrue($r->importable, (string) $r->manualOnlyReason);
        self::assertStringContainsString('{each_wishlist_item_top}{if_item_image}<a href="{item_url}">' . $img . '</a>{/if_item_image}<i>{if_item_image}' . $img . '{/if_item_image}</i>{/each_wishlist_item_top}', $r->translatedContent);

        $inTag = $this->t->composeWishlist(null, '<a title="{image}">x</a>');
        self::assertFalse($inTag->importable);
        self::assertStringContainsString('has {image} inside an HTML tag', (string) $inTag->manualOnlyReason);
    }

    /** Every wishlist item token becomes one Luster's wishlist loops fill for each entry. */
    public function testEveryWishlistItemTokenIsOneTheLoopsFill(): void
    {
        foreach (FanaticallyTemplateTranslator::wishlistItemMap() as $source => $luster) {
            self::assertTrue(TemplateContracts::acceptsRow('wishlist_template', $luster), $source . ' -> ' . $luster);
        }
    }

    /** A missing half is Luster's own: its built-in wishlist, or its row. */
    public function testAMissingWishlistHalfIsLustersOwn(): void
    {
        $default = SiteSettingsRepo::defaultWishlistTemplate();
        $opening = substr($default, 0, (int) strpos($default, '{if_has_top}'));

        $noPage = $this->t->composeWishlist(null, self::WISHLIST_ITEM);
        self::assertTrue($noPage->importable, (string) $noPage->manualOnlyReason);
        self::assertStringStartsWith($opening . '{if_has_top}', $noPage->translatedContent, "Luster's own page, its heading included");
        self::assertSame(3, substr_count($noPage->translatedContent, '<p class="w-'));

        $noItem = $this->t->composeWishlist('<section>{content}</section>', null);
        self::assertTrue($noItem->importable, (string) $noItem->manualOnlyReason);
        self::assertSame('<section>' . substr($default, strlen($opening)) . '</section>', $noItem->translatedContent, "The owner's page has its own heading");
    }

    /** Anything Luster can't show stops the file, naming the half it's in. */
    public function testWishlistRefusals(): void
    {
        $cases = [
            'an unknown item token'   => [['{content}', '<b>{email}</b>'], 'The site-wide wishlist-item.php uses {email}, which Luster has no match for.'],
            'item PHP'                => [['{content}', '<?php echo 1; ?>'], 'The site-wide wishlist-item.php has PHP in it'],
            'item conditions crossed' => [['{content}', '{if_url}{if_image}x{/if_url}{/if_image}'], 'In the site-wide wishlist-item.php: '],
            'an unknown page token'   => [['{content}<p>{wishlist_count}</p>', null], '{wishlist_count}'],
            'a block twice'           => [['{content}{content}', null], 'Your page has {content} more than once'],
            'a block in a tag'        => [['<p title="{no_items}">x</p>{content}', null], 'Your page has {no_items} inside an HTML tag'],
            'no list at all'          => [['<p>{no_items}</p>', null], 'Luster lists your wishlist with its own list blocks'],
        ];
        foreach ($cases as $what => [[$p, $i], $reason]) {
            $r = $this->t->composeWishlist($p, $i, 'the site-wide wishlist.php', 'the site-wide wishlist-item.php');
            self::assertFalse($r->importable, $what);
            self::assertStringContainsString($reason, (string) $r->manualOnlyReason . ' ' . implode(' ', $r->unmappedTokens), $what);
        }
    }

    /** Each section's copy of the item counts towards the size, worked out before it's saved. */
    public function testEveryCopyOfTheWishlistItemCountsTowardsTheSize(): void
    {
        $item = str_repeat('<b>{subject}</b>', 1_400); // 22.4 KB, 29.4 KB translated: fits once, not three times
        $r    = $this->t->composeWishlist(null, $item);

        self::assertFalse($r->importable);
        self::assertStringContainsString('Translated, this page would be', (string) $r->manualOnlyReason);
        self::assertSame($item, $r->translatedContent, 'Refused: the owner\'s own text');
        self::assertFalse($this->t->composeWishlist('{content}', $item)->importable);
    }

    /** Fanatically 1.2.3's own wishlist files, with a line of the owner's, come over. Needs fanatically.zip. */
    public function testFanaticallysOwnWishlistComesOver(): void
    {
        $files = self::fanaticallyFiles(['wishlist.php', 'wishlist-item.php']);
        $r     = $this->t->composeWishlist($files['wishlist.php'] . "\n<p class=\"mine\">Mine.</p>", $files['wishlist-item.php'] . "\n<small>{subject}</small>");

        self::assertTrue($r->importable, implode(', ', $r->unmappedTokens) . ' ' . $r->manualOnlyReason);
        self::assertTrue($r->commentsRemoved);
        self::assertStringContainsString('<p class="mine">Mine.</p>', $r->translatedContent);
        self::assertStringContainsString('fan-wishlist-item--granted', $r->translatedContent);
        self::assertSame(3, substr_count($r->translatedContent, '<small>{item_subject}</small>'));
        self::assertSame(1, substr_count($r->translatedContent, '<span class="fan-wishlist-granted-badge">Granted</span>'), 'Only in the Granted section');
        self::assertStringNotContainsString('{if_item_image}{if_item_image}', $r->translatedContent);
        self::assertEveryTokenIsFilled('wishlist_template', $r->translatedContent);
        self::assertSame('wishlist_template', $this->translate('templates/display/wishlist-item.php', 'display', '<b>{subject}</b>')->targetTemplateKey);
    }

    /**
     * Fanatically's shipped files, by name, from fanatically.zip (skipped without it).
     *
     * @param list<string> $names
     * @return array<string, string>
     */
    private static function fanaticallyFiles(array $names): array
    {
        $zipPath = dirname(__DIR__, 2) . '/fanatically.zip';
        if (!is_file($zipPath) || !class_exists(\ZipArchive::class)) {
            self::markTestSkipped('Needs the Fanatically download as fanatically.zip in the checkout.');
        }
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($zipPath));
        $files = [];
        foreach ($names as $name) {
            $files[$name] = $zip->getFromName('admin/default-templates/display/' . $name);
            if ($files[$name] === false) {
                $files[$name] = $zip->getFromName('templates/display/' . $name);
            }
            self::assertIsString($files[$name], $name);
        }
        $zip->close();

        return $files;
    }

    /** Every token left in a translation is one its destination fills, on the page or in a row, or a loop. */
    private static function assertEveryTokenIsFilled(string $key, string $content): void
    {
        preg_match_all('/\{\/?\w+\}/', $content, $m);
        foreach (array_unique($m[0]) as $token) {
            $loop = preg_match('/^\{\/?each_(\w+)\}$/', $token) === 1;
            self::assertTrue($loop || TemplateContracts::accepts($key, $token) || TemplateContracts::acceptsRow($key, $token), $key . ': ' . $token);
        }
    }

    // -----------------------------------------------------------------------
    // Form templates
    // -----------------------------------------------------------------------

    /** @dataProvider formTemplates */
    public function testAFormTemplateWithoutTheFormIsAManualCopy(string $path): void
    {
        // Every token maps, but there's no form: saved, the page would have no fields
        // and no button.
        $r = $this->translate($path, 'display', '<h2>{title}</h2>');
        self::assertSame([], $r->unmappedTokens);
        self::assertFalse($r->importable);
        self::assertNotNull($r->manualOnlyReason);
        self::assertStringContainsString('no form', $r->manualOnlyReason);
    }

    /** @return array<string, array{string}> */
    public static function formTemplates(): array
    {
        return [
            'join'   => ['templates/display/join.php'],
            'update' => ['templates/display/update.php'],
            'reset'  => ['templates/display/lostpass.php'],
        ];
    }

    // -----------------------------------------------------------------------
    // Form pages: Luster's form goes where {form} was (5B-2, B2)
    // -----------------------------------------------------------------------

    /**
     * The owner's design around {form} comes over, Luster's own form goes in its
     * place, {if_form} keeps its contents, and the success message comes out
     * whole, named for the preview.
     *
     * @dataProvider formPages
     */
    public function testAFormPageGetsLustersFormWhereFanaticallysWas(string $path, string $key, string $successLabel): void
    {
        $source = '<div class="mine">{if_success}<p>Thanks, {title}!</p>{/if_success}'
            . '{if_form}<h2>Fill in {title}</h2>{form}{/if_form}</div>';

        $r = $this->translate($path, 'display', $source);

        self::assertTrue($r->importable, implode(', ', $r->unmappedTokens) . ' ' . $r->manualOnlyReason);
        self::assertSame($key, $r->targetTemplateKey);
        self::assertSame(
            '<div class="mine"><h2>Fill in {listing_title}</h2>' . FanaticallyTemplateTranslator::formBlock($key) . '</div>',
            $r->translatedContent,
        );
        self::assertSame([['label' => $successLabel, 'text' => '<p>Thanks, {title}!</p>']], $r->takenOut);
        self::assertFalse($r->unsupportedStructure);
    }

    /** @return array<string, array{string, string, string}> */
    public static function formPages(): array
    {
        return [
            'join'   => ['templates/display/join.php', 'join_form_template', 'your thank-you message for after someone joins'],
            'update' => ['templates/display/update.php', 'update_form_template', 'your message for after someone\'s update is saved'],
            'reset'  => ['templates/display/lostpass.php', 'reset_form_template', 'your message for after the email is sent'],
        ];
    }

    public function testJoinFormWithFormTokenGetsLustersForm(): void
    {
        $r = $this->translate('templates/display/join.php', 'display', '<div>{form}</div>');
        self::assertFalse($r->unsupportedStructure);
        self::assertTrue($r->importable);
        self::assertStringContainsString('{submit_button}', $r->translatedContent);
        self::assertSame([], $r->takenOut);
    }

    public function testUpdatesPendingMessageComesOutTooInFanaticallysOrder(): void
    {
        $r = $this->translate('templates/display/update.php', 'display',
            '{if_pending}<p>Waiting</p>{/if_pending}{form}{if_success}<p>Saved</p>{/if_success}');

        self::assertTrue($r->importable, (string) $r->manualOnlyReason);
        self::assertSame(FanaticallyTemplateTranslator::formBlock('update_form_template'), $r->translatedContent);
        self::assertSame([
            ['label' => 'your message for after someone\'s update is saved', 'text' => '<p>Saved</p>'],
            ['label' => 'your message for an update that\'s waiting for approval', 'text' => '<p>Waiting</p>'],
        ], $r->takenOut);
    }

    public function testPendingIsOnlyUpdatesSoElsewhereItStopsTheFile(): void
    {
        $r = $this->translate('templates/display/join.php', 'display', '{if_pending}x{/if_pending}{form}');
        self::assertFalse($r->importable);
        self::assertSame(['{/if_pending}', '{if_pending}'], $r->unmappedTokens);
    }

    public function testEveryCopyOfTheSuccessMessageComesOut(): void
    {
        $r = $this->translate('templates/display/join.php', 'display', '{if_success}a{/if_success}{form}{if_success}b{/if_success}');
        self::assertTrue($r->importable);
        self::assertSame(['a', 'b'], array_column($r->takenOut, 'text'));
    }

    /** Update and Reset templates only cover their first step, and the preview says so. */
    public function testTheFirstStepNoteIsOnUpdateAndResetOnly(): void
    {
        self::assertSame([], $this->translate('templates/display/join.php', 'display', '{form}')->notes);
        self::assertStringContainsString('only the sign-in step', $this->translate('templates/display/update.php', 'display', '{form}')->notes[0] ?? '');
        self::assertStringContainsString('reaches only the first step', $this->translate('templates/display/lostpass.php', 'display', '{form}')->notes[0] ?? '');
        self::assertSame([], $this->translate('templates/display/stats.php', 'display', '{title}')->notes);
    }

    /**
     * Luster's form is its built-in template from the fields on: the heading (and
     * Update's and Reset's sentence) stays out, every box and the button stay in.
     *
     * @dataProvider formPages
     */
    public function testLustersFormIsTheBuiltInTemplateFromItsFieldsOn(string $path, string $key): void
    {
        $block    = FanaticallyTemplateTranslator::formBlock($key);
        $standard = \Luster\Import\TemplateRescueScope::standardText($key);

        self::assertStringStartsWith('<div class="fl-form-fields">', $block);
        self::assertStringEndsWith($block, $standard);
        self::assertNotSame($standard, $block, 'The heading stays out');
        self::assertStringNotContainsString('<h2', $block);
        self::assertStringContainsString('{submit_button}', $block);
        self::assertNull(TemplateContracts::missing($key, $block));
    }

    /**
     * Every token in Luster's form is on its page's list, so the real-database
     * check (which draws every listed token) proves the page fills them.
     *
     * @dataProvider formPages
     */
    public function testEveryTokenInLustersFormIsOneItsPageFills(string $path, string $key): void
    {
        preg_match_all('/\{\/?\w+\}/', FanaticallyTemplateTranslator::formBlock($key), $tokens);
        $needs = array_map(static fn(string $n): string => '{' . $n . '}', TemplateContracts::pages()[$key]['needs']);

        self::assertNotSame([], $tokens[0]);
        foreach ($tokens[0] as $token) {
            self::assertTrue(TemplateContracts::accepts($key, $token) || in_array($token, $needs, true), $key . ': ' . $token);
        }
    }

    /**
     * A design with nowhere sound for Luster's form stays a manual copy, and says
     * why.
     *
     * @dataProvider formPagesWithNowhereForTheForm
     */
    public function testAFormPageWithNowhereSoundForLustersFormIsAManualCopy(string $source, string $reason): void
    {
        $r = $this->translate('templates/display/join.php', 'display', $source);

        self::assertFalse($r->importable);
        self::assertStringContainsString($reason, (string) $r->manualOnlyReason);
    }

    /** @return array<string, array{string, string}> */
    public static function formPagesWithNowhereForTheForm(): array
    {
        return [
            'two forms'                => ['{form}<hr>{form}', '{form} more than once'],
            'in an attribute'          => ['<div title="{form}">x</div>', 'inside an HTML tag'],
            'in a script'              => ['<script>var f = "{form}";</script>', 'inside an HTML tag'],
            'inside a form of its own' => ['<form action="search.php">{form}</form>', 'a form of its own'],
            'a form beside it'         => ['{form}<FORM method="get"><input name="q"></FORM>', 'a form of its own'],
            'a closing form tag'       => ['{form}</form>', 'a form of its own'],
            'no form at all'           => ['<h2>{title}</h2>', 'no {form}'],
            'only in the success text' => ['{if_success}{form}{/if_success}', 'no {form}'],
        ];
    }

    public function testASuccessMessageInsideATagRefusesTheFile(): void
    {
        $r = $this->translate('templates/display/join.php', 'display', '<p title="{if_success}Yay{/if_success}">x</p>{form}');

        self::assertFalse($r->importable);
        self::assertStringContainsString('Luster can\'t show {if_success}, ', (string) $r->manualOnlyReason);
        self::assertSame([], $r->takenOut);
    }

    public function testTheFormConditionKeepsItsContents(): void
    {
        $r = $this->translate('templates/display/lostpass.php', 'display', '{if_form}<p>Forgot it?</p>{/if_form}{form}');
        self::assertTrue($r->importable);
        self::assertStringStartsWith('<p>Forgot it?</p><div class="fl-form-fields">', $r->translatedContent);
    }

    public function testAFormConditionThatNeverClosesStopsTheFile(): void
    {
        $r = $this->translate('templates/display/join.php', 'display', '{if_form}{form}');
        self::assertFalse($r->importable);
        self::assertSame(['{if_form}'], $r->unmappedTokens);
    }

    public function testCommentsMentioningFormGoFirst(): void
    {
        // Fanatically's own files describe {form} in a comment; only the real one counts.
        $r = $this->translate('templates/display/join.php', 'display', "<!-- {form} - the form -->\n<div>{form}</div>");
        self::assertTrue($r->importable, (string) $r->manualOnlyReason);
        self::assertSame(1, substr_count($r->translatedContent, '{submit_button}'));
    }

    public function testFanaticallysSubjectStaysUnmappedOnFormPages(): void
    {
        $r = $this->translate('templates/display/join.php', 'display', '<h2>Join {subject}</h2>{form}');
        self::assertFalse($r->importable);
        self::assertSame(['{subject}'], $r->unmappedTokens);
    }

    // -----------------------------------------------------------------------
    // Email templates
    // -----------------------------------------------------------------------

    public function testEmailJoinTranslatesName(): void
    {
        $r = $this->translate('templates/email/join.txt', 'email', 'Dear {name},');
        self::assertStringContainsString('{fan_name}', $r->translatedContent);
        self::assertStringNotContainsString('{name}', $r->translatedContent);
    }

    public function testEmailJoinTranslatesPassword(): void
    {
        $r = $this->translate('templates/email/join.txt', 'email', 'Your password: {password}');
        self::assertStringContainsString('{fan_password}', $r->translatedContent);
    }

    public function testEmailJoinTargetKey(): void
    {
        $r = $this->translate('templates/email/join.txt', 'email', 'Dear {name},');
        self::assertSame('email:join', $r->targetTemplateKey);
    }

    public function testEmailJoinImportableWhenMapped(): void
    {
        $r = $this->translate('templates/email/join.txt', 'email',
            "Dear {name},\nYou joined {listing_title}.\n{owner_name}");
        self::assertTrue($r->importable);
    }

    public function testEmailApproveTargetKey(): void
    {
        $r = $this->translate('templates/email/approved.txt', 'email', 'Dear {name},');
        self::assertSame('email:approve', $r->targetTemplateKey);
    }

    public function testAnApprovalEmailWithoutASetPasswordLinkGetsLustersSentenceBeforeItsSignOff(): void
    {
        // Fanatically's shipped approved.txt. ApprovalEmails only makes a set-password
        // link when the email has {reset_url}, so Luster's own sentence goes in, as its
        // own paragraph before the last one (Star's S3).
        $source = "Hello {name},\n\nYour membership to {listing_title} has been approved! Welcome to the fanlisting.\n\n"
            . "You can update your information at any time here:\n  {update_link}\n\n"
            . "{listing_title} is part of {collective_name}, maintained by {owner_name}.\n\nThank you for joining!\n{owner_name}\n";
        $r = $this->translate('templates/email/approved.txt', 'email', $source);

        self::assertTrue($r->importable);
        self::assertSame(
            "Hello {fan_name},\n\nYour membership to {listing_subject_or_title} has been approved! Welcome to the fanlisting.\n\n"
            . "You can update your information at any time here:\n  {update_url}\n\n"
            . "{listing_subject_or_title} is part of {site_name}, maintained by {owner_name}.\n\n"
            . self::SET_PASSWORD . "\n\nThank you for joining!\n{owner_name}\n",
            $r->translatedContent,
        );
        self::assertSame([self::SET_PASSWORD], $r->added);
    }

    public function testALusterTokenTypedIntoAFanaticallyEmailIsStillUnmapped(): void
    {
        // A token passes only through the map, never on its name, even one Luster fills.
        $r = $this->translate('templates/email/approved.txt', 'email', 'Hi {name}, write to {fan_email}');
        self::assertFalse($r->importable);
        self::assertSame(['{fan_email}'], $r->unmappedTokens);
    }

    public function testAdminNewMemberEmailUsesItsOwnMap(): void
    {
        // The map used to be filed under a type nothing resolves to, so none of these mapped.
        $r = $this->translate('templates/email/admin-new-member.txt', 'email',
            "New member for {listing_title}\nName: {name}\nEmail: {email}\nURL: {url}\nCountry: {country}\nReview: {admin_url}");
        self::assertTrue($r->importable);
        self::assertSame(
            "New member for {listing_title}\nName: {fan_name}\nEmail: {fan_email}\nURL: {fan_url}\nCountry: {fan_country}\nReview: {admin_url}",
            $r->translatedContent,
        );
    }

    public function testATokenAnEmailsSendNeverFilledStopsIt(): void
    {
        // Fanatically's new-member notice was never given these, so they went out as typed.
        $r = $this->translate('templates/email/admin-new-member.txt', 'email', "{name}\n{collective_name}\n{owner_name}");
        self::assertSame(['{collective_name}', '{owner_name}'], $r->unmappedTokens);
        self::assertFalse($r->importable);

        // The code approval was given {donor_name}, never {name}.
        $code = $this->translate('templates/email/donor-code-approved.txt', 'email', 'Hello {name}, and thank you!');
        self::assertSame(['{name}'], $code->unmappedTokens);
        self::assertFalse($code->importable);
    }

    public function testLostPasswordEmailIsManualOnlyEvenWhenEveryTokenIsKnown(): void
    {
        // Fanatically's shipped lost-password wording. Luster's reset email has no
        // password to give, so importing this would send "Your password is:" and nothing.
        $source = "Hi {name},\n\nYour password is: {password}\n\nUpdate at {update_link}\n{owner_name}";
        $r = $this->translate('templates/email/lostpassword.txt', 'email', $source);

        self::assertFalse($r->importable);
        self::assertNotNull($r->manualOnlyReason);
        self::assertSame('email:reset', $r->targetTemplateKey);
        self::assertSame($source, $r->translatedContent, 'Manual-only templates are shown untranslated');
        self::assertStringNotContainsString('{fan_password}', $r->translatedContent);
    }

    public function testOtherEmailsHaveNoManualOnlyReason(): void
    {
        $r = $this->translate('templates/email/join.txt', 'email', 'Dear {name},');
        self::assertNull($r->manualOnlyReason);
    }

    public function testEmailAdminNewMemberTargetKey(): void
    {
        $r = $this->translate('templates/email/admin-new-member.txt', 'email', '{name}');
        self::assertSame('email:notify_join', $r->targetTemplateKey);
    }

    /** @dataProvider emailDestinations */
    public function testEachEmailGoesToTheLusterEmailSentAtTheSameMoment(string $file, string $key): void
    {
        $r = $this->translate('templates/email/' . $file, 'email', 'Hello');
        self::assertSame($key, $r->targetTemplateKey);
        self::assertTrue($r->importable, $file);
    }

    /** @return array<string, array{string, string}> */
    public static function emailDestinations(): array
    {
        return [
            'join'                  => ['join.txt', 'email:join'],
            'approval'              => ['approved.txt', 'email:approve'],
            'removal'               => ['removal.txt', 'email:remove'],
            // Luster's one update email goes out when you approve a held update, and
            // both of Fanatically's are offered for it (Star's S9).
            'update saved'          => ['update.txt', 'email:update'],
            'update approved'       => ['update-approved.txt', 'email:update'],
            'new member notice'     => ['admin-new-member.txt', 'email:notify_join'],
            'member update notice'  => ['admin-member-update.txt', 'email:notify_update'],
            'affiliate application' => ['admin-new-affiliate.txt', 'email:affiliate_applied'],
            'affiliate approved'    => ['affiliate-approved.txt', 'email:affiliate_approved'],
            'code donation notice'  => ['admin-new-code-donation.txt', 'email:notify_code'],
            'code approved'         => ['donor-code-approved.txt', 'email:code_approved'],
            'KIM sign-up notice'    => ['kim-suggestion.txt', 'email:kim_applied'],
            'KIM approved'          => ['kim-approved.txt', 'email:kim_approved'],
        ];
    }

    /** @dataProvider emailsWithNowhereToGo */
    public function testAnEmailWithNoLusterEmailSaysWhy(string $file, string $why): void
    {
        $r = $this->translate('templates/email/' . $file, 'email', 'Hello {name}');
        self::assertNull($r->targetTemplateKey);
        self::assertFalse($r->importable);
        self::assertFalse($r->unsupportedStructure);
        self::assertStringContainsString($why, (string) $r->manualOnlyReason);
    }

    /** @return array<string, array{string, string}> */
    public static function emailsWithNowhereToGo(): array
    {
        return [
            'update held'          => ['update-pending.txt', 'Luster doesn\'t email the fan then'],
            'admin password reset' => ['reset-password.txt', 'reset your own admin password'],
            'overdue reminder'     => ['admin-overdue-listings.txt', 'overdue for an update'],
        ];
    }

    /**
     * Fanatically filled {listing_title} with the subject (or the title without one) in
     * its approvals and the KIM emails, and with the title everywhere else.
     *
     * @dataProvider listingTitleMeanings
     */
    public function testListingTitleMeansWhatThatEmailWasGiven(string $file, string $expected): void
    {
        $r = $this->translate('templates/email/' . $file, 'email', 'Re: {listing_title}');
        self::assertStringStartsWith('Re: ' . $expected, $r->translatedContent, $file);
    }

    /** @return array<string, array{string, string}> */
    public static function listingTitleMeanings(): array
    {
        $title   = '{listing_title}';
        $subject = '{listing_subject_or_title}';
        return [
            'join'                  => ['join.txt', $title],
            'approval'              => ['approved.txt', $subject],
            'removal'               => ['removal.txt', $title],
            'update saved'          => ['update.txt', $title],
            'update approved'       => ['update-approved.txt', $subject],
            'new member notice'     => ['admin-new-member.txt', $title],
            'member update notice'  => ['admin-member-update.txt', $title],
            'affiliate application' => ['admin-new-affiliate.txt', $title],
            'code donation notice'  => ['admin-new-code-donation.txt', $title],
            'code approved'         => ['donor-code-approved.txt', $subject],
            'KIM sign-up notice'    => ['kim-suggestion.txt', $subject],
            'KIM approved'          => ['kim-approved.txt', $subject],
        ];
    }

    public function testTheUpdateLinkIsTheUpdatePagesAddress(): void
    {
        // Fanatically's {update_link} was the fanlisting's address; Luster's {update_url}
        // is the Update page's, and the fanlisting's when there's none.
        foreach (['join.txt', 'approved.txt', 'update-approved.txt'] as $file) {
            $r = $this->translate('templates/email/' . $file, 'email', 'Update: {update_link}');
            self::assertStringStartsWith('Update: {update_url}', $r->translatedContent, $file);
        }
        $join = $this->translate('templates/email/join.txt', 'email', 'Joined {listing_url}');
        self::assertTrue($join->importable);
        self::assertSame('Joined {listing_url}', $join->translatedContent);
    }

    public function testAHeldJoinsStatusMessageBecomesFanaticallysWordsForIt(): void
    {
        // Every Luster join waits for approval, so it's always Fanatically's held-join text.
        $r = $this->translate('templates/email/admin-new-member.txt', 'email', "New: {name}\n\n{status_message}\n");
        self::assertTrue($r->importable);
        self::assertSame("New: {fan_name}\n\nPending approval \u{2014} awaiting review in the admin.\n", $r->translatedContent);
        self::assertCount(1, $r->notes);
        self::assertStringContainsString('{status_message}', $r->notes[0]);

        self::assertSame([], $this->translate('templates/email/admin-new-member.txt', 'email', 'New: {name}')->notes, 'Only said when it\'s used');
    }

    public function testAnOwnersNoticeLeavesOutWhatLusterCantFillAndKeepsItsWords(): void
    {
        $code = $this->translate('templates/email/admin-new-code-donation.txt', 'email',
            "New code for {listing_title}\nDonor: {donor_name}\nSize: {size_label}\nReview: {admin_url}\n");
        self::assertTrue($code->importable);
        self::assertSame("New code for {listing_title}\nDonor: {fan_name}\nSize: \nReview: {admin_url}\n", $code->translatedContent);
        self::assertSame(['the code\'s size'], $code->leftOut);

        $kim = $this->translate('templates/email/kim-suggestion.txt', 'email', "Name: {sender_name}\nNotes: {notes}\n");
        self::assertTrue($kim->importable);
        self::assertSame("Name: {kim_name}\nNotes: \n", $kim->translatedContent);
        self::assertCount(1, $kim->leftOut);
        self::assertStringStartsWith('the sign-up\'s notes', $kim->leftOut[0]);

        self::assertSame([], $this->translate('templates/email/kim-suggestion.txt', 'email', 'Name: {sender_name}')->leftOut);
    }

    public function testAnEmailToAFanNeverLosesATokenQuietly(): void
    {
        // Left-outs are only for the owner's notices; anywhere else an unknown token stops the email.
        $r = $this->translate('templates/email/donor-code-approved.txt', 'email', 'Thanks, {donor_name}! Your {size_label} code is up.');
        self::assertFalse($r->importable);
        self::assertSame(['{size_label}'], $r->unmappedTokens);
    }

    public function testTheKimNoticesOlderTokenNamesStillMap(): void
    {
        $r = $this->translate('templates/email/kim-suggestion.txt', 'email', '{sender_name} for {subject}: {url} / {sender_url}');
        self::assertTrue($r->importable);
        self::assertSame('{kim_name} for {listing_subject_or_title}: {kim_url} / {kim_url}', $r->translatedContent);
    }

    /** @dataProvider emailNotes */
    public function testThePreviewSaysWhatsDifferentAboutAnEmail(string $file, string $source, string $note): void
    {
        $r = $this->translate('templates/email/' . $file, 'email', $source);
        self::assertTrue($r->importable, $file);
        self::assertCount(1, $r->notes, $file);
        self::assertStringContainsString($note, $r->notes[0], $file);
    }

    /** @return array<string, array{string, string, string}> */
    public static function emailNotes(): array
    {
        return [
            'update saved'    => ['update.txt', 'Updated, {name}', 'saved straight away'],
            'update approved' => ['update-approved.txt', 'Approved, {name}', 'when you approved'],
            'code approved'   => ['donor-code-approved.txt', 'Thanks, {donor_name}', 'never sent this for codes donated to the collective'],
            'donor URL'       => ['admin-new-code-donation.txt', 'From {donor_url}', 'Luster fills it with the donor\'s website'],
        ];
    }

    // -----------------------------------------------------------------------
    // The set-password sentence in an approval email (Star's S3)
    // -----------------------------------------------------------------------

    /** @dataProvider setPasswordPlacements */
    public function testTheSetPasswordSentenceGoesBeforeTheLastParagraph(string $file, string $source, string $expected): void
    {
        $r = $this->translate('templates/email/' . $file, 'email', $source);
        self::assertTrue($r->importable);
        self::assertSame(str_replace('SENTENCE', self::SET_PASSWORD, $expected), $r->translatedContent);
        self::assertSame([self::SET_PASSWORD], $r->added);
    }

    /** @return array<string, array{string, string, string}> */
    public static function setPasswordPlacements(): array
    {
        return [
            'one paragraph'               => ['approved.txt', 'Hi {name}, you\'re in!', "Hi {fan_name}, you're in!\n\nSENTENCE"],
            'one paragraph, line at end'  => ['approved.txt', "Hi {name}\n", "Hi {fan_name}\n\nSENTENCE\n"],
            'Windows line endings'        => ['approved.txt', "Hi {name},\r\n\r\nYou're in.\r\n\r\nBye!\r\n{owner_name}\r\n", "Hi {fan_name},\r\n\r\nYou're in.\r\n\r\nSENTENCE\r\n\r\nBye!\r\n{owner_name}\r\n"],
            'several blank lines'         => ['approved.txt', "Hi\n\n  \n\nBye", "Hi\n\n  \n\nSENTENCE\n\nBye"],
            'an indented last paragraph'  => ['approved.txt', "Hi\n\n  {update_link}", "Hi\n\nSENTENCE\n\n  {update_url}"],
            'an empty email'              => ['approved.txt', '', 'SENTENCE'],
            'KIM approval'                => ['kim-approved.txt', "Hello {name},\n\nThank you!\n{owner_name}\n", "Hello {kim_name},\n\nSENTENCE\n\nThank you!\n{owner_name}\n"],
        ];
    }

    /** @dataProvider approvalFiles */
    public function testAnApprovalWithItsOwnSetPasswordLinkIsLeftAlone(string $file): void
    {
        $r = $this->translate('templates/email/' . $file, 'email', "Hi {name}\n\nSet it here: {reset_url}\n\nBye");
        self::assertTrue($r->importable);
        self::assertSame(1, substr_count($r->translatedContent, '{reset_url}'));
        self::assertStringNotContainsString('It works for 3 days', $r->translatedContent);
        self::assertSame([], $r->added);
    }

    /** @return array<string, array{string}> */
    public static function approvalFiles(): array
    {
        return ['member' => ['approved.txt'], 'KIM' => ['kim-approved.txt']];
    }

    public function testNoOtherEmailGetsTheSetPasswordSentence(): void
    {
        foreach (['join.txt', 'update-approved.txt', 'removal.txt', 'affiliate-approved.txt'] as $file) {
            $r = $this->translate('templates/email/' . $file, 'email', "Hello\n\nBye");
            self::assertSame("Hello\n\nBye", $r->translatedContent, $file);
            self::assertSame([], $r->added, $file);
        }
    }

    public function testAnApprovalIsMeasuredWithTheSentenceInIt(): void
    {
        // "Hi", a blank line, then a long paragraph: the sentence and a blank line go before it.
        $fits = 'Hi' . "\n\n" . str_repeat('a', FanaticallyTemplateTranslator::MAX_TEMPLATE_BYTES - 4 - strlen(self::SET_PASSWORD) - 2);
        $r    = $this->translate('templates/email/approved.txt', 'email', $fits);
        self::assertTrue($r->importable);
        self::assertSame(FanaticallyTemplateTranslator::MAX_TEMPLATE_BYTES, strlen($r->translatedContent));

        $over = $this->translate('templates/email/approved.txt', 'email', $fits . 'a');
        self::assertFalse($over->importable);
        self::assertStringContainsString(number_format(FanaticallyTemplateTranslator::MAX_TEMPLATE_BYTES + 1) . ' bytes', (string) $over->manualOnlyReason);
        self::assertSame($fits . 'a', $over->translatedContent, 'Refused before it was built');
    }

    // -----------------------------------------------------------------------
    // PHP detection
    // -----------------------------------------------------------------------

    public function testDetectsPhpOpenTag(): void
    {
        $r = $this->translate('templates/display/stats.php', 'display', '<?php echo "hi"; ?>');
        self::assertTrue($r->containsPhp);
        self::assertFalse($r->importable);
    }

    public function testDetectsShortEchoTag(): void
    {
        $r = $this->translate('templates/display/stats.php', 'display', '<?= $foo ?>');
        self::assertTrue($r->containsPhp);
        self::assertFalse($r->importable);
    }

    public function testDoesNotFlagXmlDeclaration(): void
    {
        $r = $this->translate('templates/display/stats.php', 'display', '<?xml version="1.0"?><root/>');
        self::assertFalse($r->containsPhp);
    }

    // -----------------------------------------------------------------------
    // Unsupported structure detection
    // -----------------------------------------------------------------------

    // -----------------------------------------------------------------------
    // Affiliates page: two files joined into one template (5B-3b, B3)
    // -----------------------------------------------------------------------

    private const AFF_PAGE = '<div class="mine">{if_affiliates}{affiliates}{/if_affiliates}'
        . '{if_no_affiliates}{no_affiliates}{/if_no_affiliates}{apply_button}{apply_form}</div>';
    private const AFF_ITEM = '<span>{if_image}<a href="{affiliate_url}">{affiliate_image}</a>{/if_image}'
        . '{if_text}<a href="{affiliate_url}">{affiliate_name}</a>{/if_text}</span>';

    public function testTheAffiliatesPageAndItsItemBecomeOneTemplate(): void
    {
        $r = $this->t->composeAffiliates(self::AFF_PAGE, self::AFF_ITEM);

        self::assertTrue($r->importable, implode(', ', $r->unmappedTokens) . ' ' . $r->manualOnlyReason);
        self::assertSame('affiliates_section_template', $r->targetTemplateKey);
        self::assertSame(
            '<div class="mine">{if_affiliates}{each_affiliate}<span>{if_aff_image}<a href="{aff_url}">{aff_image}</a>{/if_aff_image}'
            . '{if_no_aff_image}<a href="{aff_url}">{aff_name}</a>{/if_no_aff_image}</span>{/each_affiliate}{/if_affiliates}'
            . '{if_no_affiliates}<p class="fl-empty">No affiliates yet.</p>{/if_no_affiliates}{affiliate_apply_toggle}{affiliate_apply_form}</div>',
            $r->translatedContent,
        );
    }

    public function testEitherHalfOnItsOwnGoesWithLustersDefaultForTheOther(): void
    {
        $standard = \Luster\Repositories\ListingSettingsRepo::defaultAffiliatesSectionTemplate();

        $pageOnly = $this->translate('templates/display/affiliates.php', 'display', '<div>{affiliates}</div>');
        self::assertTrue($pageOnly->importable);
        self::assertStringStartsWith('<div>{each_affiliate}' . FanaticallyTemplateTranslator::defaultAffiliatesItem() . '{/each_affiliate}', $pageOnly->translatedContent);

        // Luster's own page, with the item in its loop.
        $itemOnly = $this->translate('templates/display/affiliate-item.php', 'display', self::AFF_ITEM);
        self::assertTrue($itemOnly->importable);
        self::assertSame(
            str_replace(FanaticallyTemplateTranslator::defaultAffiliatesItem(), strtr(self::AFF_ITEM, FanaticallyTemplateTranslator::affiliateItemMap()), $standard),
            $itemOnly->translatedContent,
        );
        self::assertSame('affiliates_section_template', FanaticallyTemplateTranslator::targetFor('templates/display/affiliate-item.php'));
    }

    /**
     * Fanatically's {affiliates} said "No affiliates at this time." when there were
     * none, and its {affiliates_list} was nothing. A condition the page already has
     * around them isn't added again (the same one inside itself is refused).
     *
     * @dataProvider affiliatesEmptyStates
     */
    public function testTheEmptyStateFollowsWhatFanaticallyShowed(string $page, string $expected): void
    {
        $r = $this->t->composeAffiliates($page, '<i>{affiliate_name}</i>');

        self::assertTrue($r->importable, (string) $r->manualOnlyReason);
        self::assertSame($expected, $r->translatedContent);
    }

    /** @return array<string, array{string, string}> */
    public static function affiliatesEmptyStates(): array
    {
        $loop     = '{each_affiliate}<i>{aff_name}</i>{/each_affiliate}';
        $sentence = '<p class="fl-empty">No affiliates yet.</p>';
        $list     = '<ul class="fl-affiliates-list">{each_affiliate}<li><a href="{aff_url}" target="_blank" rel="noopener">{aff_name}</a></li>{/each_affiliate}</ul>';

        return [
            'the list on its own'          => ['<div>{affiliates}</div>', '<div>' . $loop . '{if_no_affiliates}' . $sentence . '{/if_no_affiliates}</div>'],
            'the list inside if_affiliates' => ['{if_affiliates}{affiliates}{/if_affiliates}', '{if_affiliates}' . $loop . '{/if_affiliates}'],
            'the list inside if_no_affiliates' => ['{if_no_affiliates}{affiliates}{/if_no_affiliates}', '{if_no_affiliates}' . $loop . $sentence . '{/if_no_affiliates}'],
            'the text list on its own'     => ['<div>{affiliates_list}</div>', '<div>{if_affiliates}' . $list . '{/if_affiliates}</div>'],
            'the text list inside if_affiliates' => ['{if_affiliates}{affiliates_list}{/if_affiliates}', '{if_affiliates}' . $list . '{/if_affiliates}'],
            'the message'                  => ['{affiliates}{if_no_affiliates}<b>{no_affiliates}</b>{/if_no_affiliates}', $loop . '{if_no_affiliates}' . $sentence . '{/if_no_affiliates}{if_no_affiliates}<b>' . $sentence . '</b>{/if_no_affiliates}'],
        ];
    }

    /**
     * A page showing {affiliates_list} never drew the item, so the item isn't
     * checked at all: even a broken one doesn't stop the page. It's only named.
     */
    public function testAnItemThePageDoesntUseNeverStopsIt(): void
    {
        $r = $this->t->composeAffiliates('<div>{affiliates_list}</div>', '<?php echo 1; ?>{nonsense}', 'the site-wide affiliates.php', 'its affiliate-item.php');

        self::assertTrue($r->importable, (string) $r->manualOnlyReason);
        self::assertFalse($r->containsPhp);
        self::assertSame([], $r->unmappedTokens);
        self::assertStringContainsString('Its affiliate-item.php isn\'t used', $r->notes[0] ?? '');
        self::assertFalse(FanaticallyTemplateTranslator::affiliatesUsesItem('<!-- {affiliates} -->{affiliates_list}'), 'A {affiliates} in a comment doesn\'t count');
        self::assertTrue(FanaticallyTemplateTranslator::affiliatesUsesItem(null), 'Luster\'s own page uses the item');
    }

    /** @dataProvider affiliatesItemsThatCantComeOver */
    public function testAnItemThatCantComeOverStopsThePageAndIsNamed(string $item, string $reason): void
    {
        $r = $this->t->composeAffiliates(self::AFF_PAGE, $item, 'its affiliates.php', 'the site-wide affiliate-item.php');

        self::assertFalse($r->importable);
        self::assertStringContainsString($reason, (string) $r->manualOnlyReason);
    }

    /** @return array<string, array{string, string}> */
    public static function affiliatesItemsThatCantComeOver(): array
    {
        return [
            'an unknown token'       => ['<b>{affiliate_name}</b>{affiliate_email}', 'The site-wide affiliate-item.php uses {affiliate_email}, which Luster has no match for.'],
            'PHP'                    => ['<?php echo 1; ?>', 'The site-wide affiliate-item.php has PHP in it'],
            'the picture in a tag'   => ['<a title="{affiliate_image}">x</a>', 'The site-wide affiliate-item.php has {affiliate_image} inside an HTML tag'],
            'conditions out of order' => ['{if_image}{affiliate_image}', 'In the site-wide affiliate-item.php: Its {if_image} block doesn\'t open and close in order'],
            'a loop of its own'      => ['{each_affiliate}x{/each_affiliate}', 'which Luster has no match for'],
        ];
    }

    /**
     * A reason names only the first few of the owner's tokens, each cut short, and
     * how many more: it's kept for every row whose page is made from the same file.
     */
    public function testAReasonNamesOnlyAFewTokensEachCutShort(): void
    {
        $item = '';
        for ($t = 0; $t < 3_000; $t++) {
            $item .= sprintf('{z%04d}', $t);
        }
        $reason = (string) $this->t->composeAffiliates(self::AFF_PAGE, $item, 'its affiliates.php', 'the site-wide affiliate-item.php')->manualOnlyReason;
        self::assertSame('The site-wide affiliate-item.php uses {z0000}, {z0001}, {z0002}, {z0003}, {z0004} and 2,995 more, which Luster has no match for. Copy this one by hand.', $reason);

        $long   = '{' . str_repeat('y', 100_000) . '}';
        $reason = (string) $this->t->composeAffiliates(self::AFF_PAGE, $long)->manualOnlyReason;
        self::assertStringContainsString('uses {' . str_repeat('y', 60) . '..., which Luster has no match for.', $reason);
        self::assertLessThan(300, strlen($reason));

        $unclosed = '{affiliates}{if_' . str_repeat('x', 60_000) . '}';
        $reason   = (string) $this->t->composeAffiliates($unclosed, null)->manualOnlyReason;
        self::assertStringContainsString('Its {if_' . str_repeat('x', 57) . '... block doesn\'t open and close in order', $reason);
        self::assertLessThan(400, strlen($reason));
    }

    /** @dataProvider affiliatesPagesWithNowhereForABlock */
    public function testAnAffiliatesPageWithNowhereSoundForABlockIsAManualCopy(string $page, string $reason): void
    {
        $r = $this->t->composeAffiliates($page, null);

        self::assertFalse($r->importable);
        self::assertStringContainsString($reason, (string) $r->manualOnlyReason);
    }

    /** @return array<string, array{string, string}> */
    public static function affiliatesPagesWithNowhereForABlock(): array
    {
        return [
            'both lists'           => ['{affiliates}<hr>{affiliates_list}', 'Your page shows both {affiliates} and {affiliates_list}, and Luster can only draw one list'],
            'the list twice'       => ['{affiliates}{affiliates}', 'Your page has {affiliates} more than once'],
            'the text list twice'  => ['{affiliates_list}{affiliates_list}', 'Your page has {affiliates_list} more than once'],
            'the apply form twice' => ['{affiliates}{apply_form}{apply_form}', 'Your page has {apply_form} more than once'],
            'the list in a tag'    => ['<div title="{affiliates}">x</div>', 'Your page has {affiliates} inside an HTML tag'],
            'no list at all'       => ['<h2>Affiliates</h2>{apply_button}', 'Luster lists your affiliates with its own list block'],
        ];
    }

    public function testAPageWithPhpSaysSo(): void
    {
        self::assertTrue($this->t->composeAffiliates('<?php echo 1; ?>{affiliates}', null)->containsPhp);
    }

    /** Every item token becomes one Luster's {each_affiliate} loop fills for each affiliate. */
    public function testEveryItemTokenIsOneTheLoopFills(): void
    {
        foreach (FanaticallyTemplateTranslator::affiliateItemMap() as $source => $luster) {
            self::assertTrue(TemplateContracts::acceptsRow('affiliates_section_template', $luster), $source . ' -> ' . $luster);
        }
    }

    /**
     * A big item is refused before anything is built, and so is a page that would be
     * too big with the item in it; many copies of {affiliates} are refused as copies.
     */
    public function testAffiliatesTooBigAreRefusedBeforeTheyreBuilt(): void
    {
        $bigItem = str_repeat('{affiliate_name}', 7_000); // 112 KB, 70 KB translated
        $r       = $this->t->composeAffiliates(self::AFF_PAGE, $bigItem);
        self::assertFalse($r->importable);
        self::assertStringContainsString('Translated, this page would be 70,000 bytes', (string) $r->manualOnlyReason);

        $item = str_repeat('{affiliate_name}', 3_500); // 35 KB translated, fine alone
        $page = str_repeat('a', 40_000) . '{affiliates}';
        $r    = $this->t->composeAffiliates($page, $item);
        self::assertFalse($r->importable);
        self::assertStringContainsString('more than the 65,535 Luster can keep', (string) $r->manualOnlyReason);
        self::assertSame($page, $r->translatedContent, 'Nothing was built');

        $many = str_repeat('{affiliates}', 40_000);
        $r    = $this->t->composeAffiliates($many, self::AFF_ITEM);
        self::assertStringContainsString('Your page has {affiliates} more than once', (string) $r->manualOnlyReason);
        self::assertSame($many, $r->translatedContent);
    }

    /**
     * Fanatically 1.2.3's own affiliates.php and affiliate-item.php, with a line of
     * the owner's added to each, come over as one template. Needs fanatically.zip.
     */
    public function testFanaticallysOwnAffiliatesPageComesOver(): void
    {
        $zipPath = dirname(__DIR__, 2) . '/fanatically.zip';
        if (!is_file($zipPath) || !class_exists(\ZipArchive::class)) {
            self::markTestSkipped('Needs the Fanatically download as fanatically.zip in the checkout.');
        }
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($zipPath));
        $page = $zip->getFromName('admin/default-templates/display/affiliates.php');
        $item = $zip->getFromName('admin/default-templates/display/affiliate-item.php');
        $zip->close();
        self::assertIsString($page);
        self::assertIsString($item);

        $r = $this->t->composeAffiliates($page . "\n<p class=\"mine\">Want to link to us?</p>", $item . "\n<small>{affiliate_name}</small>");

        self::assertTrue($r->importable, implode(', ', $r->unmappedTokens) . ' ' . $r->manualOnlyReason);
        self::assertTrue($r->commentsRemoved);
        self::assertSame(1, substr_count($r->translatedContent, '{each_affiliate}'));
        self::assertStringContainsString('{if_aff_image}<a href="{aff_url}" target="_blank" rel="noopener">{aff_image}</a>{/if_aff_image}', $r->translatedContent);
        self::assertStringContainsString('<small>{aff_name}</small>', $r->translatedContent);
        self::assertStringContainsString('{affiliate_apply_toggle}', $r->translatedContent);
        self::assertStringContainsString('{affiliate_apply_form}', $r->translatedContent);
        self::assertStringNotContainsString('fan-affiliates-list', $r->translatedContent);
    }

    // -----------------------------------------------------------------------
    // Codes page: Luster's codes list goes where {codes_list} was (5B-3a, B2)
    // -----------------------------------------------------------------------

    public function testACodesPageGetsLustersListAndMessageWhereFanaticallysWere(): void
    {
        $source = '<div class="mine"><h2>{title}</h2><p>Link to <a href="{listing_url}">{subject}</a>.</p>'
            . '{size_nav}{codes_list}{no_codes}{pagination}{donation_button}{donation_form}</div>';

        $r = $this->translate('templates/display/codes.php', 'display', $source);

        self::assertTrue($r->importable, implode(', ', $r->unmappedTokens) . ' ' . $r->manualOnlyReason);
        self::assertFalse($r->unsupportedStructure);
        self::assertSame(
            '<div class="mine"><h2>{site_name}</h2><p>Link to <a href="{listing_url}">{listing_subject_or_title}</a>.</p>'
            . FanaticallyTemplateTranslator::codesListBlock() . FanaticallyTemplateTranslator::noCodesBlock()
            . '{codes_submit_toggle}{codes_submit_form}</div>',
            $r->translatedContent,
        );
        self::assertSame(['the menu of code sizes', 'the page links (Luster puts its own after the codes)'], $r->leftOut);
    }

    /** Luster's codes list and message are the parts of its built-in codes template. */
    public function testLustersCodesBlocksAreTheBuiltInTemplatesOwn(): void
    {
        $standard = \Luster\Repositories\ListingSettingsRepo::defaultCodesTemplate();
        $list     = FanaticallyTemplateTranslator::codesListBlock();
        $none     = FanaticallyTemplateTranslator::noCodesBlock();

        self::assertStringContainsString($list, $standard);
        self::assertStringContainsString($none, $standard);
        self::assertStringStartsWith('{if_codes}', $list);
        self::assertStringEndsWith('{/if_codes}', $list);
        self::assertStringContainsString('{each_size_group}', $list);
        self::assertSame(1, substr_count($list, '{each_code}'));
        self::assertMatchesRegularExpression('/^\{if_no_codes\}.+\{\/if_no_codes\}$/s', $none);
        self::assertNull(TemplateContracts::missing('codes_template', $list));
    }

    /**
     * Every page-level token in Luster's codes blocks is one the codes page fills
     * (the loop's own tokens are drawn by the loop, which the real-database check
     * covers by drawing a translated page).
     */
    public function testEveryPageTokenInLustersCodesBlocksIsOneThePageFills(): void
    {
        $outside = preg_replace('/\{each_size_group\}.*\{\/each_size_group\}/s', '', FanaticallyTemplateTranslator::codesListBlock() . FanaticallyTemplateTranslator::noCodesBlock());
        preg_match_all('/\{\/?\w+\}/', (string) $outside, $tokens);

        self::assertNotSame([], $tokens[0]);
        foreach ($tokens[0] as $token) {
            self::assertTrue(TemplateContracts::accepts('codes_template', $token), $token);
        }
    }

    public function testACodesPageWithoutTheListIsAManualCopy(): void
    {
        $r = $this->translate('templates/display/codes.php', 'display', '<h2>{title}</h2>{no_codes}');
        self::assertFalse($r->importable);
        self::assertStringContainsString("Luster lists your codes with its own list block", (string) $r->manualOnlyReason);
    }

    /** @dataProvider codesPagesWithNowhereForABlock */
    public function testACodesPageWithNowhereSoundForABlockIsAManualCopy(string $source, string $reason): void
    {
        $r = $this->translate('templates/display/codes.php', 'display', $source);

        self::assertFalse($r->importable);
        self::assertStringContainsString($reason, (string) $r->manualOnlyReason);
    }

    /** @return array<string, array{string, string}> */
    public static function codesPagesWithNowhereForABlock(): array
    {
        return [
            'the list twice'          => ['{codes_list}<hr>{codes_list}', 'Your page has {codes_list} more than once, and Luster can only put its codes list in one place.'],
            'the message twice'       => ['{codes_list}{no_codes}{no_codes}', '{no_codes} more than once'],
            'the donation form twice' => ['{codes_list}{donation_form}{donation_form}', '{donation_form} more than once'],
            'the button twice'        => ['{codes_list}{donation_button}<p>{donation_button}</p>', '{donation_button} more than once'],
            'the list in an attribute' => ['<div title="{codes_list}">x</div>', 'Your page has {codes_list} inside an HTML tag (or a script or style), where Luster can\'t put its codes list.'],
            'the button in a script'  => ['{codes_list}<script>var b = "{donation_button}";</script>', '{donation_button} inside an HTML tag'],
        ];
    }

    /**
     * A block that's there more than once is refused before anything is built.
     * 40,000 {codes_list} make a 480 KB file, inside the reader's limits; building
     * the translation first would make about 28 MB, and scanning it far more.
     *
     * @dataProvider manyCopiesOfABlock
     */
    public function testManyCopiesOfABlockAreRefusedBeforeAnythingIsBuilt(string $path, string $token, int $copies): void
    {
        $source = str_repeat($token, $copies);
        $before = memory_get_usage();

        $r = $this->translate($path, 'display', $source);

        self::assertFalse($r->importable);
        self::assertStringContainsString('Your page has ' . $token . ' more than once', (string) $r->manualOnlyReason);
        self::assertSame($source, $r->translatedContent, 'Nothing was built');
        self::assertLessThan(16 * 1024 * 1024, memory_get_usage() - $before);
    }

    /** @return array<string, array{string, string, int}> */
    public static function manyCopiesOfABlock(): array
    {
        return [
            'the codes list' => ['templates/display/codes.php', '{codes_list}', 40_000],
            'the form'       => ['templates/display/join.php', '{form}', 80_000],
            'the affiliates' => ['templates/display/affiliates.php', '{affiliates}', 40_000],
        ];
    }

    public function testAPageTooBigOnceTranslatedIsRefusedBeforeItsBuiltAndSaysWhy(): void
    {
        // 50,000 {subject} (450 KB) would become 50,000 {listing_subject_or_title} (1.3 MB).
        $source = str_repeat('{subject}', 50_000);
        $r      = $this->translate('templates/display/stats.php', 'display', $source);

        self::assertFalse($r->importable);
        self::assertSame($source, $r->translatedContent);
        self::assertStringContainsString('Translated, this page would be 1,300,000 bytes, more than the 65,535 Luster can keep', (string) $r->manualOnlyReason);
    }

    /** The size is worked out exactly: right at the limit imports, one byte over doesn't. */
    public function testTheWorkedOutSizeIsExactAtTheLimit(): void
    {
        // {title} (7 bytes) becomes {listing_title} (15 bytes).
        $fits = str_repeat('a', FanaticallyTemplateTranslator::MAX_TEMPLATE_BYTES - 15) . '{title}';
        $r    = $this->translate('templates/display/stats.php', 'display', $fits);
        self::assertTrue($r->importable, (string) $r->manualOnlyReason);
        self::assertSame(FanaticallyTemplateTranslator::MAX_TEMPLATE_BYTES, strlen($r->translatedContent));

        $over = $this->translate('templates/display/stats.php', 'display', 'a' . $fits);
        self::assertFalse($over->importable);
        self::assertStringContainsString('would be 65,536 bytes', (string) $over->manualOnlyReason);
    }

    /**
     * The size is worked out by counting each token, which is only exact because a
     * token is a {word} with no braces inside, so two copies can't overlap.
     */
    public function testEveryTokenTheSizeIsWorkedOutFromIsABraceWord(): void
    {
        $keys = ['{form}', '{codes_list}', '{no_codes}'];
        foreach (FanaticallyTemplateTranslator::tokenMaps() as $map) {
            array_push($keys, ...array_keys($map['map']));
        }
        foreach ($keys as $key) {
            self::assertMatchesRegularExpression('/^\{\/?\w[\w-]*\}$/', $key);
        }
    }

    public function testTheSizeMenuInsideATagRefusesTheFile(): void
    {
        $r = $this->translate('templates/display/codes.php', 'display', '{codes_list}<nav title="{size_nav}"></nav>');
        self::assertFalse($r->importable);
        self::assertStringContainsString('Luster can\'t show {size_nav}', (string) $r->manualOnlyReason);
    }

    public function testAnOwnFormIsFineOnACodesPage(): void
    {
        // Only a form page is drawn inside Luster's own form.
        $r = $this->translate('templates/display/codes.php', 'display', '<form action="search.php"><input name="q"></form>{codes_list}');
        self::assertTrue($r->importable, (string) $r->manualOnlyReason);
    }

    // -----------------------------------------------------------------------
    // Unknown path / no target key
    // -----------------------------------------------------------------------

    public function testUnknownPathIsNotImportable(): void
    {
        $r = $this->translate('some/unknown/path.php', 'display', '<p>Hello</p>');
        self::assertFalse($r->importable);
        self::assertNull($r->targetTemplateKey);
    }

    public function testMembersRowHasNullTargetKey(): void
    {
        $r = $this->translate('templates/display/members.php', 'display', '<tr></tr>');
        self::assertNull($r->targetTemplateKey);
        self::assertFalse($r->importable);
    }

    public function testHeadTemplateHasNullTargetKey(): void
    {
        $r = $this->translate('templates/display/head.php', 'display', '<link rel="stylesheet">');
        self::assertNull($r->targetTemplateKey);
        self::assertFalse($r->importable);
    }

    // -----------------------------------------------------------------------
    // Per-listing category
    // -----------------------------------------------------------------------

    public function testPerListingStatsIsImportable(): void
    {
        $r = $this->translate('listing-slug/templates/stats.php', 'per-listing', '{member_count}');
        self::assertSame('stats_template', $r->targetTemplateKey);
        self::assertStringContainsString('{stat_approved}', $r->translatedContent);
    }

    // -----------------------------------------------------------------------
    // TranslationResult value object
    // -----------------------------------------------------------------------

    // -----------------------------------------------------------------------
    // Every map against what its destination fills
    // -----------------------------------------------------------------------

    public function testEveryMapIsForATypeWithADestination(): void
    {
        // A map filed under a type that resolves nowhere is never used (admin-new-member's was).
        foreach (FanaticallyTemplateTranslator::tokenMaps() as $type => $entry) {
            self::assertNotNull($entry['target'], "The {$type} map has no destination, so it's never used");
        }
    }

    public function testEveryDestinationHasAContract(): void
    {
        foreach (FanaticallyTemplateTranslator::targetKeys() as $key) {
            self::assertTrue(TemplateContracts::has($key), "{$key} has no contract, so nothing could be imported into it");
        }
    }

    public function testEveryMappedTokenIsOneItsDestinationFills(): void
    {
        foreach (FanaticallyTemplateTranslator::tokenMaps() as $type => $entry) {
            foreach ($entry['map'] as $source => $luster) {
                self::assertTrue(
                    TemplateContracts::accepts((string) $entry['target'], $luster),
                    "{$type}: {$source} maps to {$luster}, which {$entry['target']} doesn't fill",
                );
            }
        }
    }

    public function testEveryMappedTokenTranslatesOnItsOwn(): void
    {
        // Each source token, alone in a template, becomes exactly its Luster token. strtr()
        // does one pass; with str_replace() a value that's also a later key would change twice.
        foreach (FanaticallyTemplateTranslator::tokenMaps() as $type => $entry) {
            $path = self::pathFor($type);
            foreach ($entry['map'] as $source => $luster) {
                $r = $this->translate($path, str_starts_with($path, 'templates/email/') ? 'email' : 'display', '<' . $source . '>');
                // An approval email with no set-password link gets Luster's at the end.
                $link = in_array($type, ['email_approve', 'email_kim_approved'], true) && $luster !== '{reset_url}'
                    ? "\n\n" . self::SET_PASSWORD
                    : '';
                self::assertSame('<' . $luster . '>' . $link, $r->translatedContent, "{$type}: {$source}");
            }
        }
    }

    private static function pathFor(string $type): string
    {
        $paths = [
            'stats' => 'templates/display/stats.php', 'collective_stats' => 'templates/display/collective-stats.php',
            'owned_listings' => 'templates/display/owned-listings.php', 'joined_listings' => 'templates/display/joined.php',
            'owned_listings_past' => 'templates/display/owned-listings-past.php',
            'join_form' => 'templates/display/join.php', 'update_form' => 'templates/display/update.php',
            'reset_form' => 'templates/display/lostpass.php', 'affiliates' => 'templates/display/affiliates.php',
            'codes' => 'templates/display/codes.php', 'wishlist' => 'templates/display/wishlist.php',
            'email_join' => 'templates/email/join.txt', 'email_approve' => 'templates/email/approved.txt',
            'email_remove' => 'templates/email/removal.txt', 'email_update' => 'templates/email/update.txt',
            'email_update_approved' => 'templates/email/update-approved.txt',
            'email_admin_new_member' => 'templates/email/admin-new-member.txt',
            'email_admin_member_update' => 'templates/email/admin-member-update.txt',
            'email_admin_new_affiliate' => 'templates/email/admin-new-affiliate.txt',
            'email_affiliate_approved' => 'templates/email/affiliate-approved.txt',
            'email_admin_code_donation' => 'templates/email/admin-new-code-donation.txt',
            'email_code_approved' => 'templates/email/donor-code-approved.txt',
            'email_kim_suggestion' => 'templates/email/kim-suggestion.txt',
            'email_kim_approved' => 'templates/email/kim-approved.txt',
        ];
        self::assertArrayHasKey($type, $paths, "Add {$type}'s file to pathFor()");

        return $paths[$type];
    }

    // -----------------------------------------------------------------------
    // Comments Fanatically never showed (5B, B1)
    // -----------------------------------------------------------------------

    public function testCommentsFanaticallyNeverShowedAreRemovedFromAPage(): void
    {
        // Fanatically's own files list every tag in a comment at the top, most of
        // them ones that page doesn't use. Fanatically removed comments before showing
        // a page, so they don't stop the import.
        $source = "<!--\nAVAILABLE TAGS\n{title} {form} {total_count}\n-->\n<p>{member_count} fans</p><!-- a note -->";

        $r = $this->translate('templates/display/stats.php', 'display', $source);

        self::assertTrue($r->importable);
        self::assertTrue($r->commentsRemoved);
        self::assertSame("\n<p>{stat_approved} fans</p>", $r->translatedContent);
        self::assertFalse($this->translate('templates/display/stats.php', 'display', '<p>{member_count}</p>')->commentsRemoved);
    }

    public function testPhpCommentBlocksGoOnlyWhereFanaticallyRemovedThem(): void
    {
        // Stats, owned, joined and rules also remove a PHP comment block; the others don't.
        $stats = $this->translate('templates/display/stats.php', 'display', '<?php /* my notes */ ?><p>{member_count}</p>');
        self::assertTrue($stats->importable);
        self::assertSame('<p>{stat_approved}</p>', $stats->translatedContent);

        $collective = $this->translate('templates/display/collective-stats.php', 'display', '<?php /* my notes */ ?><p>{owned_count}</p>');
        self::assertFalse($collective->importable);
        self::assertTrue($collective->containsPhp);
    }

    public function testPhpInsideACommentWasNeverShownSoItGoesWithIt(): void
    {
        $r = $this->translate('templates/display/collective-stats.php', 'display', '<!-- <?php echo 1; ?> --><p>{owned_count}</p>');
        self::assertTrue($r->importable);
        self::assertFalse($r->containsPhp);
    }

    public function testEmailsAreLeftAsTheyAre(): void
    {
        $r = $this->translate('templates/email/join.txt', 'email', '<!-- not a comment in an email --> Dear {name},');
        self::assertSame('<!-- not a comment in an email --> Dear {fan_name},', $r->translatedContent);
        self::assertFalse($r->commentsRemoved);
    }

    // -----------------------------------------------------------------------
    // What Luster can't show is left out and named (5B, B4)
    // -----------------------------------------------------------------------

    public function testAnFffBadgeBlockIsLeftOutWholeAndNamed(): void
    {
        $r = $this->translate('templates/display/stats.php', 'display', '<p>{member_count}</p>{if_fff_badge}<div class="fff">{fff_badge}</div>{/if_fff_badge}');

        self::assertTrue($r->importable);
        self::assertSame('<p>{stat_approved}</p>', $r->translatedContent);
        self::assertSame(['the FansFansFans badge'], $r->leftOut);
    }

    public function testALeftOutValueStandingInTheTextIsTakenOut(): void
    {
        $r = $this->translate('templates/display/stats.php', 'display', '<p>{member_count}</p> {fff_badge}');
        self::assertTrue($r->importable);
        self::assertSame('<p>{stat_approved}</p> ', $r->translatedContent);
        self::assertSame(['the FansFansFans badge'], $r->leftOut);
    }

    /**
     * Taking a value out of a tag, a script or a style would leave it broken, so
     * the file stays copy-by-hand and the token is named.
     *
     * @dataProvider leftOutValuesInsideMarkup
     */
    public function testALeftOutValueInsideMarkupRefusesTheFile(string $path, string $source, string $token): void
    {
        $r = $this->translate($path, 'display', $source);
        self::assertFalse($r->importable);
        self::assertStringContainsString('Luster can\'t show ' . $token . ', and here it\'s inside an HTML tag', (string) $r->manualOnlyReason);
    }

    /** @return array<string, array{string, string, string}> */
    public static function leftOutValuesInsideMarkup(): array
    {
        $stats      = 'templates/display/stats.php';
        $collective = 'templates/display/collective-stats.php';

        return [
            'an image address'           => [$stats, '<img src="{fff_badge}" alt="">', '{fff_badge}'],
            'a link after a quoted >'    => [$collective, '<a title="a > b" href="{random_joined_url}">x</a>', '{random_joined_url}'],
            'a script'                   => [$stats, '<script>var badge = "{fff_badge}";</script>', '{fff_badge}'],
            'a style'                    => [$collective, '<style>.x { background: url({latest_joined_image}); }</style>', '{latest_joined_image}'],
            'a tag that never ends'      => [$stats, '<p>{member_count}</p><img src="{fff_badge}"', '{fff_badge}'],
        ];
    }

    /**
     * A left-out condition inside a tag would leave the tag empty if its block
     * were taken out (<img src="">, <a href="">), so the file stays a manual copy
     * and the condition is named.
     *
     * @dataProvider leftOutConditionsInsideMarkup
     */
    public function testALeftOutConditionInsideMarkupRefusesTheFile(string $path, string $source, string $condition): void
    {
        $r = $this->translate($path, 'display', $source);

        self::assertFalse($r->importable);
        self::assertStringContainsString('Luster can\'t show ' . $condition . ', ', (string) $r->manualOnlyReason);
        self::assertStringContainsString('inside an HTML tag', (string) $r->manualOnlyReason);
        self::assertSame([], $r->leftOut);
    }

    /** @return array<string, array{string, string, string}> */
    public static function leftOutConditionsInsideMarkup(): array
    {
        $stats      = 'templates/display/stats.php';
        $collective = 'templates/display/collective-stats.php';

        return [
            'a badge picture'            => [$stats, '<p>{member_count}</p><img src="{if_fff_badge}{fff_badge}{/if_fff_badge}">', '{if_fff_badge}'],
            'a random joined link'       => [$collective, '<a href="{if_random_joined}{random_joined_url}{/if_random_joined}">Random</a>', '{if_random_joined}'],
            'a newest owned title'       => [$collective, '<a href="{newest_owned_url}" title="{if_newest_owned}newest{/if_newest_owned}">x</a>', '{if_newest_owned}'],
            'a script'                   => [$stats, '<script>var b = "{if_fff_badge}on{/if_fff_badge}";</script>', '{if_fff_badge}'],
        ];
    }

    /**
     * A big Stats page that's within every limit comes over, and quickly: checking
     * each token against every tag took over ten seconds on this one, enough for
     * a few such files to time the import out. The limit is far above the time it
     * takes now, so a slow machine doesn't fail it.
     */
    public function testABigStatsPageWithinTheLimitsComesOverQuickly(): void
    {
        $source = str_repeat('<i>x</i>{fff_badge}', 8_000); // about 150 KB in, 64 KB out
        $start  = microtime(true);

        $r = $this->translate('templates/display/stats.php', 'display', $source);

        self::assertLessThan(5.0, microtime(true) - $start);
        self::assertTrue($r->importable, (string) $r->manualOnlyReason);
        self::assertSame(str_repeat('<i>x</i>', 8_000), $r->translatedContent);
        self::assertSame(['the FansFansFans badge'], $r->leftOut);
    }

    public function testACollectiveStatsLikeFanaticallysComesOverWithWhatsLeftOutNamed(): void
    {
        $source = '{if_collective}<p><a href="{collective_url}">{collective_name}</a> by {owner_name}</p>{/if_collective}'
            . '<p>{owned_count} owned</p>'
            . '{if_wishlist}<p>Wishlist: {wishlist_count}</p>{/if_wishlist}'
            . '{if_newest_owned}<p>Newest: <a href="{newest_owned_url}">{newest_owned_name}</a></p>{/if_newest_owned}'
            . '{if_random_joined}<p><a href="{random_joined_url}">{random_joined_name}</a></p>{/if_random_joined}'
            . '<p>{newest_owned_image}</p>'
            . '{if_fff_collective_badge}{fff_collective_badge}{/if_fff_collective_badge}';

        $r = $this->translate('templates/display/collective-stats.php', 'display', $source);

        self::assertTrue($r->importable, implode(', ', $r->unmappedTokens) . ' ' . $r->manualOnlyReason);
        self::assertSame(
            '{if_site_name}<p><a href="{site_url}">{site_name}</a> by {owner_name}</p>{/if_site_name}<p>{owned_active} owned</p><p></p>',
            $r->translatedContent,
        );
        self::assertSame(
            ['the FansFansFans badge', 'the wishlist count', 'the newest fanlisting line', 'a random joined fanlisting', "the newest fanlisting's picture"],
            $r->leftOut,
        );
    }

    public function testAnythingNotOnTheLeftOutListStillStopsTheFile(): void
    {
        $r = $this->translate('templates/display/stats.php', 'display', '{if_fff_badge}x{/if_fff_badge}{fff_badges}');
        self::assertFalse($r->importable);
        self::assertSame(['{fff_badges}'], $r->unmappedTokens);
    }

    // -----------------------------------------------------------------------
    // Conditions must open and close in order
    // -----------------------------------------------------------------------

    /** @dataProvider conditionsOutOfOrder */
    public function testConditionsThatDontOpenAndCloseInOrderAreRefused(string $source, string $named): void
    {
        $r = $this->translate('templates/display/stats.php', 'display', $source);
        self::assertFalse($r->importable);
        self::assertStringContainsString('Its ' . $named . ' block doesn\'t open and close in order', (string) $r->manualOnlyReason);
    }

    /** @return array<string, array{string, string}> */
    public static function conditionsOutOfOrder(): array
    {
        return [
            'never closed'             => ['{if_description}<p>{description}</p>', '{if_description}'],
            'closed before it opens'   => ['{/if_opened_date}x{if_opened_date}', '{/if_opened_date}'],
            'crossing another'         => ['{if_description}a{if_opened_date}b{/if_description}c{/if_opened_date}', '{/if_description}'],
            'inside itself'            => ['{if_description}a{if_description}b{/if_description}{/if_description}', '{if_description}'],
            'left behind by a removal' => ['{if_fff_badge}{if_approved_by}{/if_fff_badge}x{/if_approved_by}', '{/if_approved_by}'],
        ];
    }

    public function testConditionsInOrderComeOver(): void
    {
        $source = '{if_description}a{if_opened_date}b{/if_opened_date}{/if_description}{if_description}c{/if_description}';
        $r      = $this->translate('templates/display/stats.php', 'display', $source);
        self::assertTrue($r->importable);
    }

    // -----------------------------------------------------------------------
    // Fanatically's own files
    // -----------------------------------------------------------------------

    /**
     * Fanatically 1.2.3's own Stats and collective Stats, with a line of the owner's
     * added, come over whole apart from what Luster leaves out. This only runs where
     * the Fanatically download sits in the checkout as fanatically.zip, since its
     * files can't be shipped with Luster; the tests above cover the same shapes
     * everywhere.
     *
     * @dataProvider fanaticallysOwnPages
     * @param list<string> $leftOut
     */
    public function testFanaticallysOwnStatsPagesComeOver(string $file, string $added, array $leftOut): void
    {
        $zipPath = dirname(__DIR__, 2) . '/fanatically.zip';
        if (!is_file($zipPath) || !class_exists(\ZipArchive::class)) {
            self::markTestSkipped('Needs the Fanatically download as fanatically.zip in the checkout.');
        }
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($zipPath));
        $text = $zip->getFromName('admin/default-templates/display/' . $file);
        $zip->close();
        self::assertIsString($text);

        $r = $this->translate('templates/display/' . $file, 'display', $text . "\n" . $added);

        self::assertTrue($r->importable, implode(', ', $r->unmappedTokens) . ' ' . $r->manualOnlyReason);
        self::assertTrue($r->commentsRemoved);
        self::assertSame($leftOut, $r->leftOut);
    }

    /** @return array<string, array{string, string, list<string>}> */
    public static function fanaticallysOwnPages(): array
    {
        return [
            'stats'            => ['stats.php', '<p>Thanks for visiting {title}!</p>', ['the FansFansFans badge']],
            'collective stats' => ['collective-stats.php', '<p>{owned_count} and counting!</p>', [
                'the FansFansFans badge', 'the wishlist count', 'the newest fanlisting line',
                'the random fanlisting line', 'a random joined fanlisting', 'the newest joined fanlisting',
            ]],
        ];
    }

    /**
     * Fanatically 1.2.3's own Join, Update and Lost Password pages, with a line of
     * the owner's added, come over with Luster's form in {form}'s place and their
     * success messages taken out. Needs fanatically.zip, like the Stats test above.
     *
     * @dataProvider fanaticallysOwnFormPages
     */
    public function testFanaticallysOwnFormPagesComeOver(string $file, string $key, int $takenOut): void
    {
        $zipPath = dirname(__DIR__, 2) . '/fanatically.zip';
        if (!is_file($zipPath) || !class_exists(\ZipArchive::class)) {
            self::markTestSkipped('Needs the Fanatically download as fanatically.zip in the checkout.');
        }
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($zipPath));
        $text = $zip->getFromName('admin/default-templates/display/' . $file);
        $zip->close();
        self::assertIsString($text);

        $r = $this->translate('templates/display/' . $file, 'display', $text . "\n<p class=\"mine\">Welcome to {title}!</p>");

        self::assertTrue($r->importable, implode(', ', $r->unmappedTokens) . ' ' . $r->manualOnlyReason);
        self::assertSame($key, $r->targetTemplateKey);
        self::assertTrue($r->commentsRemoved);
        self::assertCount($takenOut, $r->takenOut);
        self::assertSame(1, substr_count($r->translatedContent, FanaticallyTemplateTranslator::formBlock($key)));
        self::assertStringContainsString('<p class="mine">Welcome to {listing_title}!</p>', $r->translatedContent);
        // Fanatically's own conditions are gone; the only ones left are the links under Luster's form.
        self::assertDoesNotMatchRegularExpression('/\{\/?if_(success|form|pending)\}/', $r->translatedContent);
    }

    /**
     * Fanatically 1.2.3's own codes page, with a line of the owner's added, comes
     * over with Luster's list, message and donation pieces in place of its own.
     */
    public function testFanaticallysOwnCodesPageComesOver(): void
    {
        $zipPath = dirname(__DIR__, 2) . '/fanatically.zip';
        if (!is_file($zipPath) || !class_exists(\ZipArchive::class)) {
            self::markTestSkipped('Needs the Fanatically download as fanatically.zip in the checkout.');
        }
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($zipPath));
        $text = $zip->getFromName('admin/default-templates/display/codes.php');
        $zip->close();
        self::assertIsString($text);

        $r = $this->translate('templates/display/codes.php', 'display', $text . "\n<p class=\"mine\">Thanks for linking {title}!</p>");

        self::assertTrue($r->importable, implode(', ', $r->unmappedTokens) . ' ' . $r->manualOnlyReason);
        self::assertSame('codes_template', $r->targetTemplateKey);
        self::assertTrue($r->commentsRemoved);
        self::assertSame(1, substr_count($r->translatedContent, FanaticallyTemplateTranslator::codesListBlock()));
        self::assertSame(1, substr_count($r->translatedContent, '{codes_submit_form}'));
        self::assertStringContainsString('<a href="{listing_url}">{listing_subject_or_title}</a>', $r->translatedContent);
        self::assertStringContainsString('<p class="mine">Thanks for linking {site_name}!</p>', $r->translatedContent);
        self::assertSame(['the menu of code sizes', 'the page links (Luster puts its own after the codes)'], $r->leftOut);
    }

    /** @return array<string, array{string, string, int}> */
    public static function fanaticallysOwnFormPages(): array
    {
        return [
            'join'          => ['join.php', 'join_form_template', 1],
            'update'        => ['update.php', 'update_form_template', 0],
            'lost password' => ['lostpass.php', 'reset_form_template', 1],
        ];
    }

    public function testTranslationResultIsReadonly(): void
    {
        $r = $this->translate('templates/display/stats.php', 'display', '{member_count}');
        self::assertInstanceOf(TranslationResult::class, $r);
        self::assertIsString($r->translatedContent);
        self::assertIsArray($r->unmappedTokens);
        self::assertIsBool($r->containsPhp);
        self::assertIsBool($r->unsupportedStructure);
        self::assertIsBool($r->importable);
    }
}
