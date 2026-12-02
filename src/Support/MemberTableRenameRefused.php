<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 A member table rename that was refused before anything was renamed, with
 the reason in words the owner can act on.
*/

declare(strict_types=1);

namespace Luster\Support;

use Luster\Import\SafeMessage;
use RuntimeException;

/** Thrown by ListingRepo::renameMemberTable() before it renames anything. Its message is shown as written. */
final class MemberTableRenameRefused extends RuntimeException implements SafeMessage
{
}
