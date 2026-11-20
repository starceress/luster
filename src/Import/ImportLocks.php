<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 The locks an import changes members under. The import page holds the run lock
 (MemberTableClaims) for the whole import; each member is then saved holding the
 address lock for their address (MemberAddressLock), the one Join, Update, Reset and
 the admin member pages take, so a fan and an import never work on one address at once.
*/

declare(strict_types=1);

namespace Luster\Import;

use Luster\Core\Application;
use Luster\Core\Database;
use Luster\Repositories\FieldRepo;
use Luster\Support\MemberAddressBusy;
use Luster\Support\MemberAddressHandover;
use Luster\Support\MemberAddressLock;
use Luster\Support\MemberTableClaims;
use PDO;

/**
 * Everything here is on Luster's own connection, which is the import's target. Named
 * locks belong to one connection, so locks on any other would protect nothing (isOn()).
 *
 * The rule for each member (C11 in the Fanatically Phase 2 plan): the run lock is
 * checked again after every address-lock attempt, got or not. Older MySQL (before
 * 5.7.5) silently lets go of the lock a connection holds when it asks for another, and
 * the attempt that does that can be the one that then times out. Luster's own tables
 * need a newer server, so on a real install this never fires; it's a guard. When it
 * does, the import stops: another import could have started.
 */
final class ImportLocks
{
    /** forAddresses(): the work ran. */
    public const DONE = 'done';

    /** forAddresses(): someone else held an address. The work didn't run. */
    public const BUSY = 'busy';

    /** forAddresses(): the run lock is gone, or couldn't be checked. The work didn't run. */
    public const LOST = 'lost';

    /** Why a members step wrote nothing: it wasn't given these locks, or they're on another connection. */
    public const MEMBERS_NEED_LOCKS =
        "Luster couldn't lock members' addresses, so no members were imported, to keep them from crossing with a fan joining or updating at the same time. Try the import again from the import page.";

    /** Why one member wasn't imported: their address was busy. */
    public const MEMBER_ADDRESS_BUSY =
        "Someone was using this address in Luster at the time, so this member wasn't imported. Run the import again.";

    /** The "Import stopped" row's message when the run lock was lost while saving members. */
    public const RUN_LOCK_LOST_MEMBERS =
        "The import lost its hold on Luster's database while it was saving members, so another import could have started. It stopped right there, before changing anything else. The rows above show what was saved before that. Import again.";

    public function __construct(
        private readonly Database $db,
        private readonly MemberTableClaims $runLock,
        private readonly MemberAddressLock $addressLock,
        private readonly MemberAddressHandover $handover,
        private readonly FieldRepo $fields,
    ) {}

    /** The locks the import page gives an import: $runLock is the one it holds around run(). */
    public static function for(Application $app, MemberTableClaims $runLock): self
    {
        return new self(
            $app->getDatabase(),
            $runLock,
            $app->getMemberAddressLock(),
            MemberAddressHandover::for($app),
            new FieldRepo($app->getDatabase(), $app->getConfig()),
        );
    }

    /**
     * Where Luster reads each of a listing's extra fields from, the way every page does:
     * the listing's own definitions as they stand now (FieldRepo::getFieldsForListing())
     * and its member table's columns, read fresh (FieldRepo::fieldColumns()). A field with
     * no safe column is null. An import puts an answer only where Luster will show it as
     * that field's: never into a column another field holds.
     *
     * @param string $dbprefix The listing's dbtable, or the enth_ layout's dbprefix.
     * @return array<string, ?string> Field name => its column, or null.
     * @throws \RuntimeException if the definitions or the columns can't be read.
     */
    public function fieldColumns(int $listingId, string $dbprefix): array
    {
        return $this->fields->fieldColumns($dbprefix, $this->fields->getFieldsForListing($listingId));
    }

    /**
     * Runs $work holding the address lock for every address, with the run lock checked
     * after the attempt.
     *
     * Any exception from $work comes straight out, after the address lock is let go,
     * even a MemberAddressBusy: BUSY only ever means the lock wasn't got and $work
     * never started.
     *
     * @template T
     * @param list<array{0: int, 1: string}> $addresses Listing id and email pairs.
     * @param callable(): T                  $work
     * @return array{0: string, 1: T|null} [DONE, what $work returned], or [BUSY, null] / [LOST, null].
     */
    public function forAddresses(array $addresses, callable $work): array
    {
        $started = false;
        try {
            return $this->addressLock->run(
                $addresses,
                function () use (&$started, $work): array {
                    if (!$this->runLockHeld()) {
                        return [self::LOST, null];
                    }
                    $started = true;
                    return [self::DONE, $work()];
                },
            );
        } catch (MemberAddressBusy $e) {
            if ($started) {
                // The work threw it, so the locks were got: it isn't a busy address.
                throw $e;
            }
            // The attempt that failed may be the one that let go of the run lock.
            return [$this->runLockHeld() ? self::BUSY : self::LOST, null];
        }
    }

    /** Whether the import still holds its run lock. A check that fails counts as not held. */
    public function runLockHeld(): bool
    {
        try {
            return $this->runLock->stillHeld();
        } catch (\Throwable) {
            return false;
        }
    }

    /** Whether these locks are on $target, the connection the import writes with. */
    public function isOn(PDO $target): bool
    {
        return $this->db->pdo() === $target;
    }

    /**
     * Clears what's left at a free address before the import adds someone there, as
     * Join and Add Member do. Only while holding that address's lock (forAddresses()),
     * and never inside a transaction: see MemberAddressHandover.
     *
     * @throws \Luster\Support\MemberStorageUnavailable if the listing has no member table. Nothing is cleared.
     * @throws \RuntimeException if anything can't be cleared. Don't add the member.
     */
    public function clearAddress(int $listingId, string $dbprefix, string $email): void
    {
        $this->handover->clear($listingId, $dbprefix, $email);
    }

    /**
     * Forgets which tables Luster has seen this request. The clean-up checks the member
     * table through Database::tableExists(), which remembers its answer, and an import
     * can have made the table a moment ago. Each members step calls this first.
     */
    public function forgetTables(): void
    {
        $this->db->forgetTables();
    }
}
