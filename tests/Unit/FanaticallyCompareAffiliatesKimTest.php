<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Import\FanaticallyComparison;
use Luster\Import\FanaticallyImportSource;
use Luster\Tests\Unit\Support\FanaticallyImportFixture;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Compare's Affiliates, KIM and Pictures (Unit 7-7b2, plan design F): affiliate placements
 * on listings through their import records, KIM entries by listing and address the way
 * the database compares them, and whether each record with a picture in Fanatically has
 * one in Luster with its file there. Collective affiliates are the collective part's.
 */
final class FanaticallyCompareAffiliatesKimTest extends TestCase
{
    use FanaticallyImportFixture;

    private const MOON = 'https://fans.test/moon';
    private const SUN  = 'https://fans.test/sun';

    private string $publicDir = '';

    protected function tearDown(): void
    {
        if ($this->publicDir !== '' && is_dir($this->publicDir)) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->publicDir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $item) {
                $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
            }
            rmdir($this->publicDir);
        }
    }

    private static function header(): array
    {
        return ['at' => '2026-11-29T10:00:00Z', 'copy' => ['kind' => 'live', 'where' => 'this_server', 'uploaded' => null]];
    }

    private function options77(string $strategy = 'skip'): \Luster\Import\ImportOptions
    {
        return $this->options(['import_listings' => '1', 'import_affiliates' => '1', 'import_kim' => '1', 'import_codes' => '1', 'conflict_strategy' => $strategy]);
    }

    private function compare(PDO $src, PDO $tgt, string $strategy = 'skip'): FanaticallyComparison
    {
        return $this->previewAdapter($tgt, $this->publicDir !== '' ? $this->publicDir : null)->compare($src, $tgt, $this->options77($strategy), self::header());
    }

    /** Moon and Sun, an affiliate on both, one on Moon, a collective one, and KIM entries; imported. @return array{0: PDO, 1: PDO} */
    private function imported(?\Closure $more = null, string $strategy = 'skip'): array
    {
        $src = $this->makeSource();
        $this->addSourceListing($src, 1, 'Moon', self::MOON);
        $this->addSourceListing($src, 2, 'Sun', self::SUN);
        $src->exec("INSERT INTO affiliates (subject, url, email, listing_ids) VALUES
            ('Both', 'https://aff.test/both', 'both@aff.test', '[1,2]'), ('Moony', 'https://aff.test/moony', '', '[1]'), ('All', 'https://aff.test/all', '', '')");
        $src->exec("INSERT INTO kim (listing_id, name, email, url) VALUES (1, 'Kay', 'kay@fans.test', 'https://kay.test'), (2, 'Lu', 'lu@fans.test', '')");
        if ($more !== null) {
            $more($src);
        }
        $tgt    = $this->makeOwnedTarget();
        $result = $this->runImport($src, $tgt, $this->options77($strategy));
        self::assertFalse($result->hasErrors(), $result->toText());
        return [$src, $tgt];
    }

    /** @return list<string> "kind: group: label: what" */
    private static function items(FanaticallyComparison $c, string $section): array
    {
        return array_map(static fn(array $i): string => "{$i['kind']}: {$i['group']}: {$i['label']}: {$i['what']}", $c->section($section)['items']);
    }

    // ---- Affiliates -------------------------------------------------------------

    public function testACleanImportComparesClean(): void
    {
        [$src, $tgt] = $this->imported();

        $c = $this->compare($src, $tgt);

        self::assertSame([], self::items($c, 'affiliates'));
        self::assertSame(3, $c->section('affiliates')['matched'], 'Both on two listings, Moony on one; the collective one is the collective part\'s');
        self::assertSame([], self::items($c, 'kim'));
        self::assertSame(2, $c->section('kim')['matched']);
    }

    public function testAffiliateChangesOnEitherSideAreNamed(): void
    {
        [$src, $tgt] = $this->imported();
        $tgt->exec("UPDATE lstr_affiliates SET name = 'Moony Renamed', pending = 1 WHERE url = 'https://aff.test/moony'");
        $src->exec("UPDATE affiliates SET email = 'new@aff.test' WHERE subject = 'Both'");

        self::assertSame(
            [
                "unknown: 'Moon': https://aff.test/both: Its email differs. It was changed in Fanatically or in Luster since the import: check which is right.",
                "unknown: 'Sun': https://aff.test/both: Its email differs. It was changed in Fanatically or in Luster since the import: check which is right.",
                "unknown: 'Moon': https://aff.test/moony: Its name, approval differ. It was changed in Fanatically or in Luster since the import: check which is right.",
            ],
            self::items($this->compare($src, $tgt), 'affiliates'),
        );
    }

    public function testAffiliatesOnOneSideOnlyAreListed(): void
    {
        [$src, $tgt] = $this->imported();
        $src->exec("INSERT INTO affiliates (subject, url, listing_ids) VALUES ('New', 'https://aff.test/new', '[2]')"); // added since
        $src->exec("UPDATE affiliates SET listing_ids = '[1]' WHERE subject = 'Both'");                            // taken off Sun
        $tgt->exec("DELETE FROM lstr_affiliates WHERE url = 'https://aff.test/moony'");                           // removed in Luster

        self::assertSame(
            [
                "check: 'Moon': https://aff.test/moony: In Fanatically but not in Luster: it was added to Fanatically after the import, or it was removed in Luster since.",
                "check: 'Sun': https://aff.test/new: In Fanatically but not in Luster: it was added to Fanatically after the import, or it was removed in Luster since.",
                "unknown: 'Sun': https://aff.test/both: In Luster but not in Fanatically any more (or not on this listing there): removed from Fanatically, or taken off this listing, since.",
            ],
            self::items($this->compare($src, $tgt), 'affiliates'),
        );
    }

    public function testAffiliatesTheImportLeavesOutAreExpected(): void
    {
        [$src, $tgt] = $this->imported(static function (PDO $src): void {
            $src->exec("INSERT INTO affiliates (subject, url, listing_ids) VALUES ('Bad', 'https://aff.test/bad', '{nope'), ('Far', 'https://aff.test/far', '[1,99]')");
        });

        self::assertSame(
            [
                "expected: : https://aff.test/bad: Not in Luster: its list of fanlistings (listing_ids) in Fanatically can't be read, so the import left it out.",
                "expected: : https://aff.test/far: Not on Fanatically listing #99 in Luster: that listing isn't in Luster (see Listings).",
            ],
            self::items($this->compare($src, $tgt), 'affiliates'),
        );
    }

    // ---- KIM --------------------------------------------------------------------

    public function testKimChangesAndEntriesOnOneSideAreListed(): void
    {
        [$src, $tgt] = $this->imported();
        $tgt->exec("UPDATE lstr_kim_members SET name = 'Kay Kay' WHERE email = 'kay@fans.test'");
        $src->exec("INSERT INTO kim (listing_id, name, email) VALUES (1, 'New', 'new@fans.test')");
        $tgt->exec("INSERT INTO lstr_kim_members (fanlisting_id, name, email, url, password, pending) SELECT fanlisting_id, 'Own', 'own@fans.test', '', '', 0 FROM lstr_kim_members WHERE email = 'lu@fans.test'");

        self::assertSame(
            [
                "unknown: 'Moon': kay@fans.test: Its name differs. It was changed in Fanatically or in Luster since the import: check which is right.",
                "check: 'Moon': new@fans.test: In Fanatically but not in Luster: it was added to Fanatically after the import, or it was removed in Luster since.",
                "unknown: 'Sun': own@fans.test: In Luster but not in Fanatically: added in Luster, or removed from Fanatically since.",
            ],
            self::items($this->compare($src, $tgt), 'kim'),
        );
    }

    public function testKimEntriesTheImportLeavesOutAreExpected(): void
    {
        [$src, $tgt] = $this->imported(static function (PDO $src): void {
            $src->exec("INSERT INTO kim (listing_id, name, email) VALUES (0, 'Nowhere', 'no@fans.test'), (99, 'Far', 'far@fans.test'), (1, 'Kay again', 'KAY@fans.test')");
        });

        self::assertSame(
            [
                "expected: : no@fans.test: Not in Luster: it's on no fanlisting in Fanatically (listing 0), so Luster has nowhere to put it.",
                "expected: : far@fans.test: Not in Luster: its listing isn't in Luster (see Listings).",
                "expected: 'Moon': kay@fans.test: On its KIM list in Fanatically more than once: the import made it one entry in Luster.",
            ],
            self::items($this->compare($src, $tgt), 'kim'),
        );
    }

    public function testARepeatedKimAddressComparesWithWhatRunLeftIt(): void
    {
        foreach (['overwrite' => 'Kay again', 'skip' => 'Kay'] as $strategy => $name) {
            [$src, $tgt] = $this->imported(static function (PDO $src): void {
                $src->exec("INSERT INTO kim (listing_id, name, email, url) VALUES (1, 'Kay again', 'KAY@fans.test', 'https://kay.test')");
            }, $strategy);
            self::assertSame($name, $tgt->query("SELECT name FROM lstr_kim_members WHERE email = 'kay@fans.test'")->fetchColumn(), "{$strategy}: what Run left it");

            $c = $this->compare($src, $tgt, $strategy);

            self::assertSame(0, $c->section('kim')['counts']['unknown'], "{$strategy}: no difference");
            self::assertSame(2, $c->section('kim')['matched']);
        }
    }

    public function testWithoutAKimListInFanaticallyTheresNothingToCompare(): void
    {
        [$src, $tgt] = $this->imported();
        $src->exec('DROP TABLE kim');

        $kim = $this->compare($src, $tgt)->section('kim');

        self::assertSame([FanaticallyComparison::COMPARED, 0, []], [$kim['state'], $kim['matched'], $kim['items']]);
    }

    public function testWithoutAKimTableInLusterOneLineSaysSo(): void
    {
        [$src, $tgt] = $this->imported();
        $tgt->exec('DROP TABLE lstr_kim_members'); // its add-on uninstalled

        $c = $this->compare($src, $tgt);

        self::assertSame(FanaticallyComparison::COMPARED, $c->section('kim')['state']);
        self::assertSame(
            ["check: : 2 in Fanatically: Luster has no lstr_kim_members table (its KIM add-on isn't installed, or KIM was never imported), so none of them are in Luster."],
            self::items($c, 'kim'),
        );
    }

    // ---- Pictures ---------------------------------------------------------------

    public function testEachPictureIsThereOrSaidToBeMissing(): void
    {
        $this->publicDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lstr_cmppics_' . bin2hex(random_bytes(6));
        foreach (['listings', 'codes', 'affiliates'] as $folder) {
            mkdir($this->publicDir . '/uploads/' . $folder, 0777, true);
        }
        [$src, $tgt] = $this->imported(static function (PDO $src): void {
            $src->exec("UPDATE listings SET image_file = 'moon.png' WHERE id = 1");
            $src->exec("INSERT INTO codes (listing_id, size_label, file_name) VALUES (1, '88x31', 'moon1.gif')");
            $src->exec("UPDATE affiliates SET image_file = 'moony.png' WHERE subject = 'Moony'");
        });
        $moon = (int) $tgt->query("SELECT listingid FROM owned WHERE title = 'Moon'")->fetchColumn();
        // No picture was copied (the test import has nowhere to copy from): give Luster them by hand.
        $tgt->prepare('INSERT OR REPLACE INTO lstr_fanlisting_settings (fanlisting_id, image) VALUES (:id, :img)')->execute(['id' => $moon, 'img' => 'l1.png']);
        $tgt->exec("UPDATE lstr_codes SET filename = 'c1.gif'");
        $tgt->exec("UPDATE lstr_affiliates SET image = 'a1.png' WHERE url = 'https://aff.test/moony'");
        foreach (['listings/l1.png', 'codes/c1.gif', 'affiliates/a1.png'] as $file) {
            file_put_contents($this->publicDir . '/uploads/' . $file, 'x');
        }

        $c = $this->compare($src, $tgt);
        self::assertSame([], self::items($c, 'pictures'));
        self::assertSame(3, $c->section('pictures')['matched']);

        unlink($this->publicDir . '/uploads/codes/c1.gif');
        $tgt->exec("UPDATE lstr_affiliates SET image = NULL WHERE url = 'https://aff.test/moony'");

        self::assertSame(
            [
                "check: 'Moon': moon1.gif: Luster has a picture for it, but its file isn't in Luster's uploads folder any more. Importing again with Skip fills it in.",
                "check: 'Moon': https://aff.test/moony: It has a picture in Fanatically but none in Luster. Importing again with Skip fills in a missing picture.",
            ],
            self::items($this->compare($src, $tgt), 'pictures'),
        );

        // Taken off Moon in Fanatically since: Run won't visit that row again, so it isn't a
        // picture to fill in (the Affiliates section lists the placement as gone).
        $src->exec("UPDATE affiliates SET listing_ids = '' WHERE subject = 'Moony'");
        $c = $this->compare($src, $tgt);
        self::assertSame(
            ["check: 'Moon': moon1.gif: Luster has a picture for it, but its file isn't in Luster's uploads folder any more. Importing again with Skip fills it in."],
            self::items($c, 'pictures'),
        );
        self::assertContains(
            "unknown: 'Moon': https://aff.test/moony: In Luster but not in Fanatically any more (or not on this listing there): removed from Fanatically, or taken off this listing, since.",
            self::items($c, 'affiliates'),
        );
        // And a Skip import after it, which doesn't visit that row, leaves it so: the
        // code's file is still the only picture to fill in.
        $this->runImport($src, $tgt, $this->options77());
        self::assertSame(
            ["check: 'Moon': moon1.gif: Luster has a picture for it, but its file isn't in Luster's uploads folder any more. Importing again with Skip fills it in."],
            self::items($this->compare($src, $tgt), 'pictures'),
        );
    }
}
