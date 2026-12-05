<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 One of the owner's listings that W5 checks against the networks' update posts.
*/

declare(strict_types=1);

namespace Luster\Support\OwnListings;

/**
 * A current owned listing (not upcoming, inactive, closed or adopted out) whose
 * approving network is saved: TFL or TAFL.
 */
final class CheckedListing
{
    public function __construct(
        public readonly int $id,
        public readonly string $title,
        public readonly string $subject,
        public readonly string $url,
        /** 'tfl' or 'tafl' */
        public readonly string $network,
        /** When it opened (start of that day), or null when the date is blank or zero. */
        public readonly ?int $openedAt,
        /** The listing's own email, '' for none (OwnerNotice decides where mail goes). */
        public readonly string $email = '',
    ) {}
}
