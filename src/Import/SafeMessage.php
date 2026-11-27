<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Marks an exception whose message is Luster's own words: safe to show on an import's
 results and to keep in a report someone may download and share. ImportError::detail()
 lets these through as they are and describes every other exception instead.
*/

declare(strict_types=1);

namespace Luster\Import;

/**
 * Only for exceptions whose message Luster writes itself, from values that are the
 * owner's own data (listing titles, Source IDs, table names, addresses). Never put a
 * database's, a library's or PHP's own message inside one: wrap that exception as the
 * previous one instead (ImportFailure's $previous), and ImportError::detail()
 * describes it.
 */
interface SafeMessage
{
}
