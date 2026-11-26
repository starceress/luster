<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Import\FanaticallySourceKey;
use Luster\Import\ListingAdminSourceKey;
use Luster\Tests\Unit\Support\FanaticallyImportFixture;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Fanatically Phase 2A: an import knows which Fanatically site it came from.
 *
 * Every Fanatically site numbers its listings from 1, so listing #1 from a
 * second site used to land in listing #1 from the first. Each site's listing
 * records are now kept under its own Source ID ('fanatically:<key>'), and a
 * listing whose record and address disagree, or whose address belongs to more
 * than one Luster listing, isn't imported at all.
 */
final class FanaticallySourceIdentityTest extends TestCase
{
    use FanaticallyImportFixture;

    /** @return array<string, array{0: string}> */
    public static function strategyProvider(): array
    {
        return ['Skip' => ['skip'], 'Overwrite' => ['overwrite']];
    }

    private function setSiteUrl(PDO $src, string $url): void
    {
        $src->prepare("INSERT OR REPLACE INTO settings (setting_key, setting_value) VALUES ('site_url', ?)")->execute([$url]);
    }

    /** A Luster listing with a real member table. */
    private function lusterListing(PDO $tgt, int $id, string $title, string $url): void
    {
        $table = 'tbl_' . $id;
        $tgt->prepare('INSERT INTO owned (listingid, dbtable, title, subject, url) VALUES (?, ?, ?, ?, ?)')
            ->execute([$id, $table, $title, $title, $url]);
        $tgt->exec("CREATE TABLE {$table} (
            email TEXT NOT NULL PRIMARY KEY, name TEXT NOT NULL DEFAULT '', country TEXT NOT NULL DEFAULT '',
            url TEXT NOT NULL DEFAULT '', pending INTEGER NOT NULL DEFAULT 0, password TEXT NOT NULL DEFAULT '',
            showemail INTEGER NOT NULL DEFAULT 1, showurl INTEGER NOT NULL DEFAULT 1, added TEXT NULL)");
    }

    /** @return array<int, array{title: string, url: string}> Every Luster listing, by id */
    private function listings(PDO $tgt): array
    {
        $out = [];
        foreach ($tgt->query('SELECT listingid, title, url FROM owned ORDER BY listingid')->fetchAll() as $row) {
            $out[(int) $row['listingid']] = ['title' => (string) $row['title'], 'url' => (string) $row['url']];
        }
        return $out;
    }

    /** @return array<string, int> "source/external id" => Luster listing, every listing record */
    private function records(PDO $tgt): array
    {
        $out = [];
        foreach ($tgt->query('SELECT source, external_id, listing_id FROM lstr_listing_external_refs ORDER BY source, external_id')->fetchAll() as $row) {
            $out[$row['source'] . '/' . $row['external_id']] = (int) $row['listing_id'];
        }
        return $out;
    }

    /** @return list<string> Members' emails in one Luster listing's table */
    private function membersOf(PDO $tgt, int $listingId): array
    {
        $table = (string) $tgt->query("SELECT dbtable FROM owned WHERE listingid = {$listingId}")->fetchColumn();
        return array_map('strval', $tgt->query("SELECT email FROM `{$table}` ORDER BY email")->fetchAll(PDO::FETCH_COLUMN));
    }

    // -----------------------------------------------------------------------
    // Two sites
    // -----------------------------------------------------------------------

    /** @dataProvider strategyProvider */
    public function testListingOneFromTwoSitesStaysTwoListings(string $strategy): void
    {
        $siteA = $this->makeSource();
        $this->addSourceListing($siteA, 1, 'Moon', 'https://a.test/moon');
        $this->addSourceMember($siteA, 1, 'a@example.com');
        $siteB = $this->makeSource();
        $this->addSourceListing($siteB, 1, 'Sun', 'https://b.test/sun');
        $this->addSourceMember($siteB, 1, 'b@example.com');
        $tgt  = $this->makeOwnedTarget();
        $opts = static fn(string $site): array => [
            'import_listings' => '1', 'import_members' => '1', 'conflict_strategy' => $strategy, 'fn_source_id' => $site,
        ];

        $this->runImport($siteA, $tgt, $this->options($opts('site-a')));
        $this->runImport($siteB, $tgt, $this->options($opts('site-b')));
        $this->runImport($siteA, $tgt, $this->options($opts('site-a')));

        self::assertSame([1 => ['title' => 'Moon', 'url' => 'https://a.test/moon'], 2 => ['title' => 'Sun', 'url' => 'https://b.test/sun']],
            $this->listings($tgt), "Site B's listing #1 is its own listing, and site A's again is found again");
        self::assertSame(['fanatically:site-a/1' => 1, 'fanatically:site-b/1' => 2], $this->records($tgt));
        self::assertSame(['a@example.com'], $this->membersOf($tgt, 1));
        self::assertSame(['b@example.com'], $this->membersOf($tgt, 2));
    }

    public function testTheSourceIdComesFromTheSitesInstallationUrl(): void
    {
        $src = $this->makeSource();
        $this->setSiteUrl($src, 'https://Fans.Test/admin/');
        $this->addSourceListing($src, 1, 'Moon', 'https://fans.test/moon');
        $tgt  = $this->makeOwnedTarget();
        $opts = $this->options(['import_listings' => '1', 'fn_source_id' => '']);
        $key  = substr(sha1('fans.test/admin|'), 0, 12);

        self::assertSomeWarningContains($this->previewRow($src, $tgt, $opts, 'Owned Listings')['warnings'],
            "Listings will be saved under Source ID {$key}, worked out from this Fanatically site's Installation URL.");
        $row = $this->resultRow($this->runImport($src, $tgt, $opts), 'Owned Listings');

        self::assertSame(['fanatically:' . $key . '/1' => 1], $this->records($tgt));
        self::assertSomeWarningContains($row['warnings'], "Source ID for this Fanatically site: {$key}.");
        self::assertSomeWarningContains($row['warnings'], "set LUSTER_FN_SOURCE to \"{$key}\" in this site's luster-bridge.php");
        // Unit 6-8b: the download can fill it in.
        self::assertSomeWarningContains($row['warnings'], 'only use this site\'s listings. The Fanatically Bridge page (Admin, Collective, Migration & Bridges) has a download for each site with it filled in.');
    }

    public function testATypedSourceIdIsNamedOnThePreview(): void
    {
        $src = $this->makeSource();
        $this->addSourceListing($src, 1, 'Moon', 'https://fans.test/moon');

        self::assertSomeWarningContains(
            $this->previewRow($src, $this->makeOwnedTarget(), $this->options(['import_listings' => '1']), 'Owned Listings')['warnings'],
            'Listings will be saved under the Source ID you entered: test-site.'
        );
    }

    public function testALiveConnectionAndAnUploadedDumpOfOneSiteGetTheSameSourceId(): void
    {
        $live = $this->makeSource();
        $this->setSiteUrl($live, 'https://fans.test/admin');
        $this->addSourceListing($live, 1, 'Moon', 'https://fans.test/moon');

        // An uploaded .sql dump's tables get a temporary prefix in front of the real one.
        $dump = $this->makeSource();
        $this->setSiteUrl($dump, 'https://fans.test/admin');
        $this->addSourceListing($dump, 1, 'Moon', 'https://fans.test/moon');
        foreach (['listings', 'members', 'settings', 'codes', 'kim', 'affiliates'] as $table) {
            $dump->exec("ALTER TABLE {$table} RENAME TO lstrdump_{$table}");
        }

        $fromLive = $this->makeOwnedTarget();
        $this->runImport($live, $fromLive, $this->options(['import_listings' => '1', 'fn_source_id' => '']));
        $fromDump = $this->makeOwnedTarget();
        $this->runImport($dump, $fromDump, $this->options(['import_listings' => '1', 'fn_source_id' => '', '_dump_table_prefix' => 'lstrdump_']));

        self::assertCount(1, $this->records($fromLive));
        self::assertSame($this->records($fromLive), $this->records($fromDump));
    }

    public function testADomainMoveWithTheOldSourceIdTypedFindsTheOldListings(): void
    {
        $src = $this->makeSource();
        $this->setSiteUrl($src, 'https://old.test/fan');
        $this->addSourceListing($src, 1, 'Moon', 'https://old.test/moon');
        $tgt = $this->makeOwnedTarget();
        $this->runImport($src, $tgt, $this->options(['import_listings' => '1', 'fn_source_id' => '']));
        $oldKey = substr(sha1('old.test/fan|'), 0, 12);

        // The site moved, so its address and its listings' addresses changed.
        $this->setSiteUrl($src, 'https://new.test/fan');
        $src->exec("UPDATE listings SET url = 'https://new.test/moon'");
        $this->runImport($src, $tgt, $this->options([
            'import_listings' => '1', 'conflict_strategy' => 'overwrite', 'fn_source_id' => $oldKey,
        ]));

        self::assertSame([1 => ['title' => 'Moon', 'url' => 'https://new.test/moon']], $this->listings($tgt), 'Found by its record, not added again');
        self::assertSame(["fanatically:{$oldKey}/1" => 1], $this->records($tgt));
    }

    // -----------------------------------------------------------------------
    // No Source ID: nothing is written
    // -----------------------------------------------------------------------

    /** @return array<string, array{0: ?string, 1: string}> */
    public static function noKeyProvider(): array
    {
        return [
            'no Installation URL'   => [null, FanaticallySourceKey::NO_ADDRESS_MESSAGE],
            'a blank one'           => ['  ', FanaticallySourceKey::NO_ADDRESS_MESSAGE],
            'no host'               => ['https:///Moon', FanaticallySourceKey::unusableAddressMessage('https:///Moon')],
            'not a web address'     => ['ftp://fans.test', FanaticallySourceKey::unusableAddressMessage('ftp://fans.test')],
            'just words'            => ['not a url', FanaticallySourceKey::unusableAddressMessage('not a url')],
        ];
    }

    /** @dataProvider noKeyProvider */
    public function testASiteWithoutAUsableAddressIsRefusedBeforeAnyWrite(?string $siteUrl, string $message): void
    {
        $src = $this->makeSource();
        if ($siteUrl !== null) {
            $this->setSiteUrl($src, $siteUrl);
        }
        $this->addSourceListing($src, 1, 'Moon', 'https://fans.test/moon');
        $this->addSourceMember($src, 1, 'fan@example.com');
        $tgt  = $this->makeOwnedTarget();
        $opts = $this->options(['import_listings' => '1', 'import_members' => '1', 'fn_source_id' => '']);

        self::assertSame(["Can't import — " . $message], $this->previewRow($src, $tgt, $opts, 'Source ID')['warnings']);
        $result = $this->runImport($src, $tgt, $opts);

        self::assertSame([$message . ' Nothing was imported.'], $this->resultRow($result, 'Source ID')['errors']);
        self::assertCount(1, $result->rows);
        self::assertSame([], $this->listings($tgt));
        self::assertSame([], $this->records($tgt));
    }

    public function testSettingsThatCantBeReadAreRefusedForThatReason(): void
    {
        $src = $this->makeSource();
        $src->exec('DROP TABLE settings');
        $this->addSourceListing($src, 1, 'Moon', 'https://fans.test/moon');
        $tgt  = $this->makeOwnedTarget();
        $opts = $this->options(['import_listings' => '1', 'fn_source_id' => '']);

        self::assertSomeWarningContains($this->previewRow($src, $tgt, $opts, 'Source ID')['warnings'],
            "couldn't read this Fanatically site's settings to find its Installation URL");
        self::assertSomeWarningContains($this->resultRow($this->runImport($src, $tgt, $opts), 'Source ID')['errors'],
            "couldn't read this Fanatically site's settings");
        self::assertSame([], $this->listings($tgt));
    }

    public function testABadTypedSourceIdIsRefusedEvenWhenNothingNeedsOne(): void
    {
        $src  = $this->makeSource();
        $tgt  = $this->makeOwnedTarget();
        $opts = $this->options(['import_kim' => '1', 'fn_source_id' => 'Old Site!']);

        self::assertSame(["Can't import — " . ListingAdminSourceKey::INVALID_ID_MESSAGE],
            $this->previewRow($src, $tgt, $opts, 'Source ID')['warnings']);
        self::assertSame([ListingAdminSourceKey::INVALID_ID_MESSAGE . ' Nothing was imported.'],
            $this->resultRow($this->runImport($src, $tgt, $opts), 'Source ID')['errors']);
    }

    public function testNoSourceIdIsNeededWhenNothingKeepsRecords(): void
    {
        $result = $this->runImport($this->makeSource(), $this->makeOwnedTarget(), $this->options(['import_kim' => '1', 'fn_source_id' => '']));

        self::assertNotContains('Source ID', array_column($result->rows, 'type'));
    }

    /** @return array<string, array{0: string}> */
    public static function keyedStepProvider(): array
    {
        return [
            'categories'       => ['import_categories'],
            'joined listings'  => ['import_joined'],
            'wishes'           => ['import_wishlist'],
            'affiliates'       => ['import_affiliates'],
            'codes'            => ['import_codes'],
            'adoption'         => ['fn_import_adoption'],
        ];
    }

    /**
     * Each of these keeps records under the Source ID, and can run without
     * Listings (collective affiliates and codes, categories, wishes, joined).
     *
     * @dataProvider keyedStepProvider
     */
    public function testEveryStepThatKeepsRecordsNeedsASourceId(string $step): void
    {
        $tgt    = $this->makeOwnedTarget();
        $result = $this->runImport($this->makeSource(), $tgt, $this->options([$step => '1', 'fn_source_id' => '']));

        self::assertSame([FanaticallySourceKey::NO_ADDRESS_MESSAGE . ' Nothing was imported.'], $this->resultRow($result, 'Source ID')['errors']);
        self::assertCount(1, $result->rows);
    }

    // -----------------------------------------------------------------------
    // A record and an address that disagree
    // -----------------------------------------------------------------------

    /**
     * Fanatically listing #1 was imported as Moon. Since then its address in
     * Fanatically changed to Luna's, a different Luster listing. It has a
     * member, a queued update, a code, a KIM entry, an affiliate and a Closed
     * status, none of which may land in either listing.
     */
    private function recordAndAddressDisagree(PDO $src, PDO $tgt): void
    {
        $this->addSourceListing($src, 1, 'Moon', 'https://fans.test/moon');
        $this->runImport($src, $tgt, $this->options(['import_listings' => '1']));
        $this->lusterListing($tgt, 2, 'Luna', 'https://fans.test/luna');

        $src->exec("UPDATE listings SET url = 'https://fans.test/luna', title = 'Moon renamed', status = 'closed' WHERE id = 1");
        $this->addSourceMember($src, 1, 'fan@example.com', true, null, json_encode(['name' => 'New Name']));
        $src->exec("INSERT INTO codes (listing_id, size_label, file_name) VALUES (1, '88x31', 'moon.png')");
        $src->exec("INSERT INTO kim (listing_id, name, email) VALUES (1, 'Kim', 'kim@example.com')");
        $src->exec("INSERT INTO affiliates (subject, url, listing_ids) VALUES ('Friend', 'https://friend.test', '[1]')");
    }

    /** @return array<string,string> */
    private function everything(): array
    {
        return [
            'import_listings' => '1', 'import_members' => '1', 'import_codes' => '1', 'import_kim' => '1',
            'import_affiliates' => '1',
        ];
    }

    /** @dataProvider strategyProvider */
    public function testARecordAndAnAddressThatDisagreeAreRefused(string $strategy): void
    {
        $src = $this->makeSource();
        $tgt = $this->makeOwnedTarget();
        $this->recordAndAddressDisagree($src, $tgt);
        $before = $this->listings($tgt);
        $opts   = $this->options($this->everything() + ['conflict_strategy' => $strategy]);
        $why    = 'Fanatically listing #1 (Moon renamed) was imported before as "Moon", but its address now belongs to "Luna" in Luster.';

        $preview = $this->previewRow($src, $tgt, $opts, 'Owned Listings');
        self::assertSame([0, 1], [$preview['import'], $preview['skip']]);
        self::assertSomeWarningContains($preview['warnings'], $why);

        $result = $this->runImport($src, $tgt, $opts);
        $row    = $this->resultRow($result, 'Owned Listings');
        self::assertSame([0, 1], [$row['imported'], $row['skipped']]);
        self::assertSomeWarningContains($row['warnings'], $why);
        self::assertSame([], $row['errors']);

        self::assertSame($before, $this->listings($tgt), 'Neither listing changes');
        self::assertSame([self::fixtureRefSource() . '/1' => 1], $this->records($tgt), 'The record stays with Moon');
        self::assertSame([], $this->membersOf($tgt, 1));
        self::assertSame([], $this->membersOf($tgt, 2));
        foreach (['lstr_pending_updates', 'lstr_codes', 'lstr_kim_members', 'lstr_affiliates', 'lstr_listing_lifecycle'] as $table) {
            self::assertSame(0, (int) $tgt->query("SELECT COUNT(*) FROM {$table}")->fetchColumn(), "Nothing in {$table}");
        }
    }

    public function testARecordWithOtherListingsAtItsAddressStillFindsItsOwn(): void
    {
        $src = $this->makeSource();
        $this->addSourceListing($src, 1, 'Moon', 'https://fans.test/moon');
        $tgt = $this->makeOwnedTarget();
        $this->runImport($src, $tgt, $this->options(['import_listings' => '1']));
        // Someone gave another Luster listing the same address.
        $this->lusterListing($tgt, 2, 'Moon copy', 'https://fans.test/moon/');

        $row = $this->resultRow($this->runImport($src, $tgt, $this->options(['import_listings' => '1', 'conflict_strategy' => 'overwrite'])), 'Owned Listings');

        self::assertSame([], $row['errors']);
        self::assertSame([self::fixtureRefSource() . '/1' => 1], $this->records($tgt), 'The record says which one');
        self::assertCount(2, $this->listings($tgt));
    }

    // -----------------------------------------------------------------------
    // Two Luster listings at one address
    // -----------------------------------------------------------------------

    /** @dataProvider strategyProvider */
    public function testTwoLusterListingsAtOneAddressAreAmbiguous(string $strategy): void
    {
        $src = $this->makeSource();
        $this->addSourceListing($src, 1, 'Moon', 'https://fans.test/moon');
        $this->addSourceMember($src, 1, 'fan@example.com');
        $tgt = $this->makeOwnedTarget();
        // The same address once scheme, domain capitals and the trailing slash are set aside.
        $this->lusterListing($tgt, 1, 'Moon', 'http://fans.test/moon');
        $this->lusterListing($tgt, 2, 'Moon 2', 'https://FANS.test/moon/');
        $before = $this->listings($tgt);
        $opts   = $this->options(['import_listings' => '1', 'import_members' => '1', 'conflict_strategy' => $strategy]);
        $why    = 'Luster has more than one listing at the address of Fanatically listing #1 (Moon): "Moon" and "Moon 2".';

        self::assertSomeWarningContains($this->previewRow($src, $tgt, $opts, 'Owned Listings')['warnings'], $why);
        $result = $this->runImport($src, $tgt, $opts);

        self::assertSomeWarningContains($this->resultRow($result, 'Owned Listings')['warnings'], $why);
        self::assertSame($before, $this->listings($tgt));
        self::assertSame([], $this->records($tgt));
        self::assertSame([], $this->membersOf($tgt, 1));
        self::assertSame([], $this->membersOf($tgt, 2));
    }

    public function testCapitalsInFolderNamesMakeADifferentAddress(): void
    {
        $src = $this->makeSource();
        $this->addSourceListing($src, 1, 'Moon', 'https://fans.test/moon');
        $this->addSourceListing($src, 2, 'Sun', 'https://fans.test/sun');
        $tgt = $this->makeOwnedTarget();
        $this->lusterListing($tgt, 1, 'Moon', 'https://fans.test/Moon');
        $this->lusterListing($tgt, 2, 'Sun', 'http://FANS.TEST/sun/');

        $this->runImport($src, $tgt, $this->options(['import_listings' => '1']));

        self::assertSame([self::fixtureRefSource() . '/1' => 3, self::fixtureRefSource() . '/2' => 2], $this->records($tgt),
            '/Moon and /moon can be different folders; http, domain capitals and a trailing slash don\'t matter');
    }

    // -----------------------------------------------------------------------
    // Records earlier imports left, before Source IDs
    // -----------------------------------------------------------------------

    /**
     * Moon was imported before Source IDs, with an old shared record and the
     * field names it gave Fanatically's Color field. Since then its address
     * changed in Fanatically, so only the record can find it.
     */
    private function earlierImport(PDO $src, PDO $tgt): void
    {
        $this->lusterListing($tgt, 1, 'Moon', 'https://fans.test/moon');
        $tgt->exec("ALTER TABLE tbl_1 ADD COLUMN color TEXT NULL");
        $tgt->exec("INSERT INTO tbl_1 (email, name, color) VALUES ('fan@example.com', 'Fan', 'blue')");
        $tgt->exec("INSERT INTO lstr_listing_external_refs (listing_id, source, external_id, metadata_json)
            VALUES (1, 'fanatically', '1', '{\"field_map\":{\"Color\":\"color\"}}')");
        $this->addSourceListing($src, 1, 'Moon', 'https://fans.test/moon-new', [['name' => 'Color', 'label' => 'Colour']]);
    }

    public function testAnEarlierSharedRecordIsOnlyUsedWithTheTick(): void
    {
        $src = $this->makeSource();
        $tgt = $this->makeOwnedTarget();
        $this->earlierImport($src, $tgt);

        $this->runImport($src, $tgt, $this->options(['import_listings' => '1']));

        self::assertCount(2, $this->listings($tgt), 'Without the tick, nothing ties it to Moon');
        self::assertSame(['fanatically/1' => 1, self::fixtureRefSource() . '/1' => 2], $this->records($tgt));
    }

    public function testTheTickClaimsAnEarlierSharedRecordWithItsFieldNames(): void
    {
        $src = $this->makeSource();
        $tgt = $this->makeOwnedTarget();
        $this->earlierImport($src, $tgt);
        $opts = $this->options(['import_listings' => '1', 'conflict_strategy' => 'overwrite', 'fn_match_earlier' => '1']);

        $row = $this->resultRow($this->runImport($src, $tgt, $opts), 'Owned Listings');

        self::assertSame([], $row['errors']);
        self::assertSame([1 => ['title' => 'Moon', 'url' => 'https://fans.test/moon-new']], $this->listings($tgt));
        self::assertSame(['fanatically/1' => 1, self::fixtureRefSource() . '/1' => 1], $this->records($tgt),
            "This site's record is written; the shared one is left alone");
        self::assertNotContains('color_2', array_column($tgt->query('PRAGMA table_info(tbl_1)')->fetchAll(), 'name'),
            'Color keeps the column it had');
        $meta = json_decode((string) $tgt->query("SELECT metadata_json FROM lstr_listing_external_refs WHERE source = '" . self::fixtureRefSource() . "'")->fetchColumn(), true);
        self::assertSame(['Color' => 'color'], $meta['field_map'] ?? null);

        // From now on this site's own record finds it, tick or not.
        $this->runImport($src, $tgt, $this->options(['import_listings' => '1', 'conflict_strategy' => 'overwrite']));
        self::assertCount(1, $this->listings($tgt));
    }

    public function testAClaimedRecordKeepsItsFieldNamesEvenIfSavingThemFails(): void
    {
        $src = $this->makeSource();
        $tgt = $this->makeOwnedTarget($this->makeTracingPdo());
        $this->earlierImport($src, $tgt);

        $tgt->failOn = '/UPDATE lstr_listing_external_refs SET metadata_json/';
        $this->runImport($src, $tgt, $this->options(['import_listings' => '1', 'conflict_strategy' => 'overwrite', 'fn_match_earlier' => '1']));
        $tgt->failOn = null;

        $meta = json_decode((string) $tgt->query("SELECT metadata_json FROM lstr_listing_external_refs WHERE source = '" . self::fixtureRefSource() . "'")->fetchColumn(), true);
        self::assertSame(['Color' => 'color'], $meta['field_map'] ?? null, 'Written with the record itself');
    }

    public function testAnEarlierSharedRecordThatDisagreesWithTheAddressIsRefused(): void
    {
        $src = $this->makeSource();
        $tgt = $this->makeOwnedTarget();
        $this->earlierImport($src, $tgt);
        $this->lusterListing($tgt, 2, 'Luna', 'https://fans.test/moon-new');
        $before = $this->listings($tgt);

        $row = $this->resultRow($this->runImport($src, $tgt, $this->options([
            'import_listings' => '1', 'conflict_strategy' => 'overwrite', 'fn_match_earlier' => '1',
        ])), 'Owned Listings');

        self::assertSomeWarningContains($row['warnings'], 'was imported before as "Moon", but its address now belongs to "Luna"');
        self::assertSame($before, $this->listings($tgt));
        self::assertSame(['fanatically/1' => 1], $this->records($tgt));
    }

    // -----------------------------------------------------------------------
    // A source address that changes while the import runs
    // -----------------------------------------------------------------------

    /**
     * Moon and Sun are imported. On the next run, Moon gets a new member, and
     * $newUrl becomes Moon's address in Fanatically after the import has
     * planned where every listing goes, just before it saves them.
     */
    private function moonMovesMidImport(PDO $src, PDO $tgt, string $newUrl): void
    {
        $this->addSourceListing($src, 1, 'Moon', 'https://fans.test/moon');
        $this->addSourceListing($src, 2, 'Sun', 'https://fans.test/sun');
        $this->runImport($src, $tgt, $this->options(['import_listings' => '1', 'import_members' => '1']));
        $this->addSourceMember($src, 1, 'fan@example.com');

        $reads = 0;
        $src->beforeStatement = static function (string $sql) use ($src, $newUrl, &$reads): void {
            if (str_contains($sql, 'SELECT * FROM `listings` ORDER BY id ASC') && ++$reads === 2) {
                $src->quiet("UPDATE listings SET url = '{$newUrl}' WHERE id = 1");
            }
        };
    }

    /** @dataProvider strategyProvider */
    public function testAListingWhoseAddressChangesMidImportIsntWritten(string $strategy): void
    {
        $src = $this->makeSource($this->makeTracingPdo());
        $tgt = $this->makeOwnedTarget();
        $this->moonMovesMidImport($src, $tgt, 'https://fans.test/sun');
        $before = $this->listings($tgt);

        $result = $this->runImport($src, $tgt, $this->options([
            'import_listings' => '1', 'import_members' => '1', 'conflict_strategy' => $strategy,
        ]));
        $row = $this->resultRow($result, 'Owned Listings');

        self::assertSame([], $this->membersOf($tgt, 1), "Moon's new member isn't written");
        self::assertSame($before, $this->listings($tgt), "Moon doesn't take Sun's address");
        self::assertSame([
            "Fanatically listing #1 (Moon): its address changed in Fanatically while this import was running, so it wasn't imported and nothing was saved for it. Import again to bring it over.",
            "The 1 listing(s) after it weren't imported either, because where they belong was worked out with its old address. Import again to bring them over.",
        ], $row['errors']);

        // Run again, and Moon's new address is Sun's: a conflict, refused as usual.
        $src->beforeStatement = null;
        $again = $this->resultRow($this->runImport($src, $tgt, $this->options([
            'import_listings' => '1', 'import_members' => '1', 'conflict_strategy' => $strategy,
        ])), 'Owned Listings');
        self::assertSomeWarningContains($again['warnings'], 'Fanatically listing #1 (Moon) was imported before as "Moon", but its address now belongs to "Sun"');
        self::assertSame($before, $this->listings($tgt));
        self::assertSame([], $this->membersOf($tgt, 1));
    }

    public function testAChangeThatLeavesTheSameAddressStillImports(): void
    {
        $src = $this->makeSource($this->makeTracingPdo());
        $tgt = $this->makeOwnedTarget();
        $this->moonMovesMidImport($src, $tgt, 'http://FANS.test/moon/');

        $row = $this->resultRow($this->runImport($src, $tgt, $this->options([
            'import_listings' => '1', 'import_members' => '1',
        ])), 'Owned Listings');

        self::assertSame([], $row['errors']);
        self::assertSame(['fan@example.com'], $this->membersOf($tgt, 1));
    }

    // -----------------------------------------------------------------------
    // The preview and the import agree
    // -----------------------------------------------------------------------

    public function testThePreviewCountsWhatTheImportDoes(): void
    {
        $src = $this->makeSource();
        $tgt = $this->makeOwnedTarget();
        $this->recordAndAddressDisagree($src, $tgt);
        $this->addSourceListing($src, 2, 'Sun', 'https://fans.test/sun');
        $opts = $this->options(['import_listings' => '1']);

        $preview = $this->previewRow($src, $tgt, $opts, 'Owned Listings');
        $row     = $this->resultRow($this->runImport($src, $tgt, $opts), 'Owned Listings');

        self::assertSame([2, 1, 1], [$preview['found'], $preview['import'], $preview['skip']]);
        self::assertSame([1, 1], [$row['imported'], $row['skipped']]);
    }
}
