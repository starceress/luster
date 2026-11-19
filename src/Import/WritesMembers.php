<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 An importer that adds or changes members. The import page hands it the locks to do
 that under before it runs.
*/

declare(strict_types=1);

namespace Luster\Import;

interface WritesMembers
{
    /**
     * The locks this importer changes members under (see ImportLocks). They must be on
     * the connection run() is given as $target. Without them, or on another
     * connection, a step that changes members writes nothing and says why.
     */
    public function useLocks(ImportLocks $locks): void;
}
