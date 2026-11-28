<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 An importer whose Preview compares addresses the way the database does
 (AddressMatcher), on a connection of its own. The import page hands it a way to open
 one before the Preview.
*/

declare(strict_types=1);

namespace Luster\Import;

interface MatchesAddresses
{
    /**
     * How to open a connection of its own to Luster's database, for its
     * AddressMatcher. Without one, a Preview row that needs it has no numbers and
     * says why; it's never worked out on the import's own connection.
     *
     * @param \Closure(): \PDO $open
     */
    public function useOwnConnection(\Closure $open): void;
}
