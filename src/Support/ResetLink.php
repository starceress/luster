<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Puts a password link's token on a page's address, so every link Luster makes
 gets it in the right place.
*/

declare(strict_types=1);

namespace Luster\Support;

final class ResetLink
{
    /** Ahead of any #anchor, because a browser never sends what's after the # to the server. */
    public static function withToken(string $page, string $rawToken): string
    {
        [$address, $anchor] = explode('#', $page, 2) + [1 => null];

        return $address . (str_contains($address, '?') ? '&' : '?') . 'token=' . urlencode($rawToken)
            . ($anchor === null ? '' : '#' . $anchor);
    }
}
