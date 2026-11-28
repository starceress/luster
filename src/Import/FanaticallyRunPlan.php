<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 The Fanatically Preview's pretend copy of what Luster would hold, step by step, as the
 Preview walks the import in Run's own order without writing anything.
*/

declare(strict_types=1);

namespace Luster\Import;

/**
 * In Run, earlier steps change later ones: the Categories step decides where each
 * listing's categories go, the Listings step which Luster listing each member goes
 * into, member storage which table and columns they find there. So the Preview walks
 * the whole import in Run's order (FanaticallyImportSource::preview()), and each step
 * leaves here what the steps after it read, the way run() hands its own maps along.
 *
 * Numbers below 0 stand for something Run would create: a category or a listing that
 * isn't in Luster yet. Nothing here is written anywhere.
 */
final class FanaticallyRunPlan
{
    /**
     * Fanatically category id => the Luster category Run would put it in (below 0: one
     * it would add). Run's $categoryIdMap. Empty when Categories isn't ticked.
     *
     * @var array<int,int>
     */
    public array $categoryMap = [];

    /** @var list<int> Every Fanatically category id the Categories step would read. */
    public array $categoriesRead = [];

    /**
     * Why the Categories step's part couldn't be worked out ('' when it could). A step
     * that needs the map then has no numbers.
     */
    public string $categoriesUnread = '';

    /**
     * Fanatically listing id => the Luster listing Run would map it to (below 0: one it
     * would create). Run's $listingIdMap.
     *
     * @var array<int,int>
     */
    public array $listingIdMap = [];

    /**
     * Fanatically listing id => 'created', 'updated' or 'kept' (Skip), as runListings()
     * reports them to member storage. Run's $listingOutcomes.
     *
     * @var array<int,string>
     */
    public array $listingOutcomes = [];

    /**
     * Fanatically listing id => the member table name runListings() hands member
     * storage (a new listing's is made up the way Run makes it up). Run's $listingDbtables.
     *
     * @var array<int,string>
     */
    public array $listingDbtables = [];

    /**
     * Why the listings themselves couldn't be worked out ('' when they could). The map
     * above is missing some then, so nothing after them can be worked out either.
     */
    public string $listingsUnread = '';

    /**
     * Fanatically listing id => member storage, as provisionMemberStorage() would leave
     * it (plus 'exists': whether its table is there before the import). Run's
     * $memberStorage.
     *
     * @var array<int,array<string,mixed>>
     */
    public array $memberStorage = [];

    /** Why member storage couldn't be worked out ('' when it could). */
    public string $storageUnread = '';

    /** Where the members end (FanaticallyImportSource::membersBound()), once the Members step has read it. */
    public ?array $membersBound = null;

    /** Why the Members step couldn't be worked out ('' when it could). The queued updates depend on it. */
    public string $membersUnread = '';

    /**
     * Every member the Members step would add, as [Luster listing, address]. Run clears
     * what was left at each of those addresses first (MemberAddressHandover::clear()),
     * unheld queued requests included, so the queued updates step finds them gone.
     *
     * @var list<array{0: int, 1: string}>
     */
    public array $addedMembers = [];

    /**
     * The addresses the walk has pretended to save so far: each member table's, then
     * the queued requests'. Opened by the Members step, on a connection of its own, and
     * closed (close()) when the Preview is done with it.
     */
    public ?AddressMatcher $matcher = null;

    /** Drops the matcher's temporary tables. Never throws. */
    public function close(): void
    {
        $this->matcher?->close();
        $this->matcher = null;
    }
}
