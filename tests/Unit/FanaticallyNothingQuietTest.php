<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Tests\Unit\Support\FailingStatement;
use Luster\Tests\Unit\Support\FanaticallyImportFixture;
use Luster\Tests\Unit\Support\TracingPdo;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Fanatically Phase 7, unit 7-0: nothing goes wrong quietly.
 *
 *  - A Preview count Luster couldn't read says so on its row, with no numbers,
 *    instead of showing 0 (which reads as "nothing to import").
 *  - A check for an optional part of the Fanatically database (KIM, Wishlist,
 *    queued updates and so on) that couldn't be made stops the Preview and Run,
 *    naming the part, instead of taking it as missing and skipping it.
 *  - A member with no email address is listed with its number and listing.
 *  - The Preview says FansFansFans IDs are kept with each listing, which Run does.
 *  - When Luster can't read its own KIM list, the KIM step stops instead of
 *    taking the list as empty and adding everyone again.
 */
final class FanaticallyNothingQuietTest extends TestCase
{
    use FanaticallyImportFixture;

    private const MOON = 'https://fans.test/moon';

    /** A Fanatically site with one listing, Moon, and one member on it. */
    private function moonSite(?PDO $pdo = null): PDO
    {
        $src = $this->makeSource($pdo);
        $this->addSourceListing($src, 1, 'Moon', self::MOON);
        $this->addSourceMember($src, 1, 'a@fans.test');
        return $src;
    }

    /** @return array<string,mixed> */
    private static function rowOf(array $rows, string $type): array
    {
        foreach ($rows as $row) {
            if ($row['type'] === $type) {
                return $row;
            }
        }
        self::fail("No '{$type}' row. Rows: " . implode(', ', array_column($rows, 'type')));
    }

    // -----------------------------------------------------------------------
    // Preview counts that can't be read
    // -----------------------------------------------------------------------

    public function testARowCountLusterCouldntReadSaysSoInsteadOfZero(): void
    {
        // The Members row is worked out the way Run reads members (unit 7-4a), and its
        // first read is where they end.
        $src = $this->moonSite($this->makeTracingPdo());
        $src->failOn = '/^SELECT MAX\(id\) FROM `members`$/';

        $row = $this->previewRow($src, $this->makeOwnedTarget(), $this->options(['import_listings' => '1', 'import_members' => '1']), 'Members');

        self::assertTrue($row['unread'] ?? false, 'The row is marked as having no numbers');
        self::assertSame([0, 0, 0], [$row['found'], $row['import'], $row['skip']], 'and adds nothing to the totals');
        self::assertSomeWarningContains($row['warnings'], "Couldn't check — Luster couldn't find where your Fanatically members end");
    }

    public function testARowWhoseNumbersCantBeWorkedOutIsMarkedToo(): void
    {
        // The Affiliates row is worked out the way Run does it (unit 7-4c), which needs
        // Luster's own affiliates.
        $src = $this->moonSite();
        $src->exec("INSERT INTO affiliates (subject, url, listing_ids) VALUES ('Aff', 'https://aff.test', '[1]')");
        $tgt = $this->makeOwnedTarget($this->makeTracingPdo());
        $tgt->failOn = '/^SELECT id, fanlisting_id, url FROM lstr_affiliates$/';

        $row = $this->previewRow($src, $tgt, $this->options(['import_listings' => '1', 'import_affiliates' => '1']), 'Affiliates');

        self::assertTrue($row['unread'] ?? false, "Which affiliates are already in Luster is unknown, so the numbers are too");
        self::assertSomeWarningContains($row['warnings'], "Couldn't check — Luster couldn't read its own affiliates");
    }

    public function testAnUnreadRowKeepsNoNumbersAndAddsNothingToTheTotals(): void
    {
        // The walk reads the affiliates once, as Run does, so when that fails nothing
        // about them is known, the ones that couldn't come over included.
        $src = $this->moonSite($this->makeTracingPdo());
        $src->exec("INSERT INTO affiliates (subject, url, listing_ids) VALUES ('Bad', 'https://bad.test', '{nope')");
        $src->failOn = '/^SELECT \* FROM `affiliates` ORDER BY id ASC$/';
        $opts = $this->options(['import_affiliates' => '1']);

        $row = $this->previewRow($src, $this->makeOwnedTarget(), $opts, 'Affiliates');

        self::assertTrue($row['unread'] ?? false);
        self::assertSame([0, 0, 0], [$row['found'], $row['import'], $row['skip']], 'Nothing taken off a number Luster never had');
        self::assertSomeWarningContains($row['warnings'], "Couldn't check — Luster couldn't read your Fanatically affiliates");
        $tgt = $this->makeOwnedTarget();
        self::assertSame(0, $this->previewAdapter($tgt)->preview($src, $tgt, $opts)->totalToImport(), 'The total never goes below what was read');
    }

    public function testANoteWhoseCountCantBeReadSaysSo(): void
    {
        $src = $this->moonSite($this->makeTracingPdo());
        $src->failOn = '/WHERE password_hash IS NULL/';

        $warnings = $this->previewWarnings($src, $this->makeOwnedTarget(), $this->options(['import_listings' => '1', 'import_members' => '1']));

        self::assertSomeWarningContains($warnings, "Couldn't check — Luster couldn't count the members with blank passwords");
    }

    public function testQueuedUpdatesThatCantBeCountedSaySo(): void
    {
        $src = $this->moonSite($this->makeTracingPdo());
        $src->failOn = '/FROM `members` WHERE pending_update IS NOT NULL/';
        $opts = ['import_listings' => '1', 'import_members' => '1'];

        $row = $this->previewRow($src, $this->makeOwnedTarget(), $this->options($opts), 'Pending Member Updates');
        self::assertTrue($row['unread'] ?? false, 'With Members picked, the queued updates row has no numbers');
        self::assertSomeWarningContains($row['warnings'], "Couldn't check — Luster couldn't count the queued update requests");

        // Without Members, the note that they'd be left behind says it couldn't count them.
        $warnings = $this->previewWarnings($src, $this->makeOwnedTarget(), $this->options(['import_listings' => '1']));
        self::assertSomeWarningContains($warnings, "Couldn't check — Luster couldn't count the queued update requests");
    }

    public function testCountsThatCanBeReadAreUnmarked(): void
    {
        $row = $this->previewRow($this->moonSite(), $this->makeOwnedTarget(), $this->options(['import_listings' => '1', 'import_members' => '1']), 'Members');

        self::assertArrayNotHasKey('unread', $row);
        self::assertSame(1, $row['found']);
        foreach ($this->previewWarnings($this->moonSite(), $this->makeOwnedTarget(), $this->options(['import_listings' => '1', 'import_members' => '1'])) as $warning) {
            self::assertStringNotContainsString("Couldn't check", $warning);
        }
    }

    // -----------------------------------------------------------------------
    // Optional parts that can't be checked
    // -----------------------------------------------------------------------

    public function testAColumnCheckThatFailsStopsThePreviewNamingThePart(): void
    {
        $src = $this->moonSite($this->makeTracingPdo());
        $src->failOn = '/^PRAGMA table_info\(`members`\)$/';

        $preview = (new \Luster\Import\FanaticallyImportSource())->preview($src, $this->makeOwnedTarget(), $this->options(['import_listings' => '1', 'import_members' => '1']));

        self::assertCount(1, $preview->rows, 'Nothing else is worked out');
        self::assertSame('Fanatically database', $preview->rows[0]['type']);
        self::assertSame(
            ["Can't import — Luster couldn't check whether your Fanatically database has queued member updates "
                . '(the pending_update column in members), so it can\'t tell what there is to import. '
                . 'Check that the connection still works and try again.'],
            $preview->rows[0]['warnings'],
        );
    }

    public function testATableCheckThatFailsStopsThePreviewAndRunInsteadOfSkippingIt(): void
    {
        $src = $this->moonSite($this->makeTracingPdo());
        $src->exec("INSERT INTO kim (listing_id, name, email) VALUES (1, 'Kay', 'k@fans.test')");
        $src->failOn = "/^SELECT name FROM sqlite_master WHERE type='table' AND name=:t$/";
        $tgt  = $this->makeOwnedTarget();
        $opts = $this->options(['import_listings' => '1', 'import_members' => '1', 'import_kim' => '1']);

        $preview = (new \Luster\Import\FanaticallyImportSource())->preview($src, $tgt, $opts);
        self::assertCount(1, $preview->rows);
        self::assertStringContainsString('a KIM table (kim)', $preview->rows[0]['warnings'][0]);
        self::assertStringStartsWith("Can't import — Luster couldn't check whether your Fanatically database has ", $preview->rows[0]['warnings'][0]);

        $result = $this->runImport($src, $tgt, $opts);
        self::assertCount(1, $result->rows, 'Run stops before any step');
        $row = $result->rows[0];
        self::assertSame('Fanatically database', $row['type']);
        self::assertStringContainsString('a KIM table (kim)', $row['errors'][0]);
        self::assertStringEndsWith('Nothing was imported.', $row['errors'][0]);
        self::assertSame(0, (int) $tgt->query('SELECT COUNT(*) FROM owned')->fetchColumn(), 'Nothing was written');
        self::assertSame(0, (int) $tgt->query('SELECT COUNT(*) FROM lstr_kim_members')->fetchColumn());
    }

    public function testAPartThatIsReallyMissingIsStillJustLeftOut(): void
    {
        // The fixture has no wishlist table: that's an older site, not a failed check.
        $src  = $this->moonSite();
        $opts = $this->options(['import_listings' => '1', 'import_wishlist' => '1']);

        $types = array_column((new \Luster\Import\FanaticallyImportSource())->preview($src, $this->makeOwnedTarget(), $opts)->rows, 'type');
        self::assertContains('Owned Listings', $types);
        self::assertNotContains('Fanatically database', $types);
        self::assertNotContains('Wishlist', $types);
    }

    // -----------------------------------------------------------------------
    // Members with no email
    // -----------------------------------------------------------------------

    public function testAMemberWithNoEmailIsListedByNumberAndListing(): void
    {
        $src = $this->moonSite();
        $src->exec("INSERT INTO members (id, listing_id, name, email) VALUES (40, 1, 'Nobody', '')");
        $src->exec("INSERT INTO members (id, listing_id, name, email) VALUES (41, 99, 'Nowhere', '  ')");
        $tgt = $this->makeOwnedTarget();

        $row = $this->resultRow($this->runImport($src, $tgt, $this->options(['import_listings' => '1', 'import_members' => '1'])), 'Members');

        self::assertContains(['label' => "Member #40 on 'Moon'", 'reason' => 'No email address'], $row['skipped_items']);
        self::assertContains(['label' => 'Member #41 on Fanatically listing #99', 'reason' => 'No email address'], $row['skipped_items']);
        self::assertSame(2, $row['not_imported']);
        self::assertSame(1, $row['created']);
        foreach ($row['skipped_items'] as $item) {
            self::assertNotSame('', trim($item['label']), 'Every skipped member has a label');
        }
    }

    // -----------------------------------------------------------------------
    // FansFansFans IDs
    // -----------------------------------------------------------------------

    public function testThePreviewSaysFansFansFansIdsAreKeptAndRunKeepsThem(): void
    {
        $src = $this->moonSite();
        $src->exec("ALTER TABLE listings ADD COLUMN fansfansfans_id TEXT NOT NULL DEFAULT ''");
        $src->exec("UPDATE listings SET fansfansfans_id = '4321' WHERE id = 1");
        $tgt  = $this->makeOwnedTarget();
        $opts = $this->options(['import_listings' => '1']);

        $warnings = $this->previewWarnings($src, $tgt, $opts);
        self::assertSomeWarningContains($warnings, 'Data kept — 1 listing(s) have FansFansFans IDs. Luster keeps each one with its listing');
        foreach ($warnings as $warning) {
            self::assertFalse(str_contains($warning, 'FansFansFans') && str_contains($warning, 'dropped'), "No line says they're dropped: {$warning}");
        }

        $this->runImport($src, $tgt, $opts);
        $moon = (int) $tgt->query("SELECT listingid FROM owned WHERE url = '" . self::MOON . "'")->fetchColumn();
        self::assertSame(
            [['listing_id' => $moon, 'external_id' => '4321']],
            $tgt->query("SELECT listing_id, external_id FROM lstr_listing_external_refs WHERE source = 'fansfansfans'")->fetchAll(PDO::FETCH_ASSOC),
        );
    }

    public function testNoFansFansFansColumnMeansNoLine(): void
    {
        foreach ($this->previewWarnings($this->moonSite(), $this->makeOwnedTarget(), $this->options(['import_listings' => '1'])) as $warning) {
            self::assertStringNotContainsString('FansFansFans', $warning);
        }
    }

    // -----------------------------------------------------------------------
    // Luster's KIM list
    // -----------------------------------------------------------------------

    public function testAKimListLusterCantReadStopsTheKimStep(): void
    {
        $src = $this->moonSite();
        $src->exec("INSERT INTO kim (listing_id, name, email) VALUES (1, 'Kay', 'k@fans.test'), (1, 'Lu', 'l@fans.test')");
        $tgt = $this->makeOwnedTarget($this->makeTracingPdo());
        $tgt->failOn = '/^SELECT id FROM lstr_kim_members WHERE/'; // the lookup each entry uses, prepared first

        $row = $this->resultRow($this->runImport($src, $tgt, $this->options(['import_listings' => '1', 'import_kim' => '1'])), 'KIM List');

        self::assertSame(0, (int) $tgt->query('SELECT COUNT(*) FROM lstr_kim_members')->fetchColumn(), 'Nobody is added as if the list were empty');
        self::assertCount(1, $row['errors']);
        self::assertStringStartsWith("Luster couldn't read its KIM list", $row['errors'][0]);
        self::assertSame([0, 0, 0, 2], [$row['created'], $row['updated'], $row['unchanged'], $row['not_imported']],
            'Both entries were read and neither came over');
    }

    public function testAKimListLusterCantAddToStopsOnlyTheKimStep(): void
    {
        // Unit 7-4c: the insert is prepared inside the step's own check, so a failure
        // there stops this step, never the whole import.
        $src = $this->moonSite();
        $src->exec("INSERT INTO kim (listing_id, name, email) VALUES (1, 'Kay', 'k@fans.test')");
        $tgt = $this->makeOwnedTarget($this->makeTracingPdo());
        $tgt->failOn = '/^INSERT INTO lstr_kim_members/';

        $result = $this->runImport($src, $tgt, $this->options(['import_listings' => '1', 'import_kim' => '1', 'import_members' => '1']));
        $row    = $this->resultRow($result, 'KIM List');

        self::assertStringStartsWith("Luster couldn't get its KIM list ready to add to", $row['errors'][0] ?? '');
        self::assertSame([0, 0, 0, 1], [$row['created'], $row['updated'], $row['unchanged'], $row['not_imported']]);
        self::assertSame(1, $this->resultRow($result, 'Members')['created'], 'The rest of the import ran');
    }

    public function testAKimLookupThatFailsCostsThatEntryOnly(): void
    {
        // Unit 7-4c: each entry asks Luster's KIM list whether it's there already. When
        // that one question fails, the entry isn't added (it might be there), says why,
        // and the rest of the step and the steps after it go on.
        $src = $this->moonSite();
        $src->exec("INSERT INTO kim (listing_id, name, email) VALUES (1, 'Kay', 'k@fans.test'), (1, 'Lu', 'l@fans.test')");
        $src->exec("CREATE TABLE adoption_applications (
            id INTEGER PRIMARY KEY, listing_id INTEGER NOT NULL, name TEXT NOT NULL DEFAULT '', email TEXT NOT NULL DEFAULT '',
            url TEXT NOT NULL DEFAULT '', message TEXT NOT NULL DEFAULT '', applied_at TEXT NULL)");
        $src->exec("INSERT INTO adoption_applications (id, listing_id, name, email) VALUES (1, 1, 'Ada', 'ada@fans.test')");
        $tgt = $this->makeOwnedTarget($this->makeTracingPdo());
        $tgt->exec("CREATE TABLE lstr_adoption_applications (
            id INTEGER PRIMARY KEY AUTOINCREMENT, fanlisting_id INTEGER NOT NULL, name TEXT NOT NULL DEFAULT '',
            email TEXT NOT NULL DEFAULT '', url TEXT NOT NULL DEFAULT '', message TEXT NULL, admin_notes TEXT NULL,
            applied_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            status TEXT NOT NULL DEFAULT 'pending' CHECK (status IN ('pending','approved','rejected','granted')))");
        FailingStatement::reset();
        FailingStatement::$startsWith = 'SELECT id FROM lstr_kim_members WHERE';
        FailingStatement::$failAt     = 1;
        $tgt->setAttribute(PDO::ATTR_STATEMENT_CLASS, [FailingStatement::class]);
        // The simulated error's own words go to PHP's error log, here a file of the test's own.
        $log       = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lstr_kim_lookup_' . bin2hex(random_bytes(6)) . '.txt';
        $logBefore = ini_set('error_log', $log);

        try {
            $result = $this->runImport($src, $tgt, $this->options(['import_listings' => '1', 'import_kim' => '1', 'fn_import_adoption' => '1']));
        } finally {
            FailingStatement::reset();
            ini_set('error_log', (string) $logBefore);
            if (is_file($log)) {
                unlink($log);
            }
        }
        $kim = $this->resultRow($result, 'KIM List');

        self::assertCount(1, $kim['errors']);
        self::assertStringStartsWith("KIM 'k@fans.test': Luster couldn't check whether they're on its KIM list already", $kim['errors'][0]);
        self::assertSame([1, 0, 0, 1], [$kim['created'], $kim['updated'], $kim['unchanged'], $kim['not_imported']]);
        self::assertSame(['l@fans.test'], $tgt->query('SELECT email FROM lstr_kim_members')->fetchAll(PDO::FETCH_COLUMN), 'Kay was never added on a guess');
        self::assertSame(1, $this->resultRow($result, 'Adoption Applications')['created'], 'The step after KIM ran');
    }

    public function testAKimListLusterCanReadStillImports(): void
    {
        $src = $this->moonSite();
        $src->exec("INSERT INTO kim (listing_id, name, email) VALUES (1, 'Kay', 'k@fans.test')");
        $tgt = $this->makeOwnedTarget();

        $row = $this->resultRow($this->runImport($src, $tgt, $this->options(['import_listings' => '1', 'import_kim' => '1'])), 'KIM List');

        self::assertSame([], $row['errors']);
        self::assertSame(1, $row['created']);
    }
}
