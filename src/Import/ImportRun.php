<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 A run that has started (ImportRuns::start()): its history row, if one could be
 written, and the run lock it holds until that row is finalized.
*/

declare(strict_types=1);

namespace Luster\Import;

final class ImportRun
{
    /** Why there's no row: Migration 117 hasn't made the table yet. */
    public const NO_TABLE = 'no_table';

    /** Why there's no row: writing it failed, or Luster's connection had a save open. */
    public const NOT_WRITTEN = 'not_written';

    /**
     * @param int|null           $id      The row in lstr_import_runs, null when there's none
     * @param ImportRunLock|null $lock    Held until the row is finalized; null when it couldn't be taken
     * @param string             $noRow   Why there's no row ('' when there is one)
     */
    public function __construct(
        public readonly ?int $id,
        public readonly ?ImportRunLock $lock,
        public readonly string $noRow = '',
    ) {}
}
