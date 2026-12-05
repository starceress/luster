<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Support\NetworkUpdates\SubjectName;
use Luster\Support\NetworkUpdates\UpdateMention;
use Luster\Support\OwnListings\CheckedListing;
use Luster\Support\OwnListings\ListingMention;
use Luster\Support\OwnListings\OwnListingsJudge;
use Luster\Support\OwnListings\OwnWarning;
use PHPUnit\Framework\TestCase;

/**
 * Your own listings at risk (own-listings plan W5b, 2.1 and 2.2): which mentions are
 * about a listing, its category contexts, and which post decides. Pure logic: the
 * mentions are made here, as the repository would hand them over.
 */
final class OwnListingsJudgeTest extends TestCase
{
    private const DAY = 86400;
    private const T   = 1_800_000_000;

    private int $nextId = 1;

    // -----------------------------------------------------------------------
    // Which mentions are about the listing
    // -----------------------------------------------------------------------

    public function testAnExactSubjectWarnsAndAnythingElseDoesnt(): void
    {
        $listing = $this->listing('C++');

        self::assertSame([], $this->judge($listing, [$this->m(UpdateMention::AT_RISK, 'C#')]));
        self::assertSame([], $this->judge($listing, [$this->m(UpdateMention::AT_RISK, 'C')]));
        $w = $this->judge($listing, [$this->m(UpdateMention::AT_RISK, 'c++')]);
        self::assertCount(1, $w);
        self::assertSame(OwnWarning::AT_RISK, $w[0]->kind);
        self::assertTrue($w[0]->certain);
    }

    public function testBracketsAndMiddleWordsMustMatchToo(): void
    {
        self::assertSame([], $this->judge($this->listing('Mercury (planet)'), [$this->m(UpdateMention::AT_RISK, 'Mercury (god)')]));
        self::assertSame([], $this->judge($this->listing('Mercury (planet)'), [$this->m(UpdateMention::AT_RISK, 'Mercury')]));
        self::assertSame([], $this->judge($this->listing('Mercury'), [$this->m(UpdateMention::AT_RISK, 'Mercury (planet)')]));
        self::assertSame([], $this->judge($this->listing('The (Not So) Big Show'), [$this->m(UpdateMention::AT_RISK, 'The Big Show')]));
        self::assertCount(1, $this->judge($this->listing('The (Not So) Big Show'), [$this->m(UpdateMention::AT_RISK, 'the  (not so)  big show')]));
    }

    public function testCurlyQuotesDashesEntitiesAndCapitalsAside(): void
    {
        $listing = $this->listing("Howl's Moving Castle - The Film");

        self::assertCount(1, $this->judge($listing, [$this->m(UpdateMention::AT_RISK, "HOWL\u{2019}S MOVING CASTLE \u{2013} THE FILM")]));
        self::assertCount(1, $this->judge($listing, [$this->m(UpdateMention::AT_RISK, 'Howl&#8217;s Moving Castle &ndash; The Film')]));
        self::assertSame([], $this->judge($listing, [$this->m(UpdateMention::AT_RISK, 'Howls Moving Castle - The Film')]), 'an apostrophe left out is another name');
    }

    public function testAccentsAreTakenOffOnlyWithIntl(): void
    {
        if (!class_exists(\Normalizer::class)) {
            self::assertSame('pokémon', SubjectName::exact('Pokémon'));
            self::assertSame([], $this->judge($this->listing('Pokemon'), [$this->m(UpdateMention::AT_RISK, 'Pokémon')]));

            return;
        }
        self::assertSame('pokemon', SubjectName::exact('Pokémon'));
        self::assertCount(1, $this->judge($this->listing('Pokemon'), [$this->m(UpdateMention::AT_RISK, 'Pokémon')]));
    }

    public function testAnotherSpellingMergedIntoTheMentionCounts(): void
    {
        $both = $this->m(UpdateMention::AT_RISK, 'C++', spellings: ['C#']);

        self::assertCount(1, $this->judge($this->listing('C#'), [$both]));
        self::assertCount(1, $this->judge($this->listing('C++'), [$both]));
        self::assertSame([], $this->judge($this->listing('C'), [$both]));
    }

    public function testALinkToAnotherAddressIsSomeoneElses(): void
    {
        $listing = $this->listing('Moon', 'https://example.com/moon/');

        self::assertSame([], $this->judge($listing, [$this->m(UpdateMention::AT_RISK, 'Moon', link: 'elsewhere.net/moon')]));
    }

    public function testARelativeLinkIsALinkElsewhereToo(): void
    {
        $listing = $this->listing('Home', 'https://example.com/home/');
        $warning = $this->m(UpdateMention::AT_RISK, 'Home', at: self::T - 5 * self::DAY);

        $w = $this->judge($listing, [$warning, $this->m(UpdateMention::CLEARED, 'Home', linkUrl: '/another-home/')]);
        self::assertSame([$warning->id], array_map(static fn(OwnWarning $w): int => $w->mentionId, $w), "a clearance linking somewhere else doesn't end it");

        self::assertSame([], $this->judge($listing, [$this->m(UpdateMention::AT_RISK, 'Home', linkUrl: '/another-home/')]), 'nor is such a warning about it');
    }

    public function testALinkToTheListingsAddressIsItsWhateverItPrints(): void
    {
        $listing = $this->listing('Moon', 'https://www.example.com/moon/index.php');

        $w = $this->judge($listing, [$this->m(UpdateMention::AVAILABLE, 'The Moon FL', link: 'example.com/moon')]);

        self::assertCount(1, $w);
        self::assertSame(OwnWarning::REMOVED, $w[0]->kind);
        self::assertTrue($w[0]->certain);
        self::assertSame('', $w[0]->contextKey, 'nothing to say Not mine to');
    }

    public function testAnotherNetworksMentionIsIgnored(): void
    {
        self::assertSame([], $this->judge($this->listing('Moon'), [$this->m(UpdateMention::AT_RISK, 'Moon', network: 'tafl')]));
    }

    // -----------------------------------------------------------------------
    // The newest post decides
    // -----------------------------------------------------------------------

    public function testEachStatusAsTheNewestPost(): void
    {
        $older = $this->m(UpdateMention::AT_RISK, 'Moon', at: self::T - 10 * self::DAY);

        foreach ([
            UpdateMention::AT_RISK   => OwnWarning::AT_RISK,
            UpdateMention::AVAILABLE => OwnWarning::REMOVED,
            UpdateMention::CLEARED   => null,
        ] as $status => $kind) {
            $w = $this->judge($this->listing('Moon'), [$older, $this->m($status, 'Moon')]);
            self::assertSame($kind, $w[0]->kind ?? null, $status);
        }
    }

    public function testAClearedThenAtRiskAgainWarnsAgain(): void
    {
        $w = $this->judge($this->listing('Moon'), [
            $this->m(UpdateMention::AT_RISK, 'Moon', at: self::T - 20 * self::DAY),
            $this->m(UpdateMention::CLEARED, 'Moon', at: self::T - 10 * self::DAY),
            $again = $this->m(UpdateMention::AT_RISK, 'Moon', at: self::T - self::DAY),
        ]);

        self::assertSame([$again->id], array_map(static fn(OwnWarning $w): int => $w->mentionId, $w));
    }

    public function testANameOnlyTakenNeverDecides(): void
    {
        $w = $this->judge($this->listing('Moon'), [
            $risk = $this->m(UpdateMention::AT_RISK, 'Moon', at: self::T - 10 * self::DAY),
            $this->m(UpdateMention::TAKEN, 'Moon', at: self::T - self::DAY),
        ]);

        self::assertSame([$risk->id], array_map(static fn(OwnWarning $w): int => $w->mentionId, $w), "someone else's Finished doesn't end it");
    }

    public function testAnAddressLinkedFinishedEndsListedAsRemoved(): void
    {
        $listing = $this->listing('Moon', 'https://example.com/moon/');

        self::assertSame([], $this->judge($listing, [
            $this->m(UpdateMention::AVAILABLE, 'Moon', at: self::T - 10 * self::DAY),
            $this->m(UpdateMention::TAKEN, 'Moon', link: 'example.com/moon', at: self::T - self::DAY),
        ]));
    }

    public function testInOnePostTheMostSeriousWinsWhateverTheOrder(): void
    {
        foreach ([[UpdateMention::CLEARED, UpdateMention::AT_RISK, UpdateMention::AVAILABLE], [UpdateMention::AVAILABLE, UpdateMention::CLEARED, UpdateMention::AT_RISK]] as $order) {
            $post = $this->nextId + 100;
            $ms   = array_map(fn(string $s): ListingMention => $this->m($s, 'Moon', post: $post), $order);
            $w    = $this->judge($this->listing('Moon'), $ms);
            self::assertSame(OwnWarning::REMOVED, $w[0]->kind, implode(',', $order));
        }

        $post = 999;
        $w    = $this->judge($this->listing('Moon'), [$this->m(UpdateMention::CLEARED, 'Moon', post: $post), $this->m(UpdateMention::AT_RISK, 'Moon', post: $post)]);
        self::assertSame(OwnWarning::AT_RISK, $w[0]->kind, 'at risk beats cleared');
    }

    public function testSeveralOfTheWinningKindInOnePostTheLowestIdRepresentsThem(): void
    {
        $post = 777;
        $b    = $this->m(UpdateMention::AT_RISK, 'Moon', post: $post, id: 20);
        $a    = $this->m(UpdateMention::AT_RISK, 'Moon', post: $post, id: 10);

        self::assertSame(10, $this->judge($this->listing('Moon'), [$b, $a])[0]->mentionId);
    }

    public function testAnEditedOlderPostNeverBeatsANewerOne(): void
    {
        $w = $this->judge($this->listing('Moon'), [
            $this->m(UpdateMention::AT_RISK, 'Moon', at: self::T - 10 * self::DAY, post: 5, id: 90),
            $this->m(UpdateMention::CLEARED, 'Moon', at: self::T - self::DAY, post: 6, id: 1),
        ]);

        self::assertSame([], $w, 'the higher id is the older post: publish time decides');
    }

    public function testTheSamePublishTimeGoesByPostNumber(): void
    {
        $w = $this->judge($this->listing('Moon'), [
            $this->m(UpdateMention::CLEARED, 'Moon', at: self::T, post: 5),
            $risk = $this->m(UpdateMention::AT_RISK, 'Moon', at: self::T, post: 6),
        ]);

        self::assertSame([$risk->id], array_map(static fn(OwnWarning $w): int => $w->mentionId, $w));
    }

    // -----------------------------------------------------------------------
    // Category contexts (S6 = A)
    // -----------------------------------------------------------------------

    public function testOneNameUnderTwoCategoriesMayNotBeYours(): void
    {
        $songs  = $this->m(UpdateMention::AT_RISK, 'Home', cats: ['Songs']);
        $movies = $this->m(UpdateMention::AT_RISK, 'Home', cats: ['Movies'], at: self::T - 2 * self::DAY);

        $w = $this->judge($this->listing('Home'), [$songs, $movies]);

        self::assertCount(2, $w);
        self::assertFalse($w[0]->certain);
        self::assertSame('Songs', $w[0]->contextLabel);
        self::assertFalse($w[1]->certain);
        self::assertSame('Movies', $w[1]->contextLabel);

        $after = $this->judge($this->listing('Home'), [$songs, $movies], [OwnListingsJudge::contextKey($movies)]);
        self::assertSame([[$songs->id, true]], array_map(static fn(OwnWarning $w): array => [$w->mentionId, $w->certain], $after), 'Not mine on Movies: Songs is certain');
    }

    public function testTheSameGroupLineUnderTwoCategoriesIsTwoContexts(): void
    {
        $w = $this->judge($this->listing('Home'), [
            $this->m(UpdateMention::AT_RISK, 'Home', cats: ['Music'], group: 'Songs'),
            $this->m(UpdateMention::AT_RISK, 'Home', cats: ['Soundtracks'], group: 'Songs', at: self::T - self::DAY),
        ]);

        self::assertCount(2, $w);
        self::assertFalse($w[0]->certain);
        self::assertSame('Music: Songs', $w[0]->contextLabel);
    }

    public function testACatchAllCategoryDoesntMakeAnotherContext(): void
    {
        $w = $this->judge($this->listing('Smith, John'), [
            $this->m(UpdateMention::AT_RISK, 'Smith, John', cats: ['Actors', 'General'], at: self::T - 3 * self::DAY),
            $this->m(UpdateMention::CLEARED, 'Smith, John', cats: ['Actors']),
        ]);

        self::assertSame([], $w, 'one context: the clearance ends it');
    }

    public function testAnOlderWarningInOneCategoryOutlivesANewerClearanceInAnother(): void
    {
        $songs = $this->m(UpdateMention::AT_RISK, 'Home', cats: ['Songs'], at: self::T - 5 * self::DAY);
        $films = $this->m(UpdateMention::CLEARED, 'Home', cats: ['Films']);

        $w = $this->judge($this->listing('Home'), [$songs, $films]);
        self::assertSame([[$songs->id, false]], array_map(static fn(OwnWarning $w): array => [$w->mentionId, $w->certain], $w));

        $removed = $this->m(UpdateMention::AVAILABLE, 'Home', cats: ['Films']);
        self::assertSame(
            [[$removed->id, OwnWarning::REMOVED, false], [$songs->id, OwnWarning::AT_RISK, false]],
            array_map(static fn(OwnWarning $w): array => [$w->mentionId, $w->kind, $w->certain], $this->judge($this->listing('Home'), [$songs, $removed])),
            'a removal filed under Films neither: both show, each may not be yours',
        );
        $finished = $this->m(UpdateMention::TAKEN, 'Home', cats: ['Films']);
        self::assertSame(
            [[$songs->id, false]],
            array_map(static fn(OwnWarning $w): array => [$w->mentionId, $w->certain], $this->judge($this->listing('Home'), [$songs, $finished])),
            "someone else's Finished under Films is another Home: may not be yours",
        );

        self::assertSame([[$songs->id, true]], array_map(static fn(OwnWarning $w): array => [$w->mentionId, $w->certain], $this->judge($this->listing('Home'), [$songs, $films], [OwnListingsJudge::contextKey($films)])));
        self::assertSame([], $this->judge($this->listing('Home'), [$songs, $films], [OwnListingsJudge::contextKey($songs)]));
    }

    public function testAnUngroupedWarningBesideGroupedOnesShowsOnce(): void
    {
        $songs  = $this->m(UpdateMention::CLEARED, 'Home', cats: ['Music'], group: 'Songs', at: self::T - 9 * self::DAY);
        $albums = $this->m(UpdateMention::CLEARED, 'Home', cats: ['Music'], group: 'Albums', at: self::T - 9 * self::DAY);
        $vague  = $this->m(UpdateMention::AT_RISK, 'Home', cats: ['Music']);

        $w = $this->judge($this->listing('Home'), [$songs, $albums, $vague]);

        self::assertSame([[$vague->id, false, 'Music']], array_map(static fn(OwnWarning $w): array => [$w->mentionId, $w->certain, $w->contextLabel], $w));
    }

    public function testAnUngroupedClearanceThatCantSayWhichEndsNeither(): void
    {
        $songs  = $this->m(UpdateMention::AT_RISK, 'Home', cats: ['Music'], group: 'Songs', at: self::T - 9 * self::DAY);
        $albums = $this->m(UpdateMention::AT_RISK, 'Home', cats: ['Music'], group: 'Albums', at: self::T - 8 * self::DAY);
        $vague  = $this->m(UpdateMention::CLEARED, 'Home', cats: ['Music']);

        self::assertCount(2, $this->judge($this->listing('Home'), [$songs, $albums, $vague]));
        self::assertSame([], $this->judge($this->listing('Home'), [$songs, $vague]), 'with Songs alone, it can only be Songs');
        self::assertSame([], array_map(
            static fn(OwnWarning $w): int => $w->mentionId,
            $this->judge($this->listing('Home'), [$songs, $albums, $vague], [OwnListingsJudge::contextKey($albums), OwnListingsJudge::contextKey($songs)]),
        ));
        self::assertSame([$songs->id], array_map(
            static fn(OwnWarning $w): int => $w->mentionId,
            $this->judge($this->listing('Home'), [$songs, $albums, $vague], [OwnListingsJudge::contextKey($albums)]),
        ), 'Albums is Not mine, but the clearance could still be about it');
    }

    public function testAClearanceFiledOnlyUnderGeneralEndsOnlyWhatItCanBe(): void
    {
        $songs   = $this->m(UpdateMention::AT_RISK, 'Home', cats: ['Songs'], at: self::T - 9 * self::DAY);
        $movies  = $this->m(UpdateMention::AT_RISK, 'Home', cats: ['Movies'], at: self::T - 8 * self::DAY);
        $general = $this->m(UpdateMention::CLEARED, 'Home', cats: ['General']);

        self::assertCount(2, $this->judge($this->listing('Home'), [$songs, $movies, $general]), 'two categories: it ends neither');
        self::assertSame([], $this->judge($this->listing('Home'), [$songs, $general]), 'one: it ends it');
    }

    public function testAWarningFiledOnlyUnderGeneralShowsInEveryContext(): void
    {
        $songs   = $this->m(UpdateMention::CLEARED, 'Home', cats: ['Songs'], at: self::T - 9 * self::DAY);
        $movies  = $this->m(UpdateMention::CLEARED, 'Home', cats: ['Movies'], at: self::T - 8 * self::DAY);
        $general = $this->m(UpdateMention::AT_RISK, 'Home', cats: ['General']);

        $w = $this->judge($this->listing('Home'), [$songs, $movies, $general]);

        self::assertSame([[$general->id, false, 'no category']], array_map(static fn(OwnWarning $w): array => [$w->mentionId, $w->certain, $w->contextLabel], $w));
    }

    public function testAVagueWarningStaysUncertainAfterNotMineOnAnotherCandidate(): void
    {
        $songs  = $this->m(UpdateMention::CLEARED, 'Home', cats: ['Music'], group: 'Songs', at: self::T - 9 * self::DAY);
        $albums = $this->m(UpdateMention::CLEARED, 'Home', cats: ['Music'], group: 'Albums', at: self::T - 9 * self::DAY);
        $vague  = $this->m(UpdateMention::AT_RISK, 'Home', cats: ['Music']);
        $notMine = [OwnListingsJudge::contextKey($albums)];

        $w = $this->judge($this->listing('Home'), [$songs, $albums, $vague], $notMine);
        self::assertSame([[$vague->id, false]], array_map(static fn(OwnWarning $w): array => [$w->mentionId, $w->certain], $w), 'it could be the Albums one');

        $grouped = $this->m(UpdateMention::AT_RISK, 'Home', cats: ['Music'], group: 'Songs');
        $w       = $this->judge($this->listing('Home'), [$songs, $albums, $grouped], $notMine);
        self::assertSame([[$grouped->id, true]], array_map(static fn(OwnWarning $w): array => [$w->mentionId, $w->certain], $w), "Songs' own warning is certain");
    }

    public function testAnUngroupedMentionWithNoGroupedOnesIsItsOwnContext(): void
    {
        $w = $this->judge($this->listing('Moon'), [
            $this->m(UpdateMention::AT_RISK, 'Moon', cats: ['Movies'], at: self::T - 3 * self::DAY),
            $this->m(UpdateMention::CLEARED, 'Moon', cats: ['Movies']),
        ]);

        self::assertSame([], $w);
    }

    public function testNotMineOnAVagueWarningIgnoresThatPlaceFromThenOn(): void
    {
        $songs  = $this->m(UpdateMention::CLEARED, 'Home', cats: ['Music'], group: 'Songs', at: self::T - 9 * self::DAY);
        $albums = $this->m(UpdateMention::CLEARED, 'Home', cats: ['Music'], group: 'Albums', at: self::T - 9 * self::DAY);
        $vague  = $this->m(UpdateMention::AT_RISK, 'Home', cats: ['Music']);

        $w = $this->judge($this->listing('Home'), [$songs, $albums, $vague]);
        self::assertSame([], $this->judge($this->listing('Home'), [$songs, $albums, $vague], [$w[0]->contextKey]));
    }

    // -----------------------------------------------------------------------
    // Address-linked
    // -----------------------------------------------------------------------

    public function testAnAddressLinkedCurrentEndsWarningsInEveryContext(): void
    {
        $listing = $this->listing('Home', 'https://example.com/home/');

        self::assertSame([], $this->judge($listing, [
            $this->m(UpdateMention::AT_RISK, 'Home', cats: ['Songs'], at: self::T - 9 * self::DAY),
            $this->m(UpdateMention::AT_RISK, 'Home', cats: ['Movies'], at: self::T - 8 * self::DAY),
            $this->m(UpdateMention::TAKEN, 'Home', cats: ['Songs'], link: 'example.com/home'),
        ]));
    }

    public function testAnAddressLinkedWarningAloneIsCertain(): void
    {
        $listing = $this->listing('Home', 'https://example.com/home/');

        foreach ([UpdateMention::AT_RISK, UpdateMention::AVAILABLE] as $status) {
            $w = $this->judge($listing, [$this->m($status, 'Something Else Entirely', link: 'example.com/home')]);
            self::assertCount(1, $w, $status);
            self::assertTrue($w[0]->certain);
        }
    }

    public function testAnAddressLinkedWarningShowsAfterNotMineTookEveryContext(): void
    {
        $listing = $this->listing('Home', 'https://example.com/home/');
        $songs   = $this->m(UpdateMention::AT_RISK, 'Home', cats: ['Songs'], at: self::T - 9 * self::DAY);
        $movies  = $this->m(UpdateMention::AT_RISK, 'Home', cats: ['Movies'], at: self::T - 8 * self::DAY);
        $linked  = $this->m(UpdateMention::AT_RISK, 'Home', cats: ['Songs'], link: 'example.com/home', at: self::T - 20 * self::DAY);

        $w = $this->judge($listing, [$songs, $movies, $linked], [OwnListingsJudge::contextKey($songs), OwnListingsJudge::contextKey($movies)]);

        self::assertSame([[$linked->id, true]], array_map(static fn(OwnWarning $w): array => [$w->mentionId, $w->certain], $w));
    }

    public function testAnAddressLinkedWarningIsCertainBesideTwoContexts(): void
    {
        $listing = $this->listing('Home', 'https://example.com/home/');

        $w = $this->judge($listing, [
            $this->m(UpdateMention::CLEARED, 'Home', cats: ['Songs'], at: self::T - 9 * self::DAY),
            $this->m(UpdateMention::CLEARED, 'Home', cats: ['Movies'], at: self::T - 9 * self::DAY),
            $linked = $this->m(UpdateMention::AT_RISK, 'Home', link: 'example.com/home'),
        ]);

        self::assertSame([[$linked->id, true]], array_map(static fn(OwnWarning $w): array => [$w->mentionId, $w->certain], $w), 'one line, certain');
    }

    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

    /**
     * @param list<ListingMention> $mentions
     * @param list<string>         $notMine
     * @return list<OwnWarning>
     */
    private function judge(CheckedListing $listing, array $mentions, array $notMine = []): array
    {
        return OwnListingsJudge::warnings($listing, $mentions, $notMine);
    }

    private function listing(string $subject, string $url = 'https://example.com/fl/'): CheckedListing
    {
        return new CheckedListing(1, 'My ' . $subject . ' fanlisting', $subject, $url, 'tfl', null);
    }

    /**
     * @param list<string> $cats
     * @param list<string> $spellings
     */
    private function m(
        string $status,
        string $subject,
        array $cats = ['Movies'],
        string $group = '',
        int $at = self::T,
        ?int $post = null,
        string $link = '',
        array $spellings = [],
        string $network = 'tfl',
        ?int $id = null,
        ?string $linkUrl = null,
    ): ListingMention {
        $id   ??= $this->nextId++;
        $post ??= $id + 1000;

        return new ListingMention(
            $id,
            $post,
            $post,
            $network,
            $status,
            $subject,
            $spellings,
            $link,
            $group,
            SubjectName::name($group),
            'Section ' . $id,
            null,
            $cats,
            $at,
            'https://thefanlistings.org/updates/?p=' . $post,
            'Post ' . $post,
            $linkUrl ?? ($link === '' ? '' : 'https://' . $link . '/'),
        );
    }
}
