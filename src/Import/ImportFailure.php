<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 A problem an importer describes in its own words, for its results. When it happened
 because of another exception (a database error, say), that one goes in as $previous,
 never into the message, and ImportError::detail() adds a safe description of it.
*/

declare(strict_types=1);

namespace Luster\Import;

use RuntimeException;

final class ImportFailure extends RuntimeException implements SafeMessage
{
    public function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
