<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Runs one call that is allowed to fail, without PHP's warning about it. Luster
 doesn't use the @ operator: the calls that used it go through here instead,
 so each one names what it runs and why its failure is fine.
*/

declare(strict_types=1);

namespace Luster\Support;

/**
 * For a call whose failure is an answer, not a fault: a lock file that is
 * already there, a host name that doesn't resolve, a stored value that isn't
 * serialized, an upload that isn't an image, a leftover temp file that can't
 * be removed this time. The return value says what happened, and the caller
 * acts on it.
 *
 * PHP's warning for that failure would land in the error log on every request
 * that meets it, and on a host that shows errors it would be printed into the
 * page, or before a redirect's headers. The handler set here only lasts for
 * the one call, and the handler from before is put back even when the call
 * throws. A throw still goes through to the caller.
 */
final class ExpectedFailure
{
    /**
     * @template T
     * @param callable(): T $call
     * @return T
     */
    public static function run(callable $call): mixed
    {
        set_error_handler(static fn (): bool => true);
        try {
            return $call();
        } finally {
            restore_error_handler();
        }
    }
}
