<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Import\FanaticallySourceKey;
use Luster\Tests\Unit\Support\FanaticallyImportFixture;
use Luster\Tests\Unit\Support\TracingPdo;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Fanatically import, which code is which. Every code is saved with
 * import_ref = 'fanatically:<key>:<code id>' and found again by it, so two sites'
 * codes never mix, and two codes in Fanatically stay two. A code with no
 * import_ref yet can claim one no import owns, by its file. A code any import
 * owns (this site's other codes, another site's, Listing Admin's, CodeSort's) is
 * never claimed. Skip only writes a claimed code's import_ref. Unless a test says
 * otherwise, every import here is checked against its preview.
 */
final class FanaticallyCodeRefsTest extends TestCase
{
    use FanaticallyImportFixture;

    private const SKIP      = ['import_listings' => '1', 'import_codes' => '1'];
    private const OVERWRITE = self::SKIP + ['conflict_strategy' => 'overwrite'];

    private function addCode(PDO $src, int $listing, string $file, string $size = '88x31', string $donor = ''): int
    {
        $src->prepare('INSERT INTO codes (listing_id, size_label, file_name, donor_name) VALUES (:l, :s, :f, :d)')
            ->execute(['l' => $listing, 's' => $size, 'f' => $file, 'd' => $donor]);
        return (int) $src->lastInsertId();
    }

    private static function ref(int $codeId, string $site = 'test-site'): string
    {
        return FanaticallySourceKey::codeRef($site, $codeId);
    }

    /** @return list<array<string,mixed>> */
    private function codes(PDO $tgt): array
    {
        return $tgt->query('SELECT * FROM lstr_codes ORDER BY id')->fetchAll();
    }

    /**
     * Imports after checking the preview promises exactly what the run does.
     *
     * @param array<string,string> $options
     * @return array<string,mixed> The Codes row.
     */
    private function import(PDO $src, PDO $tgt, array $options): array
    {
        $opts    = $this->options($options);
        $preview = $this->previewRow($src, $tgt, $opts, 'Codes');
        $row     = $this->resultRow($this->runImport($src, $tgt, $opts), 'Codes');

        self::assertSame([], $row['errors']);
        self::assertSame([$row['imported'], $row['skipped']], [$preview['import'], $preview['skip']], 'What the preview said it would import and skip');

        return $row;
    }

    private function moonSource(): PDO
    {
        $src = $this->makeSource();
        $this->addSourceListing($src, 1, 'Moon FL', 'https://fans.test/moon');
        return $src;
    }

    /** Luster with the source's listing #1 already imported, and no codes. */
    private function targetWithMoon(PDO $src, ?PDO $tgt = null): PDO
    {
        $tgt ??= $this->makeOwnedTarget();
        $this->runImport($src, $tgt, $this->options(['import_listings' => '1']));
        return $tgt;
    }

    private function moonId(PDO $tgt): int
    {
        return (int) $tgt->query("SELECT listingid FROM owned WHERE url = 'https://fans.test/moon'")->fetchColumn();
    }

    /** A code already in Luster at 88x31, in a listing or (null) the collective. */
    private function storedCode(PDO $tgt, ?int $listing, string $name, ?string $sourceFile, ?string $ref): int
    {
        $sizeId = null;
        if ($listing !== null) {
            $st = $tgt->prepare("SELECT id FROM lstr_code_sizes WHERE fanlisting_id = :l AND label = '88x31'");
            $st->execute(['l' => $listing]);
            $sizeId = $st->fetchColumn();
            if ($sizeId === false) {
                $tgt->prepare("INSERT INTO lstr_code_sizes (fanlisting_id, label, width, height) VALUES (:l, '88x31', 88, 31)")->execute(['l' => $listing]);
                $sizeId = $tgt->lastInsertId();
            }
            $sizeId = (int) $sizeId;
        }
        $tgt->prepare(
            "INSERT INTO lstr_codes (fanlisting_id, size_id, name, filename, status, width, height, import_source_file, import_ref)
             VALUES (:l, :s, :n, 'there.png', 'approved', 88, 31, :src, :ref)"
        )->execute(['l' => $listing, 's' => $sizeId, 'n' => $name, 'src' => $sourceFile, 'ref' => $ref]);
        return (int) $tgt->lastInsertId();
    }

    private function tracingTarget(PDO $src): TracingPdo
    {
        $tgt = $this->makeTracingPdo();
        $this->makeOwnedTarget($tgt);
        $this->targetWithMoon($src, $tgt);
        return $tgt;
    }

    // ------------------------------------------------------------------
    // Saved and found by import_ref
    // ------------------------------------------------------------------

    public function testEveryCodeIsSavedWithItsOwnImportRefAndFoundByIt(): void
    {
        $src        = $this->moonSource();
        $listing    = $this->addCode($src, 1, 'moon.png');
        $collective = $this->addCode($src, 0, 'all.png');
        $tgt        = $this->makeOwnedTarget();

        self::assertSame(2, $this->import($src, $tgt, self::SKIP)['imported']);
        self::assertSame([self::ref($listing), self::ref($collective)], array_column($this->codes($tgt), 'import_ref'));

        $again = $this->import($src, $tgt, self::SKIP);
        self::assertSame([0, 2], [$again['imported'], $again['skipped']]);
        self::assertSame(2, $this->import($src, $tgt, self::OVERWRITE)['imported']);
        self::assertCount(2, $this->codes($tgt));
    }

    public function testTwoSitesCodesWithOneFileStayApart(): void
    {
        // Both sites' listing #1 is at one address, so they share a Luster listing.
        $sites = [];
        foreach (['site-a' => 'A', 'site-b' => 'B'] as $key => $donor) {
            $sites[$key] = $this->moonSource();
            $this->addCode($sites[$key], 1, 'button.png', '88x31', $donor);
            $this->addCode($sites[$key], 0, 'button.png', '88x31', $donor);
        }
        $tgt = $this->makeOwnedTarget();
        $run = fn(string $key, array $options): array => $this->import($sites[$key], $tgt, $options + ['fn_source_id' => $key]);
        $donors = static fn(): array => $tgt->query(
            'SELECT c.import_ref, COALESCE(d.name, c.submitter_name) FROM lstr_codes c
               LEFT JOIN lstr_code_donors d ON d.id = c.donor_id ORDER BY c.id'
        )->fetchAll(PDO::FETCH_KEY_PAIR);

        self::assertSame(2, $run('site-a', self::SKIP)['imported']);
        self::assertSame(2, $run('site-b', self::SKIP)['imported'], "Site B's codes are its own, never site A's");
        $again = $run('site-a', self::SKIP);
        self::assertSame([0, 2], [$again['imported'], $again['skipped']]);
        self::assertSame(
            [self::ref(1, 'site-a') => 'A', self::ref(2, 'site-a') => 'A', self::ref(1, 'site-b') => 'B', self::ref(2, 'site-b') => 'B'],
            $donors(),
        );

        // Overwrite only ever changes a site's own codes.
        $sites['site-a']->exec("UPDATE codes SET donor_name = 'A2'");
        self::assertSame(2, $run('site-a', self::OVERWRITE)['imported']);
        $sites['site-b']->exec("UPDATE codes SET donor_name = 'B2'");
        self::assertSame(2, $run('site-b', self::OVERWRITE)['imported']);
        self::assertSame(
            [self::ref(1, 'site-a') => 'A2', self::ref(2, 'site-a') => 'A2', self::ref(1, 'site-b') => 'B2', self::ref(2, 'site-b') => 'B2'],
            $donors(),
        );
    }

    public function testARenamedFileInFanaticallyIsStillTheSameCode(): void
    {
        $src        = $this->moonSource();
        $listing    = $this->addCode($src, 1, 'old.png');
        $collective = $this->addCode($src, 0, 'old-all.png');
        $tgt        = $this->makeOwnedTarget();
        $this->import($src, $tgt, self::SKIP);
        $ids = array_column($this->codes($tgt), 'id');

        $rename = $src->prepare('UPDATE codes SET file_name = :f WHERE id = :id');
        $rename->execute(['f' => 'new.png', 'id' => $listing]);
        $rename->execute(['f' => 'new-all.png', 'id' => $collective]);

        $skip = $this->import($src, $tgt, self::SKIP);
        self::assertSame([0, 2], [$skip['imported'], $skip['skipped']]);
        self::assertSame(['old.png', 'old-all.png'], array_column($this->codes($tgt), 'import_source_file'), 'Skip leaves them as they are');

        self::assertSame(2, $this->import($src, $tgt, self::OVERWRITE)['imported']);
        $codes = $this->codes($tgt);
        self::assertSame($ids, array_column($codes, 'id'), 'Still the same two codes');
        self::assertSame(['new.png', 'new-all.png'], array_column($codes, 'import_source_file'));
        self::assertSame(['old.png', 'old-all.png'], array_column($codes, 'name'), 'The name Luster shows stays');
    }

    public function testAListingCodeInAnotherLusterListingGoesWhereFanaticallySaysUnderOverwrite(): void
    {
        $src = $this->moonSource();
        $this->addCode($src, 1, 'moon.png', '88x31', 'Jane');
        $tgt = $this->makeOwnedTarget();
        $this->import($src, $tgt, self::SKIP);
        $moon = $this->moonId($tgt);
        $tgt->exec("INSERT INTO owned (dbtable, title, url) VALUES ('other', 'Other FL', 'https://fans.test/other')");
        $other = (int) $tgt->lastInsertId();
        $tgt->prepare('UPDATE lstr_codes SET fanlisting_id = :o, size_id = NULL, donor_id = NULL')->execute(['o' => $other]);

        $skip = $this->import($src, $tgt, self::SKIP);
        self::assertSame([0, 1], [$skip['imported'], $skip['skipped']]);
        self::assertSame($other, (int) $this->codes($tgt)[0]['fanlisting_id'], 'Skip leaves it where it is');

        self::assertSame(1, $this->import($src, $tgt, self::OVERWRITE)['imported']);
        $codes = $this->codes($tgt);
        self::assertCount(1, $codes);
        self::assertSame($moon, (int) $codes[0]['fanlisting_id']);
        $sizeListing  = $tgt->query('SELECT fanlisting_id FROM lstr_code_sizes WHERE id = ' . (int) $codes[0]['size_id'])->fetchColumn();
        $donorListing = $tgt->query('SELECT fanlisting_id FROM lstr_code_donors WHERE id = ' . (int) $codes[0]['donor_id'])->fetchColumn();
        self::assertSame([$moon, $moon], [(int) $sizeListing, (int) $donorListing], "Its size and donor are that listing's own");
    }

    public function testACodeThatIsTheOtherKindInLusterNowIsLeftAlone(): void
    {
        $src = $this->moonSource();
        $this->addCode($src, 1, 'moon.png');
        $this->addCode($src, 0, 'all.png');
        $tgt = $this->makeOwnedTarget();
        $this->import($src, $tgt, self::SKIP);
        // Swapped in Luster: the listing code is a collective code now, and the other way round.
        $tgt->prepare('UPDATE lstr_codes SET fanlisting_id = CASE WHEN fanlisting_id IS NULL THEN :m ELSE NULL END, size_id = NULL')
            ->execute(['m' => $this->moonId($tgt)]);
        $before = $this->codes($tgt);

        foreach ([self::SKIP, self::OVERWRITE] as $options) {
            $row = $this->import($src, $tgt, $options);

            self::assertSame([0, 2], [$row['imported'], $row['skipped']]);
            self::assertSame(['moon.png', 'all.png'], array_column($row['skipped_items'], 'label'));
            self::assertStringContainsString('is a collective code in Luster now', $row['skipped_items'][0]['reason']);
            self::assertStringContainsString('belongs to a listing in Luster now', $row['skipped_items'][1]['reason']);
            self::assertSame($before, $this->codes($tgt));
        }
    }

    // ------------------------------------------------------------------
    // Claiming a code no import owns
    // ------------------------------------------------------------------

    /** @return array<string, array{0: string, 1: string}> */
    public static function ownedRefProvider(): array
    {
        return [
            'Listing Admin'  => ['listing-admin:old:1', 'listing-admin:old:2'],
            'CodeSort'       => ['codesort:old:1', 'codesort:old:2'],
            'another site'   => ['fanatically:other-site:1', 'fanatically:other-site:2'],
        ];
    }

    /**
     * @dataProvider ownedRefProvider
     */
    public function testACodeAnotherImportOwnsIsNeverClaimed(string $listingRef, string $collectiveRef): void
    {
        $src = $this->moonSource();
        $this->addCode($src, 1, 'code.png', '88x31', 'Jane');
        $this->addCode($src, 0, 'code.png', '88x31', 'Jane');
        $tgt = $this->targetWithMoon($src);
        $this->storedCode($tgt, $this->moonId($tgt), 'code.png', 'code.png', $listingRef);
        $this->storedCode($tgt, null, 'code.png', 'code.png', $collectiveRef);
        $theirs = $this->codes($tgt);

        self::assertSame(2, $this->import($src, $tgt, self::SKIP)['imported']);
        self::assertSame(2, $this->import($src, $tgt, self::OVERWRITE)['imported']);

        $codes = $this->codes($tgt);
        self::assertCount(4, $codes);
        self::assertSame($theirs, array_slice($codes, 0, 2), 'Codes another import owns are left alone');
        self::assertSame([self::ref(1), self::ref(2)], array_column(array_slice($codes, 2), 'import_ref'));
    }

    public function testACodeAnEarlierImportLeftIsClaimedOnceAndSkipOnlyRemembersIt(): void
    {
        $src = $this->moonSource();
        $this->addCode($src, 1, 'code.png', '88x31', 'Jane');
        $this->addCode($src, 1, 'code.png', '88x31', 'Jane');
        $this->addCode($src, 0, 'code.png', '88x31', 'Jane');
        $this->addCode($src, 0, 'code.png', '88x31', 'Jane');
        $tgt = $this->targetWithMoon($src);
        // What an import before codes had IDs left: one of each, with no import_ref.
        $listingCode    = $this->storedCode($tgt, $this->moonId($tgt), 'code.png', 'code.png', null);
        $collectiveCode = $this->storedCode($tgt, null, 'code.png', 'code.png', null);
        $before         = $this->codes($tgt);

        $row = $this->import($src, $tgt, self::SKIP);

        self::assertSame([2, 2], [$row['imported'], $row['skipped']], 'The first of each claims the old code, and the second is new');
        $codes = array_column($this->codes($tgt), null, 'id');
        self::assertSame(array_replace($before[0], ['import_ref' => self::ref(1)]), $codes[$listingCode], 'Skip only remembers which code it is');
        self::assertSame(array_replace($before[1], ['import_ref' => self::ref(3)]), $codes[$collectiveCode]);
        self::assertSame([self::ref(2), self::ref(4)], array_column(array_slice(array_values($codes), 2), 'import_ref'));

        $again = $this->import($src, $tgt, self::SKIP);
        self::assertSame([0, 4], [$again['imported'], $again['skipped']]);
        self::assertCount(4, $this->codes($tgt));
    }

    // ------------------------------------------------------------------
    // Failures write nothing that could be wrong
    // ------------------------------------------------------------------

    /** @return array<string, array{0: string}> */
    public static function lusterCodeReadProvider(): array
    {
        return [
            "this site's codes"             => ['/import_ref LIKE/'],
            'collective codes to claim'     => ['/fanlisting_id IS NULL AND size_id IS NULL AND import_ref IS NULL/'],
        ];
    }

    /**
     * @dataProvider lusterCodeReadProvider
     */
    public function testAFailedReadOfLustersCodesStopsTheStep(string $failingRead): void
    {
        $src = $this->moonSource();
        $this->addCode($src, 1, 'moon.png');
        $this->addCode($src, 0, 'all.png');
        $tgt = $this->tracingTarget($src);
        $tgt->failOn = $failingRead;

        self::assertSomeWarningContains($this->previewWarnings($src, $tgt, $this->options(self::SKIP)), "Couldn't read the codes Luster already has");
        $row = $this->resultRow($this->runImport($src, $tgt, $this->options(self::SKIP)), 'Codes');
        $tgt->failOn = null;

        self::assertSame(0, $row['imported']);
        self::assertStringContainsString("Couldn't read the codes Luster already has", implode(' ', $row['errors']));
        self::assertSame([], $this->codes($tgt));
    }

    /** @return array<string, array{0: array<string,string>, 1: bool}> */
    public static function claimProvider(): array
    {
        return [
            'listing, Skip'         => [self::SKIP, false],
            'listing, Overwrite'    => [self::OVERWRITE, false],
            'collective, Skip'      => [self::SKIP, true],
            'collective, Overwrite' => [self::OVERWRITE, true],
        ];
    }

    /**
     * @dataProvider claimProvider
     * @param array<string,string> $options
     */
    public function testACodeSomethingElseClaimedFirstIsLeftAlone(array $options, bool $collective): void
    {
        $src = $this->moonSource();
        $this->addCode($src, $collective ? 0 : 1, 'code.png', '88x31', 'Jane');
        $tgt  = $this->tracingTarget($src);
        $code = $this->storedCode($tgt, $collective ? null : $this->moonId($tgt), 'code.png', 'code.png', null);
        // Something else gives it an import_ref just before this import claims it.
        $tgt->beforeStatement = static function (string $sql) use ($tgt, $code): void {
            if (str_starts_with($sql, 'UPDATE lstr_codes') && str_contains($sql, 'import_ref IS NULL')) {
                $tgt->quiet("UPDATE lstr_codes SET import_ref = 'listing-admin:old:7' WHERE id = {$code}");
            }
        };
        $before = array_replace($this->codes($tgt)[0], ['import_ref' => 'listing-admin:old:7']);

        $row = $this->resultRow($this->runImport($src, $tgt, $this->options($options)), 'Codes');
        $tgt->beforeStatement = null;

        self::assertSame(0, $row['imported']);
        self::assertStringContainsString('changed in Luster during the import', implode(' ', $row['errors']));
        self::assertSame([$before], $this->codes($tgt), 'Nothing about it changes, and nothing is added');
    }

    public function testANewCodeWhoseImportRefIsTakenAddsNothing(): void
    {
        $src = $this->moonSource();
        $this->addCode($src, 1, 'moon.png');
        $tgt = $this->tracingTarget($src);
        $tgt->beforeStatement = static function (string $sql) use ($tgt): void {
            if (str_starts_with($sql, 'INSERT INTO lstr_codes')) {
                $tgt->quiet("INSERT INTO lstr_codes (fanlisting_id, filename, import_ref) VALUES (NULL, 'there.png', 'fanatically:test-site:1')");
            }
        };

        $row = $this->resultRow($this->runImport($src, $tgt, $this->options(self::SKIP)), 'Codes');
        $tgt->beforeStatement = null;

        self::assertSame(0, $row['imported']);
        self::assertCount(1, $row['errors']);
        self::assertSame(['there.png'], array_column($this->codes($tgt), 'filename'), 'Its import_ref is one of a kind');
    }

    public function testACodeWithNoIdIsSkipped(): void
    {
        foreach ([1, 0] as $listing) {
            $src = $this->moonSource();
            $src->prepare("INSERT INTO codes (id, listing_id, size_label, file_name) VALUES (0, :l, '88x31', 'zero.png')")->execute(['l' => $listing]);
            $tgt = $this->makeOwnedTarget();

            $row = $this->import($src, $tgt, self::SKIP);

            self::assertSame([0, 1], [$row['imported'], $row['skipped']]);
            self::assertStringContainsString('It has no ID in Fanatically', $row['skipped_items'][0]['reason']);
            self::assertSame([], $this->codes($tgt));
        }
    }
}
