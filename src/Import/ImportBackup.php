<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Which kind of backup an import needs before it runs, and why.
*/

declare(strict_types=1);

namespace Luster\Import;

/**
 * The kind of backup (BackupService::PROFILES) that can undo an import:
 *  - 'complete' (uploads included) when it can replace or delete a file that's already
 *    there: Listing Admin with Overwrite and Codes ticked deletes the code picture it
 *    replaces (ListingAdminImportSource::deleteCodeImageIfUnused()), so restoring the
 *    database alone would name a file that's gone;
 *  - 'database' for every other import: Fanatically keeps an old picture it replaces,
 *    CodeSort only deletes its own new file after a failed save, and Enthusiast,
 *    FanUpdate and BellaBuffs don't delete files.
 * BackupRecord::covers() says which backups count for each.
 */
final class ImportBackup
{
    public static function kindFor(string $source, ImportOptions $options): string
    {
        return $source === 'listing-admin' && $options->conflictStrategy === 'overwrite' && $options->importCodes
            ? 'complete'
            : 'database';
    }

    /** Why that kind, for the Preview's backup card. */
    public static function why(string $source, ImportOptions $options): string
    {
        return self::kindFor($source, $options) === 'complete'
            ? 'This import replaces code pictures that are already in Luster and deletes the old ones (Overwrite, with Codes ticked), so its backup includes your uploads too.'
            : 'This import doesn\'t replace or delete any file already in Luster (pictures are only added), so a backup of the database is enough to undo it.';
    }
}
