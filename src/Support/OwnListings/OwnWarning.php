<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 One warning about one of the owner's listings: what a network's newest post says.
*/

declare(strict_types=1);

namespace Luster\Support\OwnListings;

final class OwnWarning
{
    /** Overdue, troubled, pending removal or on an extension. */
    public const AT_RISK = 'at_risk';

    /** Listed as removed: open for application. */
    public const REMOVED = 'removed';

    public function __construct(
        public readonly int $listingId,
        public readonly string $network,
        /** The mention that decides it: dismissals and emails are kept against it. */
        public readonly int $mentionId,
        public readonly string $kind,
        /** False: "may not be yours" (the same name shows under more than one category). */
        public readonly bool $certain,
        /** The deciding mention's own category context (Not mine stores it); '' for an address-linked one. */
        public readonly string $contextKey,
        /** That context as words ("Songs", "Music: Albums"), '' for an address-linked one. */
        public readonly string $contextLabel,
        public readonly string $section,
        public readonly ?string $deadline,
        public readonly string $postUrl,
        public readonly string $postTitle,
        public readonly int $publishedAt,
        /** The listing's title, for showing it. */
        public readonly string $listingTitle = '',
    ) {}
}
