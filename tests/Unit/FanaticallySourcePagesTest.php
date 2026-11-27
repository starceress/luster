<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Tests\Unit\Support\FanaticallyImportFixture;
use Luster\Tests\Unit\Support\TracingPdo;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Fanatically import: the members and codes are read in pages that can't skip a row
 * or take one twice when Fanatically changes while the import runs.
 *
 * Each page starts after the last ID the one before it read, up to a bound fixed as
 * the step starts (the highest member ID then, or the highest code ID the codes plan
 * read), so a row deleted from an earlier page can't shift the next one, and a row
 * added after the step began waits for the next import, which the results say. The
 * queued updates step uses the Members step's bound, so a member added in between
 * never has a request handled. A bound that can't be read stops both steps.
 *
 * Pages are 500 rows (the importer's CHUNK), so these sources have 502.
 */
final class FanaticallySourcePagesTest extends TestCase
{
    use FanaticallyImportFixture;

    private const MEMBERS = ['import_listings' => '1', 'import_members' => '1'];
    private const CODES   = ['import_listings' => '1', 'import_codes' => '1'];

    /** One listing with $members members, fan1@ upwards, on a source that can be hooked. */
    private function source(int $members = 0): TracingPdo
    {
        $src = $this->makeTracingPdo();
        $this->makeSource($src);
        $this->addSourceListing($src, 1, 'Moon FL', 'https://fans.test/moon');
        $src->beginTransaction();
        for ($i = 1; $i <= $members; $i++) {
            $this->addSourceMember($src, 1, "fan{$i}@example.com");
        }
        $src->commit();
        return $src;
    }

    /** Runs $change once, just before the $nth statement matching $pattern runs on $src. */
    private static function before(TracingPdo $src, string $pattern, int $nth, \Closure $change): void
    {
        $seen = 0;
        $src->beforeStatement = static function (string $sql) use ($pattern, $nth, $change, &$seen): void {
            if (preg_match($pattern, $sql) === 1 && ++$seen === $nth) {
                $change();
            }
        };
    }

    /** @return list<string> Every member address in the listing's Luster member table. */
    private function lusterMembers(PDO $tgt): array
    {
        $table = (string) $tgt->query('SELECT dbtable FROM owned')->fetchColumn();
        return $tgt->query("SELECT email FROM `{$table}` ORDER BY email")->fetchAll(PDO::FETCH_COLUMN);
    }

    /** @return list<string> */
    private static function addresses(int $from, int $to, array $without = []): array
    {
        $all = [];
        for ($i = $from; $i <= $to; $i++) {
            if (!in_array($i, $without, true)) {
                $all[] = "fan{$i}@example.com";
            }
        }
        sort($all);
        return $all;
    }

    /** @return array{0: int, 1: int, 2: int, 3: int} created, updated, unchanged, not imported */
    private static function four(array $row): array
    {
        return [$row['created'], $row['updated'], $row['unchanged'], $row['not_imported']];
    }

    // ------------------------------------------------------------------
    // Members
    // ------------------------------------------------------------------

    public function testAMemberDeletedFromAnEarlierPageDoesntMakeTheNextPageSkipOne(): void
    {
        $src = $this->source(502);
        $tgt = $this->makeOwnedTarget();
        // Between the two pages: someone on the first page leaves, and someone joins.
        self::before($src, '/^SELECT \* FROM `members`/', 2, static function () use ($src): void {
            $src->quiet('DELETE FROM members WHERE id = 1');
            $src->quiet("INSERT INTO members (listing_id, email, name) VALUES (1, 'late@example.com', 'Late')");
        });

        $row = $this->resultRow($this->runImport($src, $tgt, $this->options(self::MEMBERS)), 'Members');
        $src->beforeStatement = null;

        self::assertSame([], $row['errors']);
        self::assertSame([502, 0, 0, 0], self::four($row), 'Every member there when the step began, each read once');
        self::assertSame(self::addresses(1, 502), $this->lusterMembers($tgt), 'fan501@ is there too: the second page started after #500');
        self::assertSomeWarningContains($row['warnings'], '1 member(s) were added to Fanatically after this step started');

        // The next import brings the one who joined.
        $again = $this->resultRow($this->runImport($src, $tgt, $this->options(self::MEMBERS)), 'Members');
        self::assertSame([1, 0, 501, 0], self::four($again));
        self::assertSame([], $again['warnings']);
        self::assertContains('late@example.com', $this->lusterMembers($tgt));
    }

    public function testMembersAreReadUpToWhereTheyEndedAsTheStepBegan(): void
    {
        $src = $this->source(3);
        $tgt = $this->makeOwnedTarget();
        // After the bound is read, before the first page.
        self::before($src, '/^SELECT \* FROM `members`/', 1, static function () use ($src): void {
            $src->quiet("INSERT INTO members (listing_id, email, name) VALUES (1, 'late@example.com', 'Late')");
        });

        $row = $this->resultRow($this->runImport($src, $tgt, $this->options(self::MEMBERS)), 'Members');
        $src->beforeStatement = null;

        self::assertSame([3, 0, 0, 0], self::four($row));
        self::assertSame(self::addresses(1, 3), $this->lusterMembers($tgt));
        self::assertSomeWarningContains($row['warnings'], '1 member(s) were added to Fanatically after this step started');
        self::assertSame(1, count($src->statementsMatching('/^SELECT MAX\(id\) FROM `members`/')), 'The bound is read once');
    }

    public function testNoNoteWhenNothingWasAdded(): void
    {
        $src = $this->source(2);
        $row = $this->resultRow($this->runImport($src, $this->makeOwnedTarget(), $this->options(self::MEMBERS)), 'Members');

        self::assertSame([2, 0, 0, 0], self::four($row));
        self::assertSame([], $row['warnings']);
    }

    public function testAnEmptyMembersTableReadsNothingAndNotesAnyoneWhoJoinsDuringTheImport(): void
    {
        $src = $this->source(0);
        $tgt = $this->makeOwnedTarget();
        // The step reads no page at all; someone joins as it checks what was added.
        self::before($src, '/^SELECT COUNT\(\*\) FROM `members`/', 1, static function () use ($src): void {
            $src->quiet("INSERT INTO members (listing_id, email, name) VALUES (1, 'late@example.com', 'Late')");
        });

        $row = $this->resultRow($this->runImport($src, $tgt, $this->options(self::MEMBERS)), 'Members');
        $src->beforeStatement = null;

        self::assertSame([0, 0, 0, 0], self::four($row));
        self::assertSame([], $src->statementsMatching('/^SELECT \* FROM `members`/'), 'No page is read');
        self::assertSomeWarningContains($row['warnings'], '1 member(s) were added to Fanatically after this step started');
        self::assertSame([], $this->lusterMembers($tgt));
    }

    public function testWhetherAnyoneWasAddedThatCantBeCheckedSaysSo(): void
    {
        $src = $this->source(2);
        $src->failOn = '/^SELECT COUNT\(\*\) FROM `members` WHERE id > :upTo/';

        $row = $this->resultRow($this->runImport($src, $this->makeOwnedTarget(), $this->options(self::MEMBERS)), 'Members');

        self::assertSame([2, 0, 0, 0], self::four($row));
        self::assertSame([], $row['errors']);
        self::assertSomeWarningContains($row['warnings'], "Luster couldn't check whether any members were added to Fanatically while this step ran");
    }

    // ------------------------------------------------------------------
    // Queued updates use the Members step's bound
    // ------------------------------------------------------------------

    /** @return list<array<string,mixed>> */
    private function requests(PDO $tgt): array
    {
        return $tgt->query('SELECT member_email, changes FROM lstr_pending_updates ORDER BY id')->fetchAll();
    }

    public function testARequestFromAMemberAddedAfterTheMembersStepBeganIsntHandled(): void
    {
        $src = $this->source(1);
        $tgt = $this->makeOwnedTarget();
        self::before($src, '/^SELECT \* FROM `members`/', 1, static function () use ($src): void {
            $src->quiet("INSERT INTO members (listing_id, email, name, pending_update) VALUES (1, 'late@example.com', 'Late', '{\"name\":\"Later\"}')");
        });

        $result = $this->runImport($src, $tgt, $this->options(self::MEMBERS));
        $src->beforeStatement = null;

        self::assertSame(self::addresses(1, 1), $this->lusterMembers($tgt));
        self::assertSame([], $this->requests($tgt));
        $queue = $this->resultRow($result, 'Pending Member Updates');
        self::assertSame([], $queue['errors']);
        self::assertSame([], $queue['skipped_items'], 'It was never read, so it isn\'t listed either');
        self::assertSame(1, count($src->statementsMatching('/pending_update != \'\' AND id <= :upTo/')), 'Read with the bound');

        // The next import brings the member and the request together.
        $this->runImport($src, $tgt, $this->options(self::MEMBERS));
        self::assertSame([['member_email' => 'late@example.com', 'changes' => '{"name":"Later"}']], $this->requests($tgt));
    }

    public function testARequestFromAMemberAddedAfterTheMembersStepBeganIsntHandledEvenWhenLusterHasThatAddress(): void
    {
        $src = $this->source(1);
        $tgt = $this->makeOwnedTarget();
        $this->runImport($src, $tgt, $this->options(self::MEMBERS));
        // Luster already has someone at the address the late member joins with.
        $table = (string) $tgt->query('SELECT dbtable FROM owned')->fetchColumn();
        $tgt->exec("INSERT INTO `{$table}` (email, name, pending) VALUES ('late@example.com', 'Here Already', 0)");

        self::before($src, '/^SELECT \* FROM `members`/', 1, static function () use ($src): void {
            $src->quiet("INSERT INTO members (listing_id, email, name, pending_update) VALUES (1, 'late@example.com', 'Late', '{\"name\":\"Later\"}')");
        });
        $result = $this->runImport($src, $tgt, $this->options(self::MEMBERS));
        $src->beforeStatement = null;

        self::assertSame([], $this->requests($tgt), 'Nothing is queued for a member the Members step never read');
        self::assertSame([], $this->resultRow($result, 'Pending Member Updates')['skipped_items']);
        self::assertSame('Here Already', (string) $tgt->query("SELECT name FROM `{$table}` WHERE email = 'late@example.com'")->fetchColumn());
    }

    public function testABoundThatCantBeReadStopsTheMembersAndQueuedUpdatesSteps(): void
    {
        $src = $this->source(2);
        $this->addSourceMember($src, 1, 'asks@example.com', true, null, '{"name":"New"}');
        $tgt = $this->makeOwnedTarget();
        $src->failOn = '/^SELECT MAX\(id\) FROM `members`/';

        $result = $this->runImport($src, $tgt, $this->options(self::MEMBERS));

        $members = $this->resultRow($result, 'Members');
        $queue   = $this->resultRow($result, 'Pending Member Updates');
        self::assertStringContainsString("Luster couldn't find where your Fanatically members end", implode(' ', $members['errors']));
        self::assertStringContainsString('so no members were read', implode(' ', $members['errors']));
        self::assertStringContainsString("Luster couldn't find where your Fanatically members end", implode(' ', $queue['errors']));
        self::assertStringContainsString('so no queued updates were read', implode(' ', $queue['errors']));
        self::assertSame([], $this->lusterMembers($tgt));
        self::assertSame([], $this->requests($tgt));
        self::assertSame([], $src->statementsMatching('/^SELECT \* FROM `members`/'), 'No member page was read');
        self::assertSame([], $src->statementsMatching('/pending_update != \'\'/'), 'No request was read');
    }

    // ------------------------------------------------------------------
    // Codes
    // ------------------------------------------------------------------

    public function testACodeDeletedFromAnEarlierPageDoesntMakeTheNextPageSkipOne(): void
    {
        $src = $this->source();
        $src->beginTransaction();
        for ($i = 1; $i <= 502; $i++) {
            $src->exec("INSERT INTO codes (listing_id, size_label, file_name) VALUES (1, '88x31', 'code{$i}.png')");
        }
        $src->commit();
        $tgt = $this->makeOwnedTarget();
        self::before($src, '/^SELECT \* FROM `codes`/', 2, static function () use ($src): void {
            $src->quiet('DELETE FROM codes WHERE id = 1');
            $src->quiet("INSERT INTO codes (listing_id, size_label, file_name) VALUES (1, '88x31', 'late.png')");
        });

        $row = $this->resultRow($this->runImport($src, $tgt, $this->options(self::CODES)), 'Codes');
        $src->beforeStatement = null;

        self::assertSame([], $row['errors']);
        self::assertSame([502, 0, 0, 0], self::four($row));
        $names = $tgt->query('SELECT name FROM lstr_codes')->fetchAll(PDO::FETCH_COLUMN);
        self::assertCount(502, $names);
        self::assertContains('code501.png', $names, 'The second page started after #500');
        self::assertNotContains('late.png', $names);
        self::assertSomeWarningContains($row['warnings'], '1 code(s) were added to Fanatically after this step started');
    }

    public function testCollectiveCodesAreSortedOutFromTheCodesThePlanRead(): void
    {
        // One collective code under a size Luster can't read, and an old copy in
        // Luster from before codes had IDs. A second copy under another such size
        // arrives after the plan was read: it waits for the next import, and it
        // doesn't make the planned one ambiguous now.
        $src = $this->source();
        $src->exec("INSERT INTO codes (listing_id, size_label, file_name) VALUES (0, 'small', 'code.png')");
        $tgt = $this->makeOwnedTarget();
        $tgt->exec("INSERT INTO lstr_codes (fanlisting_id, name, filename, width, height, import_source_file)
            VALUES (NULL, 'code.png', 'old.png', 0, 0, 'code.png')");
        $armed = false;
        $done  = false;
        $src->beforeStatement = static function (string $sql) use ($src, &$armed, &$done): void {
            if ($done) {
                return;
            }
            if ($armed) {
                $done = true;
                $src->quiet("INSERT INTO codes (listing_id, size_label, file_name) VALUES (0, 'big', 'code.png')");
                return;
            }
            $armed = str_starts_with($sql, 'SELECT id, listing_id, file_name, size_label FROM `codes`');
        };

        $row = $this->resultRow($this->runImport($src, $tgt, $this->options(['import_codes' => '1', 'conflict_strategy' => 'overwrite'])), 'Codes');
        $src->beforeStatement = null;

        self::assertTrue($done);
        self::assertSame([], $row['errors']);
        self::assertSame([0, 1, 0, 0], self::four($row), 'The planned copy takes over the old one');
        self::assertSame(
            [self::fixtureRefSource() . ':1'],
            $tgt->query('SELECT import_ref FROM lstr_codes')->fetchAll(PDO::FETCH_COLUMN),
        );
        self::assertSomeWarningContains($row['warnings'], '1 code(s) were added to Fanatically after this step started');
    }
}
