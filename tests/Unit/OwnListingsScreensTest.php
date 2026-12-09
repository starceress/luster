<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Core\View;
use Luster\Support\OwnListings\CheckedListing;
use Luster\Support\OwnListings\OwnWarning;
use PHPUnit\Framework\TestCase;

/**
 * Your own listings at risk (own-listings plan W5b), as the owner sees it: the
 * Dashboard's warnings and one-time note (templates/admin/_own-listings-dashboard.php)
 * and the Notifications section (templates/admin/settings/_own-listings.php).
 */
final class OwnListingsScreensTest extends TestCase
{
    // -----------------------------------------------------------------------
    // The Dashboard
    // -----------------------------------------------------------------------

    public function testAWarningSaysWhoListsWhatAndWhereWithItsButtons(): void
    {
        $html = $this->dashboard([$this->warning(section: 'Troubles: Dead link', deadline: date('Y') . '-12-12')]);

        self::assertStringContainsString('id="own-listings"', $html);
        self::assertMatchesRegularExpression('#TFL lists <a href="/luster/admin/listings/4/edit" class="link">Moon FL</a>\s+under &ldquo;Troubles: Dead link&rdquo;#', $html);
        self::assertStringContainsString('Date given: Dec 12, ' . date('Y') . '.', $html);
        self::assertStringContainsString('<a href="https://thefanlistings.org/updates/?p=5" class="link" target="_blank" rel="noopener noreferrer">See the post</a>', $html);
        self::assertStringContainsString('action="/luster/admin/own-listings/dealt-with"', $html);
        self::assertStringContainsString('name="_csrf" value="tok&amp;en"', $html);
        self::assertStringContainsString('name="listing_id" value="4"', $html);
        self::assertStringContainsString('name="network" value="tfl"', $html);
        self::assertStringContainsString('name="mention_id" value="77"', $html);
        self::assertStringNotContainsString('not-mine', $html, 'a certain warning has no Not mine');
        self::assertStringNotContainsString('may not be yours', $html);
        self::assertStringContainsString("no warning doesn't mean the network sees no problem", $html);
    }

    /** Dates follow Settings > Date Format, like the rest of the admin (frontend audit FC-07). */
    public function testTheDateFollowsTheAdminDateFormat(): void
    {
        $year = (int) date('Y') + 1;

        self::assertStringContainsString("Date given: 03-01-{$year}.", $this->dashboard([$this->warning(deadline: $year . '-01-03')], dateFormat: 'd-m-Y'));
        self::assertStringContainsString("Date given: 3 Jan {$year}.", $this->dashboard([$this->warning(deadline: $year . '-01-03')], dateFormat: null), 'the built-in format when none is shared');
        self::assertStringNotContainsString('Date given', $this->dashboard([$this->warning(deadline: null)]));
    }

    public function testListedAsRemovedAndOnTafl(): void
    {
        $html = $this->dashboard([$this->warning(kind: OwnWarning::REMOVED, network: 'tafl')]);

        self::assertMatchesRegularExpression('#TAFL lists <a[^>]+>Moon FL</a>\s+as removed \(open for application\)#', $html);
        self::assertStringContainsString('name="network" value="tafl"', $html);
    }

    public function testAWarningThatMayNotBeYoursOffersNotMine(): void
    {
        $html = $this->dashboard([$this->warning(certain: false, contextLabel: 'Music: Songs')]);

        self::assertStringContainsString("It may not be yours: it's under Music: Songs, and the same name shows under another category too.", $html);
        self::assertStringContainsString('action="/luster/admin/own-listings/not-mine"', $html);
        self::assertSame(2, substr_count($html, 'name="mention_id" value="77"'), 'Dealt with it and Not mine');
        self::assertStringContainsString("data-confirm=\"Ignore TFL's entries under Music: Songs for this listing from now on?\"", $html);
    }

    public function testEverythingFromThePostIsEscapedAndOnlyWebLinksAreLinked(): void
    {
        $html = $this->dashboard([$this->warning(
            title: '<b>Moon</b>',
            section: '"Overdue" <i>',
            certain: false,
            contextLabel: '<Songs>',
            postUrl: 'javascript:alert(1)',
        )]);

        self::assertStringContainsString('&lt;b&gt;Moon&lt;/b&gt;', $html);
        self::assertStringContainsString('&quot;Overdue&quot; &lt;i&gt;', $html);
        self::assertStringContainsString('&lt;Songs&gt;', $html);
        self::assertStringNotContainsString('<b>Moon', $html);
        self::assertStringNotContainsString('javascript:', $html);
        self::assertStringNotContainsString('See the post', $html);
    }

    public function testListingsAreCountedNotWarnings(): void
    {
        self::assertStringContainsString('A network lists one of your listings', $this->dashboard([$this->warning()]));
        self::assertStringContainsString(
            'A network lists one of your listings',
            $this->dashboard([$this->warning(certain: false, contextLabel: 'Songs'), $this->warning(certain: false, contextLabel: 'Movies', mentionId: 78)]),
            'one Home under two categories is still one listing',
        );
        self::assertStringContainsString('The networks list 2 of your listings', $this->dashboard([$this->warning(), $this->warning(mentionId: 78, listingId: 5)]));
    }

    public function testTheOneTimeNoteAndNothingAtAll(): void
    {
        $note = $this->dashboard([], note: true);
        self::assertStringContainsString('<strong>New:</strong> Get notified when TFL or TAFL lists one of your listings during their updates.', $note);
        self::assertStringContainsString('href="/luster/admin/settings#panel-notifications"', $note);
        self::assertStringContainsString('action="/luster/admin/own-listings/dismiss-note"', $note);
        self::assertStringContainsString('name="_csrf" value="tok&amp;en"', $note);

        self::assertSame('', trim($this->dashboard([])));
    }

    // -----------------------------------------------------------------------
    // Settings, Notifications
    // -----------------------------------------------------------------------

    public function testTheSwitchItsListsAndCheckNow(): void
    {
        $panel = ['ready' => true, 'checked' => [
            new CheckedListing(4, 'Moon <FL>', 'Moon & "Stars"', 'https://example.com/moon/', 'tfl', null),
            new CheckedListing(5, 'Sun FL', 'Sun', 'https://example.com/sun/', 'tafl', null),
        ], 'unchecked' => [['id' => 9, 'title' => 'Star <FL>']]];

        $off = $this->settings($panel, '0');
        self::assertMatchesRegularExpression('#name="own_listings_enabled" value="1"\s+>#', $off, 'not checked');
        self::assertStringContainsString('<input type="hidden" name="own_listings_enabled" value="0">', $off);
        self::assertStringNotContainsString('own-listings-check-form', $off, 'no Check Now while off');
        self::assertStringContainsString('One current listing has no TFL or TAFL network saved, so it isn\'t checked:', $off);
        self::assertStringContainsString('<a href="/luster/admin/listings/9/edit" class="link">Star &lt;FL&gt;</a>', $off);
        self::assertStringContainsString('The names Luster looks for (2)', $off);
        self::assertStringContainsString('Moon &lt;FL&gt;</a>: &ldquo;Moon &amp; &quot;Stars&quot;&rdquo; on TFL', $off);
        self::assertStringContainsString('Sun FL</a>: &ldquo;Sun&rdquo; on TAFL', $off);
        self::assertStringNotContainsString('migration step', $off);

        $on = $this->settings($panel, '1', lastSuccess: 1_800_000_000);
        self::assertMatchesRegularExpression('#name="own_listings_enabled" value="1"\s+checked>#', $on);
        self::assertStringContainsString('data-submit-form="own-listings-check-form"', $on);
        self::assertStringContainsString('Both networks last read: <strong>' . date('j M Y', 1_800_000_000) . ' at ' . date('H:i', 1_800_000_000) . '</strong>', $on);
    }

    public function testBeforeTheMigrationItSaysSo(): void
    {
        $html = $this->settings(['ready' => false, 'checked' => [], 'unchecked' => []], '1');

        self::assertStringContainsString('This needs the migration step first', $html);
        self::assertStringContainsString('Both networks last read: <strong>Not yet</strong>', $html);
        self::assertStringNotContainsString('The names Luster looks for', $html);
    }

    public function testListsThatCantBeReadAreLeftOut(): void
    {
        $html = $this->settings(null, '0');

        self::assertStringContainsString('name="own_listings_enabled"', $html);
        self::assertStringNotContainsString('migration step', $html);
        self::assertStringNotContainsString('no TFL or TAFL network saved', $html);
    }

    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

    /** @param list<OwnWarning> $warnings */
    private function dashboard(array $warnings, bool $note = false, ?string $dateFormat = 'M j, Y'): string
    {
        return (new View(dirname(__DIR__, 2) . '/templates'))->render('admin/_own-listings-dashboard.php', [
            'b'            => '/luster',
            'csrf_token'   => 'tok&en',
            'own_listings' => ['warnings' => $warnings, 'note' => $note],
        ] + ($dateFormat !== null ? ['admin_date_format' => $dateFormat] : []));
    }

    /** @param array<string, mixed>|null $panel */
    private function settings(?array $panel, string $on, ?int $lastSuccess = null): string
    {
        return (new View(dirname(__DIR__, 2) . '/templates'))->render('admin/settings/_own-listings.php', [
            'b'             => '/luster',
            'own_listings'  => $panel,
            'site_settings' => ['own_listings_enabled' => $on] + ($lastSuccess !== null ? ['wishlist_watch_last_success' => (string) $lastSuccess] : []),
        ]);
    }

    private function warning(
        string $kind = OwnWarning::AT_RISK,
        string $network = 'tfl',
        bool $certain = true,
        string $contextLabel = '',
        string $section = 'Overdue',
        ?string $deadline = null,
        string $title = 'Moon FL',
        string $postUrl = 'https://thefanlistings.org/updates/?p=5',
        int $mentionId = 77,
        int $listingId = 4,
    ): OwnWarning {
        return new OwnWarning($listingId, $network, $mentionId, $kind, $certain, $certain ? '' : 'ctx', $contextLabel, $section, $deadline, $postUrl, 'Movies: Overdue', 1_800_000_000, $title);
    }
}
