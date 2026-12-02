<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Another Wishlist Watcher matching pass held on longer than MatchingLock waits.
*/

declare(strict_types=1);

namespace Luster\Addons\Wishlist\Watcher;

use RuntimeException;

/** Thrown by MatchingLock::run() before its work starts. Nothing was matched. */
final class MatchingBusy extends RuntimeException
{
    public const MESSAGE = 'The Wishlist Watcher is busy matching right now. Please try again in a moment.';

    public function __construct(?\Throwable $previous = null)
    {
        parent::__construct(self::MESSAGE, 0, $previous);
    }
}
