<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Import\FanaticallyImportSource;
use Luster\Import\FanaticallySourceKey;
use Luster\Repositories\PendingUpdateRepo;
use Luster\Support\MemberAddressLock;
use Luster\Tests\Unit\Support\FanaticallyImportFixture;
use Luster\Tests\Unit\Support\TracingPdo;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Fanatically import, queued update requests (members.pending_update).
 *
 * A request the import queued carries import_ref = 'fanatically:<key>:<member id>',
 * and its history (an import record with the fingerprint of what was queued)
 * outlives it, so a request Luster approved or rejected isn't queued again. A
 * request that was edited, held or moved in Luster, or that Luster made itself, is
 * never replaced or stacked on. Each member's request is saved holding their
 * address lock, and a lost run lock stops the whole import.
 */
final class FanaticallyQueuedUpdatesTest extends TestCase
{
    use FanaticallyImportFixture;

    private const SKIP      = ['import_listings' => '1', 'import_members' => '1'];
    private const OVERWRITE = self::SKIP + ['conflict_strategy' => 'overwrite'];

    /** @return array<string, array{0: array<string,string>}> */
    public static function strategyProvider(): array
    {
        return ['Skip' => [self::SKIP], 'Overwrite' => [self::OVERWRITE]];
    }

    /** @return array<string, array{0: bool}> */
    public static function engineProvider(): array
    {
        return ['a table that rolls back' => [false], "a table that can't (MyISAM)" => [true]];
    }

    private static function ref(int $memberId = 1): string
    {
        return FanaticallySourceKey::requestRef('test-site', $memberId);
    }

    /** One listing, and a member asking to change their name. */
    private function source(string $email = 'fan@example.com', ?array $request = ['name' => 'New Name']): PDO
    {
        $src = $this->makeSource();
        $this->addSourceListing($src, 1, 'Moon FL', 'https://fans.test/moon');
        $this->addSourceMember($src, 1, $email, true, null, $request === null ? null : json_encode($request));
        return $src;
    }

    private function ask(PDO $src, array $request, int $memberId = 1): void
    {
        $src->prepare('UPDATE members SET pending_update = :r WHERE id = :id')->execute(['r' => json_encode($request), 'id' => $memberId]);
    }

    /** @param array<string,string> $options @return array<string,mixed> The queued updates row. */
    private function queue(PDO $src, PDO $tgt, array $options = self::SKIP): array
    {
        return $this->resultRow($this->runImport($src, $tgt, $this->options($options)), 'Pending Member Updates');
    }

    /** @return list<array<string,mixed>> */
    private function requests(PDO $tgt): array
    {
        return $tgt->query('SELECT id, fanlisting_id, member_email, changes, review_state, import_ref FROM lstr_pending_updates ORDER BY id')->fetchAll();
    }

    /** @return list<array<string,mixed>> */
    private function history(PDO $tgt): array
    {
        return $tgt->query("SELECT external_id, target_id, fingerprint FROM lstr_import_records WHERE entity = 'queued_update' ORDER BY id")->fetchAll();
    }

    private function repo(PDO $tgt): PendingUpdateRepo
    {
        return new PendingUpdateRepo($this->database($tgt));
    }

    private static function reasons(array $row): string
    {
        return implode("\n", array_column($row['skipped_items'], 'reason'));
    }

    // ------------------------------------------------------------------
    // Queued once, remembered after
    // ------------------------------------------------------------------

    public function testARequestIsQueuedOnceWithItsOwnershipAndHistory(): void
    {
        $src = $this->source(' Fan@Example.COM ');
        $tgt = $this->makeOwnedTarget();

        $row = $this->queue($src, $tgt);

        self::assertSame([1, 0], [$row['imported'], $row['skipped']]);
        [$request] = $this->requests($tgt);
        self::assertSame(['fan@example.com', '{"name":"New Name"}', self::ref()], [$request['member_email'], $request['changes'], $request['import_ref']]);
        [$history] = $this->history($tgt);
        self::assertSame(['1', (int) $request['id']], [(string) $history['external_id'], (int) $history['target_id']]);
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', (string) $history['fingerprint']);

        foreach ([self::SKIP, self::OVERWRITE] as $options) {
            $again = $this->queue($src, $tgt, $options);
            self::assertSame([0, 1], [$again['imported'], $again['skipped']]);
            self::assertSame([], $again['skipped_items']);
        }
        self::assertSame([$request], $this->requests($tgt));
        self::assertSame([$history], $this->history($tgt));
    }

    /** @return array<string, array{0: \Closure(PendingUpdateRepo, int): void}> */
    public static function handledProvider(): array
    {
        return [
            'approved'           => [static fn(PendingUpdateRepo $repo, int $id) => $repo->delete($id)],
            'rejected'           => [static fn(PendingUpdateRepo $repo, int $id) => $repo->delete($id)],
            'member removed'     => [static fn(PendingUpdateRepo $repo, int $id) => $repo->deleteByListingAndEmail(1, 'fan@example.com')],
            'address handed on'  => [static fn(PendingUpdateRepo $repo, int $id) => $repo->deleteStale(1, 'fan@example.com')],
        ];
    }

    /**
     * @dataProvider handledProvider
     * @param \Closure(PendingUpdateRepo, int): void $handle
     */
    public function testARequestLusterHandledIsntQueuedAgain(\Closure $handle): void
    {
        $src = $this->source();
        $tgt = $this->makeOwnedTarget();
        $this->queue($src, $tgt);
        $handle($this->repo($tgt), (int) $this->requests($tgt)[0]['id']);
        $history = $this->history($tgt);

        foreach ([self::SKIP, self::OVERWRITE] as $options) {
            $row = $this->queue($src, $tgt, $options);

            self::assertSame([0, 1], [$row['imported'], $row['skipped']]);
            self::assertSomeWarningContains($row['warnings'], "1 request(s) were already approved or rejected in Luster, so they weren't queued again.");
            self::assertSame([], $this->requests($tgt));
            self::assertSame($history, $this->history($tgt), 'The history stays');
        }
    }

    public function testAChangedRequestIsQueuedAgainAfterLusterHandledTheOldOne(): void
    {
        $src = $this->source();
        $tgt = $this->makeOwnedTarget();
        $this->queue($src, $tgt);
        $this->repo($tgt)->delete((int) $this->requests($tgt)[0]['id']);
        $before = $this->history($tgt)[0]['fingerprint'];

        $this->ask($src, ['name' => 'Newer Name']);
        $row = $this->queue($src, $tgt);

        self::assertSame([1, 0], [$row['imported'], $row['skipped']]);
        self::assertSame(['{"name":"Newer Name"}'], array_column($this->requests($tgt), 'changes'));
        self::assertNotSame($before, $this->history($tgt)[0]['fingerprint']);
        self::assertCount(1, $this->history($tgt));
    }

    /** A listing deleted in Luster and imported again is a new destination, with a new ID. */
    public function testARecreatedListingGetsItsRequestAgain(): void
    {
        $src = $this->source();
        $tgt = $this->makeOwnedTarget();
        $this->queue($src, $tgt);
        $before = $this->history($tgt)[0]['fingerprint'];

        // What deleting the listing does (ListingController::purgeListingData()):
        // its member table, requests and listing record go, the history stays.
        $table = (string) $tgt->query('SELECT dbtable FROM owned WHERE listingid = 1')->fetchColumn();
        $tgt->exec("DROP TABLE `{$table}`");
        $tgt->exec('DELETE FROM owned WHERE listingid = 1');
        $tgt->exec('DELETE FROM lstr_pending_updates WHERE fanlisting_id = 1');
        $tgt->exec('DELETE FROM lstr_listing_external_refs WHERE listing_id = 1');

        $row = $this->queue($src, $tgt);

        self::assertSame([1, 0], [$row['imported'], $row['skipped']]);
        [$request] = $this->requests($tgt);
        self::assertNotSame(1, (int) $request['fanlisting_id'], 'The new listing has a new ID');
        self::assertSame(['fan@example.com', '{"name":"New Name"}', self::ref()], [$request['member_email'], $request['changes'], $request['import_ref']]);
        [$history] = $this->history($tgt);
        self::assertNotSame($before, $history['fingerprint']);
        self::assertSame((int) $request['id'], (int) $history['target_id']);

        // And it's remembered for the new listing too.
        self::assertSame(0, $this->queue($src, $tgt)['imported']);
        self::assertCount(1, $this->requests($tgt));
    }

    public function testOverwriteUpdatesAnUntouchedRequestAndSkipLeavesIt(): void
    {
        $src = $this->source();
        $tgt = $this->makeOwnedTarget();
        $this->queue($src, $tgt);
        $before  = $this->requests($tgt);
        $history = $this->history($tgt);
        $this->ask($src, ['name' => 'Newer Name']);

        $skip = $this->queue($src, $tgt, self::SKIP);
        self::assertSame([0, 1], [$skip['imported'], $skip['skipped']]);
        self::assertSame([], $skip['skipped_items']);
        self::assertSame($before, $this->requests($tgt));
        self::assertSame($history, $this->history($tgt));

        $overwrite = $this->queue($src, $tgt, self::OVERWRITE);
        self::assertSame([1, 0], [$overwrite['imported'], $overwrite['skipped']]);
        self::assertSame([array_replace($before[0], ['changes' => '{"name":"Newer Name"}'])], $this->requests($tgt), 'Updated in place');
        self::assertNotSame($history[0]['fingerprint'], $this->history($tgt)[0]['fingerprint']);

        // Untouched again, so the next change updates it too.
        $this->ask($src, ['name' => 'Newest Name']);
        self::assertSame(1, $this->queue($src, $tgt, self::OVERWRITE)['imported']);
        self::assertSame(['{"name":"Newest Name"}'], array_column($this->requests($tgt), 'changes'));
    }

    // ------------------------------------------------------------------
    // Never replaced or stacked on
    // ------------------------------------------------------------------

    /** @return array<string, array{0: \Closure(PDO, PendingUpdateRepo): void, 1: string}> */
    public static function changedInLusterProvider(): array
    {
        return [
            'edited'         => [static fn(PDO $tgt, PendingUpdateRepo $repo) => $tgt->exec("UPDATE lstr_pending_updates SET changes = '{\"name\":\"Edited\"}'"), 'was changed in Luster since'],
            'renamed'        => [static fn(PDO $tgt, PendingUpdateRepo $repo) => $repo->renameMemberEmail(1, 'fan@example.com', 'renamed@example.com'), 'is at another address in Luster now'],
            'held'           => [static fn(PDO $tgt, PendingUpdateRepo $repo) => $tgt->exec("UPDATE lstr_pending_updates SET review_state = '" . PendingUpdateRepo::ADDRESS_MOVED . "'"), 'is held for you to look at'],
            'history gone'   => [static fn(PDO $tgt, PendingUpdateRepo $repo) => $tgt->exec("DELETE FROM lstr_import_records WHERE entity = 'queued_update'"), 'was changed in Luster since'],
        ];
    }

    /**
     * @dataProvider changedInLusterProvider
     * @param \Closure(PDO, PendingUpdateRepo): void $change
     */
    public function testARequestChangedInLusterIsLeftAlone(\Closure $change, string $reason): void
    {
        $src = $this->source();
        $tgt = $this->makeOwnedTarget();
        $this->queue($src, $tgt);
        $change($tgt, $this->repo($tgt));
        $before  = $this->requests($tgt);
        $history = $this->history($tgt);

        $this->ask($src, ['name' => 'Newer Name']);
        foreach ([self::SKIP, self::OVERWRITE] as $options) {
            $row = $this->queue($src, $tgt, $options);

            self::assertSame([0, 1], [$row['imported'], $row['skipped']]);
            self::assertStringContainsString($reason, self::reasons($row));
            self::assertSame($before, $this->requests($tgt), 'Not replaced, and nothing stacked on it');
            self::assertSame($history, $this->history($tgt));
        }
    }

    /**
     * @dataProvider strategyProvider
     * @param array<string,string> $options
     */
    public function testARequestMadeInLusterIsntReplacedOrStackedOn(array $options): void
    {
        // The member is in Luster already and asks for a change there. (A request at an
        // address with no member is someone else's leftover: the members step clears
        // it before adding them, as Join does.)
        $src = $this->source('fan@example.com', null);
        $tgt = $this->makeOwnedTarget();
        $this->runImport($src, $tgt, $this->options(self::SKIP));
        $this->repo($tgt)->insert(1, 'fan@example.com', ['name' => 'From Luster']);
        $this->ask($src, ['name' => 'New Name']);
        $before = $this->requests($tgt);

        $row = $this->queue($src, $tgt, $options);

        self::assertSame([0, 1], [$row['imported'], $row['skipped']]);
        self::assertStringContainsString('Another request for this member is already waiting', self::reasons($row));
        self::assertSame($before, $this->requests($tgt));
        self::assertSame([], $this->history($tgt));
    }

    public function testALusterRequestThatReusedOursIdAndContentIsntTaken(): void
    {
        $src = $this->source();
        $tgt = $this->makeOwnedTarget();
        $this->queue($src, $tgt);
        [$ours] = $this->requests($tgt);
        $tgt->exec('DELETE FROM lstr_pending_updates');
        $tgt->prepare('INSERT INTO lstr_pending_updates (id, fanlisting_id, member_email, changes) VALUES (:id, :fid, :email, :changes)')
            ->execute(['id' => $ours['id'], 'fid' => $ours['fanlisting_id'], 'email' => $ours['member_email'], 'changes' => $ours['changes']]);
        $before = $this->requests($tgt);

        $this->ask($src, ['name' => 'Newer Name']);
        $row = $this->queue($src, $tgt, self::OVERWRITE);

        self::assertSame([0, 1], [$row['imported'], $row['skipped']]);
        self::assertStringContainsString('Another request for this member is already waiting', self::reasons($row));
        self::assertSame($before, $this->requests($tgt));
    }

    public function testTheMemberHasToBeInTheListing(): void
    {
        $src = $this->source();
        $tgt = $this->makeTracingPdo();
        $this->makeOwnedTarget($tgt);
        // The member leaves Luster's list between the members step and their request.
        $tgt->beforeStatement = static function (string $sql) use ($tgt): void {
            if (preg_match('/^SELECT COUNT\(\*\) FROM `(\w+)` WHERE email = :email$/', $sql, $m) === 1) {
                $tgt->quiet("DELETE FROM `{$m[1]}`");
            }
        };

        $row = $this->queue($src, $tgt);
        $tgt->beforeStatement = null;

        self::assertSame([0, 1], [$row['imported'], $row['skipped']]);
        self::assertStringContainsString("The member isn't in this listing in Luster", self::reasons($row));
        self::assertSame([], $this->requests($tgt));
        self::assertSame([], $this->history($tgt));
    }

    // ------------------------------------------------------------------
    // What isn't imported is counted (C-N6)
    // ------------------------------------------------------------------

    public function testPasswordOnlyUnreadableAndEmptyRequestsAreCountedAndNoHashIsShown(): void
    {
        $src = $this->source('fan@example.com', ['password_hash' => '$2y$10$secrethashvalue']);
        $this->addSourceMember($src, 1, 'broken@example.com', true, null, '{not json');
        $this->addSourceMember($src, 1, 'empty@example.com', true, null, json_encode(['custom_field_values' => json_encode(['Nowhere' => 'x'])]));
        $this->addSourceMember($src, 1, 'mixed@example.com', true, null, json_encode(['name' => 'Kept', 'password_hash' => '$2y$10$secrethashvalue']));
        $tgt = $this->makeOwnedTarget();

        $result = $this->runImport($src, $tgt, $this->options(self::SKIP));
        $row    = $this->resultRow($result, 'Pending Member Updates');

        self::assertSame([1, 3], [$row['imported'], $row['skipped']]);
        self::assertSomeWarningContains($row['warnings'], "1 request(s) only changed a password. Luster never queues a password change, so they weren't imported.");
        self::assertSomeWarningContains($row['warnings'], "1 request(s) couldn't be read, so they weren't imported.");
        self::assertSomeWarningContains($row['warnings'], "1 request(s) had no changes Luster can keep, so they weren't imported.");
        self::assertSomeWarningContains($row['warnings'], '1 request(s) also asked for a new password.', 'the mixed one is queued without it');
        self::assertSame(['{"name":"Kept"}'], array_column($this->requests($tgt), 'changes'), 'The password part is left out');
        self::assertStringNotContainsString('secrethash', $result->toText() . json_encode($result->rows));
    }

    /**
     * Fanatically's form always sends the name, email, url and country, so a member who
     * typed a new password sends a request like this one. The rest is queued, and the
     * results say the password wasn't, so the owner can tell them.
     */
    public function testARequestThatAlsoAskedForANewPasswordIsQueuedWithoutItAndCounted(): void
    {
        $asked = ['name' => 'New Name', 'email' => 'fan@example.com', 'url' => '', 'country' => 'Canada', 'custom_field_values' => '[]'];
        $src   = $this->source('fan@example.com', $asked + ['password_hash' => '$2y$10$secrethashvalue']);
        // Not a new password: Fanatically only applies one that isn't null.
        $this->addSourceMember($src, 1, 'nulled@example.com', true, null, json_encode(['name' => 'Nulled', 'password_hash' => null]));
        $this->addSourceMember($src, 1, 'nulled-only@example.com', true, null, json_encode(['password_hash' => null]));
        $tgt = $this->makeOwnedTarget();

        $result = $this->runImport($src, $tgt, $this->options(self::SKIP));
        $row    = $this->resultRow($result, 'Pending Member Updates');

        self::assertSame(2, $row['imported']);
        $note = '1 request(s) also asked for a new password. Luster never queues a password change, so the new password was left out, and those members keep their current one.';
        self::assertSomeWarningContains($row['warnings'], $note);
        self::assertSomeWarningContains($row['warnings'], "1 request(s) had no changes Luster can keep, so they weren't imported.", 'a null password is no change');
        self::assertStringNotContainsString('only changed a password', implode("\n", $row['warnings']));
        $changes = array_column($this->requests($tgt), 'changes', 'member_email');
        self::assertSame(json_encode(['name' => 'New Name', 'email' => 'fan@example.com', 'url' => '', 'country' => 'Canada']), $changes['fan@example.com']);
        self::assertStringNotContainsString('secrethash', $result->toText() . json_encode($result->rows));

        // Imported again, it's still waiting in Luster without the password, so it's still said.
        $again = $this->queue($src, $tgt);
        self::assertSame(0, $again['imported']);
        self::assertSomeWarningContains($again['warnings'], $note);
    }

    public function testARequestWithANewPasswordThatIsntQueuedIsntCountedAsQueuedWithoutIt(): void
    {
        $src = $this->source('fan@example.com', null);
        $tgt = $this->makeOwnedTarget();
        $this->runImport($src, $tgt, $this->options(self::SKIP));
        $this->repo($tgt)->insert(1, 'fan@example.com', ['name' => 'From Luster']);
        $this->ask($src, ['name' => 'New Name', 'password_hash' => '$2y$10$secrethashvalue']);

        $row = $this->queue($src, $tgt);

        self::assertSame([0, 1], [$row['imported'], $row['skipped']]);
        self::assertStringContainsString('Another request for this member is already waiting', self::reasons($row));
        self::assertStringNotContainsString('also asked for a new password', implode("\n", $row['warnings']));
    }

    public function testARequestWithoutANewPasswordSaysNothingAboutPasswords(): void
    {
        $row = $this->queue($this->source(), $this->makeOwnedTarget());

        self::assertSame(1, $row['imported']);
        self::assertStringNotContainsString('password', implode("\n", $row['warnings']));
    }

    public function testThePreviewSaysEachRequestIsQueuedOnce(): void
    {
        $warnings = $this->previewWarnings($this->source(), $this->makeOwnedTarget(), $this->options(self::SKIP));

        self::assertSomeWarningContains($warnings, "a request Luster already approved or rejected isn't queued again");
        self::assertSomeWarningContains($warnings, 'a new password in a request is left out (those members keep their current one)');
    }

    // ------------------------------------------------------------------
    // Locks
    // ------------------------------------------------------------------

    public function testWithoutTheLocksNothingIsQueued(): void
    {
        $src = $this->source();
        $tgt = $this->makeOwnedTarget();

        $result = (new FanaticallyImportSource())->run($src, $tgt, $this->options(self::SKIP));

        self::assertStringContainsString("couldn't lock members' addresses", implode(' ', $this->resultRow($result, 'Pending Member Updates')['errors']));
        self::assertSame([], $this->requests($tgt));
        self::assertSame([], $this->history($tgt));
        // The members step needs the same locks, so it adds nobody either.
        self::assertStringContainsString("couldn't lock members' addresses", implode(' ', $this->resultRow($result, 'Members')['errors']));
        self::assertSame(1, $this->resultRow($result, 'Owned Listings')['imported'], 'The rest of the import still runs');

        // Nothing to queue, nothing to refuse.
        $quiet = (new FanaticallyImportSource())->run($this->source('other@example.com', null), $this->makeOwnedTarget(), $this->options(self::SKIP));
        self::assertSame([], $this->resultRow($quiet, 'Pending Member Updates')['errors']);
    }

    private function lockName(PDO $tgt, string $email): string
    {
        return (new MemberAddressLock($this->database($tgt), 'fixture'))->nameFor(1, $email);
    }

    /**
     * Runs $then at the start of the $nth GET_LOCK for this lock name. The members
     * step asks for each member's address before the queue step does, so the queue
     * step's attempt for a member with one row is the second.
     */
    private function onAttempt(TracingPdo $tgt, string $lockName, int $nth, \Closure $then): void
    {
        $seen = 0;
        $tgt->beforeGetLock = static function (string $name) use ($lockName, $nth, $then, &$seen): void {
            if ($name === $lockName && ++$seen === $nth) {
                $then();
            }
        };
    }

    public function testABusyAddressQueuesNothingForThatMemberAndTheNextOneGoesThrough(): void
    {
        $src = $this->source('busy@example.com');
        $this->addSourceMember($src, 1, 'free@example.com', true, null, json_encode(['name' => 'Free']));
        $tgt = $this->makeTracingPdo();
        $this->makeOwnedTarget($tgt);
        // The members step takes this address first and adds them; only the queue
        // step's attempt, the second, finds it busy.
        $busy = $this->lockName($tgt, 'busy@example.com');
        $this->onAttempt($tgt, $busy, 2, static function () use ($tgt, $busy): void {
            $tgt->lockAnswers[$busy] = 0;
        });

        $result = $this->runImport($src, $tgt, $this->options(self::SKIP));
        $row    = $this->resultRow($result, 'Pending Member Updates');

        self::assertSame([1, 1], [$row['imported'], $row['skipped']]);
        self::assertSame(['busy@example.com'], array_column($row['skipped_items'], 'label'));
        self::assertStringContainsString("Someone was using this member's address", self::reasons($row));
        self::assertSame(['free@example.com'], array_column($this->requests($tgt), 'member_email'));
        self::assertSame(['2'], array_map('strval', array_column($this->history($tgt), 'external_id')));
        self::assertFalse(self::stopped($result));

        // Once it's free, the next import queues it, once.
        $tgt->lockAnswers   = [];
        $tgt->beforeGetLock = null;
        $this->runImport($src, $tgt, $this->options(self::SKIP));
        $this->runImport($src, $tgt, $this->options(self::SKIP));
        self::assertSame(['free@example.com', 'busy@example.com'], array_column($this->requests($tgt), 'member_email'));
    }

    /** Whether the results end with "Import stopped". */
    private static function stopped(\Luster\Import\ImportResult $result): bool
    {
        $rows = $result->rows;
        $last = end($rows);
        return $last !== false && $last['type'] === 'Import stopped';
    }

    /**
     * A site with something for every step after queued updates, and a Luster with
     * every table those steps write, so a step that ran can't pass by having nothing
     * to do.
     *
     * @return array{0: PDO, 1: TracingPdo, 2: array<string,string>, 3: \Closure(): array<string,int>}
     */
    private function everyLaterStep(array $request): array
    {
        $src = $this->source('fan@example.com', $request);
        $src->exec("CREATE TABLE joined (id INTEGER PRIMARY KEY, subject TEXT NOT NULL DEFAULT '', url TEXT NOT NULL DEFAULT '',
            status TEXT NOT NULL DEFAULT 'current', image_file TEXT NOT NULL DEFAULT '', added_at TEXT NULL, category_id INTEGER NULL,
            link_status TEXT NOT NULL DEFAULT 'unchecked', link_checked_at TEXT NULL, link_redirect_url TEXT NOT NULL DEFAULT '')");
        $src->exec("CREATE TABLE wishlist (id INTEGER PRIMARY KEY, subject TEXT NOT NULL DEFAULT '', url TEXT NOT NULL DEFAULT '',
            category TEXT NOT NULL DEFAULT '', description TEXT NOT NULL DEFAULT '', type TEXT NOT NULL DEFAULT 'wanted', image_file TEXT NOT NULL DEFAULT '')");
        $src->exec("CREATE TABLE adoption_applications (id INTEGER PRIMARY KEY, listing_id INTEGER NOT NULL, name TEXT NOT NULL DEFAULT '',
            email TEXT NOT NULL DEFAULT '', url TEXT NOT NULL DEFAULT '', message TEXT NOT NULL DEFAULT '', applied_at TEXT NULL)");
        $src->exec("INSERT INTO affiliates (subject, url, listing_ids) VALUES ('Friend', 'https://friend.test', '[1]')");
        $src->exec("INSERT INTO codes (listing_id, size_label, file_name) VALUES (1, '88x31', 'code.png')");
        $src->exec("INSERT INTO joined (id, subject, url) VALUES (1, 'Joined', 'https://joined.test')");
        $src->exec("INSERT INTO wishlist (id, subject, url) VALUES (1, 'Wish', 'https://wish.test')");
        $src->exec("INSERT INTO kim (listing_id, name, email) VALUES (1, 'Kim', 'kim@example.com')");
        $src->exec("INSERT INTO adoption_applications (id, listing_id, name, email) VALUES (1, 1, 'Adopter', 'adopter@example.com')");
        $src->exec("INSERT INTO settings (setting_key, setting_value) VALUES ('collective_name', 'My Collective')");

        $tgt = $this->makeTracingPdo();
        $this->makeOwnedTarget($tgt);
        $tgt->exec("CREATE TABLE lstr_joined (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, url TEXT NOT NULL, image TEXT NULL,
            category TEXT NOT NULL DEFAULT '', categories_json TEXT NULL, date_joined TEXT NULL, active INTEGER NOT NULL DEFAULT 1,
            status TEXT NOT NULL DEFAULT 'approved', sort_order INTEGER NOT NULL DEFAULT 0, category_id INTEGER NULL,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, link_status TEXT NOT NULL DEFAULT 'unchecked',
            link_checked_at TEXT NULL, link_redirect_url TEXT NULL)");
        $tgt->exec("CREATE TABLE lstr_wishlist (id INTEGER PRIMARY KEY AUTOINCREMENT, subject TEXT NOT NULL DEFAULT '', url TEXT NOT NULL DEFAULT '',
            image TEXT NULL, category TEXT NOT NULL DEFAULT '', type TEXT NOT NULL DEFAULT 'wanted', description TEXT NULL, added_at TEXT NULL,
            sort_order INTEGER NOT NULL DEFAULT 0, active INTEGER NOT NULL DEFAULT 1)");
        $tgt->exec("CREATE TABLE lstr_adoption_applications (id INTEGER PRIMARY KEY AUTOINCREMENT, fanlisting_id INTEGER NOT NULL,
            name TEXT NOT NULL DEFAULT '', email TEXT NOT NULL DEFAULT '', url TEXT NOT NULL DEFAULT '', message TEXT NULL,
            admin_notes TEXT NULL, applied_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, status TEXT NOT NULL DEFAULT 'pending')");
        $tgt->exec("CREATE TABLE lstr_site_settings (setting_key TEXT NOT NULL PRIMARY KEY, setting_value TEXT NOT NULL DEFAULT '')");
        $tgt->exec("CREATE TABLE lstr_categories (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL COLLATE NOCASE,
            slug TEXT NOT NULL DEFAULT '', parent_id INTEGER NULL, source TEXT NOT NULL DEFAULT 'custom',
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)");
        $tgt->exec("INSERT INTO lstr_addons (addon_key) VALUES ('Wishlist'), ('Adoption')");

        $options = self::SKIP + [
            'import_affiliates' => '1', 'import_codes' => '1', 'import_joined' => '1', 'import_wishlist' => '1',
            'import_kim' => '1', 'fn_import_adoption' => '1', 'fn_import_site_settings' => '1',
        ];
        $counts = static function () use ($tgt): array {
            $counts = [];
            foreach ([
                'requests'   => 'lstr_pending_updates', 'affiliates' => 'lstr_affiliates', 'codes' => 'lstr_codes',
                'joined'     => 'lstr_joined', 'wishes' => 'lstr_wishlist', 'kim' => 'lstr_kim_members',
                'adoption'   => 'lstr_adoption_applications', 'settings' => 'lstr_site_settings',
            ] as $name => $table) {
                $counts[$name] = (int) $tgt->query("SELECT COUNT(*) FROM {$table}")->fetchColumn();
            }
            $counts['records'] = (int) $tgt->query("SELECT COUNT(*) FROM lstr_import_records WHERE entity <> 'category'")->fetchColumn();
            return $counts;
        };

        return [$src, $tgt, $options, $counts];
    }

    private const NOTHING_AFTER = [
        'requests' => 0, 'affiliates' => 0, 'codes' => 0, 'joined' => 0, 'wishes' => 0,
        'kim' => 0, 'adoption' => 0, 'settings' => 0, 'records' => 0,
    ];

    /** The control for the stops below: with the run lock kept, every later step writes. */
    public function testEveryLaterStepWritesWhenTheRunLockIsKept(): void
    {
        [$src, $tgt, $options, $counts] = $this->everyLaterStep(['email' => 'new@example.com']);

        $result = $this->runImport($src, $tgt, $this->options($options));

        self::assertFalse(self::stopped($result));
        foreach ($counts() as $name => $count) {
            self::assertGreaterThan(0, $count, "{$name} were written");
        }
    }

    public function testLosingTheRunLockOnAFailedAddressAttemptStopsTheWholeImport(): void
    {
        // The request changes the email, so two address locks are tried. On older
        // MySQL each one drops the last: the second check fails busy, and the run
        // lock is long gone. Only the queue step asks for the new address, so the
        // older-server mode starts there, after the members step has run.
        [$src, $tgt, $options, $counts] = $this->everyLaterStep(['email' => 'new@example.com']);
        $this->onAttempt($tgt, $this->lockName($tgt, 'new@example.com'), 1, static function () use ($tgt): void {
            $tgt->oneLockAtATime = true;
        });

        $result = $this->runImport($src, $tgt, $this->options($options));

        self::assertTrue(self::stopped($result));
        $rows = $result->rows;
        self::assertStringContainsString("lost its hold on Luster's database", end($rows)['errors'][0]);
        self::assertSame(self::NOTHING_AFTER, $counts());
        self::assertSame(1, $this->resultRow($result, 'Members')['imported'], 'What came before stays');
    }

    public function testLosingTheRunLockOnASuccessfulAddressAttemptStopsBeforeTheMemberIsRead(): void
    {
        [$src, $tgt, $options, $counts] = $this->everyLaterStep(['name' => 'New Name']);
        // From the queue step's attempt on (the second for this address), with only
        // what happens from there on recorded.
        $this->onAttempt($tgt, $this->lockName($tgt, 'fan@example.com'), 2, static function () use ($tgt): void {
            $tgt->oneLockAtATime = true;
            $tgt->statements     = [];
        });

        $result = $this->runImport($src, $tgt, $this->options($options));

        self::assertTrue(self::stopped($result));
        self::assertSame(self::NOTHING_AFTER, $counts());
        self::assertSame(1, $this->resultRow($result, 'Members')['imported'], 'The members step ran first');
        self::assertSame([], $tgt->statementsMatching('/WHERE email = :email|WHERE import_ref = :ref/'), 'The work never read the member or their requests');
    }

    public function testARunLockThatCantBeCheckedStopsTheImport(): void
    {
        [$src, $tgt, $options, $counts] = $this->everyLaterStep(['name' => 'New Name']);
        // From the queue step's attempt on (the second for this address): the address
        // lock checks its own lock first; the next check is the run lock's.
        $armed  = false;
        $checks = 0;
        $this->onAttempt($tgt, $this->lockName($tgt, 'fan@example.com'), 2, static function () use (&$armed): void {
            $armed = true;
        });
        $tgt->failWhen = static function (string $sql) use (&$armed, &$checks): bool {
            return $armed && str_contains($sql, 'IS_USED_LOCK(') && ++$checks === 2;
        };

        $result = $this->runImport($src, $tgt, $this->options($options));
        $tgt->failWhen = null;

        self::assertTrue(self::stopped($result));
        self::assertSame(self::NOTHING_AFTER, $counts());
        self::assertSame(1, $this->resultRow($result, 'Members')['imported'], 'The members step ran first');
    }

    /**
     * Each read the decision needs, failing once: [arm the failure on this SQL
     * (null = straight away), then fail the next statement matching this].
     *
     * @return array<string, array{0: string|null, 1: string}>
     */
    public static function failedReadProvider(): array
    {
        return [
            'its request'  => [null, '/FROM lstr_pending_updates WHERE import_ref = :ref/'],
            'its history'  => ['import_ref IS NULL OR import_ref <> :ref', '/lstr_import_records/'],
        ];
    }

    /**
     * A read that fails with the run lock still held stops only the queue step:
     * nothing is written for that member or the ones after, no save is left open,
     * every lock is let go, and every later step still runs.
     *
     * @dataProvider failedReadProvider
     */
    public function testAFailedReadStopsOnlyTheQueueStep(?string $arm, string $fail): void
    {
        [$src, $tgt, $options, $counts] = $this->everyLaterStep(['name' => 'New Name']);
        $this->addSourceMember($src, 1, 'next@example.com', true, null, json_encode(['name' => 'Next']));
        $armed = $arm === null;
        $tgt->failWhen = static function (string $sql) use (&$armed, $arm, $fail): bool {
            if ($arm !== null && str_contains($sql, $arm)) {
                $armed = true;
                return false;
            }
            if ($armed && preg_match($fail, $sql) === 1) {
                $armed = false;
                return true;
            }
            return false;
        };

        $result = $this->runImport($src, $tgt, $this->options($options));
        $tgt->failWhen = null;
        $row = $this->resultRow($result, 'Pending Member Updates');

        self::assertFalse(self::stopped($result), 'Only the queue step stops');
        self::assertSame(0, $row['imported']);
        self::assertStringContainsString("Luster couldn't read what it needed", implode(' ', $row['errors']));
        self::assertStringContainsString('neither were the requests after it', implode(' ', $row['errors']));
        self::assertFalse($tgt->inTransaction(), 'No save left open');
        self::assertSame([], $tgt->locksHeld, 'Every lock let go');

        $after = $counts();
        self::assertSame(0, $after['requests']);
        self::assertSame(0, (int) $tgt->query("SELECT COUNT(*) FROM lstr_import_records WHERE entity = 'queued_update'")->fetchColumn());
        foreach (array_diff_key($after, ['requests' => 0, 'records' => 0]) as $name => $count) {
            self::assertGreaterThan(0, $count, "{$name} were still written");
        }
    }

    // ------------------------------------------------------------------
    // A request and its history are saved together
    // ------------------------------------------------------------------

    /** @dataProvider engineProvider */
    public function testANewRequestWhoseHistoryCantBeSavedIsTakenBack(bool $myisam): void
    {
        $src = $this->source();
        $tgt = $this->makeTracingPdo();
        $this->makeOwnedTarget($tgt);
        $tgt->noTransactions = $myisam;
        $tgt->failOn    = '/INSERT INTO `lstr_import_records`/';
        $tgt->failTimes = 1;

        $row = $this->queue($src, $tgt);
        $tgt->failOn = null;

        self::assertSame(0, $row['imported']);
        self::assertStringContainsString("so it wasn't imported", implode(' ', $row['errors']));
        self::assertSame([], $this->requests($tgt));
        self::assertSame([], $this->history($tgt));

        self::assertSame(1, $this->queue($src, $tgt)['imported']);
        self::assertCount(1, $this->requests($tgt), 'A retry adds exactly one');
    }

    /** @dataProvider engineProvider */
    public function testAnUpdatedRequestWhoseHistoryCantBeSavedIsPutBack(bool $myisam): void
    {
        $src = $this->source();
        $tgt = $this->makeTracingPdo();
        $this->makeOwnedTarget($tgt);
        $this->queue($src, $tgt);
        $before  = $this->requests($tgt);
        $history = $this->history($tgt);
        $this->ask($src, ['name' => 'Newer Name']);
        $tgt->noTransactions = $myisam;
        $tgt->failOn    = '/UPDATE `lstr_import_records`/';
        $tgt->failTimes = 1;

        $row = $this->queue($src, $tgt, self::OVERWRITE);
        $tgt->failOn = null;

        self::assertSame(0, $row['imported']);
        self::assertCount(1, $row['errors']);
        self::assertSame($before, $this->requests($tgt), 'Back to what it was, never deleted');
        self::assertSame($history, $this->history($tgt));
    }
}
