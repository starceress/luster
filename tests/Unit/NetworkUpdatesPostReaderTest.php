<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Support\NetworkUpdates\FeedReader;
use Luster\Support\NetworkUpdates\PostReading;
use Luster\Support\NetworkUpdates\UpdateMention;
use Luster\Support\NetworkUpdates\UpdatePost;
use Luster\Support\NetworkUpdates\UpdatePostReader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Reading network update posts. The fixtures and the snippets below copy the
 * structures both networks really use (read Dec 1 2026), with made-up subjects.
 */
final class NetworkUpdatesPostReaderTest extends TestCase
{
    private const FIXTURES = __DIR__ . '/fixtures/network-updates/';

    private const AVAILABLE = UpdateMention::AVAILABLE;
    private const AT_RISK   = UpdateMention::AT_RISK;
    private const CLEARED   = UpdateMention::CLEARED;
    private const TAKEN     = UpdateMention::TAKEN;

    // -----------------------------------------------------------------------
    // Whole posts from the fixtures
    // -----------------------------------------------------------------------

    public function testATflCompleteUpdate(): void
    {
        $reading = UpdatePostReader::read($this->fixturePost('tfl', 900101));

        self::assertSame([
            [self::TAKEN, 'Moonlit Harbor (2019)', 'https://fan.example.org/harbor/', '', null],
            [self::TAKEN, 'Paper Lanterns', 'https://www.example.net/lanterns/index.php', '', null],
            [self::TAKEN, 'Glass Orchard, The', 'https://fan.example.org/orchard/', '', null],
            [self::CLEARED, 'Copper Kettle (1998)', '', '', null],
            [self::CLEARED, 'Seven Tides', 'https://fan.example.org/tides/', '', null],
            // Overdue Movies, then its trouble reasons: Velvet Comet again under Dead
            // Link is the same mention, kept once. Their date is Troubled Movies' (a
            // warning with no subjects of its own).
            [self::AT_RISK, 'Velvet Comet', '', '', '2026-11-29'],
            [self::AT_RISK, 'Northbound Train', '', '', '2026-11-29'],
            [self::AT_RISK, 'Silent Meadow', '', '', '2026-11-29'],
            [self::AT_RISK, 'Hollow Pines', '', '', '2026-11-29'],
            // The removal date in the prose that opens the section, the subjects in the next paragraph.
            [self::AT_RISK, 'Amber Road', '', '', '2026-11-23'],
            [self::AT_RISK, 'Lantern Bay (2004)', '', '', '2026-11-23'],
        ], self::summary($reading));
        self::assertSame([], $reading->unrecognised);

        $sections = array_map(static fn(UpdateMention $m): string => $m->section, $reading->mentions);
        self::assertSame('Removed from Troubles: Problem Resolved (not open for applications)', $sections[3]);
        self::assertSame('Overdue Movies (not open for applications)', $sections[5]);
        self::assertSame('Inactivity: 2+ Months', $sections[8]);
    }

    public function testATflOverduePostWithGroupsHeadingsOnTheirOwnAndDatesOnSubjects(): void
    {
        $reading = UpdatePostReader::read($this->fixturePost('tfl', 900102));

        self::assertSame([
            // Pending Removal's date: its listings are the Overdue ones under it.
            [self::AT_RISK, 'Starlit Dungeon', '', 'Computer, Console, & Video Games', '2026-12-01'],
            [self::AT_RISK, 'Pixel Quest: Bramble (Thorn)', '', 'Game Characters', '2026-12-02'],
            [self::AT_RISK, 'Pixel Quest: Fizz', '', 'Game Characters', '2026-12-02'],
            [self::CLEARED, 'Pixel Quest: Pebble', 'https://fan.example.org/pebble/', 'Game Characters', null],
        ], self::summary($reading));
    }

    public function testADateInEmphasisOpeningALine(): void
    {
        $reading = UpdatePostReader::read($this->fixturePost('tfl', 900103));

        self::assertSame([
            [self::AT_RISK, 'Northbound Train', '', '', '2026-12-07'],
            [self::AVAILABLE, 'Hollow Pines', '', '', null],
            [self::AVAILABLE, 'Silent Meadow', '', '', null],
        ], self::summary($reading));
        self::assertSame('Extension Granted (not open for applications)', $reading->mentions[0]->section);
    }

    public function testAnUnderlinedNotOpen(): void
    {
        self::assertSame(
            [[self::TAKEN, 'Quill, Rosalind', 'https://fan.example.org/quill/', '', null]],
            self::summary(UpdatePostReader::read($this->fixturePost('tfl', 900104))),
        );
    }

    public function testASubjectOnTheHeadingLineAndFillerOnAnother(): void
    {
        $reading = UpdatePostReader::read($this->fixturePost('tfl', 900105));

        self::assertSame([[self::AVAILABLE, 'Snow Hare (Mammals: Lagomorphs)', '', '', null]], self::summary($reading));
        self::assertSame('Removed From Overdue: Extension Expired (Open for application):', $reading->mentions[0]->section);
    }

    public function testATaflUpdateWithTheBracketAfterTheBold(): void
    {
        $reading = UpdatePostReader::read($this->fixturePost('tafl', 500201));

        self::assertSame([
            [self::TAKEN, 'Kumo no Ito (Spider Thread): Hoshino Kaede', 'https://anime.example.org/kaede/', '', null],
            [self::AVAILABLE, 'Aozora Gakuen: Mizuki Ren', '', '', null],
            [self::AVAILABLE, 'Hikari Senki: Tachibana, Sora', '', '', null],
        ], self::summary($reading));
        self::assertSame('Closed: (OPEN for application)', $reading->mentions[1]->section);
        self::assertSame([], $reading->unrecognised);
    }

    public function testATaflBareClosedHeadingIsOpenForApplication(): void
    {
        $reading = UpdatePostReader::read($this->fixturePost('tafl', 500202));

        self::assertSame([[self::AVAILABLE, 'Hikari Senki: Sora vs. Ren', '', '', null]], self::summary($reading));
        self::assertSame('Closed', $reading->mentions[0]->section);
        self::assertSame([], $reading->unrecognised);
    }

    public function testATaflRemovalDateWrittenJustBeforeItsHeading(): void
    {
        $reading = UpdatePostReader::read($this->fixturePost('tafl', 500203));

        self::assertSame([
            [self::CLEARED, 'Tsuki no Uta: Yuki', 'https://anime.example.org/yuki/', '', null],
            [self::CLEARED, 'Tsuki no Uta: Rin', 'https://anime.example.org/rin/', '', null],
            [self::AT_RISK, 'Umi no Koe: Nagisa', '', '', '2026-11-29'],
            [self::AT_RISK, 'Yume Kairo: Shiina, Mio', '', '', '2026-11-29'],
            [self::AVAILABLE, 'Tsuki no Uta: Akane', '', '', null],
            // The heading's own date; the removal date above "Pending removals" isn't carried this far.
            [self::AT_RISK, 'Umi no Koe: Kaito', '', '', '2026-12-04'],
            [self::AT_RISK, 'Tsuki no Uta: Haru', '', '', '2026-12-04'],
        ], self::summary($reading));
        self::assertSame('Granted extension (until 4 December 2026): (NOT open for application)', $reading->mentions[5]->section);
    }

    public function testATaflTroublesPostWithOnlyTroubleReasons(): void
    {
        $reading = UpdatePostReader::read($this->fixturePost('tafl', 500204));

        self::assertSame([
            // Under Codes and again under TAFL Link: one mention.
            [self::AT_RISK, 'Umi no Koe: Kaito', '', '', '2026-11-15'],
            [self::AT_RISK, 'Yume Kairo: Shiina, Mio', '', '', '2026-11-15'],
            [self::AT_RISK, 'Tsuki no Uta: Akane', '', '', '2026-11-15'],
        ], self::summary($reading));
        self::assertSame('Codes: Lacking at least 3', $reading->mentions[0]->section);
        self::assertSame([], $reading->unrecognised);
    }

    // -----------------------------------------------------------------------
    // Headings
    // -----------------------------------------------------------------------

    /** @return array<string, array{string, string}> */
    public static function mainHeadings(): array
    {
        return [
            'closed, open'                  => ['Closed Movies (Open for application)', self::AVAILABLE],
            'removed from network, open'    => ['Removed from Network (<span>open</span> for applications)', self::AVAILABLE],
            'removed from troubles, open'   => ['Removed from troubles (OPEN for application)', self::AVAILABLE],
            'removed from overdue, closed'  => ["Removed from Overdue \u{2013} Closed (Open for application)", self::AVAILABLE],
            'extension expired, open'       => ['Removed From Overdue: Extension Expired (Open for application):', self::AVAILABLE],
            'troubled, removed, open'       => ["Troubled Actresses \u{2013} Removed from Network (OPEN for application)", self::AVAILABLE],
            'bare closed'                   => ['Closed', self::AVAILABLE],
            'bare closed with a colon'      => ['Closed:', self::AVAILABLE],
            'removed from troubles'         => ['Removed from Troubles (Not open for application)', self::CLEARED],
            'problem resolved'              => ["Removed from Troubles \u{2013} Problem resolved", self::CLEARED],
            'moved'                         => ["Removed from Troubles \u{2013} Moved", self::CLEARED],
            'removed from overdue'          => ['Overdue: Removed from Overdue (NOT open for application)', self::CLEARED],
            'overdue'                       => ['Overdue', self::AT_RISK],
            'temporary layouts'             => ['Overdue Movies: Temporary Layouts', self::AT_RISK],
            'troubled'                      => ['Troubled Movies (<u>not open</u> for application)', self::AT_RISK],
            'pending removals'              => ['Pending removals', self::AT_RISK],
            'troubles pending removal'      => ["Troubles \u{2013} Pending Removal (Not open for application)", self::AT_RISK],
            'granted extension'             => ['Granted extension (until 27 November 2026)', self::AT_RISK],
            'extension granted'             => ["Movies \u{2013} Extension Granted", self::AT_RISK],
            'extensions granted'            => ['Extensions Granted', self::AT_RISK],
            'report forms'                  => ['Movies Report Forms', self::AT_RISK],
            'report/contact forms'          => ['Report/Contact Forms', self::AT_RISK],
            'finished'                      => ['Finished Movies', self::TAKEN],
            'finished, not open'            => ['Finished Actors (NOT OPEN for application)', self::TAKEN],
            'updated'                       => ['Updated Movies', self::TAKEN],
            'moved/updated'                 => ['Moved/updated Movies', self::TAKEN],
            'updated/moved'                 => ['Updated/Moved Movies', self::TAKEN],
            'upcoming'                      => ['Upcoming Places', self::TAKEN],
        ];
    }

    #[DataProvider('mainHeadings')]
    public function testEveryMainHeading(string $heading, string $status): void
    {
        $reading = UpdatePostReader::read(self::post("<p><strong>{$heading}</strong><br />\nExample Subject</p>"));

        self::assertCount(1, $reading->mentions, $heading);
        self::assertSame($status, $reading->mentions[0]->status, $heading);
        self::assertSame('Example Subject', $reading->mentions[0]->subject, $heading);
        self::assertSame([], $reading->unrecognised);
    }

    /** @return array<string, array{string}> */
    public static function troubleReasons(): array
    {
        return [
            'inactivity'       => ['Inactivity: 2+ Months'],
            'dead link'        => ['Dead Link'],
            'codes'            => ['Codes: Lacking at least 3'],
            'navigation'       => ['Navigation: Script Errors'],
            'tfl link'         => ['TFL Link: Linking Incorrect URL'],
            'tafl link'        => ['TAFL Link: Linking Incorrect URL'],
            'temporary layout' => ['Temporary Layout'],
        ];
    }

    #[DataProvider('troubleReasons')]
    public function testATroubleReasonTakesTheStatusOfTheMainHeadingAboveIt(string $reason): void
    {
        $troubled = UpdatePostReader::read(self::post(
            "<p><strong>Troubled Movies</strong><br />First Subject</p><p><strong>{$reason}<br /></strong>Example Subject</p>",
        ));
        $cleared = UpdatePostReader::read(self::post(
            "<p><strong>Removed from Troubles (Not open for application)</strong></p><p><strong>{$reason}</strong><br />Example Subject</p>",
        ));

        self::assertSame([self::AT_RISK, 'Example Subject', '', '', null], self::summary($troubled)[1]);
        self::assertSame([[self::CLEARED, 'Example Subject', '', '', null]], self::summary($cleared));
    }

    public function testATroubleReasonGetsTheDateOfTheMainHeadingAboveIt(): void
    {
        $reading = UpdatePostReader::read(self::post(
            '<p><strong>Troubled Movies</strong><br />The following fanlistings are scheduled for removal on <strong>November 29, 2026</strong>.</p>'
            . '<p><strong>Dead Link</strong><br />Example Subject</p>',
        ));

        self::assertSame([[self::AT_RISK, 'Example Subject', '', '', '2026-11-29']], self::summary($reading));
    }

    public function testATroubleReasonWithNothingAboveItOutsideATroublesPostIsUnknown(): void
    {
        $reading = UpdatePostReader::read(self::post('<p><strong>Dead Link</strong><br />Example Subject</p>', 'Movies: F/U/C/O'));

        self::assertSame([], $reading->mentions);
        self::assertSame(['Dead Link'], $reading->unrecognised);
    }

    public function testAnUnknownHeadingIsReportedItsLinesSkippedAndItEndsTheHeadingAbove(): void
    {
        $html = '<p><strong>Overdue Movies</strong><br />First Subject</p>'
            . '<p><strong>Adopted Series</strong><br />Second Subject; Third Subject</p>'
            . '<p>Fourth Subject</p>'
            . '<p><strong>Dead Link</strong><br />Fifth Subject</p>'
            . '<p><strong>Finished Movies</strong><br />Sixth Subject</p>';

        $plain = UpdatePostReader::read(self::post($html, 'Movies: F/U/C/O'));
        self::assertSame([
            [self::AT_RISK, 'First Subject', '', '', null],
            [self::TAKEN, 'Sixth Subject', '', '', null],
        ], self::summary($plain), 'nothing under the unknown heading, and the reason after it is never "overdue"');
        self::assertSame(['Adopted Series', 'Dead Link'], $plain->unrecognised);

        $troubles = UpdatePostReader::read(self::post($html, 'Movies: Troubles'));
        self::assertSame([self::AT_RISK, 'Fifth Subject', '', '', null], self::summary($troubles)[1], 'at risk from the post title, not from before');
        self::assertSame(['Adopted Series'], $troubles->unrecognised);
    }

    public function testClosedButNotOpenIsNeverGuessed(): void
    {
        $reading = UpdatePostReader::read(self::post('<p><strong>Closed (NOT open for application)</strong><br />Example Subject</p>'));

        self::assertSame([], $reading->mentions);
        self::assertSame(['Closed (NOT open for application)'], $reading->unrecognised);
    }

    /** @return array<string, array{string}> */
    public static function closedButNotBare(): array
    {
        return [
            'not open in brackets'       => ['Closed (not open)'],
            'applications are not open'  => ['Closed (applications are not open)'],
            'not open after a colon'     => ['Closed: not open'],
            'no applications'            => ["Closed \u{2013} no applications"],
            'words with not'             => ['Closed and not open yet'],
        ];
    }

    #[DataProvider('closedButNotBare')]
    public function testOnlyABareClosedIsOpenForApplication(string $heading): void
    {
        $reading = UpdatePostReader::read(self::post("<p><strong>{$heading}</strong><br />Example</p>"));

        self::assertSame([], $reading->mentions, $heading);
        self::assertSame([$heading], $reading->unrecognised);
    }

    /** @return array<string, array{string, string}> */
    public static function bracketsAfterTheBold(): array
    {
        return [
            'not open'                => ['<b>Closed</b> (not open)', 'Closed (not open)'],
            'italic NOT'              => ['<b>Closed</b> (<i>NOT</i> open)', 'Closed (NOT open)'],
            'applications are closed' => ['<b>Closed:</b> (applications not taken)', 'Closed: (applications not taken)'],
            'colon outside the bold'  => ['<b>Closed</b>: (<i>NOT</i> open for application)', 'Closed (NOT open for application)'],
            'dash outside the bold'   => ["<b>Closed</b> \u{2013} (not open)", 'Closed (not open)'],
        ];
    }

    public function testAnOpeningBracketAfterAColonOutsideTheBoldCounts(): void
    {
        $reading = UpdatePostReader::read(self::post(
            '<p><b>Removed from Troubles</b>: (<i>OPEN</i> for application)<br />Example</p>',
        ));

        self::assertSame([[self::AVAILABLE, 'Example', '', '', null]], self::summary($reading));
        self::assertSame('Removed from Troubles (OPEN for application)', $reading->mentions[0]->section);
    }

    #[DataProvider('bracketsAfterTheBold')]
    public function testABracketAboutOpeningAfterTheBoldStaysWithTheHeading(string $line, string $heading): void
    {
        $reading = UpdatePostReader::read(self::post("<p>{$line}<br />Example</p>"));

        self::assertSame([], $reading->mentions, 'neither a false opening nor the bracket as a subject');
        self::assertSame([$heading], $reading->unrecognised);
    }

    public function testClosedFollowedByItsCategoryIsBare(): void
    {
        $reading = UpdatePostReader::read(self::post('<p><strong>Closed Movies</strong><br />Example</p>'));

        self::assertSame([[self::AVAILABLE, 'Example', '', '', null]], self::summary($reading));
    }

    public function testAHeadingElementIsAHeadingToo(): void
    {
        $reading = UpdatePostReader::read(self::post('<h3>Closed Movies</h3><p>Example Subject</p>'));

        self::assertSame([[self::AVAILABLE, 'Example Subject', '', '', null]], self::summary($reading));
    }

    public function testBoldThatDoesNotOpenALineIsNotAHeading(): void
    {
        $reading = UpdatePostReader::read(self::post(
            '<p><strong>Overdue</strong><br />Example Subject; Second <strong>Subject</strong></p>',
        ));

        self::assertSame([
            [self::AT_RISK, 'Example Subject', '', '', null],
            [self::AT_RISK, 'Second Subject', '', '', null],
        ], self::summary($reading));
    }

    // -----------------------------------------------------------------------
    // Lines that aren't subjects
    // -----------------------------------------------------------------------

    public function testFillerAndProseAreNotSubjects(): void
    {
        $reading = UpdatePostReader::read(self::post(
            '<p><strong>Overdue</strong><br />No overdue fanlistings.<br />None.<br />None since the last update.</p>'
            . '<p>One report form will be processed in the upcoming troubles update.</p>'
            . '<p>Please reply to the troubles email</p>'
            . '<p>If your fanlisting is listed, fix it</p>'
            . '<p>There are no overdue sites at this time.</p>'
            . '<p>' . str_repeat('Long ', 25) . 'Name</p>',
        ));

        self::assertSame([], $reading->mentions);
    }

    public function testSubjectsBeforeAnyHeadingAreNotRead(): void
    {
        $reading = UpdatePostReader::read(self::post('<p>Stray Subject</p><p><strong>Finished Movies</strong><br />Example Subject</p>'));

        self::assertSame([[self::TAKEN, 'Example Subject', '', '', null]], self::summary($reading));
    }

    public function testEmptyItemsAndScriptsAreIgnored(): void
    {
        $reading = UpdatePostReader::read(self::post(
            '<p><strong>Finished Movies</strong><br />Example Subject; ; Second Subject;</p><script>Third; Fourth</script><style>p{}</style>',
        ));

        self::assertSame([
            [self::TAKEN, 'Example Subject', '', '', null],
            [self::TAKEN, 'Second Subject', '', '', null],
        ], self::summary($reading));
        self::assertSame([], UpdatePostReader::read(self::post(''))->mentions);
    }

    // -----------------------------------------------------------------------
    // Two listings, one name
    // -----------------------------------------------------------------------

    public function testOneNameWithTwoLinksIsTwoMentions(): void
    {
        $reading = UpdatePostReader::read(self::post(
            '<p><strong>Closed Movies (open for applications)</strong><br />'
            . '<a href="https://one.example.org/">Example</a>; <a href="https://two.example.org/">Example</a></p>',
        ));

        self::assertCount(2, $reading->mentions);
    }

    public function testOneNameUnderTwoGroupsIsTwoMentions(): void
    {
        $reading = UpdatePostReader::read(self::post(
            '<p><strong>Overdue</strong></p><p><i>Films</i><br />Example</p><p><i>Songs</i><br />Example</p>',
        ));

        self::assertSame([
            [self::AT_RISK, 'Example', '', 'Films', null],
            [self::AT_RISK, 'Example', '', 'Songs', null],
        ], self::summary($reading));
    }

    public function testAGroupLabelEndsAtTheNextHeading(): void
    {
        $reading = UpdatePostReader::read(self::post(
            '<p><strong>Overdue</strong></p><p><i>Films</i><br />Example</p><p><strong>Finished Movies</strong><br />Other</p>',
        ));

        self::assertSame([
            [self::AT_RISK, 'Example', '', 'Films', null],
            [self::TAKEN, 'Other', '', '', null],
        ], self::summary($reading));
    }

    public function testTheSameListingUnderTwoReasonsKeepsTheEarlierDate(): void
    {
        $reading = UpdatePostReader::read(self::post(
            '<p><strong>Codes: Lacking at least 3</strong><br />Example (Dec 5th)</p>'
            . '<p><strong>Dead Link</strong><br />Example (Dec 3rd); Other</p>',
            'Movies: Troubles',
        ));

        self::assertSame([
            [self::AT_RISK, 'Example', '', '', '2026-12-03'],
            [self::AT_RISK, 'Other', '', '', null],
        ], self::summary($reading));
    }

    // -----------------------------------------------------------------------
    // Dates
    // -----------------------------------------------------------------------

    public function testTheNearestDateWins(): void
    {
        $html = '<p>Owners of the fanlistings below have until 25 November 2026 to fix them.</p>'
            . '<p><strong>Pending Removal</strong><br />The following are scheduled for removal on November 24, 2026.</p>'
            . '<p>Section Subject; Own Subject (Nov 30th)</p>'
            . '<p><strong>Granted extension (until 27 November 2026)</strong><br />Heading Subject</p>'
            . '<p><strong>Overdue</strong><br />Intro Subject</p>'
            . '<p><strong>Finished Movies</strong><br />Taken Subject</p>';

        self::assertSame([
            [self::AT_RISK, 'Section Subject', '', '', '2026-11-24'],
            [self::AT_RISK, 'Own Subject', '', '', '2026-11-30'],
            [self::AT_RISK, 'Heading Subject', '', '', '2026-11-27'],
            [self::AT_RISK, 'Intro Subject', '', '', '2026-11-25'],
            [self::TAKEN, 'Taken Subject', '', '', null],
        ], self::summary(UpdatePostReader::read(self::post($html))));
    }

    public function testAWarningsDateCoversTheListingsUnderTheHeadingsAfterIt(): void
    {
        $reading = UpdatePostReader::read(self::post(
            '<p><strong>Pending Removal</strong><br />The following fanlistings are scheduled for removal on December 1, 2026.</p>'
            . '<p><strong>Overdue</strong><br />First</p>'
            . '<p><strong>Dead Link</strong><br />Second</p>'
            . '<p><strong>Extensions Granted</strong><br />Third</p>'
            . '<p><strong>Overdue Movies: Temporary Layouts</strong><br />Fourth</p>'
            . '<p><strong>Removed from Troubles (Not open for application)</strong><br />Fifth</p>'
            . '<p><strong>Overdue</strong><br />Sixth</p>',
        ));

        self::assertSame([
            [self::AT_RISK, 'First', '', '', '2026-12-01'],
            [self::AT_RISK, 'Second', '', '', '2026-12-01'],
            [self::AT_RISK, 'Third', '', '', null],          // an extension has its own end date
            [self::AT_RISK, 'Fourth', '', '', '2026-12-01'],
            [self::CLEARED, 'Fifth', '', '', null],
            [self::AT_RISK, 'Sixth', '', '', null],          // safe again in between: the warning is over
        ], self::summary($reading));
    }

    public function testAnEmptyExtensionIsNoWarningForTheListsAfterIt(): void
    {
        $reading = UpdatePostReader::read(self::post(
            '<p><b>Extensions Granted (until 5 December 2026)</b><br />None.</p><p><b>Overdue</b><br />Example</p>',
        ));

        self::assertSame([[self::AT_RISK, 'Example', '', '', null]], self::summary($reading));
    }

    public function testAForwardDateAfterAnEmptyListCarriesToTheNextHeading(): void
    {
        $reading = UpdatePostReader::read(self::post(
            '<p><b>Removed from Troubles</b> (<i>NOT</i> open for application)<br />None.</p>'
            . '<p>The following fanlistings are scheduled for removal on 5 December 2026.</p>'
            . '<p><b>Pending removals</b> (<i>NOT</i> open for application)<br />Example</p>',
        ));

        self::assertSame([[self::AT_RISK, 'Example', '', '', '2026-12-05']], self::summary($reading));
    }

    public function testAnUnknownHeadingEndsAWarning(): void
    {
        $reading = UpdatePostReader::read(self::post(
            '<p><strong>Pending Removal</strong><br />The following fanlistings are scheduled for removal on December 1, 2026.</p>'
            . '<p><strong>Adopted Series</strong><br />Skipped</p>'
            . '<p><strong>Overdue</strong><br />First</p>',
        ));

        self::assertSame([[self::AT_RISK, 'First', '', '', null]], self::summary($reading));
    }

    public function testADateAboutTheListingsAboveStaysWithThem(): void
    {
        $reading = UpdatePostReader::read(self::post(
            '<p><strong>Pending removals</strong><br />First</p>'
            . '<p>Owners of the above fanlistings have until 5 December 2026 to fix them.</p>'
            . '<p><strong>Granted extension</strong><br />Second</p>',
        ));

        self::assertSame([
            [self::AT_RISK, 'First', '', '', '2026-12-05'],
            [self::AT_RISK, 'Second', '', '', null],
        ], self::summary($reading));
    }

    public function testADateThatDoesNotSayWhichListingsAfterSubjectsIsLeftOut(): void
    {
        $reading = UpdatePostReader::read(self::post(
            '<p><strong>Pending removals</strong><br />First</p>'
            . '<p>Removals will be processed on 5 December 2026 as usual.</p>'
            . '<p><strong>Overdue</strong><br />Second</p>',
        ));

        self::assertSame([
            [self::AT_RISK, 'First', '', '', null],
            [self::AT_RISK, 'Second', '', '', null],
        ], self::summary($reading));
    }

    public function testAnEmphasisDateNeedsItsColonAndAnAtRiskSection(): void
    {
        $reading = UpdatePostReader::read(self::post(
            '<p><strong>Overdue</strong><br /><em>December 5th</em> Memories<br /><em>Dec 6th</em>: Kept</p>'
            . '<p><strong>Finished Movies</strong><br /><em>December 5th</em><br /><em>Dec 6th</em>: Song</p>',
        ));

        self::assertSame([
            [self::AT_RISK, 'December 5th Memories', '', '', null],
            [self::AT_RISK, 'Kept', '', '', '2026-12-06'],
            [self::TAKEN, 'December 5th', '', '', null],
            [self::TAKEN, 'Dec 6th: Song', '', '', null],
        ], self::summary($reading));
    }

    public function testAYearlessDateUpToAMonthBeforeThePostIsThisYears(): void
    {
        $reading = UpdatePostReader::read(self::post(
            '<p><strong>Extensions Granted</strong><br />First (Dec 1st); Second (Nov 1st); Third (Oct 31st)</p>',
            'Movies: Overdue',
            ['Movies'],
            '2026-12-02 10:00:00 UTC',
        ));

        self::assertSame(['2026-12-01', '2026-11-01', '2027-10-31'], array_map(static fn($m) => $m->deadline, $reading->mentions));
    }

    public function testAYearlessDateJustBeforeNewYearIsLastYearsInAJanuaryPost(): void
    {
        $reading = UpdatePostReader::read(self::post(
            '<p><b>Extensions Granted</b><br />First (Dec 30th); Second (Jan 3rd)<br /><em>December 31st</em>: Third</p>',
            'Games: Overdue',
            ['Games'],
            '2027-01-02 10:00:00 UTC',
        ));

        self::assertSame(
            ['2026-12-30', '2027-01-03', '2026-12-31'],
            array_map(static fn($m) => $m->deadline, $reading->mentions),
        );
    }

    /** @return array<string, array{string, string}> */
    public static function dateShapes(): array
    {
        return [
            'month day, year'       => ['November 21, 2026', '2026-11-21'],
            'day month year'        => ['21 November 2026', '2026-11-21'],
            'ordinal day'           => ['21st November 2026', '2026-11-21'],
            'tomorrow, then a date' => ['tomorrow, 21 November 2026', '2026-11-21'],
            'short month'           => ['Nov 21, 2026', '2026-11-21'],
            'short month first day' => ['07 Dec 2026', '2026-12-07'],
            'ordinal month first'   => ['December 1st, 2026', '2026-12-01'],
            'sept'                  => ['Sept 3, 2027', '2027-09-03'],
        ];
    }

    #[DataProvider('dateShapes')]
    public function testEveryDateShape(string $written, string $date): void
    {
        $reading = UpdatePostReader::read(self::post(
            "<p><strong>Pending Removal</strong><br />The following fanlistings are scheduled for removal {$written}. Please fix them.</p><p>Example</p>",
        ));

        self::assertSame($date, $reading->mentions[0]->deadline, $written);
    }

    public function testADateLongBeforeThePostIsATypoAndIgnored(): void
    {
        $reading = UpdatePostReader::read(self::post(
            '<p><strong>Pending removals</strong><br />The following fanlistings are scheduled for removal on November 27, 2025.</p><p>Example</p>',
        ));

        self::assertNull($reading->mentions[0]->deadline);
    }

    public function testADateWithoutAYearMoreThanAMonthBeforeThePostIsNextYears(): void
    {
        $reading = UpdatePostReader::read(self::post(
            '<p><strong>Extensions Granted</strong><br />First (Jan 3rd); Second (Dec 30th); Third (Nov 1st)</p>',
            'Games: Overdue',
            ['Games'],
            '2026-12-28 10:00:00 UTC',
        ));

        self::assertSame(['2027-01-03', '2026-12-30', '2027-11-01'], array_map(static fn($m) => $m->deadline, $reading->mentions));
        self::assertSame(['First', 'Second', 'Third'], array_map(static fn($m) => $m->subject, $reading->mentions));
    }

    public function testABracketThatIsNotADateStaysInTheName(): void
    {
        $reading = UpdatePostReader::read(self::post(
            '<p><strong>Overdue</strong><br />Example (1984); Example (Purin) (Dec 2nd); Example (May Queen)</p>'
            . '<p><strong>Finished Movies</strong><br />Song (June 1st)</p>',
        ));

        self::assertSame([
            [self::AT_RISK, 'Example (1984)', '', '', null],
            [self::AT_RISK, 'Example (Purin)', '', '', '2026-12-02'],
            [self::AT_RISK, 'Example (May Queen)', '', '', null],
            [self::TAKEN, 'Song (June 1st)', '', '', null],
        ], self::summary($reading), 'a date only comes off an at-risk subject');
    }

    // -----------------------------------------------------------------------
    // The read hash
    // -----------------------------------------------------------------------

    public function testTheReadHashChangesWithTheTitleTheCategoriesAndTheBody(): void
    {
        $post = self::post('<p>Body</p>', 'Title', ['Actors']);
        $hash = UpdatePostReader::readHash($post);

        self::assertSame($hash, UpdatePostReader::readHash(self::post('<p>Body</p>', 'Title', ['Actors'])));
        self::assertNotSame($hash, UpdatePostReader::readHash(self::post('<p>Body</p>', 'Title: Troubles', ['Actors'])));
        self::assertNotSame($hash, UpdatePostReader::readHash(self::post('<p>Body</p>', 'Title', ['Albums'])));
        self::assertNotSame($hash, UpdatePostReader::readHash(self::post('<p>Body!</p>', 'Title', ['Actors'])));
        self::assertNotSame(
            $hash,
            UpdatePostReader::readHash(self::post('<p>Body</p>', 'Title', ['Actors'], '2026-11-23 20:10:46 UTC')),
            'the publish time changes how dates are read',
        );
        self::assertSame(64, strlen($hash));
        self::assertSame(64, strlen(UpdatePostReader::readHash(self::post("\xff\xfe broken", 'Title', []))));
    }

    // -----------------------------------------------------------------------

    /** @param list<string> $categories */
    private static function post(
        string $html,
        string $title = 'Movies: F/U/C/O/T',
        array $categories = ['Movies'],
        string $published = '2026-11-22 20:10:46 UTC',
    ): UpdatePost {
        return new UpdatePost('tfl', 1, $title, 'https://thefanlistings.org/updates/?p=1', (int) strtotime($published), $categories, $html);
    }

    private function fixturePost(string $network, int $postId): UpdatePost
    {
        $page = FeedReader::parse($network, (string) file_get_contents(self::FIXTURES . $network . '-page.xml'));
        foreach ($page->posts as $post) {
            if ($post->postId === $postId) {
                return $post;
            }
        }

        self::fail("No post {$postId} in the {$network} fixture.");
    }

    /** @return list<array{string, string, string, string, ?string}> */
    private static function summary(PostReading $reading): array
    {
        return array_map(
            static fn(UpdateMention $m): array => [$m->status, $m->subject, $m->link, $m->group, $m->deadline],
            $reading->mentions,
        );
    }
}
