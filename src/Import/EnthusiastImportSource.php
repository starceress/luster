<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Import adapter for Enthusiast databases. Supports two schema
 variants (unprefixed "owned" and enth_-prefixed), auto-detected
 from the live connection. Imports categories, affiliates, joined
 listings, per-listing settings, and email templates into Luster's
 lstr_* tables. Member tables are read natively when the source
 database is proven to be Luster's own; otherwise they are copied in
 chunks. EnthusiastListingPlan decides where each listing goes, and every
 phase follows it. Image migration is delegated to ImageMigrator.
*/

declare(strict_types=1);

namespace Luster\Import;

use Luster\Repositories\EmailTemplateRepo;
use Luster\Support\FieldColumnMap;
use Luster\Support\RequiredColumns;
use PDO;
use RuntimeException;

/**
 * Import adapter for Enthusiast databases.
 *
 * Supports two schema variants — unprefixed ("owned" + bare member tables) and
 * enth_-prefixed ("enth_fanlistings" + {dbprefix}members tables) — auto-detected
 * from the live connection or inferred from a SQL dump. Imports categories,
 * affiliates, joined listings, owned listing rows, per-listing member tables,
 * lstr_fanlisting_settings, email templates, and (for Erin's-fork installs) the
 * reusable saved-email template library. Image migration is delegated to
 * ImageMigrator; directory paths are read from the Enthusiast settings table when
 * available.
 */
final class EnthusiastImportSource implements ImportSourceInterface, WritesMembers
{
    private const CHUNK    = 500;
    private const SKIP_CAP = 500;

    /** The report row naming every source listing that has no destination, and why. */
    private const NOT_IMPORTED_ROW = 'Listings not imported';

    /**
     * The lstr_listing_external_refs source of a listing's Enthusiast number
     * (saveListingLinks()), which the Enthusiast bridge reads first
     * (CompatBridge::lookUpEnthusiast()).
     */
    public const LINK_SOURCE = 'enthusiast';

    /**
     * An Enthusiast number that isn't a Luster listing, in the row's
     * external_slug_or_url with listing_id 0 (saveListingLinks()): one the import
     * didn't import, and one two imports' listings both have.
     */
    public const LINK_NOT_IMPORTED = 'not-imported';
    public const LINK_TWO_LISTINGS = 'two-listings';

    /** Said whenever Luster reads member tables where they are, instead of copying them. */
    private const IN_PLACE_NOTE = 'These member tables are in this database, and Luster is already reading them directly, so keep this database and these tables. To stop using Enthusiast, remove only its PHP files.';

    private ?\ZipArchive $activeZip = null;

    /**
     * The run lock the caller holds around run(), and the address lock each member is
     * saved under (see useLocks()). Null when none were given.
     */
    private ?ImportLocks $locks = null;

    /** Set when the members step finds the run lock gone, or can't check it; run() stops after that step. */
    private bool $runLockLost = false;

    // Default image subdirectory names relative to the Enthusiast install root.
    // These are the Enthusiast defaults seeded by its install script:
    //   affiliates_dir  → {install_root}/affiliates/
    //   joined_images_dir → {install_root}/joined/
    //   owned_images_dir  → {install_root}/owned/
    // Used only as a fallback when the settings table cannot be queried.
    private const IMG_SUBDIRS = [
        'affiliates' => 'affiliates',
        'joined'     => 'joined',
        'listings'   => 'owned',
    ];

    // -----------------------------------------------------------------------
    // ImportSourceInterface
    // -----------------------------------------------------------------------

    public function getName(): string
    {
        return 'Enthusiast';
    }

    public function testConnection(array $credentials): ?string
    {
        try {
            $this->openConnection($credentials);
            return null;
        } catch (\Throwable $e) {
            return ImportError::message($e);
        }
    }

    public function openConnection(array $credentials): PDO
    {
        return SourceConnection::open($credentials);
    }

    public function detectSchema(PDO $source): string
    {
        $driver = $source->getAttribute(PDO::ATTR_DRIVER_NAME);

        if ($driver === 'sqlite') {
            // SQLite (used in tests): query sqlite_master instead of SHOW TABLES.
            $stmt = $source->prepare("SELECT name FROM sqlite_master WHERE type='table' AND name=?");
            $stmt->execute(['enth_fanlistings']);
            if ($stmt->fetchColumn() !== false) {
                return 'enthusiast_enth';
            }
            $stmt->execute(['category']);
            if ($stmt->fetchColumn() !== false) {
                return 'enthusiast_unprefixed';
            }
            return 'unknown';
        }

        // MySQL / MariaDB path.
        // Check for `enth_fanlistings` first (standard Enthusiast / enth_ prefix forks).
        $stmt = $source->query("SHOW TABLES LIKE 'enth_fanlistings'");
        if ($stmt && $stmt->fetchColumn() !== false) {
            return 'enthusiast_enth';
        }

        // Unprefixed Enthusiast: the definitive marker is the `category` table.
        // Luster never creates a `category` table (it uses `lstr_categories`), so
        // this distinguishes a real Enthusiast install from Luster's own `owned` table
        // when both share the same database.
        $stmt = $source->query("SHOW TABLES LIKE 'category'");
        if ($stmt && $stmt->fetchColumn() !== false) {
            return 'enthusiast_unprefixed';
        }

        return 'unknown';
    }

    // -----------------------------------------------------------------------
    // Preview (read-only)
    // -----------------------------------------------------------------------

    public function preview(PDO $source, PDO $target, ImportOptions $options): ImportPreview
    {
        $schema = $options->schemaVariant !== '' ? $options->schemaVariant : $this->detectSchema($source);
        $tp     = $options->tablePrefix;
        $rows   = [];
        $plan   = $this->planFor($source, $target, $schema, $options);

        if ($plan !== null && $plan->notImported() !== []) {
            $reasons = array_map(static fn(EnthusiastPlannedListing $l): string => $l->reason, $plan->notImported());
            $rows[]  = ['type' => self::NOT_IMPORTED_ROW, 'found' => count($reasons), 'import' => 0, 'skip' => count($reasons), 'warnings' => $reasons];
        }

        if ($options->importCategories) {
            $rows[] = $this->previewCategories($source, $schema, $options);
        }
        if ($options->importOwnedListings) {
            $rows[] = $this->previewOwnedListings($source, $target, $schema, $options, $plan);
        }
        if ($options->importAffiliates) {
            $rows[] = $this->previewAffiliates($source, $schema, $options);
        }
        if ($options->importJoined) {
            $rows[] = $this->previewJoined($source, $schema, $options);
        }
        if ($options->importMembers) {
            $rows[] = $this->previewMembers($source, $options, $plan);
        }
        if ($options->importSettings) {
            $rows[] = $this->previewSettings($plan);
        }
        if ($options->importTemplates) {
            $rows[] = $this->previewTemplates($plan);
        }
        if ($options->importSavedTemplates) {
            $rows[] = $this->previewSavedTemplates($source, $tp);
        }

        return new ImportPreview($rows, $schema, $plan !== null && $plan->readsEverythingInPlace(), $plan?->confirmation());
    }

    /**
     * The destination plan for a run or preview, or null when nothing in its scope cares.
     * Anything that writes to a listing needs one, so a target registry it can't read
     * refuses here, before a single write. Affiliates only care for the rare per-listing
     * row, so for those a failed read just means those rows don't attach.
     *
     * @throws RuntimeException
     */
    private function planFor(PDO $source, PDO $target, string $schema, ImportOptions $options): ?EnthusiastListingPlan
    {
        if ($options->importOwnedListings || $options->importMembers || $options->importSettings || $options->importTemplates) {
            return EnthusiastListingPlan::build($source, $target, $schema, $options);
        }
        if (!$options->importAffiliates) {
            return null;
        }
        try {
            return EnthusiastListingPlan::build($source, $target, $schema, $options);
        } catch (RuntimeException) {
            return null;
        }
    }

    // -----------------------------------------------------------------------
    // Run (writes to $target)
    // -----------------------------------------------------------------------

    public function run(PDO $source, PDO $target, ImportOptions $options): ImportResult
    {
        set_time_limit(0);
        ini_set('memory_limit', '256M');

        $start    = microtime(true);
        $schema   = $options->schemaVariant !== '' ? $options->schemaVariant : $this->detectSchema($source);
        $tp       = $options->tablePrefix;
        $rows     = [];
        $imageRows = [];
        $this->runLockLost = false;

        // Decided before anything is written, and followed by every phase below. A yes
        // from the Preview step that no longer matches stops here too. A plan Luster
        // can't make (its own listings unreadable) refuses with nothing written.
        try {
            $plan = $this->planFor($source, $target, $schema, $options);
        } catch (ImportFailure $e) {
            throw ImportRefused::from($e);
        }
        if ($plan !== null) {
            $plan->applyConsent($options->memberConsent);
        } elseif ($options->memberConsent !== '') {
            throw new MemberConfirmationChanged();
        }

        // Build image migrator if needed
        $migrator = $options->imageMode !== ''
            ? new ImageMigrator(dirname(__DIR__, 2) . '/public')
            : null;

        // Open a pre-uploaded ZIP archive.
        // When a ZIP was uploaded in the Scope step, process images inline during run().
        if ($options->imageMode === 'zip' && $options->zipPath !== '' && $migrator !== null) {
            $this->activeZip = new \ZipArchive();
            if ($this->activeZip->open($options->zipPath) !== true) {
                $this->activeZip = null;
            }
        }

        // Read image directory/URL configuration from the Enthusiast settings table.
        // This gives us the actual configured paths rather than hardcoded guesses.
        // Returns [] if the settings table is absent or unreadable (SQL dump mode,
        // permissions issue, etc.) — sub-methods fall back to user-provided root.
        $imageSettings = $migrator !== null
            ? $this->readImageSettings($source, $schema, $tp)
            : [];

        // Legacy image map (ZIP deferred mode) — kept for backward compatibility
        // but no longer stored in session when a pre-uploaded ZIP is used.
        $imageMap = [];

        // $catIdMap holds source-catid → Luster-category-id, built from runCategories().
        // Passed to runOwnedListings() so imported listings' catid column is remapped
        // to the correct ID in the target rather than being copied verbatim.
        $catIdMap = [];
        if ($options->importCategories) {
            ['row' => $catRow, 'idMap' => $catIdMap] = $this->runCategories($source, $target, $schema, $options);
            $rows[] = $catRow;
        }

        // Owned listings run before affiliates and joined so their inserted IDs are
        // available when per-listing affiliate/joined rows need to resolve fanlisting_id.
        if ($options->importOwnedListings) {
            $ownedRow = $this->runOwnedListings($source, $target, $schema, $options, $plan, $catIdMap);
            // Then each listing's Enthusiast number goes with it, so the bridge's old
            // pages ($listing = <number>) find it even when it got a new ID.
            if ($plan !== null) {
                [$linkNotes, $linkErrors] = $this->saveListingLinks($target, $plan);
                $ownedRow['warnings'] = array_values(array_unique(array_merge($ownedRow['warnings'], $linkNotes)));
                $ownedRow['errors']   = array_merge($ownedRow['errors'], $linkErrors);
            }
            $rows[] = $ownedRow;
        }

        // Build category name→new-id map for joined listings (after listings are settled).
        $catNameToId      = $this->buildCategoryNameMap($target);
        $catNameToNetwork = $this->buildCategoryNetworkMap($target);

        if ($options->importAffiliates) {
            ['row' => $affRow, 'imageMap' => $affMap] = $this->runAffiliates(
                $source, $target, $schema, $options, $migrator, $imageSettings, $plan
            );
            $rows[]   = $affRow;
            $imageMap = array_merge($imageMap, $affMap);
            if ($affRow['image_skipped'] > 0 || $affRow['image_copied'] > 0) {
                $imageRows[] = [
                    'type'    => 'Images (affiliates)',
                    'copied'  => $affRow['image_copied'],
                    'skipped' => $affRow['image_skipped'],
                    'errors'  => $affRow['image_errors'],
                ];
            }
        }

        if ($options->importJoined) {
            ['row' => $joinRow, 'imageMap' => $joinMap] = $this->runJoined(
                $source, $target, $schema, $options, $catNameToId, $catNameToNetwork, $migrator, $imageSettings
            );
            $rows[]   = $joinRow;
            $imageMap = array_merge($imageMap, $joinMap);
            if ($joinRow['image_skipped'] > 0 || $joinRow['image_copied'] > 0) {
                $imageRows[] = [
                    'type'    => 'Images (joined listings)',
                    'copied'  => $joinRow['image_copied'],
                    'skipped' => $joinRow['image_skipped'],
                    'errors'  => $joinRow['image_errors'],
                ];
            }
        }

        if ($options->importMembers) {
            $rows[] = $this->runMembers($source, $target, $options, $plan);
        }

        // The run lock gone means another import could be writing too, so nothing
        // after the members step runs, and the results end saying why.
        $stopped = $this->runLockLost;
        if ($stopped) {
            $rows[] = ['type' => 'Import stopped', 'imported' => 0, 'skipped' => 0, 'warnings' => [],
                       'errors' => [ImportLocks::RUN_LOCK_LOST_MEMBERS], 'skipped_items' => []];
        }

        if ($options->importSettings && !$stopped) {
            ['row' => $settRow, 'imageMap' => $settMap] = $this->runSettings(
                $source, $target, $schema, $options, $migrator, $imageSettings, $plan
            );
            $rows[]   = $settRow;
            $imageMap = array_merge($imageMap, $settMap);
            if ($settRow['image_skipped'] > 0 || $settRow['image_copied'] > 0) {
                $imageRows[] = [
                    'type'    => 'Images (listings)',
                    'copied'  => $settRow['image_copied'],
                    'skipped' => $settRow['image_skipped'],
                    'errors'  => $settRow['image_errors'],
                ];
            }
        }

        if ($options->importTemplates && !$stopped) {
            $rows[] = $this->runTemplates($source, $target, $schema, $options, $plan);
        }

        if ($options->importSavedTemplates && !$stopped) {
            $rows[] = $this->runSavedTemplates($source, $target, $tp, $options);
        }

        // Close the picture ZIP if one was opened. The file is the import page's: it
        // keeps it for a while after the import (ImportKeeps), then removes it.
        if ($this->activeZip !== null) {
            $this->activeZip->close();
            $this->activeZip = null;
        }

        // Listed first, and only now, so a save that failed along the way is in it too.
        if ($plan !== null && $plan->notImported() !== []) {
            $reasons = array_map(static fn(EnthusiastPlannedListing $l): string => $l->reason, $plan->notImported());
            array_unshift($rows, ['type' => self::NOT_IMPORTED_ROW, 'imported' => 0, 'skipped' => count($reasons),
                                  'warnings' => [], 'errors' => $reasons, 'skipped_items' => []]);
        }

        return new ImportResult(
            rows:          $rows,
            imageRows:     $imageRows,
            duration:      microtime(true) - $start,
            schemaVariant: $schema,
            stop:          $stopped ? ImportResult::STOPPED : null,
        );
    }

    /**
     * The locks the members step works under: the run lock the caller holds around
     * run(), and each member's address lock, taken before they're looked up or saved.
     * They must be on the target connection. Without them no member is copied.
     */
    public function useLocks(ImportLocks $locks): void
    {
        $this->locks = $locks;
    }

    // -----------------------------------------------------------------------
    // Preview helpers
    // -----------------------------------------------------------------------

    /** @return array{type:string,found:int,import:int,skip:int,warnings:string[]} */
    private function previewCategories(PDO $source, string $schema, ImportOptions $options): array
    {
        $tp       = $options->tablePrefix;
        $table    = $tp . ($schema === 'enthusiast_enth' ? 'enth_category' : 'category');
        $warnings = [];
        try {
            $stmt = $source->query("SELECT COUNT(*) FROM `{$table}`");
            $found = (int) $stmt->fetchColumn();
        } catch (\Throwable) {
            $found      = 0;
            $warnings[] = "Table `{$table}` not found — you may be connected to the wrong database, or the schema variant was mis-detected.";
        }
        return ['type' => 'Categories', 'found' => $found, 'import' => $found, 'skip' => 0, 'warnings' => $warnings];
    }

    /** @return array{type:string,found:int,import:int,skip:int,warnings:string[]} */
    private function previewAffiliates(PDO $source, string $schema, ImportOptions $options): array
    {
        $tp       = $options->tablePrefix;
        $table    = $tp . ($schema === 'enthusiast_enth' ? 'enth_affiliates' : 'affiliates');
        $warnings = [];
        try {
            $stmt = $source->query("SELECT COUNT(*) FROM `{$table}`");
            $found = (int) $stmt->fetchColumn();
        } catch (\Throwable) {
            $found      = 0;
            $warnings[] = "Table `{$table}` not found — you may be connected to the wrong database, or the schema variant was mis-detected.";
        }
        return ['type' => 'Affiliates', 'found' => $found, 'import' => $found, 'skip' => 0, 'warnings' => $warnings];
    }

    /** @return array{type:string,found:int,import:int,skip:int,warnings:string[]} */
    private function previewJoined(PDO $source, string $schema, ImportOptions $options): array
    {
        $tp    = $options->tablePrefix;
        $table = $tp . ($schema === 'enthusiast_enth' ? 'enth_joined' : 'joined');
        try {
            $stmt  = $source->query("SELECT COUNT(*) FROM `{$table}`");
            $found = (int) $stmt->fetchColumn();
        } catch (\Throwable) {
            $found = 0;
        }
        return ['type' => 'Joined listings', 'found' => $found, 'import' => $found, 'skip' => 0, 'warnings' => []];
    }

    /** @return array{type:string,found:int,import:int,skip:int,warnings:string[]} */
    private function previewSettings(?EnthusiastListingPlan $plan): array
    {
        $found  = $plan !== null ? count($plan->listings()) : 0;
        $import = $found - ($plan !== null ? count($plan->notImported()) : 0);

        return ['type' => 'Listing settings', 'found' => $found, 'import' => $import, 'skip' => $found - $import, 'warnings' => []];
    }

    /** @return array{type:string,found:int,import:int,skip:int,warnings:string[]} */
    private function previewOwnedListings(PDO $source, PDO $target, string $schema, ImportOptions $options, ?EnthusiastListingPlan $plan): array
    {
        $tp       = $options->tablePrefix;
        $srcTable = $tp . ($schema === 'enthusiast_enth' ? 'enth_fanlistings' : 'owned');
        $warnings = [];
        try {
            $source->query("SELECT COUNT(*) FROM `{$srcTable}`")->fetchColumn();
        } catch (\Throwable) {
            $warnings[] = "Table `{$srcTable}` not found — you may be connected to the wrong database, or the schema variant was mis-detected.";
        }

        $found = 0;
        $new   = 0;
        $kept  = 0;
        foreach ($plan?->listings() ?? [] as $entry) {
            $found++;
            if (!$entry->isImported()) {
                continue;
            }
            if ($entry->note !== '') {
                $warnings[] = $entry->note;
            }
            array_push($warnings, ...$entry->fields->notes);
            if ($entry->result === EnthusiastPlannedListing::NEW) {
                $new++;
                continue;
            }
            $kept++;
            if ($entry->result === EnthusiastPlannedListing::EXISTING && $options->conflictStrategy === 'overwrite' && $entry->targetTable !== null) {
                array_push($warnings, ...$this->mergePreviewNotes($target, $entry));
            }
        }

        $overwrite = $options->conflictStrategy === 'overwrite';
        if (!$options->importMembers && $plan !== null && !$plan->sameRegistry) {
            $warnings[] = 'Members aren\'t ticked, so these listings will come across without copying their members. Each gets an empty member table, so its pages work. Tick Members and import again to bring them over. If you restore an export by hand instead, one without DROP TABLE IF EXISTS can collide with the empty table.';
        }
        if ($schema === 'enthusiast_enth') {
            $warnings[] = 'enth_ schema: dbtable is derived as {dbprefix}members. Verify member table names after import.';
        }
        return [
            'type'     => 'Owned listings',
            'found'    => $found,
            'import'   => $new + ($overwrite ? $kept : 0),
            'skip'     => $found - $new - ($overwrite ? $kept : 0),
            'warnings' => array_values(array_unique($warnings)),
        ];
    }

    /**
     * What an Overwrite would say about this listing's fields. Only reads.
     *
     * @return list<string>
     */
    private function mergePreviewNotes(PDO $target, EnthusiastPlannedListing $entry): array
    {
        try {
            $columns = $entry->targetTableExists
                ? EnthusiastListingPlan::columnsOf($target, (string) $entry->targetTable)
                : [];
            return EnthusiastFieldMerge::merge($this->storedDefinitions($target, (int) $entry->targetId), $entry->fields, $columns)['notes'];
        } catch (\Throwable) {
            return [];
        }
    }

    /** @return array{type:string,found:int,import:int,skip:int,warnings:string[]} */
    private function previewTemplates(?EnthusiastListingPlan $plan): array
    {
        // 4 types per listing.
        $found    = ($plan !== null ? count($plan->listings()) : 0) * 4;
        $import   = $found - ($plan !== null ? count($plan->notImported()) * 4 : 0);
        $warnings = [];
        $warnings[] = 'Enthusiast email tokens ($$fan_name$$, $$fanlisting_title$$, $$site_owner$$, $$site_name$$, etc.) will be translated to Luster\'s token format ({fan_name}, {listing_title}, {owner_name}, {site_name}, etc.).';
        return ['type' => 'Email templates', 'found' => $found, 'import' => $import, 'skip' => $found - $import, 'warnings' => $warnings];
    }

    // -----------------------------------------------------------------------
    // Run helpers — Categories
    // -----------------------------------------------------------------------

    /**
     * @return array{
     *   row: array{type:string,imported:int,skipped:int,warnings:string[],errors:string[],skipped_items:array<int,array{label:string,reason:string}>},
     *   idMap: array<int,int>
     * }
     */
    private function runCategories(PDO $source, PDO $target, string $schema, ImportOptions $options): array
    {
        $tp           = $options->tablePrefix;
        $srcTable     = $tp . ($schema === 'enthusiast_enth' ? 'enth_category' : 'category');
        $imported     = 0;
        $skipped      = 0;
        $errors       = [];
        $skippedItems = [];

        // Load source categories
        try {
            $stmt = $source->query("SELECT * FROM `{$srcTable}` ORDER BY parent ASC, catid ASC");
            $srcRows = $stmt->fetchAll();
        } catch (\Throwable $e) {
            return [
                'row'   => ['type' => 'Categories', 'imported' => 0, 'skipped' => 0,
                            'warnings' => [], 'errors' => ['Could not read source categories: ' . ImportError::detail($e)],
                            'skipped_items' => []],
                'idMap' => [],
            ];
        }

        // Load existing category names in target to detect conflicts.
        // Keyed by "source:lowercase_name" for source-aware deduplication.
        $existStmt = $target->prepare('SELECT id, name, source FROM lstr_categories');
        $existStmt->execute();
        $existingNames = [];
        foreach ($existStmt->fetchAll() as $er) {
            $existingNames[(string) $er['source'] . ':' . strtolower((string) $er['name'])] = (int) $er['id'];
            $existingNames['any:' . strtolower((string) $er['name'])]                       = (int) $er['id'];
        }

        // Track srcId → new Luster id so runOwnedListings() can remap catid FKs.
        $srcIdToNewId = [];

        // Track newly-inserted target id → source ('custom'/'tfl'/'tafl'). Existing
        // matched categories are also recorded here (their source may have been
        // updated on overwrite), so they remain valid 'custom' parents below.
        $targetIdToSource = [];

        // Track ids actually INSERTed in this run. Only these may have their
        // parent_id mutated below — pre-existing categories are never re-parented,
        // even though they may still serve as parents for newly-created children.
        $newlyCreatedIds = [];

        $insertStmt = $target->prepare(
            'INSERT INTO lstr_categories (name, slug, source) VALUES (:name, :slug, :source)'
        );

        // Track slugs seen in this batch to avoid within-batch (source, slug) collisions.
        $seenSlugs = [];

        // Re-query slugs from target for collision tracking within this import run.
        try {
            $slugRows = $target->query("SELECT source, slug FROM lstr_categories WHERE slug != ''")->fetchAll();
            foreach ($slugRows as $sr) {
                $seenSlugs[(string) $sr['source']][(string) $sr['slug']] = true;
            }
        } catch (\Throwable) {}

        foreach ($srcRows as $row) {
            $name = trim(self::decodeEnth((string) ($row['catname'] ?? '')));
            if ($name === '') {
                continue;
            }

            [$name, $catSource] = \Luster\Support\CategorySeedCatalog::normalizeImportName($name);

            $existKey = $catSource . ':' . strtolower($name);
            if (isset($existingNames[$existKey])) {
                $existId = $existingNames[$existKey];
                $srcIdToNewId[(int) $row['catid']] = $existId;
                // Existing categories matched by (source, name) keep (skip) or are
                // updated to (overwrite) this $catSource — record it so the
                // parent-link pass below can treat them as valid 'custom'
                // parents/children alongside categories created in this run.
                $targetIdToSource[$existId] = $catSource;
                if ($options->conflictStrategy === 'skip') {
                    $skipped++;
                    if (count($skippedItems) < self::SKIP_CAP) {
                        $skippedItems[] = ['label' => $name, 'reason' => 'Already exists in Luster'];
                    }
                    continue;
                }
                // overwrite: update source if it changed
                try {
                    $target->prepare('UPDATE lstr_categories SET source = :source WHERE id = :id')
                           ->execute(['source' => $catSource, 'id' => $existId]);
                    $skipped++;
                } catch (\Throwable $e) {
                    $errors[] = "Category '{$name}': " . ImportError::detail($e);
                }
                continue;
            }

            // Generate a slug unique within this source in the target DB + this batch.
            $baseSlug = \Luster\Repositories\CategoryRepo::slugify($name);
            $slug     = $baseSlug;
            $n = 2;
            while (isset($seenSlugs[$catSource][$slug])) {
                $slug = $baseSlug . '-' . $n++;
            }
            $seenSlugs[$catSource][$slug] = true;

            try {
                $insertStmt->execute([
                    'name'   => $name,
                    'slug'   => $slug,
                    'source' => $catSource,
                ]);
                $newId = (int) $target->lastInsertId();
                $srcIdToNewId[(int) $row['catid']]       = $newId;
                $targetIdToSource[$newId]                  = $catSource;
                $newlyCreatedIds[$newId]                   = true;
                $existingNames[$existKey]                 = $newId;
                $existingNames['any:' . strtolower($name)] = $newId;
                $imported++;
            } catch (\Throwable $e) {
                $errors[] = "Category '{$name}': " . ImportError::detail($e);
            }
        }

        // Link newly-created "custom" categories into a one-level parent/child
        // hierarchy (lstr_categories.parent_id, Migration 56) when the source data
        // defines a parent relationship between two categories created in this run.
        // Pre-existing/seeded categories are never re-parented.
        if ($srcIdToNewId !== []) {
            $targetParentId = [];
            try {
                $ids          = array_values(array_unique($srcIdToNewId));
                $placeholders = implode(',', array_fill(0, count($ids), '?'));
                $pStmt        = $target->prepare("SELECT id, parent_id FROM lstr_categories WHERE id IN ({$placeholders})");
                $pStmt->execute($ids);
                foreach ($pStmt->fetchAll() as $pRow) {
                    $targetParentId[(int) $pRow['id']] = $pRow['parent_id'] !== null ? (int) $pRow['parent_id'] : null;
                }
            } catch (\Throwable) {}

            $linkStmt = $target->prepare("UPDATE lstr_categories SET parent_id = :pid WHERE id = :id AND source = 'custom'");
            foreach ($srcRows as $row) {
                $parentSrcId = (int) ($row['parent'] ?? 0);
                if ($parentSrcId === 0) {
                    continue;
                }

                $childId  = $srcIdToNewId[(int) $row['catid']] ?? null;
                $parentId = $srcIdToNewId[$parentSrcId] ?? null;
                if ($childId === null || $parentId === null) {
                    continue;
                }
                if (!isset($newlyCreatedIds[$childId])) {
                    continue;
                }
                if (($targetIdToSource[$childId] ?? null) !== 'custom' || ($targetIdToSource[$parentId] ?? null) !== 'custom') {
                    continue;
                }
                if (($targetParentId[$parentId] ?? null) !== null) {
                    continue;
                }

                try {
                    $linkStmt->execute(['pid' => $parentId, 'id' => $childId]);
                    $targetParentId[$childId] = $parentId;
                } catch (\Throwable) {}
            }
        }

        return [
            'row'   => ['type' => 'Categories', 'imported' => $imported, 'skipped' => $skipped,
                        'warnings' => [], 'errors' => $errors, 'skipped_items' => $skippedItems],
            'idMap' => $srcIdToNewId,
        ];
    }

    // -----------------------------------------------------------------------
    // Run helpers — Affiliates
    // -----------------------------------------------------------------------

    /**
     * @return array{row: array{type:string,imported:int,skipped:int,warnings:string[],errors:string[],image_copied:int,image_skipped:int,image_errors:string[]}, imageMap: array}
     */
    private function runAffiliates(
        PDO $source, PDO $target, string $schema, ImportOptions $options,
        ?ImageMigrator $migrator, array $imageSettings, ?EnthusiastListingPlan $plan = null
    ): array {
        $tp           = $options->tablePrefix;
        $srcTable     = $tp . ($schema === 'enthusiast_enth' ? 'enth_affiliates' : 'affiliates');
        $imported     = 0;
        $skipped      = 0;
        $unlinked     = 0;
        $errors       = [];
        $skippedItems = [];
        $imgCopied    = 0;
        $imgSkipped   = 0;
        $imgErrors    = [];
        $imageMap     = [];

        // Load valid target listing IDs so we can validate per-listing FK references.
        $validListingIds = [];
        try {
            $vidStmt = $target->prepare('SELECT listingid FROM owned');
            $vidStmt->execute();
            $validListingIds = array_flip($vidStmt->fetchAll(PDO::FETCH_COLUMN));
        } catch (\Throwable) {}

        // Build per-scope sort_order map; scope key = fanlisting_id or 'null' for collective.
        $sortOrders = [];
        try {
            $soStmt = $target->prepare(
                'SELECT fanlisting_id, COALESCE(MAX(sort_order), 0) AS max_so FROM lstr_affiliates GROUP BY fanlisting_id'
            );
            $soStmt->execute();
            foreach ($soStmt->fetchAll() as $soRow) {
                $scope = $soRow['fanlisting_id'] === null ? 'null' : (string) $soRow['fanlisting_id'];
                $sortOrders[$scope] = (int) $soRow['max_so'];
            }
        } catch (\Throwable) {}

        // Load existing affiliates for conflict detection; composite key = "{scope}:{url}".
        $existingKeys = [];
        try {
            $existStmt = $target->prepare('SELECT fanlisting_id, url FROM lstr_affiliates');
            $existStmt->execute();
            foreach ($existStmt->fetchAll() as $existRow) {
                $scope = $existRow['fanlisting_id'] === null ? 'null' : (string) $existRow['fanlisting_id'];
                $existingKeys[$scope . ':' . $existRow['url']] = true;
            }
        } catch (\Throwable) {}

        $insertStmt = $target->prepare(
            'INSERT INTO lstr_affiliates (fanlisting_id, name, url, email, image, sort_order, active)
             VALUES (:fanlisting_id, :name, :url, :email, :image, :sort_order, 1)'
        );
        $updateCollectiveStmt = $target->prepare(
            'UPDATE lstr_affiliates SET name = :name, email = :email WHERE url = :url AND fanlisting_id IS NULL'
        );
        $updateListingStmt = $target->prepare(
            'UPDATE lstr_affiliates SET name = :name, email = :email WHERE url = :url AND fanlisting_id = :fanlisting_id'
        );

        try {
            $stmt    = $source->query("SELECT * FROM `{$srcTable}` ORDER BY affiliateid ASC");
            $srcRows = $stmt->fetchAll();
        } catch (\Throwable $e) {
            return [
                'row' => ['type' => 'Affiliates', 'imported' => 0, 'skipped' => 0, 'warnings' => [],
                          'errors' => ['Could not read source affiliates: ' . ImportError::detail($e)],
                          'image_copied' => 0, 'image_skipped' => 0, 'image_errors' => [],
                          'skipped_items' => []],
                'imageMap' => [],
            ];
        }

        foreach ($srcRows as $row) {
            $url  = trim((string) ($row['url'] ?? ''));
            $name = trim(self::decodeEnth((string) ($row['title'] ?? ($row['aSubject'] ?? ''))));
            if ($url === '') {
                continue;
            }

            // Extract image filename early so it is available in the retry branch.
            $imageFilename = trim((string) ($row['imagefile'] ?? ''));

            // Determine fanlisting_id: 0 / missing means collective (NULL in Luster).
            // A listing id only means something through the plan.
            $srcFid   = (int) ($row['listingid'] ?? ($row['aListingId'] ?? 0));
            $fid      = null;
            if ($srcFid > 0) {
                $planned = $plan?->forSource($srcFid);
                if ($planned === null || !$planned->hasTarget()) {
                    $unlinked++;
                    continue;
                }
                $fid = $planned->targetId;
            }
            $scopeStr = $fid !== null ? (string) $fid : 'null';

            // Skip affiliates whose source listing ID has no corresponding owned row.
            if ($fid !== null && !isset($validListingIds[$fid])) {
                $unlinked++;
                continue;
            }

            $conflictKey = $scopeStr . ':' . $url;

            if (isset($existingKeys[$conflictKey])) {
                if ($options->conflictStrategy === 'skip') {
                    // Re-run: if the existing record has image = NULL (first-run copy
                    // failed), retry the image migration now and update the column.
                    if ($migrator !== null && $imageFilename !== '' && $options->imageMode !== 'zip') {
                        $rSql = $fid === null
                            ? 'SELECT id, image FROM lstr_affiliates WHERE url = :url AND fanlisting_id IS NULL LIMIT 1'
                            : 'SELECT id, image FROM lstr_affiliates WHERE url = :url AND fanlisting_id = :fid LIMIT 1';
                        $rStmt = $target->prepare($rSql);
                        $rParams = ['url' => $url];
                        if ($fid !== null) { $rParams['fid'] = $fid; }
                        $rStmt->execute($rParams);
                        $rRec = $rStmt->fetch(\PDO::FETCH_ASSOC);
                        if ($rRec !== false && $rRec['image'] === null) {
                            $dummyMap = [];
                            $retried  = $this->migrateImage(
                                $migrator, $imageFilename, 'affiliates', 'af_',
                                $options, $imageSettings, $dummyMap, $imgCopied, $imgSkipped, $imgErrors
                            );
                            if ($retried !== null) {
                                $target->prepare('UPDATE lstr_affiliates SET image = :img WHERE id = :id')
                                       ->execute(['img' => $retried, 'id' => $rRec['id']]);
                            }
                        }
                    }
                    $skipped++;
                    if (count($skippedItems) < self::SKIP_CAP) {
                        $skippedItems[] = ['label' => $name . ' — ' . $url, 'reason' => 'Already exists (same URL)'];
                    }
                    continue;
                }
                // overwrite: update name/email only
                try {
                    $email = trim((string) ($row['email'] ?? ''));
                    if ($fid === null) {
                        $updateCollectiveStmt->execute(['name' => $name, 'email' => $email, 'url' => $url]);
                    } else {
                        $updateListingStmt->execute(['name' => $name, 'email' => $email, 'url' => $url, 'fanlisting_id' => $fid]);
                    }
                    $skipped++;
                } catch (\Throwable $e) {
                    $errors[] = "Affiliate '{$url}': " . ImportError::detail($e);
                }
                continue;
            }

            // Image migration for new records
            $newImage = null;
            if ($imageFilename !== '' && $migrator !== null) {
                $newImage = $this->migrateImage(
                    $migrator, $imageFilename, 'affiliates', 'af_', $options, $imageSettings,
                    $imageMap, $imgCopied, $imgSkipped, $imgErrors
                );
            }

            $sortOrders[$scopeStr] = ($sortOrders[$scopeStr] ?? 0) + 1;
            try {
                $insertStmt->execute([
                    'fanlisting_id' => $fid,
                    'name'          => $name,
                    'url'           => $url,
                    'email'         => trim((string) ($row['email'] ?? '')),
                    'image'         => $newImage,
                    'sort_order'    => $sortOrders[$scopeStr],
                ]);
                $existingKeys[$conflictKey] = true;
                $imported++;

                // Record in image map for ZIP mode
                if ($imageFilename !== '' && $newImage === null && $options->imageMode === 'zip') {
                    $imageMap[$imageFilename] = [
                        'type'      => 'affiliates',
                        'record_id' => (int) $target->lastInsertId(),
                        'prefix'    => 'af_',
                    ];
                }
            } catch (\Throwable $e) {
                $errors[] = "Affiliate '{$url}': " . ImportError::detail($e);
            }
        }

        $warnings = [];
        if ($unlinked > 0) {
            $warnings[] = "{$unlinked} affiliate(s) were not imported because their source listing ID had no "
                . 'corresponding entry in the target `owned` table. This happens when the source listing was '
                . 'excluded from the import scope, already existed under a different URL, or was skipped due '
                . 'to a conflict. Re-run with "Owned listings" enabled to import them.';
        }

        return [
            'row' => ['type' => 'Affiliates', 'imported' => $imported, 'skipped' => $skipped,
                      'warnings' => $warnings, 'errors' => $errors,
                      'image_copied' => $imgCopied, 'image_skipped' => $imgSkipped, 'image_errors' => $imgErrors,
                      'skipped_items' => $skippedItems],
            'imageMap' => $imageMap,
        ];
    }

    // -----------------------------------------------------------------------
    // Run helpers — Joined listings
    // -----------------------------------------------------------------------

    /**
     * @return array{row: array, imageMap: array}
     */
    private function runJoined(
        PDO $source, PDO $target, string $schema, ImportOptions $options,
        array $catNameToId, array $catNameToNetwork, ?ImageMigrator $migrator, array $imageSettings
    ): array {
        $tp           = $options->tablePrefix;
        $srcTable     = $tp . ($schema === 'enthusiast_enth' ? 'enth_joined' : 'joined');
        $srcCatTable  = $tp . ($schema === 'enthusiast_enth' ? 'enth_category' : 'category');
        $imported     = 0;
        $skipped      = 0;
        $errors       = [];
        $skippedItems = [];
        $imgCopied    = 0;
        $imgSkipped   = 0;
        $imgErrors    = [];
        $imageMap     = [];
        $warnings     = [];

        // Load source categories for name resolution.
        // Try the standard Enthusiast column names first; fall back to id/name for
        // forks that renamed the primary key (e.g. Erin's Fork).
        $srcCatMap = [];
        $catLoadError = null;
        foreach (['SELECT catid, catname FROM', 'SELECT id AS catid, name AS catname FROM'] as $catSql) {
            try {
                $catStmt = $source->query("{$catSql} `{$srcCatTable}`");
                foreach ($catStmt->fetchAll() as $cat) {
                    $srcCatMap[(int) $cat['catid']] = self::decodeEnth((string) $cat['catname']);
                }
                $catLoadError = null;
                break;
            } catch (\Throwable $e) {
                $catLoadError = ImportError::detail($e);
            }
        }
        if ($catLoadError !== null) {
            $warnings[] = "Could not read source categories from `{$srcCatTable}` — joined listing categories will be blank. ({$catLoadError})";
        } elseif (empty($srcCatMap)) {
            $warnings[] = "Source category table `{$srcCatTable}` is empty — joined listings will have no category assigned.";
        }

        // Load existing URLs for conflict detection
        $existStmt = $target->prepare('SELECT url FROM lstr_joined');
        $existStmt->execute();
        $existingUrls = array_flip($existStmt->fetchAll(PDO::FETCH_COLUMN));

        $insertStmt = $target->prepare(
            'INSERT INTO lstr_joined (name, url, image, category, categories_json, category_id, date_joined, active, status, description, comments, sort_order)
             VALUES (:name, :url, :image, :category, :categories_json, :category_id, :date_joined, :active, :status, :description, :comments, 0)'
        );

        // ORDER BY the PK — try joinedid first (standard Enthusiast), fall back to id.
        $pkCol = 'joinedid';
        try {
            $source->query("SELECT 1 FROM `{$srcTable}` ORDER BY joinedid LIMIT 1");
        } catch (\Throwable) {
            $pkCol = 'id';
        }

        try {
            $stmt    = $source->query("SELECT * FROM `{$srcTable}` ORDER BY `{$pkCol}` ASC");
            $srcRows = $stmt->fetchAll();
        } catch (\Throwable $e) {
            return [
                'row' => ['type' => 'Joined listings', 'imported' => 0, 'skipped' => 0,
                          'warnings' => [], 'errors' => ['Could not read source joined: ' . ImportError::detail($e)],
                          'image_copied' => 0, 'image_skipped' => 0, 'image_errors' => [],
                          'skipped_items' => []],
                'imageMap' => [],
            ];
        }

        foreach ($srcRows as $row) {
            $url  = trim((string) ($row['url'] ?? ''));
            $name = trim(self::decodeEnth((string) ($row['subject'] ?? '')));
            if ($url === '') {
                continue;
            }

            // Extract early so the retry branch can use it.
            $imageFilename = trim((string) ($row['imagefile'] ?? ''));

            if (isset($existingUrls[$url])) {
                if ($options->conflictStrategy === 'skip') {
                    // Re-run: backfill image/description/comments on the existing record
                    // where those columns are currently NULL. Never overwrites values an
                    // admin may have edited since the previous import.
                    $rStmt = $target->prepare(
                        'SELECT id, image, description, comments FROM lstr_joined WHERE url = :url LIMIT 1'
                    );
                    $rStmt->execute(['url' => $url]);
                    $rRec = $rStmt->fetch(\PDO::FETCH_ASSOC);
                    if ($rRec !== false) {
                        if ($migrator !== null && $imageFilename !== '' && $options->imageMode !== 'zip' && $rRec['image'] === null) {
                            $dummyMap = [];
                            $retried  = $this->migrateImage(
                                $migrator, $imageFilename, 'joined', 'jn_',
                                $options, $imageSettings, $dummyMap, $imgCopied, $imgSkipped, $imgErrors
                            );
                            if ($retried !== null) {
                                $target->prepare('UPDATE lstr_joined SET image = :img WHERE id = :id')
                                       ->execute(['img' => $retried, 'id' => $rRec['id']]);
                            }
                        }

                        $backfill = [];
                        if ($rRec['description'] === null) {
                            $srcDesc = self::decodeEnth((string) ($row['desc'] ?? '')) ?: null;
                            if ($srcDesc !== null) { $backfill['description'] = $srcDesc; }
                        }
                        if ($rRec['comments'] === null) {
                            $srcComments = self::decodeEnth((string) ($row['comments'] ?? '')) ?: null;
                            if ($srcComments !== null) { $backfill['comments'] = $srcComments; }
                        }
                        if (!empty($backfill)) {
                            $setSql = implode(', ', array_map(static fn(string $c): string => "{$c} = :{$c}", array_keys($backfill)));
                            $target->prepare("UPDATE lstr_joined SET {$setSql} WHERE id = :id")
                                   ->execute([...$backfill, 'id' => $rRec['id']]);
                        }
                    }
                    $skipped++;
                    if (count($skippedItems) < self::SKIP_CAP) {
                        $skippedItems[] = ['label' => $name . ' — ' . $url, 'reason' => 'Already exists (same URL)'];
                    }
                    continue;
                }
                try {
                    // Resolve all categories for overwrite path (handles pipe-delimited catid)
                    $ovParsedIds = self::parseLegacyCategoryIds(trim((string) ($row['catid'] ?? '')));
                    $ovCatNames  = [];
                    foreach ($ovParsedIds as $sid) {
                        $n = $srcCatMap[$sid] ?? '';
                        if ($n !== '') { $ovCatNames[] = $n; }
                    }
                    if (empty($ovCatNames)) {
                        $inline = trim(self::decodeEnth((string) ($row['catname'] ?? $row['category'] ?? '')));
                        if ($inline !== '') { $ovCatNames = [$inline]; }
                    }
                    $ovJsonEntries = [];
                    $ovCatName     = '';
                    $ovCatId       = null;
                    foreach ($ovCatNames as $rawOvCat) {
                        [$ovNormName, $ovCatSrc] = \Luster\Support\CategorySeedCatalog::normalizeImportName($rawOvCat);
                        if ($ovCatName === '') { $ovCatName = $ovNormName; }
                        $ovNetwork = match ($ovCatSrc) { 'tfl' => 'TFL', 'tafl' => 'TAFL', default => 'Custom' };
                        $ovJsonEntries[] = ['network' => $ovNetwork, 'name' => $ovNormName];
                        if ($ovCatId === null) {
                            $ovIdKey = $ovCatSrc !== 'custom' ? $ovCatSrc . ':' . strtolower($ovNormName) : strtolower($ovNormName);
                            $ovCatId = $catNameToId[$ovIdKey] ?? $catNameToId[$ovNormName] ?? null;
                        }
                    }
                    $ovCatJson = \Luster\Support\JoinedCategories::encode($ovJsonEntries);
                    $updStmt = $target->prepare(
                        'UPDATE lstr_joined SET name = :name, category = :category, categories_json = :categories_json, category_id = :category_id, description = :description, comments = :comments WHERE url = :url'
                    );
                    $updStmt->execute([
                        'name'            => $name,
                        'category'        => $ovCatName,
                        'categories_json' => $ovCatJson,
                        'category_id'     => $ovCatId,
                        'description'     => self::decodeEnth((string) ($row['desc'] ?? '')) ?: null,
                        'comments'        => self::decodeEnth((string) ($row['comments'] ?? '')) ?: null,
                        'url'             => $url,
                    ]);
                    $skipped++;
                } catch (\Throwable $e) {
                    $errors[] = "Joined '{$url}': " . ImportError::detail($e);
                }
                continue;
            }

            // Resolve all categories — standard Enthusiast stores a single integer catid;
            // some forks store pipe-delimited values (|4|18|). Handle both.
            $parsedCatIds = self::parseLegacyCategoryIds(trim((string) ($row['catid'] ?? '')));
            $catNames     = [];
            foreach ($parsedCatIds as $srcId) {
                $n = $srcCatMap[$srcId] ?? '';
                if ($n !== '') { $catNames[] = $n; }
            }
            if (empty($catNames)) {
                // Fallback: inline catname/category text (Erin's Fork and similar)
                $inline = trim(self::decodeEnth((string) ($row['catname'] ?? $row['category'] ?? '')));
                if ($inline !== '') { $catNames = [$inline]; }
            }
            $catJsonEntries = [];
            $catName        = '';
            $newCatId       = null;
            foreach ($catNames as $rawCat) {
                [$normalizedName, $catSource] = \Luster\Support\CategorySeedCatalog::normalizeImportName($rawCat);
                if ($catName === '') { $catName = $normalizedName; }
                $network = match ($catSource) { 'tfl' => 'TFL', 'tafl' => 'TAFL', default => 'Custom' };
                $catJsonEntries[] = ['network' => $network, 'name' => $normalizedName];
                if ($newCatId === null) {
                    $idKey    = $catSource !== 'custom' ? $catSource . ':' . strtolower($normalizedName) : strtolower($normalizedName);
                    $newCatId = $catNameToId[$idKey] ?? $catNameToId[$normalizedName] ?? null;
                }
            }
            $categoriesJson = \Luster\Support\JoinedCategories::encode($catJsonEntries);

            // Invert pending flag: Enthusiast pending=0 means approved → active=1
            $active = ((int) ($row['pending'] ?? 0)) === 0 ? 1 : 0;

            // Old servers stored 0000-00-00 for "no date", which a strict server refuses.
            $dateJoined = self::normalizeImportDate($row['added'] ?? null);

            // Image migration for new records
            $newImage = null;
            if ($imageFilename !== '' && $migrator !== null) {
                $newImage = $this->migrateImage(
                    $migrator, $imageFilename, 'joined', 'jn_', $options, $imageSettings,
                    $imageMap, $imgCopied, $imgSkipped, $imgErrors
                );
            }

            try {
                $insertStmt->execute([
                    'name'           => $name,
                    'url'            => $url,
                    'image'          => $newImage,
                    'category'       => $catName,
                    'categories_json' => $categoriesJson,
                    'category_id'    => $newCatId,
                    'date_joined'    => $dateJoined,
                    'active'         => $active,
                    'status'         => $active === 1 ? 'approved' : 'pending',
                    'description'    => self::decodeEnth((string) ($row['desc'] ?? '')) ?: null,
                    'comments'       => self::decodeEnth((string) ($row['comments'] ?? '')) ?: null,
                ]);
                $existingUrls[$url] = true;
                $imported++;

                if ($imageFilename !== '' && $newImage === null && $options->imageMode === 'zip') {
                    $imageMap[$imageFilename] = [
                        'type'      => 'joined',
                        'record_id' => (int) $target->lastInsertId(),
                        'prefix'    => 'jn_',
                    ];
                }
            } catch (\Throwable $e) {
                $errors[] = "Joined '{$url}': " . ImportError::detail($e);
            }
        }

        return [
            'row' => ['type' => 'Joined listings', 'imported' => $imported, 'skipped' => $skipped,
                      'warnings' => $warnings, 'errors' => $errors,
                      'image_copied' => $imgCopied, 'image_skipped' => $imgSkipped, 'image_errors' => $imgErrors,
                      'skipped_items' => $skippedItems],
            'imageMap' => $imageMap,
        ];
    }

    // -----------------------------------------------------------------------
    // Run helpers — Per-listing settings
    // -----------------------------------------------------------------------

    /**
     * Settings only go to the listing the plan names. A source listing with no destination
     * is skipped, and the report's first row says why.
     *
     * @return array{row: array, imageMap: array}
     */
    private function runSettings(
        PDO $source, PDO $target, string $schema, ImportOptions $options,
        ?ImageMigrator $migrator, array $imageSettings, ?EnthusiastListingPlan $plan
    ): array {
        $tp           = $options->tablePrefix;
        $srcTable     = $tp . ($schema === 'enthusiast_enth' ? 'enth_fanlistings' : 'owned');
        $imported     = 0;
        $skipped      = 0;
        $errors       = [];
        $skippedItems = [];
        $imgCopied    = 0;
        $imgSkipped   = 0;
        $imgErrors    = [];
        $imageMap     = [];

        // Columns available vary by schema variant
        $idCol = $schema === 'enthusiast_enth' ? 'id' : 'listingid';

        try {
            $stmt    = $source->query("SELECT * FROM `{$srcTable}` ORDER BY {$idCol} ASC");
            $srcRows = $stmt->fetchAll();
        } catch (\Throwable $e) {
            return [
                'row' => ['type' => 'Listing settings', 'imported' => 0, 'skipped' => 0,
                          'warnings' => [], 'errors' => ['Could not read source listings: ' . ImportError::detail($e)],
                          'image_copied' => 0, 'image_skipped' => 0, 'image_errors' => [],
                          'skipped_items' => []],
                'imageMap' => [],
            ];
        }

        $hasLastUpdated   = $this->tableHasColumn($target, 'lstr_fanlisting_settings', 'last_updated');
        $hasAffApply      = $this->tableHasColumn($target, 'lstr_fanlisting_settings', 'affiliate_apply_enabled');
        $hasCountryField  = $this->tableHasColumn($target, 'lstr_fanlisting_settings', 'country_field_enabled');
        $hasAffSectionTpl = $this->tableHasColumn($target, 'lstr_fanlisting_settings', 'affiliates_section_template');
        $checkSelect = $hasLastUpdated
            ? 'SELECT fanlisting_id, image, last_updated FROM lstr_fanlisting_settings WHERE fanlisting_id = :fid'
            : 'SELECT fanlisting_id, image FROM lstr_fanlisting_settings WHERE fanlisting_id = :fid';
        $checkStmt  = $target->prepare($checkSelect);
        $insertColumns = 'fanlisting_id, members_per_page, queue_updates, members_template, stats_template, image,'
            . ' listing_type, form_url_join, form_url_update, form_url_reset, description'
            . ($hasCountryField  ? ', country_field_enabled'       : '')
            . ($hasLastUpdated   ? ', last_updated'                : '')
            . ($hasAffApply      ? ', affiliate_apply_enabled'     : '')
            . ($hasAffSectionTpl ? ', affiliates_section_template' : '');
        $insertValues  = ':fanlisting_id, :members_per_page, :queue_updates, :members_template, :stats_template, :image,'
            . ' :listing_type, :form_url_join, :form_url_update, :form_url_reset, :description'
            . ($hasCountryField  ? ', :country_field_enabled'       : '')
            . ($hasLastUpdated   ? ', :last_updated'                : '')
            . ($hasAffApply      ? ', 1'                            : '')
            . ($hasAffSectionTpl ? ', :affiliates_section_template' : '');
        // COALESCE preserves existing last_updated when the source has no real date.
        $lastUpdatedAssignment   = $hasLastUpdated   ? ', last_updated = COALESCE(:last_updated, last_updated)'                                              : '';
        $countryFieldAssignment  = $hasCountryField  ? ', country_field_enabled = :country_field_enabled'                                                    : '';
        $affSectionTplAssignment = $hasAffSectionTpl ? ", affiliates_section_template = COALESCE(NULLIF(:affiliates_section_template, ''), affiliates_section_template)" : '';
        $insertStmt = $target->prepare(
            "INSERT INTO lstr_fanlisting_settings ({$insertColumns}) VALUES ({$insertValues})"
        );
        $updateStmt = $target->prepare(
            "UPDATE lstr_fanlisting_settings
             SET members_per_page = :members_per_page,
                 queue_updates = :queue_updates,
                 members_template = COALESCE(NULLIF(:members_template, ''), members_template),
                 stats_template = COALESCE(NULLIF(:stats_template, ''), stats_template),
                 image = COALESCE(:image, image),
                 listing_type = :listing_type,
                 form_url_join = :form_url_join,
                 form_url_update = :form_url_update,
                 form_url_reset = :form_url_reset,
                 description = COALESCE(NULLIF(:description, ''), description)
                 {$countryFieldAssignment}
                 {$lastUpdatedAssignment}
                 {$affSectionTplAssignment}
             WHERE fanlisting_id = :fanlisting_id"
        );

        foreach ($srcRows as $row) {
            $listingId = (int) ($row[$idCol] ?? 0);
            if ($listingId === 0) {
                continue;
            }
            $planned = $plan?->forSource($listingId);
            if ($planned === null || !$planned->hasTarget()) {
                continue;
            }
            $targetListingId = (int) $planned->targetId;

            $perPage      = max(1, min(200, (int) ($row['perpage'] ?? 25)));
            $holdUpdate   = (int) ($row['holdupdate'] ?? 0);
            // `country` column: 1 = show country field, 0 = hide. Present in unprefixed `owned`;
            // may be absent in enth_ schema — default to enabled (1) when missing.
            $countryEnabled = isset($row['country']) ? ((int) $row['country'] !== 0 ? 1 : 0) : 1;
            $listTemplate  = trim((string) ($row['listtemplate'] ?? ''));
            $membersTpl    = $listTemplate === ''
                ? ''
                : self::membersTemplateFor($listTemplate, $schema, $this->listingFieldNames($target, $planned));
            $affiliatesTpl = self::translateDisplayTokens(trim((string) ($row['affiliatestemplate'] ?? '')));
            $statsTpl      = self::translateDisplayTokens(trim((string) ($row['statstemplate'] ?? '')));

            // Wrap the Enthusiast per-row template in {each_affiliate}...{/each_affiliate} so it
            // becomes a section template — Luster no longer stores a separate row-only template.
            $sectionTpl = ($hasAffSectionTpl && $affiliatesTpl !== '')
                ? '{each_affiliate}' . $affiliatesTpl . '{/each_affiliate}'
                : '';

            // owned.listingtype -> lstr_fanlisting_settings.listing_type, normalized.
            $listingType = self::normalizeListingType((string) ($row['listingtype'] ?? ''));

            // owned.joinpage/updatepage/lostpasspage -> form_url_join/update/reset overrides;
            // only when non-empty and different from Enthusiast's own default filename.
            $formUrlJoin   = self::normalizeFormUrlOverride((string) ($row['joinpage']     ?? ''), 'join.php');
            $formUrlUpdate = self::normalizeFormUrlOverride((string) ($row['updatepage']   ?? ''), 'update.php');
            $formUrlReset  = self::normalizeFormUrlOverride((string) ($row['lostpasspage'] ?? ''), 'lostpass.php');

            // owned.desc -> lstr_fanlisting_settings.description
            $description = self::decodeEnth((string) ($row['desc'] ?? ''));

            // Derive last_updated: try explicit source columns first, fall back to MAX(member.added).
            // Never invent today's date when no real source date exists. A member table
            // that may not be this listing's isn't read for it.
            $lastUpdated = self::normalizeImportDate(
                $row['date_updated'] ?? ($row['last_updated'] ?? ($row['updated'] ?? null))
            );
            if ($lastUpdated === null && $hasLastUpdated && $planned->membersAreHere()) {
                $dbtable = $schema === 'enthusiast_enth'
                    ? $tp . trim((string) ($row['dbprefix'] ?? '')) . 'members'
                    : $tp . trim((string) ($row['dbtable'] ?? ''));
                if ($dbtable !== $tp && preg_match('/^[a-zA-Z0-9_]+$/', ltrim($dbtable, $tp))) {
                    try {
                        $luStmt = $source->prepare("SELECT MAX(added) FROM `{$dbtable}`");
                        $luStmt->execute();
                        $lastUpdated = self::normalizeImportDate($luStmt->fetchColumn() ?: null);
                    } catch (\Throwable) {}
                }
            }

            // Image migration for listing image
            $imageFilename = trim((string) ($row['imagefile'] ?? ''));
            $newImage = null;
            if ($imageFilename !== '' && $migrator !== null) {
                $newImage = $this->migrateImage(
                    $migrator, $imageFilename, 'listings', 'fl_', $options, $imageSettings,
                    $imageMap, $imgCopied, $imgSkipped, $imgErrors
                );
            }

            $checkStmt->execute(['fid' => $targetListingId]);
            $existsRec = $checkStmt->fetch(\PDO::FETCH_ASSOC);
            $exists    = $existsRec !== false;

            $listingLabel = trim(self::decodeEnth((string) ($row[$schema === 'enthusiast_enth' ? 'name' : 'title'] ?? '')));
            if ($listingLabel === '') {
                $listingLabel = (string) $listingId;
            }

            try {
                if ($exists) {
                    if ($options->conflictStrategy === 'skip') {
                        // Backfill image if this run migrated it but the stored row still has NULL.
                        if ($existsRec['image'] === null) {
                            $imageToStore = $newImage;
                            if ($imageToStore === null && $migrator !== null && $imageFilename !== ''
                                && $options->imageMode !== 'zip'
                            ) {
                                // Retry for cases where first attempt was deferred (legacy path).
                                $dummyMap    = [];
                                $imageToStore = $this->migrateImage(
                                    $migrator, $imageFilename, 'listings', 'fl_',
                                    $options, $imageSettings, $dummyMap, $imgCopied, $imgSkipped, $imgErrors
                                );
                            }
                            if ($imageToStore !== null) {
                                $target->prepare(
                                    'UPDATE lstr_fanlisting_settings SET image = :img WHERE fanlisting_id = :fid'
                                )->execute(['img' => $imageToStore, 'fid' => $targetListingId]);
                            }
                        }
                        // Backfill last_updated only when the target row has none yet.
                        // Use the source date when available; fall back to today so the
                        // dashboard's staleness queue is never confused by a NULL.
                        if ($hasLastUpdated
                            && ($existsRec['last_updated'] === null || $existsRec['last_updated'] === '')
                        ) {
                            $target->prepare(
                                'UPDATE lstr_fanlisting_settings SET last_updated = :lu WHERE fanlisting_id = :fid'
                            )->execute(['lu' => $lastUpdated ?? date('Y-m-d'), 'fid' => $targetListingId]);
                        }
                        $skipped++;
                        if (count($skippedItems) < self::SKIP_CAP) {
                            $skippedItems[] = ['label' => $listingLabel, 'reason' => 'Settings already exist for this listing'];
                        }
                        continue;
                    }
                    $updateParams = [
                        'fanlisting_id'       => $targetListingId,
                        'members_per_page'    => $perPage,
                        'queue_updates'       => $holdUpdate,
                        'members_template'    => $membersTpl,
                        'stats_template'      => $statsTpl,
                        'image'               => $newImage,
                        'listing_type'        => $listingType,
                        'form_url_join'       => $formUrlJoin,
                        'form_url_update'     => $formUrlUpdate,
                        'form_url_reset'      => $formUrlReset,
                        'description'         => $description,
                    ];
                    if ($hasCountryField)  { $updateParams['country_field_enabled']       = $countryEnabled; }
                    if ($hasLastUpdated)   { $updateParams['last_updated']                 = $lastUpdated ?? date('Y-m-d'); }
                    if ($hasAffSectionTpl) { $updateParams['affiliates_section_template']  = $sectionTpl; }
                    $updateStmt->execute($updateParams);
                    $skipped++;
                } else {
                    $insertParams = [
                        'fanlisting_id'       => $targetListingId,
                        'members_per_page'    => $perPage,
                        'queue_updates'       => $holdUpdate,
                        'members_template'    => $membersTpl ?: null,
                        'stats_template'      => $statsTpl ?: null,
                        'image'               => $newImage,
                        'listing_type'        => $listingType,
                        'form_url_join'       => $formUrlJoin,
                        'form_url_update'     => $formUrlUpdate,
                        'form_url_reset'      => $formUrlReset,
                        'description'         => $description ?: null,
                    ];
                    if ($hasCountryField)  { $insertParams['country_field_enabled']       = $countryEnabled; }
                    if ($hasLastUpdated)   { $insertParams['last_updated']                 = $lastUpdated ?? date('Y-m-d'); }
                    if ($hasAffSectionTpl) { $insertParams['affiliates_section_template']  = $sectionTpl ?: null; }
                    $insertStmt->execute($insertParams);
                    $imported++;
                }

                if ($imageFilename !== '' && $newImage === null && $options->imageMode === 'zip') {
                    $imageMap[$imageFilename] = [
                        'type'          => 'listings',
                        'fanlisting_id' => $targetListingId,
                        'prefix'        => 'fl_',
                        'column'        => 'image',
                        'table'         => 'lstr_fanlisting_settings',
                        'key'           => 'fanlisting_id',
                    ];
                }
            } catch (\Throwable $e) {
                $errors[] = "Listing #{$listingId} (target #{$targetListingId}): " . ImportError::detail($e);
            }
        }

        return [
            'row' => ['type' => 'Listing settings', 'imported' => $imported, 'skipped' => $skipped,
                      'warnings' => [], 'errors' => $errors,
                      'image_copied' => $imgCopied, 'image_skipped' => $imgSkipped, 'image_errors' => $imgErrors,
                      'skipped_items' => $skippedItems],
            'imageMap' => $imageMap,
        ];
    }

    // -----------------------------------------------------------------------
    // Run helpers — Email templates
    // -----------------------------------------------------------------------

    /**
     * Templates only go to the listing the plan names.
     *
     * @return array{type:string,imported:int,skipped:int,warnings:string[],errors:string[]}
     */
    private function runTemplates(
        PDO $source, PDO $target, string $schema, ImportOptions $options, ?EnthusiastListingPlan $plan
    ): array {
        $tp           = $options->tablePrefix;
        $srcTable     = $tp . ($schema === 'enthusiast_enth' ? 'enth_fanlistings' : 'owned');
        $idCol        = $schema === 'enthusiast_enth' ? 'id' : 'listingid';
        $imported     = 0;
        $skipped      = 0;
        $errors       = [];
        $skippedItems = [];

        // Column name map: source column → Luster type key
        $typeMap = [
            'emailsignup'   => 'join',
            'emailapproved' => 'approve',
            'emailupdate'   => 'update',
            'emaillostpass' => 'reset',
        ];

        try {
            $stmt = $source->query(
                "SELECT {$idCol}, emailsignup, emailapproved, emailupdate, emaillostpass
                 FROM `{$srcTable}`"
            );
            $srcRows = $stmt->fetchAll();
        } catch (\Throwable $e) {
            return ['type' => 'Email templates', 'imported' => 0, 'skipped' => 0,
                    'warnings' => [], 'errors' => ['Could not read source listings: ' . ImportError::detail($e)],
                    'skipped_items' => []];
        }

        $checkStmt  = $target->prepare(
            'SELECT id FROM lstr_email_templates WHERE fanlisting_id = :fid AND type = :type LIMIT 1'
        );
        $insertStmt = $target->prepare(
            'INSERT INTO lstr_email_templates (fanlisting_id, type, enabled, subject, body)
             VALUES (:fanlisting_id, :type, 1, :subject, :body)'
        );
        $updateStmt = $target->prepare(
            'UPDATE lstr_email_templates SET body = :body WHERE fanlisting_id = :fanlisting_id AND type = :type'
        );

        // Comprehensive Enthusiast → Luster token translation table.
        // Enthusiast uses $$double_dollar$$ delimiters; Luster uses {single_brace}.
        // The {password} single-brace form appears in some Erin's-fork template fields.
        // Variant/alias forms ($$site_owner$$, $$site_name$$, etc.) appear in some
        // customised Enthusiast installs and are normalised to their Luster equivalents.
        $tokenSearch  = [
            '$$fan_name$$',
            '$$fan_email$$',
            '$$fan_url$$',
            '$$fan_country$$',
            '$$fanlisting_title$$',
            '$$fanlisting_subject$$',
            '$$fanlisting_url$$',
            '$$owner_name$$',
            '$$owner_email$$',
            '$$site_owner$$',
            '$$site_email$$',
            '$$site_name$$',
            '$$site_title$$',
            '$$site_url$$',
            '$$site_aff_title$$',
            '$$site_aff_url$$',
            '$$fanlisting_owner$$',
            '$$fanlisting_email$$',
            '$$fanlisting_join$$',
            '$$fanlisting_update$$',
            '$$fanlisting_lostpass$$',
            '$$listing_type$$',
            '$$fan_password$$',
            '$$password$$',
            '$$lostpass_link$$',
            '{password}',
        ];
        $tokenReplace = [
            '{fan_name}',
            '{fan_email}',
            '{fan_url}',
            '{fan_country}',
            '{listing_title}',
            '{listing_subject}',
            '{listing_url}',
            '{owner_name}',
            '{owner_email}',
            '{owner_name}',
            '{owner_email}',
            '{site_name}',
            '{site_name}',
            '{listing_url}',
            '{aff_name}',
            '{aff_url}',
            '{owner_name}',
            '{listing_email}',
            '{join_url}',
            '{update_url}',
            '{form_url_reset}',
            'fanlisting',
            '{reset_url}',
            '{reset_url}',
            '{reset_url}',
            '{reset_url}',
        ];

        foreach ($srcRows as $row) {
            $listingId = (int) ($row[$idCol] ?? 0);
            if ($listingId === 0) {
                continue;
            }
            $planned = $plan?->forSource($listingId);
            if ($planned === null || !$planned->hasTarget()) {
                continue;
            }
            $targetListingId = (int) $planned->targetId;

            foreach ($typeMap as $srcCol => $lstrType) {
                $body = trim((string) ($row[$srcCol] ?? ''));
                if ($body === '') {
                    continue;
                }
                $body = str_replace($tokenSearch, $tokenReplace, $body);

                $checkStmt->execute(['fid' => $targetListingId, 'type' => $lstrType]);
                $exists = $checkStmt->fetchColumn() !== false;

                try {
                    if ($exists) {
                        if ($options->conflictStrategy === 'skip') {
                            $skipped++;
                            if (count($skippedItems) < self::SKIP_CAP) {
                                $skippedItems[] = ['label' => $listingId . ' / ' . $lstrType, 'reason' => 'Template already exists'];
                            }
                            continue;
                        }
                        $updateStmt->execute(['body' => $body, 'fanlisting_id' => $targetListingId, 'type' => $lstrType]);
                        $skipped++;
                    } else {
                        // With a subject, or Luster skips the row and sends its built-in email.
                        // An existing row's subject isn't touched, so an older import that's
                        // been going unused can't start sending without the owner choosing to.
                        $insertStmt->execute(['fanlisting_id' => $targetListingId, 'type' => $lstrType, 'subject' => EmailTemplateRepo::defaultSubject($lstrType), 'body' => $body]);
                        $imported++;
                    }
                } catch (\Throwable $e) {
                    $errors[] = "Template listing#{$listingId} (target#{$targetListingId})/{$lstrType}: " . ImportError::detail($e);
                }
            }
        }

        $warnings = $imported > 0 || $skipped > 0
            ? ['Enthusiast email tokens ($$fan_name$$, $$fanlisting_title$$, $$site_owner$$, $$site_name$$, etc.) have been translated to Luster\'s token format ({fan_name}, {listing_title}, {owner_name}, {site_name}, etc.).']
            : [];

        return ['type' => 'Email templates', 'imported' => $imported, 'skipped' => $skipped,
                'warnings' => $warnings, 'errors' => $errors, 'skipped_items' => $skippedItems];
    }

    // -----------------------------------------------------------------------
    // Run helpers — Saved/reusable email templates (Erin's fork: emailtemplate table)
    // -----------------------------------------------------------------------

    /** @return array{type:string,found:int,import:int,skip:int,warnings:string[]} */
    private function previewSavedTemplates(PDO $source, string $tp): array
    {
        try {
            $found = (int) $source->query("SELECT COUNT(*) FROM `{$tp}emailtemplate`")->fetchColumn();
        } catch (\Throwable) {
            return ['type' => 'Saved email templates', 'found' => 0, 'import' => 0, 'skip' => 0,
                    'warnings' => ['`emailtemplate` table not found — this table is only present in Erin\'s fork of Enthusiast.']];
        }
        return ['type' => 'Saved email templates', 'found' => $found, 'import' => $found, 'skip' => 0,
                'warnings' => ['Enthusiast tokens will be translated to Luster\'s token format.']];
    }

    /** @return array{type:string,imported:int,skipped:int,warnings:string[],errors:string[],skipped_items:array} */
    private function runSavedTemplates(PDO $source, PDO $target, string $tp, ImportOptions $options): array
    {
        $tp = $tp; // already resolved by caller

        try {
            $stmt    = $source->query("SELECT templateid, templatename, subject, content FROM `{$tp}emailtemplate` ORDER BY templateid ASC");
            $srcRows = $stmt->fetchAll();
        } catch (\Throwable $e) {
            return ['type' => 'Saved email templates', 'imported' => 0, 'skipped' => 0,
                    'warnings' => ['`emailtemplate` table not found — skipped. This table only exists in Erin\'s fork of Enthusiast.'],
                    'errors' => [], 'skipped_items' => []];
        }

        // Conflict detection: match by name
        $existingNames = [];
        try {
            $existStmt = $target->query('SELECT name FROM lstr_saved_emails');
            $existingNames = array_flip($existStmt->fetchAll(\PDO::FETCH_COLUMN));
        } catch (\Throwable) {}

        $insertStmt = $target->prepare(
            'INSERT INTO lstr_saved_emails (name, subject, body) VALUES (:name, :subject, :body)'
        );
        $updateStmt = $target->prepare(
            'UPDATE lstr_saved_emails SET subject = :subject, body = :body WHERE name = :name'
        );

        // Token translation for saved/reusable templates.
        // Includes the affiliate-specific tokens that appear in affiliation-notification emails.
        $tokenSearch  = [
            '$$fan_name$$', '$$fan_email$$', '$$fan_url$$', '$$fan_country$$',
            '$$fanlisting_title$$', '$$fanlisting_subject$$', '$$fanlisting_url$$',
            '$$owner_name$$', '$$owner_email$$',
            '$$site_owner$$', '$$site_email$$', '$$site_name$$', '$$site_title$$', '$$site_url$$',
            '$$site_aff_title$$', '$$site_aff_url$$',
            '$$fanlisting_owner$$',
            '$$fanlisting_email$$',
            '$$fanlisting_join$$', '$$fanlisting_update$$', '$$fanlisting_lostpass$$',
            '$$listing_type$$',
            '$$fan_password$$', '$$password$$', '$$lostpass_link$$', '{password}',
        ];
        $tokenReplace = [
            '{fan_name}', '{fan_email}', '{fan_url}', '{fan_country}',
            '{listing_title}', '{listing_subject}', '{listing_url}',
            '{owner_name}', '{owner_email}',
            '{owner_name}', '{owner_email}', '{site_name}', '{site_name}', '{listing_url}',
            '{aff_name}', '{aff_url}',
            '{owner_name}',
            '{listing_email}',
            '{join_url}', '{update_url}', '{form_url_reset}',
            'fanlisting',
            '{reset_url}', '{reset_url}', '{reset_url}', '{reset_url}',
        ];

        $imported     = 0;
        $skipped      = 0;
        $errors       = [];
        $skippedItems = [];

        foreach ($srcRows as $row) {
            $name    = trim((string) ($row['templatename'] ?? ''));
            $subject = str_replace($tokenSearch, $tokenReplace, trim((string) ($row['subject'] ?? '')));
            $body    = str_replace($tokenSearch, $tokenReplace, trim((string) ($row['content'] ?? '')));

            if ($name === '') {
                continue;
            }

            if (isset($existingNames[$name])) {
                if ($options->conflictStrategy === 'skip') {
                    $skipped++;
                    if (count($skippedItems) < self::SKIP_CAP) {
                        $skippedItems[] = ['label' => $name, 'reason' => 'Already exists'];
                    }
                    continue;
                }
                try {
                    $updateStmt->execute(['name' => $name, 'subject' => $subject, 'body' => $body]);
                    $skipped++;
                } catch (\Throwable $e) {
                    $errors[] = "Saved template '{$name}': " . ImportError::detail($e);
                }
                continue;
            }

            try {
                $insertStmt->execute(['name' => $name, 'subject' => $subject, 'body' => $body]);
                $existingNames[$name] = true;
                $imported++;
            } catch (\Throwable $e) {
                $errors[] = "Saved template '{$name}': " . ImportError::detail($e);
            }
        }

        $warnings = $imported > 0 || $skipped > 0
            ? ['Enthusiast email tokens ($$fan_name$$, $$site_owner$$, $$site_name$$, etc.) have been translated to Luster\'s token format ({fan_name}, {owner_name}, {site_name}, etc.).']
            : [];

        return ['type' => 'Saved email templates', 'imported' => $imported, 'skipped' => $skipped,
                'warnings' => $warnings, 'errors' => $errors, 'skipped_items' => $skippedItems];
    }

    // -----------------------------------------------------------------------
    // Run helpers — Owned listings
    // -----------------------------------------------------------------------

    /**
     * Copies owned listing rows from the source registry into the target `owned` (or `enth_fanlistings`) table.
     *
     * Preserves the source listingid when the target slot is free; auto-assigns a new ID on collision.
     * Resolves and writes multi-category assignments to lstr_listing_categories when the junction
     * table exists. Goes by the plan: a listing already here is updated by its id, never by its
     * address, and a new one's id goes back into the plan for the later phases.
     *
     * @param array<int,int> $catIdMap  Source catid → Luster lstr_categories.id from runCategories().
     *                                   Pass [] when categories were not imported in this run.
     * @return array{type:string,imported:int,skipped:int,warnings:string[],errors:string[],skipped_items:array<int,array{label:string,reason:string}>}
     */
    private function runOwnedListings(
        PDO $source, PDO $target, string $schema, ImportOptions $options, EnthusiastListingPlan $plan,
        array $catIdMap = []
    ): array {
        $tp           = $options->tablePrefix;
        $srcTable     = $tp . ($schema === 'enthusiast_enth' ? 'enth_fanlistings' : 'owned');
        $idCol        = $schema === 'enthusiast_enth' ? 'id' : 'listingid';
        $imported     = 0;
        $skipped      = 0;
        $errors       = [];
        $skippedItems = [];
        $warnings     = [];
        $touchedIds   = [];

        if ($plan->sameRegistry) {
            $warnings[] = 'Same database - owned listings already exist; checked existing rows for category/date backfills.';
        }

        try {
            $stmt    = $source->query("SELECT * FROM `{$srcTable}` ORDER BY `{$idCol}` ASC");
            $srcRows = $stmt->fetchAll();
        } catch (\Throwable $e) {
            return ['type' => 'Owned listings', 'imported' => 0, 'skipped' => 0,
                    'warnings' => [], 'errors' => ['Could not read source listings: ' . ImportError::detail($e)],
                    'skipped_items' => []];
        }

        // Migrations 8, 51, and 52 add category_id / opened to `owned` and create
        // lstr_listing_categories.  If migrations ran before the owned table existed
        // (e.g. on a fresh install where the dump is the first thing imported),
        // those steps were skipped but the migration numbers were still recorded.
        // Ensure the schema is complete now so the import can write to these columns.
        // Note: ADD COLUMN IF NOT EXISTS is MariaDB-only; use tableHasColumn first
        // so this works on both MySQL and MariaDB.
        // Errors are surfaced as warnings so the user can see exactly what failed.
        if ($target->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
            if (!$this->tableHasColumn($target, 'owned', 'category_id')) {
                try {
                    $target->exec("ALTER TABLE `owned` ADD COLUMN `category_id` INT UNSIGNED NULL");
                } catch (\Throwable $e) {
                    $warnings[] = 'Schema bootstrap (category_id): ' . ImportError::detail($e);
                }
            }
            if (!$this->tableHasColumn($target, 'owned', 'opened')) {
                try {
                    $target->exec("ALTER TABLE `owned` ADD COLUMN `opened` DATE NULL");
                } catch (\Throwable $e) {
                    $warnings[] = 'Schema bootstrap (opened): ' . ImportError::detail($e);
                }
            }
            try {
                $target->exec(
                    "CREATE TABLE IF NOT EXISTS `lstr_listing_categories` (
                        `fanlisting_id` INT UNSIGNED NOT NULL,
                        `category_id`   INT UNSIGNED NOT NULL,
                        PRIMARY KEY (`fanlisting_id`, `category_id`)
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
                );
            } catch (\Throwable $e) {
                $warnings[] = 'Schema bootstrap (lstr_listing_categories): ' . ImportError::detail($e);
            }
        }

        // Check whether the target owned table has an `opened` column (added by Luster migrations).
        // Older or minimal installs may not have it yet; we degrade gracefully.
        $hasOpened      = $this->tableHasColumn($target, 'owned', 'opened');
        // Migration 8 adds owned.category_id; Migration 51 creates lstr_listing_categories.
        $hasCategoryId  = $this->tableHasColumn($target, 'owned', 'category_id');
        $hasJunction    = $this->tableHasColumn($target, 'lstr_listing_categories', 'fanlisting_id');
        $openedFoundInSource  = 0; // rows where source had a real date
        $openedMissingInSource = 0; // rows where source had no date at all

        // Load existing listingids so we know whether to preserve the source ID.
        $existIdStmt = $target->prepare('SELECT listingid FROM owned');
        $existIdStmt->execute();
        $existingIds = array_flip($existIdStmt->fetchAll(PDO::FETCH_COLUMN));

        // Two INSERT variants: one preserving the source ID, one letting MySQL auto-assign.
        $openedCol    = $hasOpened     ? ', opened'        : '';
        $openedVal    = $hasOpened     ? ', :opened'       : '';
        $openedUpdate = $hasOpened     ? ', opened = COALESCE(:opened, opened)' : '';
        $catIdCol     = $hasCategoryId ? ', category_id'   : '';
        $catIdVal     = $hasCategoryId ? ', :category_id'  : '';
        $catIdUpdate  = $hasCategoryId ? ', category_id = :category_id' : '';
        // Required text columns an older `owned` has that this doesn't list. A failed read
        // stops the step: it's never taken to mean there are none.
        try {
            $fill = RequiredColumns::forInsert($target, 'owned', [
                'listingid', 'dbtable', 'title', 'subject', 'email', 'url', 'catid', 'additional', 'status', 'opened', 'category_id',
            ]);
        } catch (\RuntimeException $e) {
            return [
                'type' => 'Owned listings', 'imported' => 0, 'skipped' => 0,
                'warnings' => [], 'errors' => ["Could not read Luster's listing table: " . ImportError::detail($e)],
                'skipped_items' => [],
            ];
        }

        $insertWithIdStmt = $target->prepare(
            "INSERT INTO owned (listingid, dbtable, title, subject, email, url, catid, additional, status{$openedCol}{$catIdCol}{$fill['columns']})
             VALUES (:listingid, :dbtable, :title, :subject, :email, :url, :catid, :additional, :status{$openedVal}{$catIdVal}{$fill['values']})"
        );
        $insertAutoStmt = $target->prepare(
            "INSERT INTO owned (dbtable, title, subject, email, url, catid, additional, status{$openedCol}{$catIdCol}{$fill['columns']})
             VALUES (:dbtable, :title, :subject, :email, :url, :catid, :additional, :status{$openedVal}{$catIdVal}{$fill['values']})"
        );
        $updateStmt = $target->prepare(
            "UPDATE owned SET title = :title, subject = :subject, email = :email,
                              catid = :catid, additional = :additional, status = :status
                              {$openedUpdate}{$catIdUpdate}
             WHERE listingid = :listingid"
        );

        foreach ($srcRows as $row) {
            $srcId   = (int) ($row[$idCol] ?? 0);
            $planned = $plan->forSource($srcId);
            if ($planned === null || !$planned->isImported()) {
                // The report's first row says why.
                continue;
            }
            $url = $planned->url;

            if ($planned->note !== '') {
                $warnings[] = $planned->note;
            }
            array_push($warnings, ...$planned->fields->notes);

            // Map columns from whichever schema variant we're reading.
            if ($schema === 'enthusiast_enth') {
                $dbprefix   = trim((string) ($row['dbprefix'] ?? ''));
                $dbtable    = $dbprefix . 'members';
                $title      = trim(self::decodeEnth((string) ($row['name'] ?? '')));
                $subject    = trim(self::decodeEnth((string) ($row['subject'] ?? '')));
                $email      = trim((string) ($row['email'] ?? ''));
                $catid      = trim((string) ($row['catid'] ?? ''));
                $trouble    = (int) ($row['trouble']  ?? 0);
                $upcoming   = (int) ($row['upcoming'] ?? 0);
                $status     = $trouble ? 0 : ($upcoming ? 1 : 2);
            } else {
                $dbtable    = trim((string) ($row['dbtable'] ?? ''));
                $title      = trim(self::decodeEnth((string) ($row['title'] ?? '')));
                $subject    = trim(self::decodeEnth((string) ($row['subject'] ?? '')));
                $email      = trim((string) ($row['email'] ?? ''));
                $catid      = trim((string) ($row['catid'] ?? ''));
                $status     = (int) ($row['status'] ?? 2);
            }
            // Full definitions on the enth_ layout, so a dropdown stays a dropdown. A real
            // Enthusiast comma list goes in as it was.
            $additional = $planned->fields->forNewListing();

            // opened date — column name varies by Enthusiast fork.
            // Standard Erin's fork: 'opened'. Fanatically fork: 'opened_date'. Older: 'date'.
            $rawOpened = $row['opened'] ?? ($row['opened_date'] ?? ($row['date'] ?? null));
            $opened    = self::normalizeImportDate($rawOpened);
            if ($opened !== null) {
                $openedFoundInSource++;
            } elseif (array_key_exists('opened', $row) || array_key_exists('opened_date', $row) || array_key_exists('date', $row)) {
                $openedMissingInSource++; // column exists but value is blank/sentinel
            } else {
                $openedMissingInSource++; // column absent from source entirely
            }

            // Remap source category ID(s) to the Luster lstr_categories ID assigned
            // during this import run.  owned.catid may be a bare integer ("12"),
            // pipe-delimited ("|8|31|"), or bang-delimited ("!8!31!") depending on
            // the Enthusiast fork.  Use the first resolved ID as the primary category
            // (owned.catid is a single FK integer in Luster's schema).
            $resolvedCategoryIds = self::resolveImportedCategoryIds($catid, $catIdMap);
            $primaryCategoryId   = $resolvedCategoryIds[0] ?? null;
            if ($resolvedCategoryIds !== []) {
                $catid = self::formatLusterCatid($resolvedCategoryIds);
            }

            $params = [
                'dbtable'    => $dbtable,
                'title'      => $title,
                'subject'    => $subject,
                'email'      => $email,
                'url'        => $url,
                'catid'      => $catid,
                'additional' => $additional,
                'status'     => $status,
            ];
            if ($hasOpened) {
                $params['opened'] = $opened;
            }
            if ($hasCategoryId) {
                $params['category_id'] = $primaryCategoryId;
            }

            // The same row in a shared registry, or the one listing with this address.
            // Everything from here goes by that listing's id, never by address.
            if ($planned->result !== EnthusiastPlannedListing::NEW) {
                $targetId = (int) $planned->targetId;
                if ($options->conflictStrategy === 'skip') {
                    // Backfill opened date only when source has one and target is still blank.
                    // CAST(opened AS CHAR) avoids MySQL strict mode rejecting the '' /
                    // '0000-00-00' literals as invalid dates when comparing a DATE column.
                    if ($hasOpened && $opened !== null) {
                        $target->prepare(
                            "UPDATE owned SET opened = :opened WHERE listingid = :id AND (opened IS NULL OR CAST(opened AS CHAR) IN ('', '0000-00-00'))"
                        )->execute(['opened' => $opened, 'id' => $targetId]);
                    }
                    // Backfill catid / category_id / junction when the existing row has an
                    // unmapped or invalid value (pipe-/bang-delimited from a prior failed import).
                    if ($resolvedCategoryIds !== []) {
                        try {
                            $curCatStmt = $target->prepare(
                                'SELECT listingid, catid' . ($hasCategoryId ? ', category_id' : '') . ' FROM owned WHERE listingid = :id LIMIT 1'
                            );
                            $curCatStmt->execute(['id' => $targetId]);
                            $curRow = $curCatStmt->fetch(PDO::FETCH_ASSOC);
                            $currentPrimary = null;
                            if ($hasCategoryId && $curRow !== false && array_key_exists('category_id', $curRow) && $curRow['category_id'] !== null) {
                                $currentPrimary = (int) $curRow['category_id'];
                            }
                            if ($this->categoryBackfillNeeded(
                                $target,
                                $targetId,
                                $currentPrimary,
                                (string) ($curRow['catid'] ?? ''),
                                $resolvedCategoryIds,
                                $hasJunction
                            )) {
                                $updateSql = 'UPDATE owned SET catid = :catid' . ($hasCategoryId ? ', category_id = :category_id' : '') . ' WHERE listingid = :id';
                                $updateP   = ['catid' => self::formatLusterCatid($resolvedCategoryIds), 'id' => $targetId];
                                if ($hasCategoryId) {
                                    $updateP['category_id'] = $primaryCategoryId;
                                }
                                $target->prepare($updateSql)->execute($updateP);
                                $this->replaceListingCategories($target, $targetId, $resolvedCategoryIds, $hasJunction);
                            }
                        } catch (\Throwable) {}
                    }
                    $this->prepareMemberTable($target, $planned, [], $errors, $warnings);
                    $skipped++;
                    if (count($skippedItems) < self::SKIP_CAP) {
                        $skippedItems[] = ['label' => ($title !== '' ? $title : $url), 'reason' => 'Already exists (same URL)'];
                    }
                    continue;
                }
                try {
                    // dbtable is not updated (renaming member tables could break existing data).
                    $updateParams = $params;
                    unset($updateParams['dbtable'], $updateParams['url']);
                    $updateParams['listingid']  = $targetId;
                    $updateParams['additional'] = $this->definitionsAfterOverwrite($target, $planned, $errors, $warnings);
                    $updateStmt->execute($updateParams);
                    if ($targetId > 0 && !$options->importSettings) {
                        $touchedIds[] = $targetId;
                    }
                    // Overwrite: replace junction row for this listing.
                    if ($resolvedCategoryIds !== []) {
                        $this->replaceListingCategories($target, $targetId, $resolvedCategoryIds, $hasJunction);
                    }
                    $this->prepareMemberTable($target, $planned, [], $errors, $warnings);
                    $skipped++;
                } catch (\Throwable $e) {
                    $errors[] = "Listing '" . ($url !== '' ? $url : $planned->label()) . "': " . ImportError::detail($e);
                    $plan->markFailed($srcId, '"' . $planned->label() . '" wasn\'t imported: saving it failed, and the error is in the Owned listings row.');
                }
                continue;
            }

            // Try to preserve the source listingid so that linked settings/templates
            // rows keep their fanlisting_id references intact.  If the ID is already
            // taken in the target, fall back to auto-increment; the plan carries the
            // real id to the later phases.
            $idTaken = $srcId > 0 && isset($existingIds[$srcId]);
            if ($idTaken) {
                $warnings[] = "Listing #{$srcId} ({$url}): ID already in use in target — auto-assigned a new ID. "
                    . 'Luster saves its Enthusiast number with it, so its old pages still find it.';
            }

            try {
                if ($srcId > 0 && !$idTaken) {
                    $insertWithIdStmt->execute(array_merge(['listingid' => $srcId], $params));
                    $existingIds[$srcId] = true;
                    $newListingId = $srcId;
                } else {
                    $insertAutoStmt->execute($params);
                    $newListingId = (int) $target->lastInsertId();
                    $existingIds[$newListingId] = true;
                }
                $planned->targetId = $newListingId;
                // Write junction rows so the admin UI and public filters can see every category.
                if ($resolvedCategoryIds !== []) {
                    $this->replaceListingCategories($target, $newListingId, $resolvedCategoryIds, $hasJunction);
                }
                if (!$options->importSettings) {
                    $touchedIds[] = $newListingId;
                }
                $this->prepareMemberTable($target, $planned, $planned->fields->columns(), $errors, $warnings);
                $imported++;
            } catch (\Throwable $e) {
                $errors[] = "Listing '{$url}': " . ImportError::detail($e);
                $plan->markFailed($srcId, $this->failedSaveReason($target, $planned));
            }
        }

        if (!$options->importMembers && !$plan->sameRegistry) {
            $warnings[] = 'Members weren\'t ticked, so these listings came across without copying their members. Each has an empty member table for now, so its pages work. Tick Members and import again to bring them over. If you restore an export by hand instead, one without DROP TABLE IF EXISTS can collide with the empty table.';
        }

        // Diagnostic: tell the admin whether opened dates were found and stored.
        if (!$hasOpened) {
            $warnings[] = '"Opened On" date: the owned table does not have an opened column — run the Luster migration runner (public/migrate/) to add it, then re-run the import.';
        } elseif ($openedFoundInSource === 0 && $openedMissingInSource > 0) {
            $warnings[] = '"Opened On" date: your Enthusiast source has no opened, opened_date, or date column in the owned table — the date cannot be imported from this dump.';
        } elseif ($openedFoundInSource > 0) {
            $warnings[] = '"Opened On" date: imported dates for ' . $openedFoundInSource . ' of ' . ($openedFoundInSource + $openedMissingInSource) . ' listing(s).';
        }

        if ($touchedIds !== []) {
            $this->touchImportedListingSettings($target, $touchedIds);
        }

        // Reset the owned table AUTO_INCREMENT so future listing creation cannot collide
        // with IDs that were just explicitly inserted.  MySQL treats AUTO_INCREMENT=1 as
        // "use MAX(id)+1", so this is safe even when no explicit IDs were inserted.
        if ($imported > 0 && $target->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
            try {
                $target->exec('ALTER TABLE `owned` AUTO_INCREMENT = 1');
            } catch (\Throwable) {}
        }

        return ['type' => 'Owned listings', 'imported' => $imported, 'skipped' => $skipped,
                'warnings' => array_values(array_unique($warnings)), 'errors' => $errors, 'skipped_items' => $skippedItems];
    }

    /**
     * Saves each listing's Enthusiast number for the Enthusiast bridge
     * (lstr_listing_external_refs, source LINK_SOURCE, external_id = the Enthusiast
     * listing number), so an old page's $listing = <number> finds its listing even
     * when the import gave it a new ID, or matched it to a listing Luster already had,
     * and never shows the wrong one (CompatBridge::lookUpEnthusiast()). One row per
     * number, one of:
     *  - a link: listing_id = the Luster listing it went into. Every listing this run
     *    gave a row to: a new one, one matched by its address (Skip and Overwrite
     *    alike, so importing again adds the numbers an older import didn't save), and
     *    the same row in a shared registry;
     *  - LINK_NOT_IMPORTED (listing_id 0): a listing this run didn't import, or whose
     *    save failed, so a page naming it gets an error instead of whichever Luster
     *    listing has that ID. A number with a link already keeps it, and importing it
     *    later replaces the mark with its link;
     *  - LINK_TWO_LISTINGS (listing_id 0): the number already leads to another
     *    listing, from an earlier import (another Enthusiast install numbers from 1
     *    too), so it's no longer either one's: pages naming it get an error and need
     *    $luster_listing_id. It stays that way.
     * Numbers this run doesn't have are left alone. All in one transaction, so a
     * failure changes none of them.
     *
     * Known limit, left as it is on purpose (Star, Nov 26): the rows don't say which
     * Enthusiast install a number came from. With two installs imported, where both
     * have a listing with the same number and one of the two was refused, a link one
     * install saved can still answer the other install's page (a refused number keeps
     * an existing link, and a later import replaces a not-imported mark). The bridge
     * guide says to set $luster_listing_id on those pages.
     *
     * @return array{0: list<string>, 1: list<string>} [notes, errors]
     */
    private function saveListingLinks(PDO $target, EnthusiastListingPlan $plan): array
    {
        $want    = []; // Enthusiast number => [Luster listing id, label]
        $refused = []; // Enthusiast numbers this run didn't import
        foreach ($plan->listings() as $entry) {
            if ($entry->sourceId <= 0) {
                continue;
            }
            if ($entry->hasTarget()) {
                $want[(string) $entry->sourceId] = [(int) $entry->targetId, $entry->label()];
            } elseif (!$entry->isImported()) {
                $refused[] = (string) $entry->sourceId;
            }
        }
        if ($want === [] && $refused === []) {
            return [[], []];
        }

        $notes = [];
        $saved = 0;
        $two   = [];
        try {
            $target->beginTransaction();
            $read = $target->prepare('SELECT external_id, listing_id, external_slug_or_url FROM lstr_listing_external_refs WHERE source = :src');
            $read->execute(['src' => self::LINK_SOURCE]);
            $have = [];
            foreach ($read->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $have[(string) $row['external_id']] = [(int) $row['listing_id'], (string) $row['external_slug_or_url']];
            }

            $insert = null;
            $update = null;
            $write  = static function (string $number, int $listingId, string $mark, bool $new) use ($target, &$insert, &$update): void {
                if ($new) {
                    $insert ??= $target->prepare(
                        'INSERT INTO lstr_listing_external_refs (listing_id, source, external_id, external_slug_or_url) VALUES (:lid, :src, :eid, :mark)'
                    );
                    $insert->execute(['lid' => $listingId, 'src' => self::LINK_SOURCE, 'eid' => $number, 'mark' => $mark]);
                    return;
                }
                $update ??= $target->prepare(
                    'UPDATE lstr_listing_external_refs SET listing_id = :lid, external_slug_or_url = :mark WHERE source = :src AND external_id = :eid'
                );
                $update->execute(['lid' => $listingId, 'mark' => $mark, 'src' => self::LINK_SOURCE, 'eid' => $number]);
            };

            foreach ($want as $number => [$listingId, $label]) {
                $number = (string) $number;
                [$haveId, $haveMark] = $have[$number] ?? [null, ''];
                if ($haveId === null) {
                    $write($number, $listingId, '', true);
                    $saved++;
                } elseif ($haveId === 0 && $haveMark === self::LINK_NOT_IMPORTED) {
                    $write($number, $listingId, '', false);
                    $saved++;
                } elseif ($haveId !== $listingId && $haveId > 0) {
                    $write($number, 0, self::LINK_TWO_LISTINGS, false);
                    $two[] = "Enthusiast listing #{$number} is \"{$label}\" (#{$listingId}) here, and an earlier import saved it for listing #{$haveId}. "
                        . "Another Enthusiast install numbers its listings from 1 too, so Luster can't tell which one an old page with \$listing = {$number} means: "
                        . "those pages show an error until you set \$luster_listing_id on them.";
                }
                // The same link, or a number already two listings: nothing to change.
            }
            foreach ($refused as $number) {
                if (!isset($have[$number])) {
                    $write($number, 0, self::LINK_NOT_IMPORTED, true);
                }
            }
            $target->commit();
        } catch (\Throwable $e) {
            $undone = true;
            try {
                if ($target->inTransaction()) {
                    $target->rollBack();
                }
            } catch (\Throwable) {
                $undone = false;
            }
            return [[], ["Luster couldn't save the listings' Enthusiast numbers: " . ImportError::detail($e) . '.'
                . ($undone ? ' Nothing changed: numbers an earlier import saved still work, and the others go by the listing\'s ID until you import again.'
                           : " Luster couldn't finish undoing it either.")]];
        }

        if ($saved > 0) {
            array_unshift($notes, "Luster saved the Enthusiast numbers of {$saved} listing(s), so old pages with \$listing = <number> find them, "
                . 'even one that got a new ID here.');
        }
        return [array_merge($notes, $two), []];
    }

    /**
     * What to say about a new listing whose save failed. An error doesn't prove nothing was
     * written, since MyISAM keeps a row through a failed statement, so it looks.
     */
    private function failedSaveReason(PDO $target, EnthusiastPlannedListing $planned): string
    {
        $reason = '"' . $planned->label() . '" wasn\'t imported: saving it failed, and the error is in the Owned listings row.';
        try {
            $stmt = $target->prepare('SELECT COUNT(*) FROM owned WHERE url = :url');
            $stmt->execute(['url' => $planned->url]);
            if ((int) $stmt->fetchColumn() > 0) {
                $reason .= ' Its row was saved anyway, so importing again will pick it up.';
            }
        } catch (\Throwable) {
        }
        return $reason;
    }

    /** owned.additional as it's stored now. @throws RuntimeException */
    private function storedDefinitions(PDO $target, int $listingId): string
    {
        $stmt = $target->prepare('SELECT additional FROM owned WHERE listingid = :id');
        $stmt->execute(['id' => $listingId]);
        $value = $stmt->fetchColumn();
        if ($value === false) {
            throw new ImportFailure("Listing #{$listingId} couldn't be read.");
        }
        return (string) $value;
    }

    /**
     * What owned.additional should hold after an Overwrite (see EnthusiastFieldMerge). A new
     * field's column goes in first, and a field whose column can't be added isn't added, so
     * definitions can't end up ahead of the table. A shared registry's row is its own
     * source, so it's left as it is.
     *
     * @param string[] $errors
     * @param string[] $warnings
     * @throws \Throwable If the listing or its table can't be read.
     */
    private function definitionsAfterOverwrite(PDO $target, EnthusiastPlannedListing $planned, array &$errors, array &$warnings): string
    {
        $stored = $this->storedDefinitions($target, (int) $planned->targetId);

        if ($planned->sameTable || $planned->targetTable === null) {
            return $stored;
        }
        if (!$this->ensureMemberTable($target, $planned, [], $errors)) {
            return $stored;
        }

        $columns = EnthusiastListingPlan::columnsOf($target, $planned->targetTable);
        $merged  = EnthusiastFieldMerge::merge($stored, $planned->fields, $columns);
        array_push($warnings, ...$merged['notes']);

        $failed = [];
        foreach ($merged['added'] as $new) {
            if (self::hasColumn($columns, $new['column'])) {
                continue;
            }
            try {
                $this->addMemberColumn($target, $planned->targetTable, $new['column']);
                $columns[] = $new['column'];
            } catch (\Throwable $e) {
                $errors[]         = "Field \"{$new['name']}\" wasn't added to \"{$planned->label()}\": its column couldn't be created. " . ImportError::detail($e);
                $failed[$new['name']] = true;
            }
        }

        $definitions = array_values(array_filter(
            $merged['definitions'],
            static fn(array $definition): bool => !isset($failed[(string) $definition['name']]),
        ));

        // If nothing really changed, what's stored stays exactly as it was.
        return $definitions == EnthusiastFieldMerge::parseStored($stored) ? $stored : serialize($definitions);
    }

    /**
     * Makes sure a listing has its table and its fields have their columns. A shared
     * registry's table is the owner's real Enthusiast table and is never touched.
     *
     * @param list<string> $newTableColumns Extra columns for a table made now.
     * @param string[] $errors
     * @param string[] $warnings
     */
    private function prepareMemberTable(PDO $target, EnthusiastPlannedListing $planned, array $newTableColumns, array &$errors, array &$warnings): void
    {
        if ($planned->result === EnthusiastPlannedListing::SAME_ROW || $planned->sameTable || $planned->targetTable === null) {
            return;
        }
        if ($this->ensureMemberTable($target, $planned, $newTableColumns, $errors)) {
            $this->fillMissingColumns($target, $planned, $errors, $warnings);
        }
    }

    /**
     * Every listing the import keeps ends up with a member table, because a listing without
     * one throws on every public member list. This only fills a gap: IF NOT EXISTS never
     * replaces or empties a table that's there.
     *
     * @param list<string> $columns
     * @param string[] $errors
     */
    private function ensureMemberTable(PDO $target, EnthusiastPlannedListing $planned, array $columns, array &$errors): bool
    {
        try {
            $this->createMemberTable($target, (string) $planned->targetTable, $columns);
            return true;
        } catch (\Throwable $e) {
            $errors[] = "\"{$planned->label()}\": its member table `{$planned->targetTable}` couldn't be created, so its public page won't work until that table exists. " . ImportError::detail($e);
            return false;
        }
    }

    /**
     * Adds a column for any definition that has none, as long as that doesn't change what
     * another field reads.
     *
     * @param string[] $errors
     * @param string[] $warnings
     */
    private function fillMissingColumns(PDO $target, EnthusiastPlannedListing $planned, array &$errors, array &$warnings): void
    {
        try {
            $definitions = EnthusiastFieldMerge::parseStored($this->storedDefinitions($target, (int) $planned->targetId));
            if ($definitions === []) {
                return;
            }
            $columns = EnthusiastListingPlan::columnsOf($target, (string) $planned->targetTable);
        } catch (\Throwable $e) {
            $errors[] = "\"{$planned->label()}\": its fields couldn't be checked. " . ImportError::detail($e);
            return;
        }

        foreach (EnthusiastFieldMerge::map($definitions, $columns) as $name => $column) {
            if ($column !== null) {
                continue;
            }
            $name      = (string) $name;
            $newColumn = self::plannedColumn($planned, $name);
            if (!EnthusiastFieldMerge::bindsCleanly($definitions, $columns, $name, $newColumn)) {
                $warnings[] = "Field \"{$name}\" on \"{$planned->label()}\" has nowhere to save answers, and giving it a column would change what another field shows. It's labelled on the Fields page.";
                continue;
            }
            if (self::hasColumn($columns, $newColumn)) {
                continue;
            }
            try {
                $this->addMemberColumn($target, (string) $planned->targetTable, $newColumn);
                $columns[] = $newColumn;
            } catch (\Throwable $e) {
                $errors[] = "Field \"{$name}\" on \"{$planned->label()}\" has no column, and one couldn't be added. " . ImportError::detail($e);
            }
        }
    }

    /** The column a definition with none should get: the source's if it has one, else its own name unless that's a built-in. */
    private static function plannedColumn(EnthusiastPlannedListing $planned, string $name): string
    {
        foreach ($planned->fields->fields as $field) {
            if (strcasecmp($field['name'], $name) === 0) {
                return $field['column'];
            }
        }
        return in_array(strtolower($name), FieldColumnMap::CORE_COLUMNS, true) ? 'additional_' . $name : $name;
    }

    /** @param list<string> $columns */
    private static function hasColumn(array $columns, string $column): bool
    {
        foreach ($columns as $existing) {
            if (strcasecmp($existing, $column) === 0) {
                return true;
            }
        }
        return false;
    }

    /** The same column FieldRepo::addColumn() makes. Both names have been validated. */
    private function addMemberColumn(PDO $target, string $table, string $column): void
    {
        if (preg_match('/^[a-zA-Z0-9_]+$/', $table) !== 1 || preg_match('/^[a-zA-Z0-9_]+$/', $column) !== 1) {
            throw new ImportFailure("`{$table}`.`{$column}` isn't a valid column name.");
        }
        $target->exec("ALTER TABLE `{$table}` ADD COLUMN `{$column}` TEXT NULL");
    }

    /**
     * Seeds the admin-controlled Last Updated date for freshly imported listings.
     * This keeps a new Enthusiast import from immediately appearing in the
     * dashboard's neglected-listing maintenance queue.
     *
     * @param int[] $listingIds
     */
    private function touchImportedListingSettings(PDO $target, array $listingIds): void
    {
        $listingIds = array_values(array_unique(array_filter(array_map('intval', $listingIds))));
        if ($listingIds === []) {
            return;
        }

        try {
            // INSERT IGNORE / OR IGNORE: only create the row when it doesn't already exist.
            // Never overwrite an existing last_updated with today's date — real source dates
            // are written by runSettings(); this function only seeds brand-new rows.
            $hasAffApply = $this->tableHasColumn($target, 'lstr_fanlisting_settings', 'affiliate_apply_enabled');
            $affCol = $hasAffApply ? ', affiliate_apply_enabled' : '';
            $affVal = $hasAffApply ? ', 1'                       : '';
            if ($target->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
                $stmt = $target->prepare(
                    "INSERT IGNORE INTO lstr_fanlisting_settings (fanlisting_id, last_updated{$affCol})
                     VALUES (:id, CURRENT_DATE{$affVal})"
                );
            } else {
                $stmt = $target->prepare(
                    "INSERT OR IGNORE INTO lstr_fanlisting_settings (fanlisting_id, last_updated{$affCol})
                     VALUES (:id, CURRENT_DATE{$affVal})"
                );
            }

            foreach ($listingIds as $listingId) {
                $stmt->execute(['id' => $listingId]);
            }
        } catch (\Throwable) {
            // Older installs/tests may not have lstr_fanlisting_settings.last_updated yet.
        }
    }

    /**
     * Returns a YYYY-MM-DD string from $raw, or null for empty/sentinel/invalid values.
     * Rejects '', '0000-00-00', '1970-01-01', anything not starting with YYYY-MM-DD,
     * and dates that don't exist (2009-05-00, 2024-02-30). Old servers stored those,
     * and a strict server refuses them.
     */
    private static function normalizeImportDate(mixed $raw): ?string
    {
        if ($raw === null) {
            return null;
        }
        $s = trim((string) $raw);
        if ($s === '' || $s === '0000-00-00' || $s === '1970-01-01') {
            return null;
        }
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $s, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return substr($s, 0, 10);
        }
        return null;
    }

    /**
     * @param array<int,int> $catIdMap Source Enthusiast catid => Luster category id.
     * @return int[]
     */
    private static function resolveImportedCategoryIds(string $raw, array $catIdMap): array
    {
        if ($catIdMap === []) {
            return [];
        }

        $resolved = [];
        foreach (self::parseLegacyCategoryIds($raw) as $srcCatId) {
            $targetId = (int) ($catIdMap[$srcCatId] ?? 0);
            if ($targetId > 0) {
                $resolved[] = $targetId;
            }
        }

        return array_values(array_unique($resolved));
    }

    /**
     * @param int[] $categoryIds Luster category ids.
     */
    private static function formatLusterCatid(array $categoryIds): string
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $categoryIds), static fn(int $id): bool => $id > 0)));
        return $ids === [] ? '' : '|' . implode('|', $ids) . '|';
    }

    /**
     * @param int[] $categoryIds Luster category ids.
     */
    private function replaceListingCategories(PDO $target, int $listingId, array $categoryIds, bool $hasJunction): void
    {
        if (!$hasJunction || $listingId <= 0) {
            return;
        }

        $ids = array_values(array_unique(array_filter(array_map('intval', $categoryIds), static fn(int $id): bool => $id > 0)));

        try {
            $target->prepare('DELETE FROM lstr_listing_categories WHERE fanlisting_id = :fid')
                   ->execute(['fid' => $listingId]);

            if ($ids === []) {
                return;
            }

            $stmt = $target->prepare(
                'INSERT INTO lstr_listing_categories (fanlisting_id, category_id) VALUES (:fid, :cid)'
            );
            foreach ($ids as $categoryId) {
                $stmt->execute(['fid' => $listingId, 'cid' => $categoryId]);
            }
        } catch (\Throwable) {
            // Category assignment backfill should never abort the rest of the import.
        }
    }

    /**
     * @param int[] $expectedIds Luster category ids.
     */
    private function categoryBackfillNeeded(
        PDO $target,
        int $listingId,
        ?int $currentPrimary,
        string $currentCatid,
        array $expectedIds,
        bool $hasJunction
    ): bool {
        $expectedIds = array_values(array_unique(array_filter(array_map('intval', $expectedIds), static fn(int $id): bool => $id > 0)));
        if ($expectedIds === []) {
            return false;
        }

        $expectedCatid = self::formatLusterCatid($expectedIds);
        $currentCatid  = trim($currentCatid);

        if ($currentPrimary === null || $currentPrimary <= 0 || $currentPrimary !== $expectedIds[0]) {
            return true;
        }

        if ($currentCatid === '' || $currentCatid === '0' || $currentCatid !== $expectedCatid) {
            return true;
        }

        if (!$hasJunction || $listingId <= 0) {
            return false;
        }

        try {
            $stmt = $target->prepare(
                'SELECT category_id FROM lstr_listing_categories WHERE fanlisting_id = :fid ORDER BY category_id ASC'
            );
            $stmt->execute(['fid' => $listingId]);
            $currentIds = array_values(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
            sort($currentIds);
            $sortedExpected = $expectedIds;
            sort($sortedExpected);
            return $currentIds !== $sortedExpected;
        } catch (\Throwable) {
            return true;
        }
    }

    /**
     * Translates Enthusiast $$token$$ placeholders in the stats and affiliates templates
     * to Luster's {token} format. The members template goes through
     * membersTemplateFor() instead, because its field tokens depend on the listing.
     */
    private static function translateDisplayTokens(string $tpl): string
    {
        $tpl = self::translateBuiltInTokens($tpl);

        // Additional field tokens not covered by the table above.
        // enth_ schema uses $$fan_additional_FIELDNAME$$ (strip the prefix).
        // Unprefixed schema uses $$fan_FIELDNAME$$ (keep as-is).
        $tpl = (string) preg_replace('/\$\$fan_additional_([a-zA-Z0-9_]+)\$\$/', '{fan_$1}', $tpl);
        $tpl = (string) preg_replace('/\$\$fan_([a-zA-Z0-9_]+)\$\$/', '{fan_$1}', $tpl);
        return $tpl;
    }

    /**
     * A listing's members template in Luster's tokens, or '' when Luster's own member
     * list should be used instead.
     *
     * Field tokens are worked out from the fields the listing really has, spelled the
     * way Luster kept them (EnthusiastMembersTemplate). The template is only kept when
     * at least one token is one of those fields: Enthusiast's standard template only
     * shows a name, an email and a website, and Luster's own list does that better. So
     * $$fan_name$$ alone doesn't count, even on a listing with a field called "name".
     *
     * @param list<string> $fieldNames
     */
    private static function membersTemplateFor(string $tpl, string $schema, array $fieldNames): string
    {
        if ($tpl === '' || $fieldNames === []) {
            return '';
        }

        $translated = EnthusiastMembersTemplate::translateFieldTokens(self::translateBuiltInTokens($tpl), $schema, $fieldNames);

        return $translated['usesFields'] ? $translated['template'] : '';
    }

    /**
     * The field names a listing has right now, as Luster spells them. A listing's
     * fields are settled before its settings are imported, so these are what its
     * members template will be shown with. If they can't be read, the source's own
     * fields stand in, which is what this used before.
     *
     * @return list<string>
     */
    private function listingFieldNames(PDO $target, EnthusiastPlannedListing $planned): array
    {
        try {
            $definitions = EnthusiastFieldMerge::parseStored($this->storedDefinitions($target, (int) $planned->targetId));
        } catch (\Throwable) {
            return $planned->fields->names();
        }

        return array_values(array_filter(
            array_map(static fn(array $definition): string => trim((string) ($definition['name'] ?? '')), $definitions),
            static fn(string $name): bool => $name !== '',
        ));
    }

    /**
     * Translates every Enthusiast token that isn't a field: stats, the member's own
     * details, affiliates and the listing.
     */
    private static function translateBuiltInTokens(string $tpl): string
    {
        if ($tpl === '') {
            return $tpl;
        }

        // Enthusiast's default affiliate template embeds $$aff_image$$ inside an <img> src=""
        // attribute. Translate the entire <img> element to use {aff_image_url} with an
        // {if_aff_image} guard so affiliates without images get a text fallback.
        $tpl = (string) preg_replace(
            '/<img\b[^>]*?src=["\'][^"\']*\$\$aff_image\$\$[^"\']*["\'][^>]*?\/?>/is',
            '{if_aff_image}<img src="{aff_image_url}" alt="{aff_name}">{/if_aff_image}{if_no_aff_image}{aff_name}{/if_no_aff_image}',
            $tpl,
        );

        return str_replace(
            [
                // Stats tokens
                '$$stat_opened$$',
                '$$stat_updated$$',
                '$$stat_lastupdated$$',
                '$$stat_approved$$',
                '$$stat_pending$$',
                '$$stat_newmembers$$',
                '$$stat_growth$$',
                // Member row tokens (generic and plain variants first — longest match wins)
                '$$fan_email_generic$$',
                '$$fan_url_generic$$',
                '$$fan_email_plain$$',
                '$$fan_url_plain$$',
                '$$fan_name$$',
                '$$fan_email$$',
                '$$fan_url$$',
                '$$fan_country$$',
                // Affiliate row tokens ($$aff_title$$ is the name token in Enthusiast's default template)
                '$$aff_title$$',
                '$$aff_name$$',
                '$$aff_url$$',
                '$$aff_image$$',
                // $$aff_width$$ and $$aff_height$$ have no Luster equivalent; remove them.
                '$$aff_width$$',
                '$$aff_height$$',
                // Listing info (may appear in any template)
                '$$fanlisting_title$$',
                '$$fanlisting_url$$',
            ],
            [
                '{stat_opened}',
                '{stat_updated}',
                '{stat_updated}',
                '{stat_approved}',
                '{stat_pending}',
                '{stat_newmembers}',
                '{stat_growth}',
                '{fan_email}',
                '{fan_url}',
                '{fan_email}',
                '{fan_url}',
                '{fan_name}',
                '{fan_email}',
                '{fan_url}',
                '{fan_country}',
                '{aff_name}',
                '{aff_name}',
                '{aff_url}',
                '{if_aff_image}<img src="{aff_image_url}" alt="{aff_name}">{/if_aff_image}{if_no_aff_image}{aff_name}{/if_no_aff_image}',
                '',
                '',
                '{listing_title}',
                '{listing_url}',
            ],
            $tpl,
        );
    }

    private function tableHasColumn(PDO $pdo, string $table, string $column): bool
    {
        try {
            if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
                $stmt = $pdo->query("PRAGMA table_info(`{$table}`)");
                foreach ($stmt ? $stmt->fetchAll() : [] as $row) {
                    if (($row['name'] ?? '') === $column) {
                        return true;
                    }
                }
                return false;
            }

            if (!preg_match('/^[A-Za-z0-9_]+$/', $table) || !preg_match('/^[A-Za-z0-9_]+$/', $column)) {
                return false;
            }
            $stmt = $pdo->prepare(
                'SELECT 1
                 FROM INFORMATION_SCHEMA.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE()
                   AND TABLE_NAME = :table
                   AND COLUMN_NAME = :column
                 LIMIT 1'
            );
            $stmt->execute(['table' => $table, 'column' => $column]);
            return $stmt->fetchColumn() !== false;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * A source's field definitions in stored form, through the one reader. Kept for what
     * reads a definition list directly.
     *
     * @return list<array<string, mixed>>
     */
    private function parseAdditionalFieldDefinitions(string $raw): array
    {
        return EnthusiastSourceFields::read($raw, 'enthusiast_enth')->definitions();
    }

    // -----------------------------------------------------------------------
    // Preview + Run helpers — Members
    // -----------------------------------------------------------------------

    /** @return array{type:string,found:int,import:int,skip:int,warnings:string[]} */
    private function previewMembers(PDO $source, ImportOptions $options, ?EnthusiastListingPlan $plan): array
    {
        $tp       = $options->tablePrefix;
        $warnings = [];
        $found    = 0;
        $import   = 0;
        $skip     = 0;
        $missing  = 0;
        $inPlace  = false;

        if ($plan !== null && $plan->sourceError !== '') {
            $warnings[] = 'Could not read listing registry: ' . $plan->sourceError;
        }

        foreach ($plan?->listings() ?? [] as $entry) {
            if (!$entry->isImported()) {
                continue;
            }
            if (!$options->importOwnedListings) {
                array_push($warnings, ...$entry->fields->notes);
            }
            if (!$entry->membersAreHere()) {
                $warnings[] = self::locationNote($entry, true);
                continue;
            }
            if ($entry->sameTable) {
                $inPlace = true;
            } elseif ($entry->targetTable === null) {
                $warnings[] = "\"{$entry->label()}\": the listing here has no member table name, so its members can't be copied.";
                continue;
            }
            // Only true for a valid name, so this is what lets it go in the query below.
            if (!$entry->sourceTableExists) {
                $missing++;
                continue;
            }

            try {
                $count = (int) $source->query("SELECT COUNT(*) FROM `{$tp}{$entry->sourceTable}`")->fetchColumn();
            } catch (\Throwable) {
                $missing++;
                continue;
            }
            $found += $count;
            if ($entry->sameTable) {
                $skip += $count;
            } else {
                $import += $count;
            }
        }

        if ($inPlace) {
            $warnings[] = self::IN_PLACE_NOTE;
        }
        if ($missing > 0) {
            $warnings[] = "{$missing} member table(s) not found in source database — they will be skipped.";
        }

        return ['type' => 'Members', 'found' => $found, 'import' => $import, 'skip' => $skip,
                'warnings' => array_values(array_unique($warnings))];
    }

    /**
     * Copies members for each listing the plan says can have them, into that listing's own
     * table, through the columns it really has.
     *
     * Each member is copied holding their address lock (copyMembers()). Without the locks,
     * or with them on another connection, every listing still gets its member table, but
     * no member is copied.
     *
     * @return array{type:string,imported:int,skipped:int,warnings:string[],errors:string[],skipped_items:array<int,array{label:string,reason:string}>}
     */
    private function runMembers(PDO $source, PDO $target, ImportOptions $options, ?EnthusiastListingPlan $plan): array
    {
        $tp           = $options->tablePrefix;
        $imported     = 0;
        $skipped      = 0;
        $errors       = [];
        $skippedItems = [];
        $warnings     = [];
        $copiedAny    = false;
        $inPlace      = false;
        $locks        = $this->locks !== null && $this->locks->isOn($target) ? $this->locks : null;

        if ($plan !== null && $plan->sourceError !== '') {
            $errors[] = 'Could not read listing registry: ' . $plan->sourceError;
        }

        foreach ($plan?->listings() ?? [] as $entry) {
            if (!$entry->isImported()) {
                continue;
            }
            if (!$options->importOwnedListings) {
                array_push($warnings, ...$entry->fields->notes);
            }

            // Every listing the import keeps gets a table, whether or not it gets members.
            $this->prepareMemberTable($target, $entry, [], $errors, $warnings);

            if (!$entry->membersAreHere()) {
                $warnings[] = self::locationNote($entry, false);
                continue;
            }
            if ($entry->sameTable) {
                $inPlace = true;
                continue;
            }
            if ($entry->targetTable === null) {
                $warnings[] = "\"{$entry->label()}\": the listing here has no member table name, so its members can't be copied.";
                continue;
            }
            if ($entry->sourceTable === '') {
                $errors[] = "\"{$entry->label()}\" has no member table name in the source, so no members were copied.";
                continue;
            }
            if (!$entry->sourceTableExists) {
                $errors[] = "Could not read `{$tp}{$entry->sourceTable}` for \"{$entry->label()}\": that table isn't in the source.";
                continue;
            }
            if ($locks === null) {
                // Said once, for every listing.
                if (!in_array(ImportLocks::MEMBERS_NEED_LOCKS, $errors, true)) {
                    $errors[] = ImportLocks::MEMBERS_NEED_LOCKS;
                }
                continue;
            }

            $copiedAny = true;
            $this->copyMembers($source, $target, $entry, $options, $locks, $imported, $skipped, $skippedItems, $errors, $warnings);
            if ($this->runLockLost) {
                // Not one more member: another import could be writing too.
                break;
            }
        }

        if ($inPlace) {
            $warnings[] = self::IN_PLACE_NOTE;
        }
        if ($copiedAny) {
            $warnings[] = 'Selected data imported. Review this report and check your listings before you retire Enthusiast.';
        }

        return ['type' => 'Members', 'imported' => $imported, 'skipped' => $skipped,
                'warnings' => array_values(array_unique($warnings)), 'errors' => $errors, 'skipped_items' => $skippedItems];
    }

    /**
     * Each member is saved holding the address lock for their address in this listing,
     * the one Join and Update take, so a fan joining or updating there at that moment
     * can't cross with the import (ImportLocks::forAddresses(), MemberImportWrite::save()):
     *  - someone already there is kept (Skip) or updated (Overwrite);
     *  - someone new gets Join's clean start first: what was left at that free address
     *    (an unused reset link, a request that isn't held, the Collective Update link)
     *    is cleared, then they're added;
     *  - a busy address costs that member only (skipped, listed);
     *  - a read or write that fails costs that member only (an error, not added or
     *    updated);
     *  - the run lock gone after any attempt, or uncheckable, sets runLockLost and
     *    nothing more is copied.
     *
     * @param array<int,array{label:string,reason:string}> $skippedItems
     * @param string[] $errors
     * @param string[] $warnings
     */
    private function copyMembers(
        PDO $source, PDO $target, EnthusiastPlannedListing $entry, ImportOptions $options, ImportLocks $locks,
        int &$imported, int &$skipped, array &$skippedItems, array &$errors, array &$warnings
    ): void {
        $dbtable    = (string) $entry->targetTable;
        $srcDbtable = $options->tablePrefix . $entry->sourceTable;
        // The listing's number here: a member's lock is for their address in it.
        $listingId  = (int) $entry->targetId;
        if ($listingId <= 0) {
            $errors[] = "\"{$entry->label()}\" has no listing number here, so no members were copied.";
            return;
        }

        // The address clean-up asks whether the member table is there, and the answer
        // may have been remembered before prepareMemberTable() made it.
        $locks->forgetTables();
        $writer = new MemberImportWrite($locks);

        try {
            $columns = EnthusiastListingPlan::columnsOf($target, $dbtable);
            $map     = EnthusiastFieldMerge::map(
                EnthusiastFieldMerge::parseStored($this->storedDefinitions($target, (int) $entry->targetId)),
                $columns,
            );
        } catch (\Throwable $e) {
            $errors[] = "\"{$entry->label()}\": its member table couldn't be read, so no members were copied. " . ImportError::detail($e);
            return;
        }

        // Only built-ins this table really has are written.
        $lowerColumns = array_map('strtolower', $columns);
        $hasCore      = static fn(string $column): bool => in_array($column, $lowerColumns, true);

        // Source field => the column of the field it matches here. A field this listing
        // doesn't have isn't written anywhere.
        $fieldTargets = [];
        foreach ($entry->fields->fields as $field) {
            $column = null;
            foreach ($map as $name => $bound) {
                if (strcasecmp((string) $name, $field['name']) === 0) {
                    $column = $bound;
                    break;
                }
            }
            if ($column === null) {
                $warnings[] = "Field \"{$field['name']}\" isn't on \"{$entry->label()}\" here, so its answers weren't copied. An import with Owned listings ticked and Overwrite adds it, if it can have a column of its own.";
                continue;
            }
            $fieldTargets[strtolower($field['column'])] = $column;
        }

        // Members are read in pages ordered by address. When no two can share an
        // address, each page starts after the last address the one before it read,
        // so a member deleted from an earlier page can't make the next one skip
        // somebody. Otherwise (pagedByEmail() says why) pages go by position.
        $byEmail = self::pagedByEmail($source, $srcDbtable);
        $offset  = 0;
        $last    = null; // the last address the page before read; null on the first page
        do {
            try {
                if (!$byEmail) {
                    $stmt = $source->prepare("SELECT * FROM `{$srcDbtable}` ORDER BY email LIMIT :lim OFFSET :off");
                    $stmt->bindValue(':off', $offset, PDO::PARAM_INT);
                } elseif ($last === null) {
                    $stmt = $source->prepare("SELECT * FROM `{$srcDbtable}` WHERE email IS NOT NULL ORDER BY email LIMIT :lim");
                } else {
                    $stmt = $source->prepare("SELECT * FROM `{$srcDbtable}` WHERE email > :last ORDER BY email LIMIT :lim");
                    $stmt->bindValue(':last', $last);
                }
                $stmt->bindValue(':lim', self::CHUNK, PDO::PARAM_INT);
                $stmt->execute();
                $chunk = $stmt->fetchAll(PDO::FETCH_ASSOC);
            } catch (\Throwable $e) {
                $errors[] = "Could not read `{$srcDbtable}`" . ($byEmail ? '' : " at offset {$offset}") . ': ' . ImportError::detail($e);
                break;
            }
            if ($byEmail && $chunk !== []) {
                $last = (string) (array_change_key_case($chunk[array_key_last($chunk)], CASE_LOWER)['email'] ?? '');
            }

            foreach ($chunk as $row) {
                $row   = array_change_key_case($row, CASE_LOWER);
                $email = strtolower(trim((string) ($row['email'] ?? '')));
                if ($email === '') {
                    continue;
                }

                // Only fields really in this row get written, so a field the source's table
                // doesn't have can't blank an answer here.
                $fieldValues = [];
                foreach ($fieldTargets as $sourceColumn => $targetColumn) {
                    if (array_key_exists($sourceColumn, $row)) {
                        $fieldValues[$targetColumn] = (string) ($row[$sourceColumn] ?? '');
                    }
                }

                // A new member: every built-in this table has.
                $insert = ['email' => $email] + self::onlyColumns([
                    'name'      => trim((string) ($row['name']      ?? '')),
                    'country'   => \Luster\Core\Countries::canonical(trim((string) ($row['country']   ?? ''))),
                    'url'       => trim((string) ($row['url']       ?? '')),
                    'pending'   => self::memberPending($row),
                    'password'  => (string)      ($row['password']  ?? ''),
                    // No choice in the source means nobody agreed to show it.
                    'showemail' => (int)         ($row['showemail'] ?? 0),
                    'showurl'   => (int)         ($row['showurl']   ?? 1),
                    // Old servers stored 0000-00-00 for "no date", which a strict server refuses.
                    'added'     => self::normalizeImportDate($row['added'] ?? null),
                ], $hasCore) + $fieldValues;

                // Someone already here: Skip leaves them as they are; Overwrite replaces
                // every member field, but not their join date.
                $update = null;
                if ($options->conflictStrategy !== 'skip') {
                    $core = [
                        'name'     => trim((string) ($row['name']     ?? '')),
                        'country'  => \Luster\Core\Countries::canonical(trim((string) ($row['country']  ?? ''))),
                        'url'      => trim((string) ($row['url']      ?? '')),
                        'pending'  => self::memberPending($row),
                        'password' => (string)      ($row['password'] ?? ''),
                        'showurl'  => (int)         ($row['showurl']  ?? 1),
                    ];
                    // Only a real choice in the source replaces the one saved here.
                    if (isset($row['showemail'])) {
                        $core['showemail'] = (int) $row['showemail'];
                    }
                    $update = self::onlyColumns($core, $hasCore) + $fieldValues;
                }

                try {
                    [$locked, $saved] = $locks->forAddresses(
                        [[$listingId, $email]],
                        static fn(): string => $writer->save($target, $dbtable, $listingId, $dbtable, $email, $insert, $update),
                    );
                } catch (\Throwable $e) {
                    // This member wasn't added or updated; the rest go on.
                    $errors[] = "Member {$email} in `{$dbtable}`: " . ImportError::detail($e);
                    continue;
                }

                if ($locked === ImportLocks::LOST) {
                    $this->runLockLost = true;
                    return;
                }
                if ($locked === ImportLocks::BUSY || $saved === MemberImportWrite::KEPT) {
                    $skipped++;
                    if (count($skippedItems) < self::SKIP_CAP) {
                        $skippedItems[] = [
                            'label'  => $email,
                            'reason' => $locked === ImportLocks::BUSY ? ImportLocks::MEMBER_ADDRESS_BUSY : 'Already exists',
                        ];
                    }
                    continue;
                }
                $imported++;
            }

            $offset += self::CHUNK;
        } while (count($chunk) === self::CHUNK);
    }

    /**
     * Whether a source member table can be read in pages that each start after the
     * last address the page before read: only when no two members can share an
     * address, because email alone is the table's primary key or a unique index of
     * its own. Enthusiast's own member tables are made that way (email is the
     * primary key). An index on email and something else doesn't count: two rows
     * could still have the same address.
     *
     * Any other table, or one Luster can't check, is read in pages by position
     * (ordered by address), as before. Those can only shift if the table changes
     * while it's read, which the quiet time of a switch-over rules out. Rows that
     * tie on the order there have addresses the database counts as the same, and
     * those all end up as one Luster member anyway.
     */
    private static function pagedByEmail(PDO $source, string $table): bool
    {
        try {
            if ($source->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
                // SQLite (used in tests): its own list of a table's indexes.
                $indexes = $source->query("PRAGMA index_list(`{$table}`)");
                foreach ($indexes ? $indexes->fetchAll(PDO::FETCH_ASSOC) : [] as $index) {
                    if ((int) ($index['unique'] ?? 0) !== 1 || (int) ($index['partial'] ?? 0) === 1) {
                        continue;
                    }
                    $name    = str_replace('"', '""', (string) $index['name']);
                    $columns = $source->query("PRAGMA index_info(\"{$name}\")");
                    $columns = $columns ? $columns->fetchAll(PDO::FETCH_ASSOC) : [];
                    if (count($columns) === 1 && strtolower((string) ($columns[0]['name'] ?? '')) === 'email') {
                        return true;
                    }
                }
                return false;
            }

            // One row per index: how many columns it has, and whether it's unique.
            $stmt = $source->prepare(
                'SELECT INDEX_NAME, COUNT(*) AS columns_in_it, MAX(COLUMN_NAME) AS one_column, MIN(NON_UNIQUE) AS non_unique
                   FROM INFORMATION_SCHEMA.STATISTICS
                  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t
                  GROUP BY INDEX_NAME'
            );
            $stmt->execute(['t' => $table]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $index) {
                if ((int) $index['columns_in_it'] === 1 && (int) $index['non_unique'] === 0
                    && strtolower((string) $index['one_column']) === 'email') {
                    return true;
                }
            }
            return false;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Just the built-in columns this member table really has.
     *
     * @param array<string, mixed>     $values  Column => value.
     * @param callable(string): bool   $hasCore Whether the table has that column.
     * @return array<string, mixed>
     */
    private static function onlyColumns(array $values, callable $hasCore): array
    {
        return array_filter($values, static fn(string $column): bool => $hasCore($column), ARRAY_FILTER_USE_KEY);
    }

    /**
     * A member's waiting status. A source with no pending column has approved instead, the
     * opposite way round, so a fan who was never approved doesn't go public.
     *
     * @param array<string, mixed> $row With lowercase keys.
     */
    private static function memberPending(array $row): int
    {
        if (array_key_exists('pending', $row)) {
            return (int) $row['pending'];
        }
        if (array_key_exists('approved', $row)) {
            return (int) $row['approved'] === 0 ? 1 : 0;
        }
        return 0;
    }

    /** What to say about a listing whose members may be somewhere else. Never mentions a saved user or password. */
    private static function locationNote(EnthusiastPlannedListing $entry, bool $isPreview): string
    {
        $where = $entry->savedDatabase === '' ? 'another database' : 'database "' . $entry->savedDatabase . '"';
        if ($entry->savedServer !== '') {
            $where .= ' on "' . $entry->savedServer . '"';
        }
        $says = '"' . $entry->label() . '" says its members are in ' . $where;

        if ($entry->sameTable || $entry->result === EnthusiastPlannedListing::SAME_ROW) {
            $text = $says . ', but Luster only reads this database, so those members won\'t show until the table is here.';
            if ($entry->offered) {
                $text .= $isPreview
                    ? ' If this is a restored backup and they really are here, tick the box below.'
                    : ' If this is a restored backup and they really are here, tick the box on the Preview step.';
            }
            return $text;
        }

        if (!$entry->offered) {
            return $says . ', and its table `' . $entry->sourceTable . '` isn\'t in what you picked, so its members '
                . ($isPreview ? 'won\'t be' : 'weren\'t') . ' copied. Export that table from where it lives and use Import Members.';
        }

        if ($isPreview) {
            return $says . ', and Luster can\'t confirm that\'s what you picked, so they won\'t be copied unless you tick the box below.';
        }

        return $says . ', and Luster can\'t confirm that\'s what you picked, so they weren\'t copied. If this is a moved copy or a backup, tick the box on the Preview step and run the import again. If they really are elsewhere, export that table and use Import Members.';
    }

    /**
     * Creates a per-listing member table in the target DB if it does not already exist.
     * Uses driver detection to omit MySQL-specific engine/charset options when running
     * against SQLite (e.g. in unit tests).
     *
     * @param string[] $fieldNames Validated additional field column names (no prefix for
     *                             unprefixed schema; `additional_*` for enth_ schema).
     */
    private function createMemberTable(PDO $target, string $dbtable, array $fieldNames): void
    {
        if (preg_match('/^[a-zA-Z0-9_]+$/', $dbtable) !== 1) {
            throw new ImportFailure("`{$dbtable}` isn't a valid table name.");
        }

        $extraCols = '';
        foreach ($fieldNames as $field) {
            if (!preg_match('/^[a-zA-Z0-9_]+$/', $field)) {
                continue;
            }
            // The same column FieldRepo::addColumn() makes. MySQL in strict mode refuses a
            // default on a TEXT column.
            $extraCols .= "  `{$field}` TEXT NULL,\n";
        }

        $driver = $target->getAttribute(PDO::ATTR_DRIVER_NAME);
        $suffix = $driver === 'mysql'
            ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
            : '';

        $target->exec(
            "CREATE TABLE IF NOT EXISTS `{$dbtable}` (
              `email`     VARCHAR(255) NOT NULL,
              `name`      VARCHAR(128) NOT NULL DEFAULT '',
              `country`   VARCHAR(128) NOT NULL DEFAULT '',
              `url`       VARCHAR(500) NOT NULL DEFAULT '',
              `pending`   TINYINT(1)   NOT NULL DEFAULT 0,
              `password`  VARCHAR(255) NOT NULL DEFAULT '',
              `showemail` TINYINT(1)   NOT NULL DEFAULT 1,
              `showurl`   TINYINT(1)   NOT NULL DEFAULT 1,
              `added`     DATE         NULL,
              {$extraCols}
              PRIMARY KEY (`email`)
            ){$suffix}"
        );
    }

    // -----------------------------------------------------------------------
    // Shared utilities
    // -----------------------------------------------------------------------

    /**
     * Parses legacy category ID strings used by Enthusiast and Listing Admin.
     *
     * Handled formats:
     *   '12'       → [12]
     *   '|12|'     → [12]
     *   '|12|34|'  → [12, 34]
     *   '!12!'     → [12]
     *   '!12!!34!' → [12, 34]
     *
     * Returns empty array for blank input or non-numeric strings (plain names).
     *
     * @return int[]
     */
    private static function parseLegacyCategoryIds(string $raw): array
    {
        $raw = trim($raw);
        if ($raw === '') {
            return [];
        }
        if (str_starts_with($raw, '|')) {
            preg_match_all('/\|(\d+)(?=\|)/', $raw, $m);
            return array_map('intval', $m[1]);
        }
        if (str_starts_with($raw, '!')) {
            preg_match_all('/!(\d+)!/', $raw, $m);
            return array_map('intval', $m[1]);
        }
        if (ctype_digit($raw)) {
            return [(int) $raw];
        }
        return [];
    }

    /**
     * Builds a category name → Luster id map from the target DB.
     * Stores two keys per row: plain name ("Adult" → id) and source-keyed
     * ("tfl:adult" → id, "tafl:adult" → id) so that runJoined() can resolve
     * the five ambiguous same-name TFL/TAFL categories (Adult, Companies, etc.)
     * correctly when the source is known from normalizeImportName().
     *
     * @return array<string, int>
     */
    private function buildCategoryNameMap(PDO $target): array
    {
        try {
            $stmt = $target->prepare('SELECT id, name, source FROM lstr_categories');
            $stmt->execute();
            $map = [];
            foreach ($stmt->fetchAll() as $row) {
                $id     = (int)    $row['id'];
                $name   = (string) $row['name'];
                $source = (string) $row['source'];
                $map[$name]                             = $id;
                $map[$source . ':' . strtolower($name)] = $id;
            }
            return $map;
        } catch (\PDOException) {
            return [];
        }
    }

    /**
     * Builds a name → network-label map from the target lstr_categories.
     * Uses the `source` column as authoritative. Stores two keys per row:
     * plain lowercase name (last wins for ambiguous) and source-keyed
     * ("tfl:adult" → "TFL", "tafl:adult" → "TAFL") for precise disambiguation.
     *
     * @return array<string, string>
     */
    private function buildCategoryNetworkMap(PDO $target): array
    {
        try {
            $stmt = $target->prepare('SELECT name, source FROM lstr_categories');
            $stmt->execute();
            $map = [];
            foreach ($stmt->fetchAll() as $row) {
                $nameLower = strtolower((string) $row['name']);
                $source    = (string) $row['source'];
                $network   = match ($source) { 'tfl' => 'TFL', 'tafl' => 'TAFL', default => 'Custom' };
                $map[$nameLower]                 = $network;
                $map[$source . ':' . $nameLower] = $network;
            }
            return $map;
        } catch (\PDOException) {
            return [];
        }
    }

    /**
     * Migrates a single image file using the configured mode.
     *
     * Path/URL resolution priority:
     *   1. Use the directory/URL read from the Enthusiast settings table
     *      ($imageSettings['affiliates_dir'], 'joined_dir', 'listings_dir', etc.)
     *   2. Fall back to the user-supplied install root + correct default subdirectory
     *      (affiliates/, joined/, owned/ — the Enthusiast defaults)
     *
     * @param array<string,string> $imageSettings  From readImageSettings(); may be empty.
     */
    private function migrateImage(
        ImageMigrator $migrator,
        string $imageFilename,
        string $targetSubDir,
        string $prefix,
        ImportOptions $options,
        array $imageSettings,
        array &$imageMap,
        int &$copied,
        int &$skipped,
        array &$errors,
    ): ?string {
        $newFilename = null;

        if ($options->imageMode === 'auto') {
            $dirKey = match ($targetSubDir) {
                'affiliates' => 'affiliates_dir',
                'joined'     => 'joined_dir',
                default      => 'listings_dir',
            };
            $urlKey = match ($targetSubDir) {
                'affiliates' => 'affiliates_url',
                'joined'     => 'joined_url',
                default      => 'listings_url',
            };
            $configuredDir = $imageSettings[$dirKey] ?? '';
            $configuredUrl = $imageSettings[$urlKey] ?? '';

            $newFilename   = null;
            $tried         = []; // what was tried, by kind: never the path or address itself

            // Try server path first
            if ($configuredDir !== '') {
                $tryPath = $configuredDir . '/' . $imageFilename;
                $tried['folder'] = "Enthusiast's image folder";
                $newFilename  = $migrator->copyFromPath($tryPath, $targetSubDir, $prefix);
            } elseif ($options->imagePath !== '') {
                $tryPath = $options->imagePath . '/' . self::IMG_SUBDIRS[$targetSubDir] . '/' . $imageFilename;
                $tried['folder'] = 'the Server Path';
                $newFilename  = $migrator->copyFromPath($tryPath, $targetSubDir, $prefix);
            }

            // Fall back to URL
            if ($newFilename === null) {
                if ($configuredUrl !== '') {
                    $tryUrl       = $configuredUrl . '/' . rawurlencode($imageFilename);
                    $tried['url'] = "Enthusiast's image address";
                    $newFilename  = $migrator->fetchFromUrl($tryUrl, $targetSubDir, $prefix);
                } elseif ($options->imageUrl !== '') {
                    $tryUrl       = $options->imageUrl . '/' . self::IMG_SUBDIRS[$targetSubDir] . '/' . rawurlencode($imageFilename);
                    $tried['url'] = 'the Site URL';
                    $newFilename  = $migrator->fetchFromUrl($tryUrl, $targetSubDir, $prefix);
                }
            }

            if ($newFilename !== null) {
                $copied++;
            } else {
                $skipped++;
                $where    = $tried !== [] ? ' (tried ' . implode(', then ', $tried) . ')' : ' (no path or URL configured)';
                $errors[] = 'Image not copied: ' . PictureLabel::of($imageFilename) . $where;
            }
        } elseif ($options->imageMode === 'zip') {
            if ($this->activeZip !== null) {
                // Pre-uploaded ZIP: extract image inline during run().
                $newFilename = $migrator->copyFromZip($this->activeZip, $imageFilename, $targetSubDir, $prefix);
                if ($newFilename !== null) {
                    $copied++;
                } else {
                    $skipped++;
                    $errors[] = 'Image not found in ZIP: ' . PictureLabel::of($imageFilename);
                }
            } else {
                // No ZIP opened — skip (legacy deferred mode or ZIP could not be opened).
                $skipped++;
            }
        } else {
            $skipped++;
        }

        return $newFilename;
    }

    /**
     * Reads image directory paths and web URLs from the Enthusiast settings table.
     *
     * Returns an associative array with keys:
     *   affiliates_dir, joined_dir, listings_dir  (absolute filesystem paths)
     *   affiliates_url, joined_url, listings_url  (web-accessible URLs)
     *
     * All values are rtrim'd (no trailing slash). Returns [] on any failure so
     * callers fall back to the user-provided install root + default subdirectories.
     *
     * @param  string $schema  'enthusiast_enth' | 'enthusiast_unprefixed'
     * @param  string $tp      Table prefix from ImportOptions (e.g. '' or 'tmp_x_')
     * @return array<string,string>
     */
    private function readImageSettings(PDO $source, string $schema, string $tp): array
    {
        $table = $tp . ($schema === 'enthusiast_enth' ? 'enth_settings' : 'settings');

        try {
            // Enthusiast unprefixed uses columns `setting`/`value`;
            // the enth_ variant uses `setting_name`/`setting_value`.
            $nameCol  = $schema === 'enthusiast_enth' ? 'setting_name' : 'setting';
            $valueCol = $schema === 'enthusiast_enth' ? 'setting_value' : 'value';
            $stmt = $source->prepare(
                "SELECT `{$nameCol}`, `{$valueCol}` FROM `{$table}`
                  WHERE `{$nameCol}` IN (
                      'affiliates_dir', 'joined_images_dir', 'owned_images_dir',
                      'affiliates_url', 'joined_images_url', 'owned_images_url',
                      'root_path_absolute', 'root_path_web',
                      'installation_path', 'collective_url'
                  )"
            );
            $stmt->execute();
            $rows = $stmt->fetchAll(\PDO::FETCH_KEY_PAIR);
        } catch (\Throwable) {
            return [];
        }

        // Derive a public URL equivalent for any dir path that lacks an explicit URL.
        // Enthusiast stores the server's absolute path but not always the public URL.
        // If we know the root absolute path and its web address, we can compute the URL.
        $rootAbs = rtrim((string) ($rows['root_path_absolute'] ?? ($rows['installation_path'] ?? '')), '/\\');
        $rootWeb = rtrim((string) ($rows['root_path_web']      ?? ($rows['collective_url']      ?? '')), '/');

        $deriveUrl = static function (string $dir) use ($rootAbs, $rootWeb): string {
            if ($dir === '' || $rootAbs === '' || $rootWeb === '') {
                return '';
            }
            // Normalise separators so Windows paths (backslash) also match.
            $normDir = str_replace('\\', '/', $dir);
            $normAbs = str_replace('\\', '/', $rootAbs);
            if (str_starts_with($normDir, $normAbs . '/')) {
                $relative = substr($normDir, strlen($normAbs) + 1);
                return $rootWeb . '/' . $relative;
            }
            return '';
        };

        $affiliatesDir = rtrim((string) ($rows['affiliates_dir']    ?? ''), '/\\');
        $joinedDir     = rtrim((string) ($rows['joined_images_dir'] ?? ''), '/\\');
        $listingsDir   = rtrim((string) ($rows['owned_images_dir']  ?? ''), '/\\');

        return [
            'affiliates_dir' => $affiliatesDir,
            'joined_dir'     => $joinedDir,
            'listings_dir'   => $listingsDir,
            'affiliates_url' => rtrim((string) ($rows['affiliates_url']    ?? ''), '/')
                ?: $deriveUrl($affiliatesDir),
            'joined_url'     => rtrim((string) ($rows['joined_images_url'] ?? ''), '/')
                ?: $deriveUrl($joinedDir),
            'listings_url'   => rtrim((string) ($rows['owned_images_url']  ?? ''), '/')
                ?: $deriveUrl($listingsDir),
        ];
    }

    /**
     * Decodes HTML entities stored by Enthusiast in its database.
     * Enthusiast HTML-encodes text fields (title, subject, catname, etc.) before
     * writing to the DB, so "&amp;" → "&" and "&#039;" → "'" must be reversed
     * on read. ENT_HTML5 covers both numeric (&#039;) and named (&amp;) entities.
     */
    private static function decodeEnth(string $value): string
    {
        return html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /**
     * Normalizes Enthusiast's free-text `owned.listingtype` into one of Luster's
     * fixed `lstr_fanlisting_settings.listing_type` values.
     */
    private static function normalizeListingType(string $value): string
    {
        return match (strtolower(trim($value))) {
            '', 'fanlisting' => 'listing',
            'clique'         => 'clique',
            'collective'     => 'collective',
            'shrine'         => 'shrine',
            'webring'        => 'webring',
            default          => 'other',
        };
    }

    /**
     * Maps an Enthusiast custom page filename (e.g. `owned.joinpage`) to a Luster
     * form URL override. Returns '' when the source value is blank or matches
     * Enthusiast's own default filename for that form (i.e. not actually customized).
     */
    private static function normalizeFormUrlOverride(string $value, string $default): string
    {
        $value = trim($value);
        if ($value === '' || $value === $default) {
            return '';
        }

        return $value;
    }
}
