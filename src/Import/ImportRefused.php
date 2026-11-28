<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 An importer refusing before it has written anything (a missing table, a Source ID
 it can't use, a listing that isn't there), in Luster's own words. The import page
 records such a run as refused ("Nothing was imported") rather than failed ("Some
 things may already be saved").
*/

declare(strict_types=1);

namespace Luster\Import;

use RuntimeException;

final class ImportRefused extends RuntimeException implements SafeMessage
{
    public function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }

    /**
     * The same refusal, marked as one: an ImportFailure an importer's checks threw
     * before anything was written. Its words and its cause stay as they were, so
     * ImportError::detail() says exactly what it said before.
     */
    public static function from(ImportFailure $e): self
    {
        return new self($e->getMessage(), $e->getPrevious());
    }
}
