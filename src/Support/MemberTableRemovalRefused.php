<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 A listing delete that was refused before anything was deleted, because of its
 member table, with the reason to show.
*/

declare(strict_types=1);

namespace Luster\Support;

use RuntimeException;

/**
 * Thrown by MemberTableRemoval::decide(). Its own class so a caller can tell a refusal
 * (nothing deleted) from a database error partway through a delete.
 */
final class MemberTableRemovalRefused extends RuntimeException
{
}
