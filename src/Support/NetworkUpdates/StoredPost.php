<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 What storing one update post changed.
*/

declare(strict_types=1);

namespace Luster\Support\NetworkUpdates;

final class StoredPost
{
    /** Read for the first time. */
    public const NEW = 'new';

    /** Read before, and nothing that changes how it's read has changed. */
    public const UNCHANGED = 'unchanged';

    /** Read before, and its body, title, categories or the reading rules changed: reconciled. */
    public const CHANGED = 'changed';

    /**
     * @param list<int>    $added       Mentions inserted.
     * @param list<int>    $withdrawn   Mentions taken out of an edited post (withdrawn_at set).
     * @param list<int>    $returned    Withdrawn mentions put back by a later edit.
     * @param list<int>    $kept        Mentions in both readings (their as-written fields refreshed).
     * @param list<string> $identities  identity_key of every listing whose mentions were added,
     *                                  withdrawn or put back.
     */
    public function __construct(
        public readonly int $postRef,
        public readonly string $outcome,
        public readonly array $added = [],
        public readonly array $withdrawn = [],
        public readonly array $returned = [],
        public readonly array $kept = [],
        public readonly array $identities = [],
    ) {}
}
