<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Import\FanaticallyDispositions;
use Luster\Import\ImportFailure;
use Luster\Import\ImportReport;
use Luster\Import\ImportResult;
use PHPUnit\Framework\TestCase;

/**
 * A saved import report (format 1): what it keeps, what it refuses to read, how it
 * fits the 2 MB budget, and which outcome a result gives.
 */
final class ImportReportTest extends TestCase
{
    /** @return array<string,mixed> */
    private static function header(): array
    {
        return ImportReport::header(
            'fanatically', 'Fanatically', 3, 'star', 'sql_file', ['Listings', 'Members'], 'overwrite', 'auto',
            ['server_path', 'web_address'], '2026-11-27T10:00:00Z',
        );
    }

    private static function fullResult(): ImportResult
    {
        return new ImportResult(
            [
                ['type' => 'Owned Listings', 'imported' => 3, 'skipped' => 2, 'created' => 2, 'updated' => 1, 'unchanged' => 1, 'not_imported' => 1,
                 'warnings' => ['Source ID abc123'], 'errors' => ["Listing 'Moon': it couldn't be saved"],
                 'skipped_items' => [['label' => 'Stars', 'reason' => 'Not imported, see the note above']],
                 // A step's own working keys don't survive the trip.
                 'image_copied' => 4, 'image_skipped' => 0, 'image_errors' => []],
                ['type' => 'Codes', 'imported' => 1, 'skipped' => 0, 'warnings' => [], 'errors' => [], 'skipped_items' => [],
                 'missing_images' => ['Moonlight: moon-a.png (code #41)']],
            ],
            [
                ['type' => 'Images (listings)', 'copied' => 2, 'skipped' => 1, 'errors' => ['a picture error'],
                 'missing_images' => ["Listing 'Moon': moon.png wasn't found"], 'missing_advice' => 'Upload them again.',
                 'already' => 1, 'kept' => 0, 'replaced_images' => ["Listing 'Sun'"]],
            ],
            1.5,
            'fanatically_1x',
            ImportResult::STOPPED,
            ['source_key' => 'abc123', 'fanatically_version' => ['state' => 'stamped', 'value' => '1.2.3'],
             'parts' => ['kim' => 'present', 'wishlist' => 'absent', 'adoption' => 'unreadable']],
            [
                ['id' => 1, 'title' => 'Moon', 'luster_id' => 12, 'outcome' => 'new', 'reason' => ''],
                ['id' => 2, 'title' => 'Stars', 'luster_id' => null, 'outcome' => 'not_imported', 'reason' => "Luster can't tell where it belongs"],
            ],
        );
    }

    private static function fullReport(): ImportReport
    {
        return new ImportReport(self::header(), ImportReport::STOPPED, self::fullResult(), '', FanaticallyDispositions::all());
    }

    public function testAReportReadsBackAsItWasSaved(): void
    {
        $report = self::fullReport();

        $again = ImportReport::fromJson($report->encode());

        self::assertSame($report->toArray(), $again->toArray());
        self::assertSame(ImportReport::STOPPED, $again->outcome);
        self::assertSame(ImportResult::STOPPED, $again->result?->stop);
        self::assertSame('abc123', $again->sourceKey());
        self::assertSame(1.5, $again->result?->duration);
        self::assertTrue(ImportResult::hasFourCounts($again->result->rows[0]));
        self::assertArrayNotHasKey('image_copied', $again->result->rows[0], "a step's working keys aren't kept");
        self::assertSame(['Moonlight: moon-a.png (code #41)'], $again->result->rows[1]['missing_images']);
        self::assertSame(["Listing 'Sun'"], $again->result->imageRows[0]['replaced_images']);
        self::assertSame(self::fullResult()->toText(), $again->result->toText(), 'the text report is the same after the trip');
    }

    public function testAFinishedReportReadsBackAsItWasSavedToo(): void
    {
        $report = self::fullReport()->finishedAt('2026-11-27T10:05:00Z');

        self::assertSame($report->toArray(), ImportReport::fromJson($report->encode())->toArray());
        self::assertSame('2026-11-27T10:05:00Z', $report->header['finished']);
    }

    public function testAFailedRunKeepsItsErrorAndNoResult(): void
    {
        $report = new ImportReport(self::header(), ImportReport::FAILED, null, 'A database error, SQLSTATE 42S02; reference ABC123 in your server\'s PHP error log');

        $again = ImportReport::fromJson($report->encode());

        self::assertNull($again->result);
        self::assertSame($report->error, $again->error);
        self::assertSame([], $again->dispositions);
    }

    /** @return array<string, array{0: \Closure(array<string,mixed>): array<string,mixed>}> */
    public static function damage(): array
    {
        return [
            'another format'              => [static fn(array $d): array => ['format' => 2] + $d],
            'no format'                   => [static function (array $d): array { unset($d['format']); return $d; }],
            'an unknown outcome'          => [static fn(array $d): array => ['outcome' => 'done'] + $d],
            'no header'                   => [static function (array $d): array { unset($d['header']); return $d; }],
            'a header with no source'     => [static function (array $d): array { unset($d['header']['source']); return $d; }],
            'a number for the admin'      => [static function (array $d): array { $d['header']['admin'] = 7; return $d; }],
            'steps that are not a list'   => [static function (array $d): array { $d['header']['steps'] = ['a' => 'b']; return $d; }],
            'a count as text'             => [static function (array $d): array { $d['result']['rows'][0]['imported'] = '3'; return $d; }],
            'a negative count'            => [static function (array $d): array { $d['result']['rows'][0]['skipped'] = -1; return $d; }],
            'errors as a number'          => [static function (array $d): array { $d['result']['rows'][1]['errors'] = 2; return $d; }],
            'a warning that is a number'  => [static function (array $d): array { $d['result']['rows'][0]['warnings'] = [5]; return $d; }],
            'a row with no type'          => [static function (array $d): array { unset($d['result']['rows'][0]['type']); return $d; }],
            'three of the four counts'    => [static function (array $d): array { unset($d['result']['rows'][0]['unchanged']); return $d; }],
            'a skipped item with no reason' => [static function (array $d): array { unset($d['result']['rows'][0]['skipped_items'][0]['reason']); return $d; }],
            'a cut of a list it lacks'    => [static function (array $d): array { $d['result']['rows'][0]['cut'] = ['replaced_images' => 3]; return $d; }],
            'a cut of nothing'            => [static function (array $d): array { $d['result']['rows'][0]['cut'] = ['errors' => 0]; return $d; }],
            'an unknown stop'             => [static function (array $d): array { $d['result']['stop'] = 'paused'; return $d; }],
            'a duration as text'          => [static function (array $d): array { $d['result']['duration'] = '1.5'; return $d; }],
            'an unknown map outcome'      => [static function (array $d): array { $d['result']['listing_map'][0]['outcome'] = 'moved'; return $d; }],
            'a map Luster ID as text'     => [static function (array $d): array { $d['result']['listing_map'][0]['luster_id'] = '12'; return $d; }],
            'an unknown part state'       => [static function (array $d): array { $d['result']['source_info']['parts']['kim'] = 'maybe'; return $d; }],
            'an unknown version state'    => [static function (array $d): array { $d['result']['source_info']['fanatically_version']['state'] = 'old'; return $d; }],
            'an unknown disposition'      => [static function (array $d): array { $d['dispositions'][0]['state'] = 'lost'; return $d; }],
            'rows that are a map'         => [static function (array $d): array { $d['result']['rows'] = ['first' => $d['result']['rows'][0]]; return $d; }],
            'a header that is a list'     => [static fn(array $d): array => ['header' => ['fanatically']] + $d],
            // An optional list is only "none" when it isn't there: null is damage.
            'picture rows that are null'  => [static function (array $d): array { $d['result']['image_rows'] = null; return $d; }],
            'a listing map that is null'  => [static function (array $d): array { $d['result']['listing_map'] = null; return $d; }],
            'source info that is null'    => [static function (array $d): array { $d['result']['source_info'] = null; return $d; }],
            'skipped items that are null' => [static function (array $d): array { $d['result']['rows'][0]['skipped_items'] = null; return $d; }],
            'dispositions that are null'  => [static function (array $d): array { $d['dispositions'] = null; return $d; }],
        ];
    }

    /**
     * @dataProvider damage
     * @param \Closure(array<string,mixed>): array<string,mixed> $damage
     */
    public function testADamagedReportIsRefusedNotGuessedAt(\Closure $damage): void
    {
        $data = $damage(self::fullReport()->toArray());

        try {
            ImportReport::fromArray($data);
            self::fail('A damaged report was read.');
        } catch (ImportFailure $e) {
            self::assertSame(ImportResult::UNREADABLE, $e->getMessage());
        }

        $this->expectException(ImportFailure::class);
        ImportReport::fromJson(json_encode($data, JSON_THROW_ON_ERROR));
    }

    public function testTextThatIsNotJsonIsRefused(): void
    {
        $this->expectException(ImportFailure::class);
        $this->expectExceptionMessage(ImportResult::UNREADABLE);
        ImportReport::fromJson('O:8:"stdClass":0:{}');
    }

    public function testAFieldAddedLaterIsIgnoredAndAMissingOptionalOneIsFine(): void
    {
        $data = self::fullReport()->toArray();
        $data['header']['something_new'] = ['x' => 1];
        $data['result']['rows'][0]['later_count'] = 4;
        unset($data['result']['listing_map_cut'], $data['result']['source_info'], $data['dispositions'], $data['header']['admin']);

        $report = ImportReport::fromArray($data);

        self::assertSame([], $report->result?->sourceInfo);
        self::assertSame('', $report->header['admin']);
        self::assertArrayNotHasKey('something_new', $report->header);
    }

    public function testBadUtf8FromAnOldSiteDoesNotStopTheReportBeingSaved(): void
    {
        $result = new ImportResult([['type' => 'Members', 'imported' => 1, 'skipped' => 0, 'warnings' => ["Caf\xE9 listing"],
            'errors' => [], 'skipped_items' => []]], [], 0.0, 'fanatically_1x');

        $again = ImportReport::fromJson((new ImportReport(self::header(), ImportReport::FINISHED, $result))->encode());

        self::assertSame("Caf\u{FFFD} listing", $again->result?->rows[0]['warnings'][0]);
        self::assertSame(0.0, $again->result->duration);
    }

    /** A report whose lists hold far more than the budget allows. */
    private static function bigResult(int $items, int $width): ImportResult
    {
        $text = static fn(string $what, int $i): string => $what . ' #' . $i . ' ' . str_repeat('x', $width);
        $list = static fn(string $what): array => array_map(static fn(int $i): string => $text($what, $i), range(1, $items));

        return new ImportResult(
            [
                ['type' => 'Members', 'imported' => 900, 'skipped' => 800, 'created' => 500, 'updated' => 400, 'unchanged' => 300, 'not_imported' => 500,
                 'warnings' => $list('note'), 'errors' => $list('error'),
                 'skipped_items' => array_map(static fn(string $l): array => ['label' => $l, 'reason' => 'No email address'], $list('member')),
                 'missing_images' => $list('code')],
                ['type' => 'KIM List', 'imported' => 1, 'skipped' => 0, 'warnings' => ['short'], 'errors' => [], 'skipped_items' => []],
            ],
            [['type' => 'Images (codes)', 'copied' => 70, 'skipped' => 60, 'errors' => $list('picture error'),
              'missing_images' => $list('picture'), 'replaced_images' => $list('replaced'), 'missing_advice' => 'Upload them again.']],
            9.25,
            'fanatically_1x',
            null,
            ['source_key' => 'abc123'],
            array_map(static fn(int $i): array => ['id' => $i, 'title' => $text('listing', $i), 'luster_id' => $i + 100, 'outcome' => 'new', 'reason' => ''], range(1, $items)),
        );
    }

    public function testABigReportIsCutToTheBudgetAndKeepsEveryCount(): void
    {
        $result = self::bigResult(400, 200);
        $report = new ImportReport(self::header(), ImportReport::ERRORS, $result);
        $budget = 64 * 1024;
        self::assertGreaterThan($budget * 10, strlen(json_encode($report->toArray(), JSON_THROW_ON_ERROR)));

        $json  = $report->encode($budget);
        $again = ImportReport::fromJson($json);

        self::assertLessThanOrEqual($budget, strlen($json));

        // Counts and totals are never cut.
        $row = $again->result->rows[0];
        foreach (['imported', 'skipped', 'created', 'updated', 'unchanged', 'not_imported'] as $count) {
            self::assertSame($result->rows[0][$count], $row[$count], $count);
        }
        self::assertSame($result->totalImported(), $again->result->totalImported());
        self::assertSame($result->totalSkipped(), $again->result->totalSkipped());
        self::assertSame($result->totalImagesCopied(), $again->result->totalImagesCopied());
        self::assertSame($result->dataErrors(), $again->result->dataErrors(), 'errors left out still count');

        // Every list kept its first items and says how many it left out.
        foreach (ImportResult::ROW_LISTS as $list) {
            self::assertSame(400, count($row[$list]) + ($row['cut'][$list] ?? 0), $list);
            self::assertGreaterThan(0, $row['cut'][$list] ?? 0, "{$list} was cut");
            self::assertSame(array_slice($result->rows[0][$list], 0, count($row[$list])), $row[$list], "{$list} keeps its first items");
        }
        $image = $again->result->imageRows[0];
        foreach (ImportResult::IMAGE_ROW_LISTS as $list) {
            self::assertSame(400, count($image[$list]) + ($image['cut'][$list] ?? 0), $list);
            self::assertGreaterThan(0, $image['cut'][$list] ?? 0, "{$list} was cut");
        }
        self::assertSame(400, count($again->result->listingMap) + $again->result->listingMapCut);
        self::assertGreaterThan(0, $again->result->listingMapCut);

        // The short list was left alone: the longest go first.
        self::assertSame(['short'], $again->result->rows[1]['warnings']);
        self::assertArrayNotHasKey('cut', $again->result->rows[1]);

        // And the text says so.
        $text = $again->toText();
        self::assertStringContainsString("more errors weren't saved in this report", $text);
        self::assertStringContainsString("more weren't saved in this report", $text);
    }

    public function testTheRealBudgetIsTwoMegabytes(): void
    {
        $report = new ImportReport(self::header(), ImportReport::ERRORS, self::bigResult(5000, 300));
        self::assertGreaterThan(ImportReport::BUDGET, strlen(json_encode($report->toArray(), JSON_THROW_ON_ERROR)));

        $json = $report->encode();

        self::assertLessThanOrEqual(ImportReport::BUDGET, strlen($json));
        self::assertGreaterThan(ImportReport::BUDGET - 64 * 1024, strlen($json), 'it keeps close to as much as fits');
        $again = ImportReport::fromJson($json);
        self::assertSame(5000, count($again->result->rows[0]['errors']) + $again->result->rows[0]['cut']['errors']);
    }

    public function testAReportThatFitsIsNotCut(): void
    {
        $report = self::fullReport();

        $again = ImportReport::fromJson($report->encode());

        foreach ($again->result->rows as $row) {
            self::assertArrayNotHasKey('cut', $row);
        }
        self::assertSame(0, $again->result->listingMapCut);
    }

    public function testOneListLongerThanTheBudgetOnItsOwnIsCut(): void
    {
        $errors = array_map(static fn(int $i): string => 'error ' . $i . str_repeat('y', 500), range(1, 300));
        $result = new ImportResult([['type' => 'Members', 'imported' => 0, 'skipped' => 0, 'warnings' => [], 'errors' => $errors, 'skipped_items' => []]], [], 1.0, 'x');

        $json = (new ImportReport(self::header(), ImportReport::ERRORS, $result))->encode(20000);

        self::assertLessThanOrEqual(20000, strlen($json));
        $row = ImportReport::fromJson($json)->result->rows[0];
        self::assertSame(300, count($row['errors']) + $row['cut']['errors']);
    }

    /** @return array<string, array{0: ImportResult|null, 1: bool, 2: string}> */
    public static function outcomes(): array
    {
        $row = static fn(array $errors): array => ['type' => 'Members', 'imported' => 1, 'skipped' => 0, 'warnings' => [], 'errors' => $errors, 'skipped_items' => []];
        $pictureOnly = new ImportResult([$row([])], [['type' => 'Images', 'copied' => 0, 'skipped' => 2, 'errors' => ['bad picture']]], 1.0, 'x');

        return [
            'finished'                  => [new ImportResult([$row([])], [], 1.0, 'x'), false, ImportReport::FINISHED],
            'a data error'              => [new ImportResult([$row(['oops'])], [], 1.0, 'x'), false, ImportReport::ERRORS],
            'only a picture problem'    => [$pictureOnly, false, ImportReport::FINISHED],
            'stopped'                   => [new ImportResult([$row(['stopped'])], [], 1.0, 'x', ImportResult::STOPPED), false, ImportReport::STOPPED],
            'refused by the importer'   => [new ImportResult([$row(['no'])], [], 1.0, 'x', ImportResult::REFUSED), false, ImportReport::REFUSED],
            'no result, nothing written' => [null, true, ImportReport::REFUSED],
            'no result'                 => [null, false, ImportReport::FAILED],
        ];
    }

    /** @dataProvider outcomes */
    public function testTheOutcomeFollowsWhatTheImporterSaid(?ImportResult $result, bool $refused, string $outcome): void
    {
        self::assertSame($outcome, ImportReport::outcomeOf($result, $refused));
    }

    public function testTheTextReportHasTheHeaderAndNoAddresses(): void
    {
        $text = self::fullReport()->finishedAt('2026-11-27T10:05:00Z')->toText();

        self::assertStringContainsString('Luster version: ' . \Luster\Core\Version::CURRENT, $text);
        self::assertStringContainsString('Started: 2026-11-27T10:00:00Z   Finished: 2026-11-27T10:05:00Z', $text);
        self::assertStringContainsString('Run by: star', $text);
        self::assertStringContainsString('Source: Fanatically (Source ID abc123)', $text);
        self::assertStringContainsString('Read from: an SQL file you uploaded', $text);
        self::assertStringContainsString('Fanatically says its database was last upgraded by version 1.2.3', $text);
        self::assertStringContainsString("Optional parts: found: KIM; not found: Wishlist; couldn't check: adoption applications", $text);
        self::assertStringContainsString('Picked: Listings, Members', $text);
        self::assertStringContainsString('Already in Luster: Overwrite', $text);
        self::assertStringContainsString('Pictures from: the server path, then the web address', $text);
        self::assertStringContainsString('Outcome: stopped partway', $text);
        self::assertStringContainsString('#1 Moon: new, Luster listing #12', $text);
        self::assertStringContainsString("#2 Stars: not imported (Luster can't tell where it belongs)", $text);
        self::assertStringContainsString('What comes over from Fanatically', $text);
        self::assertStringContainsString('Left out on purpose:', $text);
        self::assertSame(1, substr_count($text, 'Luster Import Report'), 'one title');
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function versionStamps(): array
    {
        return [
            'none'       => ['none', "Fanatically's database has no version stamp (older than 1.1.16, or never upgraded)"],
            'unreadable' => ['unreadable', "Luster couldn't read Fanatically's version stamp"],
        ];
    }

    /** @dataProvider versionStamps */
    public function testTheVersionLineSaysWhatFanaticallySaid(string $state, string $line): void
    {
        $result = new ImportResult([], [], 1.0, 'fanatically_1x', null, ['fanatically_version' => ['state' => $state, 'value' => '']]);

        self::assertStringContainsString($line, (new ImportReport(self::header(), ImportReport::FINISHED, $result))->toText());
    }

    public function testEveryRunningStateHasItsOwnWords(): void
    {
        $running = new ImportReport(self::header(), ImportReport::RUNNING);

        self::assertStringContainsString('Outcome: still running', $running->toText('busy'));
        self::assertStringContainsString("Outcome: didn't finish (the server may have stopped it)", $running->toText('unfinished'));
        self::assertStringContainsString("Outcome: Luster hasn't recorded this import finishing. It may still be running.", $running->toText('unknown'));
        self::assertStringContainsString("Luster hasn't recorded this import finishing", $running->toText(''), 'never "didn\'t finish" without the lock saying so');
    }

    public function testAResultWhoseErrorsAreACountIsABugNotAReport(): void
    {
        $result = new ImportResult([['type' => 'Updates', 'imported' => 0, 'skipped' => 0, 'warnings' => [], 'errors' => 3]], [], 1.0, 'x');

        $this->expectException(\LogicException::class);
        $result->toArray();
    }

    public function testAnUnknownOutcomeCantBeMade(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new ImportReport(self::header(), 'done');
    }

    // ---- Unit 7-3: pictures are counted apart from data problems -----------

    public function testPicturesNotCopiedAndPictureErrorsAreCountedApart(): void
    {
        $result = new ImportResult(
            [
                ['type' => 'Codes', 'imported' => 2, 'skipped' => 0, 'warnings' => [], 'errors' => [], 'skipped_items' => [],
                 'missing_images' => ['Moon: a.png (code #1)'], 'cut' => ['missing_images' => 3]],
                ['type' => 'Members', 'imported' => 1, 'skipped' => 0, 'warnings' => [], 'errors' => ['a member error'], 'skipped_items' => []],
            ],
            [
                ['type' => 'Images (listings)', 'copied' => 5, 'skipped' => 2, 'errors' => ['moon.png: not found', 'sun.png: not found'], 'cut' => ['errors' => 4]],
                ['type' => 'Images (affiliates)', 'copied' => 1, 'skipped' => 1, 'errors' => []],
            ],
            1.0,
            'x',
        );

        self::assertSame(7, $result->picturesNotCopied(), "each image row's skipped count, plus the codes listed without an image, cut ones included");
        self::assertSame(6, $result->pictureErrors(), 'error lines, cut ones included, never added to the pictures not copied');
        self::assertSame(1, $result->dataErrors(), 'and neither is a data problem');
        self::assertTrue($result->hasErrors());
        self::assertSame(ImportReport::ERRORS, ImportReport::outcomeOf($result));

        $picturesOnly = new ImportResult([], [['type' => 'Images', 'copied' => 0, 'skipped' => 1, 'errors' => ['x']]], 1.0, 'x');
        self::assertSame(ImportReport::FINISHED, ImportReport::outcomeOf($picturesOnly));
        self::assertSame(1, $picturesOnly->picturesNotCopied());
        self::assertSame(1, $picturesOnly->pictureErrors());
    }
}
