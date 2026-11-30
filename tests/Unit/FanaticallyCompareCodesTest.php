<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Import\FanaticallyComparison;
use Luster\Tests\Unit\Support\FanaticallyImportFixture;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Compare's Codes, sizes and donors (Unit 7-7b1, plan design F): every Fanatically
 * listing code, found in Luster only through its import_ref, compared the way the
 * import writes it (listing, file, approval, and its size and donor through its own
 * size_id and donor_id), and every Luster code of this site's whose Fanatically code is
 * gone. Collective codes are the collective part's (7-7c).
 */
final class FanaticallyCompareCodesTest extends TestCase
{
    use FanaticallyImportFixture;

    private const MOON = 'https://fans.test/moon';

    private static function header(): array
    {
        return ['at' => '2026-11-29T10:00:00Z', 'copy' => ['kind' => 'live', 'where' => 'this_server', 'uploaded' => null]];
    }

    private function options77(): \Luster\Import\ImportOptions
    {
        return $this->options(['import_listings' => '1', 'import_codes' => '1', 'conflict_strategy' => 'overwrite']);
    }

    private function compare(PDO $src, PDO $tgt): FanaticallyComparison
    {
        return $this->previewAdapter($tgt)->compare($src, $tgt, $this->options77(), self::header());
    }

    private function addCode(PDO $src, int $listing, string $file, string $size = '88x31', string $donor = '', bool $approved = true): int
    {
        $src->prepare('INSERT INTO codes (listing_id, size_label, file_name, donor_name, is_approved) VALUES (:l, :s, :f, :d, :a)')
            ->execute(['l' => $listing, 's' => $size, 'f' => $file, 'd' => $donor, 'a' => $approved ? 1 : 0]);
        return (int) $src->lastInsertId();
    }

    /** Moon with three codes (one with a donor, one pending), imported. @return array{0: PDO, 1: PDO} */
    private function imported(): array
    {
        $src = $this->makeSource();
        $this->addSourceListing($src, 1, 'Moon', self::MOON);
        $this->addCode($src, 1, 'moon1.gif');
        $this->addCode($src, 1, 'moon2.gif', '100x35', 'Ann');
        $this->addCode($src, 1, 'moon3.gif', '88x31', '', false);
        $tgt = $this->makeOwnedTarget();
        $result = $this->runImport($src, $tgt, $this->options77());
        self::assertFalse($result->hasErrors(), $result->toText());
        return [$src, $tgt];
    }

    /** @return list<string> "kind: group: label: what" */
    private static function items(FanaticallyComparison $c): array
    {
        return array_map(static fn(array $i): string => "{$i['kind']}: {$i['group']}: {$i['label']}: {$i['what']}", $c->section('codes')['items']);
    }

    private static function codeId(PDO $tgt, string $file): int
    {
        $st = $tgt->prepare('SELECT id FROM lstr_codes WHERE import_source_file = :f');
        $st->execute(['f' => $file]);
        return (int) $st->fetchColumn();
    }

    public function testACleanImportComparesClean(): void
    {
        [$src, $tgt] = $this->imported();

        $c = $this->compare($src, $tgt);

        self::assertSame(FanaticallyComparison::COMPARED, $c->section('codes')['state']);
        self::assertSame(3, $c->section('codes')['matched']);
        self::assertSame([], self::items($c));
    }

    public function testASizeLusterAlreadyHadByItsMeasurementsIsTheSameSize(): void
    {
        [$src, $tgt] = $this->imported();
        // The import made Moon's sizes; then one is renamed in Luster.
        $tgt->exec("UPDATE lstr_code_sizes SET label = 'Buttons' WHERE width = 88 AND height = 31");

        self::assertSame([], self::items($this->compare($src, $tgt)), '88x31 is the size that measures 88 by 31, whatever its label');
    }

    public function testChangesInLusterAreNamed(): void
    {
        [$src, $tgt] = $this->imported();
        $other = (int) $tgt->query('SELECT id FROM lstr_code_sizes WHERE width = 100')->fetchColumn();
        $tgt->prepare('UPDATE lstr_codes SET size_id = :s WHERE id = :id')->execute(['s' => $other, 'id' => self::codeId($tgt, 'moon1.gif')]);
        $tgt->prepare("UPDATE lstr_codes SET donor_id = NULL, status = 'approved' WHERE id = :id")->execute(['id' => self::codeId($tgt, 'moon2.gif')]);
        $tgt->prepare("UPDATE lstr_codes SET status = 'approved' WHERE id = :id")->execute(['id' => self::codeId($tgt, 'moon3.gif')]);

        self::assertSame(
            [
                "unknown: 'Moon': moon1.gif: Its size differs. It was changed in Fanatically or in Luster since the import: check which is right.",
                "unknown: 'Moon': moon2.gif: Its donor differs. It was changed in Fanatically or in Luster since the import: check which is right.",
                "unknown: 'Moon': moon3.gif: Its approval differs. It was changed in Fanatically or in Luster since the import: check which is right.",
            ],
            self::items($this->compare($src, $tgt)),
        );
    }

    public function testACodeClaimedUnderSkipHasItsFileLeftUncompared(): void
    {
        // Moon is in Luster already, with an untagged code.gif; Skip claims it, writing only its import_ref.
        $src = $this->makeSource();
        $this->addSourceListing($src, 1, 'Moon', self::MOON);
        $tgt = $this->makeOwnedTarget();
        $this->runImport($src, $tgt, $this->options(['import_listings' => '1']));
        $moon = (int) $tgt->query('SELECT listingid FROM owned')->fetchColumn();
        $tgt->prepare("INSERT INTO lstr_code_sizes (fanlisting_id, label, width, height) VALUES (:l, '88x31', 88, 31)")->execute(['l' => $moon]);
        $size = (int) $tgt->lastInsertId();
        $tgt->prepare("INSERT INTO lstr_codes (fanlisting_id, size_id, name, filename, status, width, height) VALUES (:l, :s, 'code.gif', 'there.gif', 'approved', 88, 31)")
            ->execute(['l' => $moon, 's' => $size]);
        $this->addCode($src, 1, 'code.gif');
        $skip   = $this->options(['import_listings' => '1', 'import_codes' => '1']);
        $result = $this->runImport($src, $tgt, $skip);
        self::assertFalse($result->hasErrors(), $result->toText());
        self::assertNull($tgt->query('SELECT import_source_file FROM lstr_codes')->fetchColumn(), 'Skip only remembered which code it is');

        $note = "Its file wasn't compared: an import under Skip found this code in Luster by its name and didn't note which file it was. Importing with Overwrite notes it.";
        $c    = $this->previewAdapter($tgt)->compare($src, $tgt, $skip, self::header());
        self::assertSame(["expected: 'Moon': code.gif: {$note}"], self::items($c), 'no file to compare: said so, never "differs"');
        self::assertSame(0, $c->section('codes')['matched'], 'and never counted as agreeing');

        // A name edited in Luster, or a file renamed in Fanatically, can't be told from that.
        $tgt->exec("UPDATE lstr_codes SET name = 'Pretty button'");
        $src->exec("UPDATE codes SET file_name = 'code-new.gif'");
        self::assertSame(["expected: 'Moon': code-new.gif: {$note}"], self::items($this->previewAdapter($tgt)->compare($src, $tgt, $skip, self::header())));

        // Overwrite notes the file, and from then on it's compared.
        $overwrite = $this->options(['import_listings' => '1', 'import_codes' => '1', 'conflict_strategy' => 'overwrite']);
        $this->runImport($src, $tgt, $overwrite);
        self::assertSame('code-new.gif', $tgt->query('SELECT import_source_file FROM lstr_codes')->fetchColumn());
        self::assertSame([], self::items($this->previewAdapter($tgt)->compare($src, $tgt, $overwrite, self::header())));
        $src->exec("UPDATE codes SET file_name = 'code-newer.gif'");
        self::assertSame(
            ["unknown: 'Moon': code-newer.gif: Its file differs. It was changed in Fanatically or in Luster since the import: check which is right."],
            self::items($this->previewAdapter($tgt)->compare($src, $tgt, $overwrite, self::header())),
        );
    }

    public function testACodeMovedToAnotherListingIsNamed(): void
    {
        $src = $this->makeSource();
        $this->addSourceListing($src, 1, 'Moon', self::MOON);
        $this->addSourceListing($src, 2, 'Sun', 'https://fans.test/sun');
        $this->addCode($src, 1, 'moon1.gif');
        $tgt = $this->makeOwnedTarget();
        $this->runImport($src, $tgt, $this->options77());
        $sun = (int) $tgt->query("SELECT listingid FROM owned WHERE title = 'Sun'")->fetchColumn();
        $tgt->prepare('UPDATE lstr_codes SET fanlisting_id = :sun')->execute(['sun' => $sun]); // moved in Luster

        self::assertSame(
            ["unknown: 'Moon': moon1.gif: Its listing differs. It was changed in Fanatically or in Luster since the import: check which is right."],
            self::items($this->compare($src, $tgt)),
        );
    }

    public function testAFileOrDonorChangedInFanaticallyIsNamedToo(): void
    {
        [$src, $tgt] = $this->imported();
        $src->exec("UPDATE codes SET file_name = 'moon1-new.gif' WHERE file_name = 'moon1.gif'");
        $src->exec("UPDATE codes SET donor_name = 'Bo' WHERE file_name = 'moon2.gif'");

        self::assertSame(
            [
                "unknown: 'Moon': moon1-new.gif: Its file differs. It was changed in Fanatically or in Luster since the import: check which is right.",
                "unknown: 'Moon': moon2.gif: Its donor differs. It was changed in Fanatically or in Luster since the import: check which is right.",
            ],
            self::items($this->compare($src, $tgt)),
        );
    }

    public function testCodesOnOneSideOnlyAreListed(): void
    {
        [$src, $tgt] = $this->imported();
        $this->addCode($src, 1, 'moon4.gif');                                                // added in Fanatically since
        $tgt->prepare('DELETE FROM lstr_codes WHERE id = :id')->execute(['id' => self::codeId($tgt, 'moon2.gif')]); // removed in Luster
        $gone = (int) $src->query("SELECT id FROM codes WHERE file_name = 'moon3.gif'")->fetchColumn();
        $src->exec("DELETE FROM codes WHERE file_name = 'moon3.gif'");                       // removed from Fanatically

        self::assertSame(
            [
                "check: 'Moon': moon2.gif: In Fanatically but not in Luster: it was added to Fanatically after the import, or it was removed in Luster since.",
                "check: 'Moon': moon4.gif: In Fanatically but not in Luster: it was added to Fanatically after the import, or it was removed in Luster since.",
                "unknown: 'Moon': Code #{$gone}: In Luster but not in Fanatically any more: removed from Fanatically, or moved to its collective codes, since.",
            ],
            self::items($this->compare($src, $tgt)),
        );
    }

    public function testCodesTheImportLeavesOutAreExpected(): void
    {
        [$src, $tgt] = $this->imported();
        $this->addCode($src, 1, '');                                 // no file name
        $this->addCode($src, 1, 'long.gif', str_repeat('x', 101));   // a size label too long to keep track of
        $this->addCode($src, 99, 'nowhere.gif');                     // a listing Fanatically doesn't have
        $this->addCode($src, 0, 'collective.gif');                   // collective: the collective part's

        $items = self::items($this->compare($src, $tgt));

        self::assertCount(3, $items);
        self::assertStringStartsWith("expected: 'Moon': Code #", $items[0]);
        self::assertStringEndsWith(': Not in Luster: it has no file name in Fanatically, so the import left it out.', $items[0]);
        self::assertSame("expected: 'Moon': long.gif: Not in Luster: Its size label is longer than 100 characters, so Luster can't keep track of it between imports.", $items[1]);
        self::assertSame("expected: : nowhere.gif: Not in Luster: its listing isn't in Luster (see Listings).", $items[2]);
    }

    public function testWithoutMigration104TheCodesSaySo(): void
    {
        [$src, $tgt] = $this->imported();
        $tgt->exec('ALTER TABLE lstr_codes DROP COLUMN import_source_file'); // Migration 104 added it with import_ref

        $c = $this->compare($src, $tgt);

        self::assertSame(FanaticallyComparison::UNREAD, $c->section('codes')['state']);
        self::assertStringStartsWith("Luster couldn't read the codes: ", $c->section('codes')['why']);
    }
}
