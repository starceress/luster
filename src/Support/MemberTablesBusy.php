<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Thrown before anything is read or written when something else is working out
 who owns which member table, so this can't safely do the same right now.
*/

declare(strict_types=1);

namespace Luster\Support;

use Luster\Import\SafeMessage;
use RuntimeException;

final class MemberTablesBusy extends RuntimeException implements SafeMessage
{
    public const MESSAGE = "An import or another listing's setup is working with member tables right now, so nothing was changed. Please try again in a moment.";

    public function __construct(?\Throwable $previous = null)
    {
        parent::__construct(self::MESSAGE, 0, $previous);
    }
}
