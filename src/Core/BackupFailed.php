<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Why a backup wasn't made, in Luster's own words.
*/

declare(strict_types=1);

namespace Luster\Core;

use Luster\Import\SafeMessage;

/**
 * Thrown by BackupService when a backup can't be made whole. Its message is Luster's
 * own (SafeMessage), so the import wizard shows it as it is; a database error behind
 * it is the previous exception, which ImportError::detail() describes instead.
 */
final class BackupFailed extends \RuntimeException implements SafeMessage
{
}
