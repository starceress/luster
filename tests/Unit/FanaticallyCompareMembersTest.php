<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Import\FanaticallyComparison;
use Luster\Import\FanaticallyImportSource;
use Luster\Tests\Unit\Support\FanaticallyImportFixture;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Compare's Members and Queued updates (Unit 7-7a2, plan design F): every Fanatically
 * member through its listing's Luster member table, by address, with values made what
 * the import writes; every Luster member nobody in Fanatically has; and every queued
 * request, against what Luster has queued for this site and the import's history.
 */
final class FanaticallyCompareMembersTest extends TestCase
{
    use FanaticallyImportFixture;

    private const MOON = 'https://fans.test/moon';

    private static function header(): array
    {
        return ['at' => '2026-11-29T10:00:00Z', 'copy' => ['kind' => 'live', 'where' => 'this_server', 'uploaded' => null]];
    }

    private function compare(PDO $src, PDO $tgt): FanaticallyComparison
    {
        return $this->previewAdapter($tgt)->compare($src, $tgt, $this->options(['import_listings' => '1', 'import_members' => '1']), self::header());
    }

    /** Moon (with an "era" field) and its members, imported. @return array{0: PDO, 1: PDO, 2: string} with Moon's member table */
    private function imported(?\Closure $more = null): array
    {
        $src = $this->makeSource();
        $this->addSourceListing($src, 1, 'Moon', self::MOON, [['name' => 'era', 'type' => 'text']]);
        $this->addSourceMember($src, 1, 'a@fans.test', true, ['era' => '90s']);
        $this->addSourceMember($src, 1, 'b@fans.test', false, ['era' => '00s']);
        if ($more !== null) {
            $more($src);
        }
        $tgt    = $this->makeOwnedTarget();
        $result = $this->runImport($src, $tgt, $this->options(['import_listings' => '1', 'import_members' => '1']));
        self::assertFalse($result->hasErrors(), $result->toText());
        return [$src, $tgt, (string) $tgt->query('SELECT dbtable FROM owned')->fetchColumn()];
    }

    /** @return list<string> "kind: group: label: what" */
    private static function items(FanaticallyComparison $c, string $section = 'members'): array
    {
        return array_map(static fn(array $i): string => "{$i['kind']}: {$i['group']}: {$i['label']}: {$i['what']}", $c->section($section)['items']);
    }

    // ---- Members --------------------------------------------------------------

    public function testACleanImportComparesClean(): void
    {
        [$src, $tgt] = $this->imported();

        $c = $this->compare($src, $tgt);

        self::assertSame(FanaticallyComparison::COMPARED, $c->section('members')['state']);
        self::assertSame(2, $c->section('members')['matched']);
        self::assertSame([], self::items($c));
    }

    public function testWhatTheImportChangesOnPurposeIsntADifference(): void
    {
        [$src, $tgt, $table] = $this->imported(function (PDO $src): void {
            $this->addSourceMember($src, 1, ' C@Fans.Test ', true); // saved trimmed and lowercased
        });
        // A member's own choices, password and joined date are Luster's to keep.
        $tgt->exec("UPDATE `{$table}` SET showemail = 1, showurl = 0, password = 'changed', added = '2020-01-01'");

        $c = $this->compare($src, $tgt);

        self::assertSame([], self::items($c));
        self::assertSame(3, $c->section('members')['matched']);
    }

    public function testAMemberAddedInFanaticallySinceIsToCheck(): void
    {
        [$src, $tgt] = $this->imported();
        $this->addSourceMember($src, 1, 'new@fans.test');

        self::assertSame(
            ["check: 'Moon': new@fans.test: In Fanatically but not in Luster: it joined Fanatically after the import, or it was removed in Luster since."],
            self::items($this->compare($src, $tgt)),
        );
    }

    public function testAMemberRemovedInLusterIsToCheckToo(): void
    {
        [$src, $tgt, $table] = $this->imported();
        $tgt->exec("DELETE FROM `{$table}` WHERE email = 'b@fans.test'");

        self::assertSame(
            ["check: 'Moon': b@fans.test: In Fanatically but not in Luster: it joined Fanatically after the import, or it was removed in Luster since."],
            self::items($this->compare($src, $tgt)),
        );
    }

    public function testAMemberApprovedOrRenamedInLusterIsUnknown(): void
    {
        [$src, $tgt, $table] = $this->imported();
        $tgt->exec("UPDATE `{$table}` SET pending = 0, name = 'Bee' WHERE email = 'b@fans.test'");

        self::assertSame(
            ["unknown: 'Moon': b@fans.test: Its name, approval differ. It was changed in Fanatically or in Luster since the import: check which is right."],
            self::items($this->compare($src, $tgt)),
        );
    }

    public function testAFieldAnswerChangedIsNamedNeverShown(): void
    {
        [$src, $tgt] = $this->imported();
        $src->exec("UPDATE members SET custom_field_values = '{\"era\":\"80s\"}' WHERE email = 'a@fans.test'");

        $items = self::items($this->compare($src, $tgt));

        self::assertSame(["unknown: 'Moon': a@fans.test: Its answer to 'era' differs. It was changed in Fanatically or in Luster since the import: check which is right."], $items);
        self::assertStringNotContainsString('80s', $items[0], 'values are never saved in a Compare');
    }

    public function testAnAddressChangedIsOneOnEachSide(): void
    {
        [$src, $tgt] = $this->imported();
        $src->exec("UPDATE members SET email = 'a2@fans.test' WHERE email = 'a@fans.test'");

        self::assertSame(
            [
                "check: 'Moon': a2@fans.test: In Fanatically but not in Luster: it joined Fanatically after the import, or it was removed in Luster since.",
                "unknown: 'Moon': a@fans.test: In Luster but not in Fanatically: added in Luster, or removed from Fanatically since.",
            ],
            self::items($this->compare($src, $tgt)),
        );
    }

    public function testMembersTheImportLeavesOutAreExpected(): void
    {
        [$src, $tgt] = $this->imported(function (PDO $src): void {
            $src->exec("INSERT INTO members (listing_id, name, email) VALUES (1, 'Nobody', '')");
            $this->addSourceMember($src, 1, 'A@fans.test'); // a@ again
            $this->addSourceMember($src, 99, 'z@fans.test'); // a listing Fanatically doesn't have
        });

        self::assertSame(
            [
                "expected: 'Moon' (Fanatically #1): Member #3 on 'Moon': Not in Luster: it has no email address, and every Luster member needs one.",
                "expected: 'Moon': a@fans.test: In Fanatically more than once (the same address, or two listings that came over as one): the import made it one member in Luster.",
                "expected: Untitled (Fanatically #99): z@fans.test: Not in Luster: its listing isn't in Luster (see Listings).",
            ],
            self::items($this->compare($src, $tgt)),
        );
    }

    public function testAnswersToFieldsLusterDoesntHaveAreExpected(): void
    {
        [$src, $tgt] = $this->imported();
        $src->exec("UPDATE members SET custom_field_values = '{\"era\":\"90s\",\"pet\":\"cat\"}' WHERE email = 'a@fans.test'");

        self::assertSame(
            ["expected: 'Moon': Field answers: 1 answer(s) in Fanatically are to fields this Luster listing doesn't have, so the import left them out (a listing that was already in Luster keeps its own fields under Skip)."],
            self::items($this->compare($src, $tgt)),
        );
    }

    public function testWithoutAConnectionOfItsOwnMembersCantBeComparedAndSayWhy(): void
    {
        [$src, $tgt] = $this->imported();

        $c = (new FanaticallyImportSource())->compare($src, $tgt, $this->options(['import_listings' => '1']), self::header());

        self::assertSame(FanaticallyComparison::UNREAD, $c->section('members')['state']);
        self::assertStringStartsWith("Luster couldn't read the members: ", $c->section('members')['why']);
        self::assertSame(FanaticallyComparison::UNREAD, $c->section('queued')['state'], 'the queued updates go with the members');
        self::assertSame(1, $c->section('listings')['matched'], 'the listings are still compared');
    }

    public function testNothingIsLeftOnItsConnection(): void
    {
        [$src, $tgt] = $this->imported();

        $this->compare($src, $tgt);

        self::assertSame(0, (int) $tgt->query("SELECT COUNT(*) FROM sqlite_temp_master WHERE type = 'table'")->fetchColumn());
    }

    public function testMemoryOnALargeListingStaysUnderACeiling(): void
    {
        [$src, $tgt] = $this->imported(function (PDO $src): void {
            $src->beginTransaction();
            $insert = $src->prepare("INSERT INTO members (listing_id, name, email, country, custom_field_values, is_approved) VALUES (1, :n, :e, 'Canada', :v, 1)");
            for ($i = 0; $i < 3000; $i++) {
                $insert->execute(['n' => "Fan {$i}", 'e' => "fan{$i}@fans.test", 'v' => json_encode(['era' => str_repeat('an answer with some length ', 8)])]);
            }
            $src->commit();
        });

        // Only Compare's own peak: the import before it read every request at once.
        if (!function_exists('memory_reset_peak_usage')) {
            self::markTestSkipped('Needs PHP 8.2 to measure Compare on its own.');
        }
        gc_collect_cycles();
        memory_reset_peak_usage();
        $before = memory_get_usage();
        $c      = $this->compare($src, $tgt);
        $grew   = memory_get_peak_usage() - $before;

        self::assertSame(3002, $c->section('members')['matched']);
        self::assertLessThan(12 * 1024 * 1024, $grew, 'Fanatically is read in pages and addresses are kept in the database');
    }

    // ---- Queued updates ---------------------------------------------------------

    private function queuedSite(): array
    {
        return $this->imported(function (PDO $src): void {
            $this->addSourceMember($src, 1, 'c@fans.test', true, null, '{"name":"Cee"}');
            $this->addSourceMember($src, 1, 'd@fans.test', true, null, '{"password_hash":"$2y$10$secret"}');
        });
    }

    public function testARequestStillWaitingAgreesAndAPasswordOnlyOneIsExpected(): void
    {
        [$src, $tgt] = $this->queuedSite();

        $c = $this->compare($src, $tgt);

        self::assertSame(FanaticallyComparison::COMPARED, $c->section('queued')['state']);
        self::assertSame(1, $c->section('queued')['matched']);
        self::assertSame(
            ["expected: 'Moon': d@fans.test: Not queued in Luster: it only changes a password, and Luster never queues one."],
            self::items($c, 'queued'),
        );
    }

    public function testARequestHandledInLusterIsExpected(): void
    {
        [$src, $tgt] = $this->queuedSite();
        $tgt->exec('DELETE FROM lstr_pending_updates'); // approved or rejected

        self::assertContains(
            "expected: 'Moon': c@fans.test: Approved or rejected in Luster already, so it isn't waiting there.",
            self::items($this->compare($src, $tgt), 'queued'),
        );
    }

    public function testARequestChangedSinceIsUnknown(): void
    {
        [$src, $tgt] = $this->queuedSite();
        $src->exec("UPDATE members SET pending_update = '{\"name\":\"Cee Cee\"}' WHERE email = 'c@fans.test'");

        self::assertContains(
            "unknown: 'Moon': c@fans.test: Luster's queued request isn't the one in Fanatically. It was changed in Fanatically or in Luster since the import: check which is right.",
            self::items($this->compare($src, $tgt), 'queued'),
        );
    }

    public function testARequestChangedInLusterSinceIsUnknownToo(): void
    {
        foreach ([
            'its changes'  => "UPDATE lstr_pending_updates SET changes = '{\"name\":\"Someone Else\"}'",
            'its address'  => "UPDATE lstr_pending_updates SET member_email = 'other@fans.test'",
        ] as $what => $sql) {
            [$src, $tgt] = $this->queuedSite();
            $tgt->exec($sql);

            self::assertContains(
                "unknown: 'Moon': c@fans.test: Luster's queued request was changed in Luster since the import (its changes, address or listing). Check which is right.",
                self::items($this->compare($src, $tgt), 'queued'),
                $what,
            );
            self::assertSame(0, $this->compare($src, $tgt)->section('queued')['matched'], "{$what}: never agrees");
        }
    }

    public function testManyRequestsWithLongAnswersStayUnderAMemoryCeiling(): void
    {
        [$src, $tgt] = $this->imported(function (PDO $src): void {
            $src->beginTransaction();
            $insert = $src->prepare("INSERT INTO members (listing_id, name, email, country, is_approved, pending_update) VALUES (1, :n, :e, 'Canada', 1, :u)");
            for ($i = 0; $i < 3000; $i++) {
                $insert->execute(['n' => "Fan {$i}", 'e' => "fan{$i}@fans.test", 'u' => json_encode(['name' => "Fan {$i} renamed", 'custom_field_values' => json_encode(['era' => str_repeat('x', 9500)])])]);
            }
            $src->commit();
        });

        // Only Compare's own peak: the import before it read every request at once.
        if (!function_exists('memory_reset_peak_usage')) {
            self::markTestSkipped('Needs PHP 8.2 to measure Compare on its own.');
        }
        gc_collect_cycles();
        memory_reset_peak_usage();
        $before = memory_get_usage();
        $c      = $this->compare($src, $tgt);
        $grew   = memory_get_peak_usage() - $before;

        self::assertSame(3000, $c->section('queued')['matched'], 'every request waiting, as queued');
        self::assertLessThan(20 * 1024 * 1024, $grew, 'requests are read in pages, never all at once');
    }

    // ---- A repeated address (Unit 7-7a2, round 1) --------------------------------

    /** Two Fanatically listings at one address (one Luster listing), the same member in both, named differently. */
    private function sharedMember(string $strategy): array
    {
        $src = $this->makeSource();
        $this->addSourceListing($src, 1, 'Moon', self::MOON, [['name' => 'era', 'type' => 'text']]);
        $this->addSourceListing($src, 2, 'Moon Again', self::MOON, [['name' => 'era', 'type' => 'text']]);
        $src->exec("INSERT INTO members (listing_id, name, email, country, custom_field_values) VALUES (1, 'First', 'a@fans.test', 'Canada', '{\"era\":\"90s\"}')");
        $src->exec("INSERT INTO members (listing_id, name, email, country, custom_field_values) VALUES (2, 'Last', 'A@Fans.Test', 'Peru', '{}')");
        $tgt    = $this->makeOwnedTarget();
        $result = $this->runImport($src, $tgt, $this->options(['import_listings' => '1', 'import_members' => '1', 'conflict_strategy' => $strategy]));
        self::assertFalse($result->hasErrors(), $result->toText());
        return [$src, $tgt, (string) $tgt->query('SELECT dbtable FROM owned')->fetchColumn()];
    }

    public function testARepeatedAddressComparesWithWhatRunLeftIt(): void
    {
        foreach (['overwrite' => ['Last', 'Peru'], 'skip' => ['First', 'Canada']] as $strategy => [$name, $country]) {
            [$src, $tgt, $table] = $this->sharedMember($strategy);
            self::assertSame([$name, $country, '90s'], array_values($tgt->query("SELECT name, country, era FROM `{$table}`")->fetch(PDO::FETCH_ASSOC)), "{$strategy}: what Run left it");

            $c = $this->previewAdapter($tgt)->compare($src, $tgt, $this->options(['import_listings' => '1', 'import_members' => '1', 'conflict_strategy' => $strategy]), self::header());

            self::assertSame(
                ["expected: 'Moon': a@fans.test: In Fanatically more than once (the same address, or two listings that came over as one): the import made it one member in Luster."],
                self::items($c),
                "{$strategy}: only the note, no difference",
            );
            self::assertSame(1, $c->section('members')['matched'], "{$strategy}: compared once, and agrees");

            $tgt->exec("UPDATE `{$table}` SET country = 'Chile'");
            $after = self::items($this->previewAdapter($tgt)->compare($src, $tgt, $this->options(['import_listings' => '1', 'import_members' => '1', 'conflict_strategy' => $strategy]), self::header()));
            self::assertContains("unknown: 'Moon': a@fans.test: Its country differs. It was changed in Fanatically or in Luster since the import: check which is right.", $after, "{$strategy}: then a change shows");
        }
    }

    public function testUnderSkipALaterRowsAnswerIsntWhatLusterHas(): void
    {
        $src = $this->makeSource();
        $this->addSourceListing($src, 1, 'Moon', self::MOON, [['name' => 'era', 'type' => 'text']]);
        $this->addSourceListing($src, 2, 'Moon Again', self::MOON, [['name' => 'era', 'type' => 'text']]);
        // The first has no answer; the later one does, which Skip never writes.
        $src->exec("INSERT INTO members (listing_id, name, email, custom_field_values) VALUES (1, 'First', 'a@fans.test', '{}'), (2, 'Last', 'a@fans.test', '{\"era\":\"90s\"}')");
        $tgt     = $this->makeOwnedTarget();
        $options = $this->options(['import_listings' => '1', 'import_members' => '1']);
        $this->runImport($src, $tgt, $options);

        $c = $this->previewAdapter($tgt)->compare($src, $tgt, $options, self::header());

        self::assertSame(1, $c->section('members')['matched']);
        self::assertSame(0, $c->section('members')['counts']['unknown']);
    }

    public function testManyRepeatedAddressesWithLongAnswersStayUnderAMemoryCeiling(): void
    {
        $src = $this->makeSource();
        $this->addSourceListing($src, 1, 'Moon', self::MOON, [['name' => 'era', 'type' => 'text']]);
        $this->addSourceListing($src, 2, 'Moon Again', self::MOON, [['name' => 'era', 'type' => 'text']]);
        $src->beginTransaction();
        $insert = $src->prepare("INSERT INTO members (listing_id, name, email, country, custom_field_values) VALUES (:l, :n, :e, 'Canada', :v)");
        foreach ([1, 2] as $listing) {
            for ($i = 0; $i < 1500; $i++) {
                $insert->execute(['l' => $listing, 'n' => "Fan {$i} of {$listing}", 'e' => "fan{$i}@fans.test", 'v' => json_encode(['era' => str_repeat((string) $listing, 9500)])]);
            }
        }
        $src->commit();
        $tgt     = $this->makeOwnedTarget();
        $options = $this->options(['import_listings' => '1', 'import_members' => '1', 'conflict_strategy' => 'overwrite']);
        $this->runImport($src, $tgt, $options);

        if (!function_exists('memory_reset_peak_usage')) {
            self::markTestSkipped('Needs PHP 8.2 to measure Compare on its own.');
        }
        gc_collect_cycles();
        memory_reset_peak_usage();
        $before = memory_get_usage();
        $c      = $this->previewAdapter($tgt)->compare($src, $tgt, $options, self::header());
        $grew   = memory_get_peak_usage() - $before;

        self::assertSame(1500, $c->section('members')['matched'], 'each one member, with what Overwrite left it');
        self::assertSame(1500, $c->section('members')['counts']['expected'], 'and each noted once');
        self::assertLessThan(20 * 1024 * 1024, $grew, 'a repeated address keeps which parts are decided, never its rows or answers');
    }

    public function testRepeatedMembersAreKeptApartWhateverTheEmailColumnIsCalled(): void
    {
        $src = $this->makeSource();
        $this->addSourceListing($src, 1, 'Moon', self::MOON);
        $this->addSourceListing($src, 2, 'Moon Again', self::MOON);
        $src->exec("INSERT INTO members (listing_id, name, email) VALUES (1, 'Ann First', 'a@fans.test'), (1, 'Bo First', 'b@fans.test'),
            (2, 'Ann Last', 'a@fans.test'), (2, 'Bo Last', 'b@fans.test')");
        $tgt     = $this->makeOwnedTarget();
        $options = $this->options(['import_listings' => '1', 'import_members' => '1', 'conflict_strategy' => 'overwrite']);
        $this->runImport($src, $tgt, $options);
        $table = (string) $tgt->query('SELECT dbtable FROM owned')->fetchColumn();
        $tgt->exec("ALTER TABLE `{$table}` RENAME COLUMN email TO EMAIL");

        $warnings = [];
        set_error_handler(static function (int $no, string $message) use (&$warnings): bool {
            $warnings[] = $message;
            return true;
        });
        try {
            $c = $this->previewAdapter($tgt)->compare($src, $tgt, $options, self::header());
        } finally {
            restore_error_handler();
        }

        self::assertSame([], $warnings);
        self::assertSame(2, $c->section('members')['matched'], 'Ann and Bo, each with their own last row');
        self::assertSame(0, $c->section('members')['counts']['unknown']);
    }

    public function testARepeatedAddressRemovedInLusterIsListedOnce(): void
    {
        [$src, $tgt, $table] = $this->sharedMember('overwrite');
        $tgt->exec("DELETE FROM `{$table}`");

        $check = array_values(array_filter(self::items($this->compare($src, $tgt)), static fn(string $i): bool => str_starts_with($i, 'check:')));

        self::assertSame(["check: 'Moon': a@fans.test: In Fanatically but not in Luster: it joined Fanatically after the import, or it was removed in Luster since."], $check);
    }

    public function testARequestMadeSinceIsToCheck(): void
    {
        [$src, $tgt] = $this->queuedSite();
        $src->exec("UPDATE members SET pending_update = '{\"country\":\"Peru\"}' WHERE email = 'a@fans.test'");

        self::assertContains(
            "check: 'Moon': a@fans.test: In Fanatically but not waiting in Luster: it was made after the import, or Luster's was removed since.",
            self::items($this->compare($src, $tgt), 'queued'),
        );
    }

    public function testARequestGoneFromFanaticallyIsUnknown(): void
    {
        [$src, $tgt] = $this->queuedSite();
        $src->exec("UPDATE members SET pending_update = NULL WHERE email = 'c@fans.test'"); // handled there

        self::assertContains(
            "unknown: 'Moon': c@fans.test: Waiting in Luster but not in Fanatically any more: approved or rejected in Fanatically, or the member removed there, since.",
            self::items($this->compare($src, $tgt), 'queued'),
        );
    }
}
