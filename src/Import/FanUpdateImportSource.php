<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Import adapter for FanUpdate databases. Imports blog/update
 entries into Luster's lstr_newsfeed table (requires the Updates
 Feed add-on). FanUpdate links entries to fanlistings via category
 tables; this adapter matches those subjects case-insensitively to
 Luster listing titles. Non-public entries are skipped, and
 comments, smilies, and display options are dropped since Luster
 has no equivalent.
*/

declare(strict_types=1);

namespace Luster\Import;

use Luster\Addons\Newsfeed\NewsfeedAddon;
use PDO;

/**
 * Import adapter for FanUpdate databases.
 *
 * Imports blog/update entries from FanUpdate's `{prefix}` table into Luster's
 * lstr_newsfeed table (requires the Updates Feed add-on to be installed). FanUpdate
 * links entries to fanlistings via a category/catjoin table pair; this adapter
 * matches those subjects case-insensitively to Luster listing titles and falls back
 * to a collective-level (NULL fanlisting_id) entry when no match is found.
 * Non-public entries (is_public = 0) are always skipped. Comments, smilies, and
 * display options have no Luster equivalent and are dropped.
 */
final class FanUpdateImportSource implements ImportSourceInterface
{
    private const CHUNK = 500;

    /**
     * Guards every raw SQL interpolation of the admin-supplied blog table
     * name (`fu_prefix`) against injection. Mirrors
     * FanaticallyImportSource::assertValidPrefix().
     *
     * @throws \RuntimeException when the prefix contains illegal characters.
     */
    private static function assertValidPrefix(string $prefix): void
    {
        if (!preg_match('/^[a-zA-Z0-9_]+$/', $prefix)) {
            throw new ImportFailure(
                "Invalid table prefix: '{$prefix}'. Only [a-zA-Z0-9_] allowed."
            );
        }
    }

    // -----------------------------------------------------------------------
    // ImportSourceInterface
    // -----------------------------------------------------------------------

    public function getName(): string
    {
        return 'FanUpdate';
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
        // Try the default `blog` table; check for entry_id to distinguish
        $stmt = $source->query("SHOW TABLES LIKE 'blog'");
        if ($stmt && $stmt->fetchColumn() !== false) {
            try {
                $source->query("SELECT entry_id FROM `blog` LIMIT 0");
                return 'fanupdate_blog';
            } catch (\Throwable) {}
        }
        return 'unknown';
    }

    // -----------------------------------------------------------------------
    // Preview (read-only)
    // -----------------------------------------------------------------------

    public function preview(PDO $source, PDO $target, ImportOptions $options): ImportPreview
    {
        $schema = $options->schemaVariant !== '' ? $options->schemaVariant : $this->detectSchema($source);
        $prefix = $options->tablePrefix . $options->fanUpdatePrefix;
        if ($prefix !== '') {
            self::assertValidPrefix($prefix);
        }
        $rows   = [];

        if ($options->importUpdates) {
            $rows[] = $this->previewUpdates($source, $target, $prefix);
        }

        return new ImportPreview($rows, $schema, false);
    }

    // -----------------------------------------------------------------------
    // Run (writes to $target)
    // -----------------------------------------------------------------------

    public function run(PDO $source, PDO $target, ImportOptions $options): ImportResult
    {
        set_time_limit(0);
        ini_set('memory_limit', '256M');

        $start  = microtime(true);
        $prefix = $options->tablePrefix . $options->fanUpdatePrefix;
        if ($prefix !== '') {
            try {
                self::assertValidPrefix($prefix);
            } catch (ImportFailure $e) {
                throw ImportRefused::from($e);
            }
        }
        $rows   = [];

        if ($options->importUpdates) {
            $rows[] = $this->runUpdates($source, $target, $prefix, $options);
        }

        return new ImportResult(
            rows:          $rows,
            imageRows:     [],
            duration:      microtime(true) - $start,
            schemaVariant: $options->schemaVariant !== '' ? $options->schemaVariant : $this->detectSchema($source),
        );
    }

    // -----------------------------------------------------------------------
    // Preview helpers
    // -----------------------------------------------------------------------

    /**
     * Checks whether $table exists on $pdo, using sqlite_master for SQLite
     * connections (used in tests) and SHOW TABLES LIKE for MySQL/MariaDB.
     */
    private function tableExists(PDO $pdo, string $table): bool
    {
        try {
            if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
                $stmt = $pdo->prepare("SELECT name FROM sqlite_master WHERE type='table' AND name = ?");
                $stmt->execute([$table]);
                return $stmt->fetchColumn() !== false;
            }
            $stmt = $pdo->query('SHOW TABLES LIKE ' . $pdo->quote($table));
            return $stmt && $stmt->fetchColumn() !== false;
        } catch (\Throwable) {
            return false;
        }
    }

    /** @return array{type:string,found:int,import:int,skip:int,warnings:string[]} */
    private function previewUpdates(PDO $source, PDO $target, string $prefix): array
    {
        $warns = [];

        if (!$this->tableExists($target, 'lstr_newsfeed')) {
            $warns[] = 'News Feed add-on is not installed yet — running the import will install it automatically so this data is not lost.';
        }

        if (!$this->tableExists($source, $prefix)) {
            $warns[] = "Table `{$prefix}` not found — check the Blog Table Name setting.";
            return ['type' => 'Updates (blog entries)', 'found' => 0, 'import' => 0, 'skip' => 0, 'warnings' => $warns];
        }

        $total     = (int) $source->query("SELECT COUNT(*) FROM `{$prefix}`")->fetchColumn();
        $public    = (int) $source->query("SELECT COUNT(*) FROM `{$prefix}` WHERE is_public = 1")->fetchColumn();
        $nonPublic = $total - $public;

        if ($nonPublic > 0) {
            $warns[] = "{$nonPublic} non-public entr" . ($nonPublic === 1 ? 'y' : 'ies') . " will be skipped.";
        }

        return [
            'type'     => 'Updates (blog entries)',
            'found'    => $total,
            'import'   => $public,
            'skip'     => $nonPublic,
            'warnings' => $warns,
        ];
    }

    // -----------------------------------------------------------------------
    // Run helpers
    // -----------------------------------------------------------------------

    /**
     * errors is a list of messages, one per entry that couldn't be saved, like every
     * other importer's rows (a saved report refuses a number there).
     *
     * @return array{type:string,imported:int,skipped:int,warnings:string[],errors:string[],skipped_items:array<array{label:string,reason:string}>}
     */
    private function runUpdates(PDO $source, PDO $target, string $prefix, ImportOptions $options): array
    {
        $imported  = 0;
        $skipped   = 0;
        $errors    = [];
        $warnings  = [];

        // Gate: lstr_newsfeed must exist (requires News Feed add-on); auto-install if absent.
        // ensureInstalled() runs first so a disabled-but-table-present add-on is re-registered.
        if (!AddonAutoInstaller::ensureInstalled($target, NewsfeedAddon::class) && !$this->tableExists($target, 'lstr_newsfeed')) {
            return [
                'type'          => 'Updates (blog entries)',
                'imported'      => 0,
                'skipped'       => 0,
                'warnings'      => [],
                'errors'        => ['News Feed add-on could not be installed automatically — updates were skipped.'],
                'skipped_items' => [],
            ];
        }

        // Gate: source table exists
        if (!$this->tableExists($source, $prefix)) {
            return [
                'type'          => 'Updates (blog entries)',
                'imported'      => 0,
                'skipped'       => 0,
                'warnings'      => ["Table `{$prefix}` not found — check the Blog Table Name setting."],
                'errors'        => [],
                'skipped_items' => [],
            ];
        }

        // Build Luster listing map: lowercase(title) → listing_id
        $listingMap = $this->buildListingMap($target);

        // Load FanUpdate fanlisting registry: fl_id → fl_subject
        $csFlMap   = [];
        $hasCatTbl = false;
        if ($this->tableExists($source, "{$prefix}_category")) {
            $hasCatTbl = true;
            $stmt = $source->query("SELECT fl_id, fl_subject FROM `{$prefix}_category`");
            foreach ($stmt->fetchAll() as $row) {
                $csFlMap[(int) $row['fl_id']] = (string) $row['fl_subject'];
            }
        }

        // Check catjoin table
        $hasCatjoin = $this->tableExists($source, "{$prefix}_catjoin");

        // Prepared statements
        $insertStmt = $target->prepare(
            'INSERT INTO lstr_newsfeed (fanlisting_id, title, body, posted_at, created_at)
             VALUES (:fid, :title, :body, :posted_at, NOW())'
        );

        $skipStmt = $target->prepare(
            'SELECT COUNT(*) FROM lstr_newsfeed
             WHERE title = :title AND posted_at = :posted_at
             AND fanlisting_id <=> :fid'
        );

        $nonPublicCount = 0;
        $offset         = 0;

        while (true) {
            $stmt = $source->prepare(
                "SELECT entry_id, added, title, body, is_public
                 FROM `{$prefix}`
                 ORDER BY entry_id ASC
                 LIMIT :limit OFFSET :offset"
            );
            $stmt->bindValue(':limit',  self::CHUNK, PDO::PARAM_INT);
            $stmt->bindValue(':offset', $offset,     PDO::PARAM_INT);
            $stmt->execute();
            $chunk = $stmt->fetchAll();

            if (empty($chunk)) {
                break;
            }

            foreach ($chunk as $row) {
                if ((int) $row['is_public'] !== 1) {
                    $nonPublicCount++;
                    continue;
                }

                $title    = (string) $row['title'];
                $body     = (string) $row['body'];
                $postedAt = (string) $row['added'];

                $flIds = $this->resolveFlIds(
                    $source, $hasCatjoin, $prefix,
                    (int) $row['entry_id'], $csFlMap, $listingMap
                );

                foreach ($flIds as $flId) {
                    try {
                        if ($options->conflictStrategy === 'skip') {
                            $skipStmt->execute(['title' => $title, 'posted_at' => $postedAt, 'fid' => $flId]);
                            if ((int) $skipStmt->fetchColumn() > 0) {
                                $skipped++;
                                continue;
                            }
                        }

                        $insertStmt->execute([
                            'fid'       => $flId,
                            'title'     => $title,
                            'body'      => $body,
                            'posted_at' => $postedAt,
                        ]);
                        $imported++;
                    } catch (\Throwable $e) {
                        $errors[] = "Blog entry #{$row['entry_id']} ('{$title}') couldn't be saved: " . ImportError::detail($e);
                    }
                }
            }

            $offset += self::CHUNK;
        }

        if ($nonPublicCount > 0) {
            $warnings[] = "{$nonPublicCount} non-public entr" . ($nonPublicCount === 1 ? 'y' : 'ies') . " skipped.";
        }

        return [
            'type'          => 'Updates (blog entries)',
            'imported'      => $imported,
            'skipped'       => $skipped,
            'warnings'      => $warnings,
            'errors'        => $errors,
            'skipped_items' => [],
        ];
    }

    // -----------------------------------------------------------------------
    // Utilities
    // -----------------------------------------------------------------------

    /**
     * Resolves an entry's target Luster fanlisting IDs by looking up catjoin rows.
     * Returns a list of int|null values — null means collective-level (no match or no catjoin).
     *
     * @param array<int,string> $csFlMap     fl_id → fl_subject from FanUpdate's category table
     * @param array<string,int> $listingMap  lowercase(title) → lstr listing id
     * @return list<int|null>
     */
    private function resolveFlIds(
        PDO    $source,
        bool   $hasCatjoin,
        string $prefix,
        int    $entryId,
        array  $csFlMap,
        array  $listingMap,
    ): array {
        if (!$hasCatjoin) {
            return [null];
        }

        try {
            $stmt = $source->prepare("SELECT cat_id FROM `{$prefix}_catjoin` WHERE entry_id = :id");
            $stmt->execute(['id' => $entryId]);
            $catIds = array_column($stmt->fetchAll(), 'cat_id');
        } catch (\Throwable) {
            return [null];
        }

        if (empty($catIds)) {
            return [null];
        }

        $seen = [];
        $out  = [];
        foreach ($catIds as $catId) {
            $subject = $csFlMap[(int) $catId] ?? null;
            $lstrId  = $subject !== null
                ? ($listingMap[strtolower(trim($subject))] ?? null)
                : null;

            $key = $lstrId === null ? '__null__' : (string) $lstrId;
            if (!isset($seen[$key])) {
                $seen[$key] = true;
                $out[]      = $lstrId;
            }
        }

        return $out ?: [null];
    }

    /**
     * Returns a lowercase-title → listing_id map from Luster's own DB.
     * Tries `owned` first (unprefixed Enthusiast schema), then `enth_fanlistings`.
     *
     * @return array<string, int>
     */
    private function buildListingMap(PDO $target): array
    {
        try {
            if ($this->tableExists($target, 'owned')) {
                $stmt = $target->query("SELECT listingid, title FROM `owned`");
                $map  = [];
                foreach ($stmt->fetchAll() as $row) {
                    $map[strtolower(trim((string) $row['title']))] = (int) $row['listingid'];
                }
                return $map;
            }
        } catch (\Throwable) {}

        try {
            if ($this->tableExists($target, 'enth_fanlistings')) {
                $stmt = $target->query("SELECT id, name FROM `enth_fanlistings`");
                $map  = [];
                foreach ($stmt->fetchAll() as $row) {
                    $map[strtolower(trim((string) $row['name']))] = (int) $row['id'];
                }
                return $map;
            }
        } catch (\Throwable) {}

        return [];
    }
}
