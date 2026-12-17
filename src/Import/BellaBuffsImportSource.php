<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Import adapter for BellaBuffs flat-file fanlisting installations. BellaBuffs
 stores all data in comma-separated text files (members.txt, newbies.txt,
 affiliates.txt, buttons.txt) rather than a database. This adapter parses those
 files, decodes BellaBuffs' email obfuscation tokens (ATTIE, DOTTY, etc.), and
 imports members, affiliates, and codes into Luster. Since there is no SQL
 source, the controller passes Luster's own PDO as both source and target.
*/

declare(strict_types=1);

namespace Luster\Import;

use Luster\Support\RequiredColumns;
use Luster\Support\WebLink;
use PDO;
use RuntimeException;

/**
 * Import adapter for BellaBuffs flat-file fanlisting installations.
 *
 * BellaBuffs stores all data in comma-separated text files (members.txt,
 * newbies.txt, affiliates.txt, buttons.txt) rather than a SQL database. This
 * adapter parses those files, decodes BellaBuffs' email obfuscation tokens
 * (ATTIE → @, DOTTY → ., DASHY → -, etc.), and imports members, affiliates,
 * and fan graphic codes into Luster's tables. Because there is no SQL source,
 * the controller passes Luster's own PDO as both the $source and $target arguments
 * in preview() and run(); openConnection() always throws RuntimeException.
 */
final class BellaBuffsImportSource implements ImportSourceInterface, WritesMembers
{
    /**
     * The run lock the caller holds around run(), and the address lock each member is
     * saved under (see useLocks()). Null when none were given.
     */
    private ?ImportLocks $locks = null;

    /** Set when a members pass finds the run lock gone, or can't check it; run() stops there. */
    private bool $runLockLost = false;

    // Longer/more-specific tokens must come before shorter ones that are substrings of them.
    // UNDERSCORE before SCORE (SCORE is a suffix of UNDERSCORE).
    // DASHY before DASH (DASH is a prefix of DASHY).
    private const EMAIL_SEARCH  = ['ATTIE', 'DOTTY', 'DASHY', 'UNDERSCORE', 'SCORE', '[at]', '[dot]', 'DASH'];
    private const EMAIL_REPLACE = ['@',     '.',     '-',     '_',          '_',     '@',    '.',     '-'    ];

    private const CODE_ALREADY_EXISTS = 'Code already exists (same filename and dimensions)';
    private const CODE_IMAGE_MISSING  = 'Image file not found or failed MIME check';

    // -----------------------------------------------------------------------
    // ImportSourceInterface — identification and connection
    // -----------------------------------------------------------------------

    public function getName(): string
    {
        return 'BellaBuffs';
    }

    /**
     * The locks the members passes work under: the run lock the caller holds around
     * run(), and each member's address lock, taken before they're looked up or saved.
     * They must be on the target connection. Without them no member is imported.
     */
    public function useLocks(ImportLocks $locks): void
    {
        $this->locks = $locks;
    }

    /**
     * Path mode: validates the folder contains a readable members.txt.
     * Upload mode ('bb_mode' => 'upload'): returns null immediately (files
     * were already saved to session by the controller).
     */
    public function testConnection(array $credentials): ?string
    {
        if (($credentials['bb_mode'] ?? '') === 'upload') {
            return null;
        }

        $path = rtrim(trim((string) ($credentials['bb_path'] ?? '')), '/\\');
        if ($path === '') {
            return 'BellaBuffs folder path is required.';
        }
        if (!is_dir($path)) {
            return 'Folder not found or not accessible: ' . $path;
        }
        $membersFile = $path . '/members.txt';
        if (!file_exists($membersFile)) {
            return 'members.txt not found in: ' . $path;
        }
        if (!is_readable($membersFile)) {
            return 'members.txt is not readable (check file permissions).';
        }
        return null;
    }

    /**
     * BellaBuffs has no SQL source database.
     * The controller bypasses this method for this source.
     */
    public function openConnection(array $credentials): PDO
    {
        throw new ImportFailure(
            'BellaBuffs imports are file-based and do not open a source database.'
        );
    }

    /**
     * Always returns 'bellabuffs_flatfile'. The PDO argument is ignored.
     */
    public function detectSchema(PDO $source): string
    {
        return 'bellabuffs_flatfile';
    }

    // -----------------------------------------------------------------------
    // Preview
    // -----------------------------------------------------------------------

    /**
     * Reads the BellaBuffs flat files and returns counts.
     *
     * BellaBuffs has no foreign source database — $source and $target are both
     * Luster's own PDO. The controller passes the target for both arguments.
     */
    public function preview(PDO $source, PDO $target, ImportOptions $options): ImportPreview
    {
        $targetPdo = $target;
        $rows      = [];

        if ($options->bbTargetListingId <= 0) {
            return new ImportPreview(
                [['type' => 'Members', 'found' => 0, 'import' => 0, 'skip' => 0,
                  'warnings' => ['No target listing selected.']]],
                'bellabuffs_flatfile',
                false
            );
        }

        try {
            [$fanlistingId, $dbtable] = $this->resolveTargetListing($targetPdo, $options->bbTargetListingId);
        } catch (RuntimeException $e) {
            return new ImportPreview(
                [['type' => 'Members', 'found' => 0, 'import' => 0, 'skip' => 0,
                  'warnings' => [ImportError::message($e)]]],
                'bellabuffs_flatfile',
                false
            );
        }

        // --- Approved members
        if ($options->bbImportApproved && $options->bbMembersPath !== '') {
            $approved = $this->parseMemberFile($options->bbMembersPath);
            $dupes    = $this->countMemberDupes($targetPdo, $dbtable, $approved);
            $rows[]   = [
                'type'     => 'Members (approved)',
                'found'    => count($approved),
                'import'   => max(0, count($approved) - $dupes),
                'skip'     => $dupes,
                'warnings' => [],
            ];
        }

        // --- Pending members
        if ($options->bbImportPending && $options->bbNewbiesPath !== '') {
            $pending = $this->parseMemberFile($options->bbNewbiesPath);
            $dupes   = $this->countMemberDupes($targetPdo, $dbtable, $pending);
            $rows[]  = [
                'type'     => 'Members (pending)',
                'found'    => count($pending),
                'import'   => max(0, count($pending) - $dupes),
                'skip'     => $dupes,
                'warnings' => [],
            ];
        }

        // --- Affiliates
        if ($options->bbImportAffiliates) {
            $affPath = $options->bbAffiliatesPath;
            if ($affPath !== '' && is_readable($affPath)) {
                $affiliates = $this->parseAffiliateFile($affPath);
                $dupes      = $this->countAffiliateDupes($targetPdo, $fanlistingId, $affiliates);
                $affWarns   = [];
                if ($options->bbButtonsDir === '') {
                    $affWarns[] = 'buttons/ directory not found — affiliate images will not be copied.';
                }
                $rows[] = [
                    'type'     => 'Affiliates',
                    'found'    => count($affiliates),
                    'import'   => max(0, count($affiliates) - $dupes),
                    'skip'     => $dupes,
                    'warnings' => $affWarns,
                ];
            } else {
                $rows[] = [
                    'type'     => 'Affiliates',
                    'found'    => 0,
                    'import'   => 0,
                    'skip'     => 0,
                    'warnings' => ['affiliates.txt not found or not readable.'],
                ];
            }
        }

        // --- Codes / Buttons
        if ($options->bbImportCodes) {
            $btnPath = $options->bbButtonsPath;
            if ($btnPath !== '' && is_readable($btnPath)) {
                $buttons   = $this->parseButtonFile($btnPath);
                $codeWarns = [];
                if ($options->bbButtonsDir === '') {
                    $codeWarns[] = "buttons/ directory not found, and a code can't be imported without its image, so these will be skipped.";
                }
                try {
                    $plan = $this->previewCodes($targetPdo, $fanlistingId, $buttons, $options);
                    array_push($codeWarns, ...$plan['warnings']);
                } catch (\Throwable) {
                    $plan = ['import' => count($buttons), 'skip' => 0];
                    $codeWarns[] = "Couldn't read Luster's existing codes to compare them, so these numbers may be off.";
                }
                $rows[] = [
                    'type'     => 'Codes / Buttons',
                    'found'    => count($buttons),
                    'import'   => $plan['import'],
                    'skip'     => $plan['skip'],
                    'warnings' => $codeWarns,
                ];
            } else {
                $rows[] = [
                    'type'     => 'Codes / Buttons',
                    'found'    => 0,
                    'import'   => 0,
                    'skip'     => 0,
                    'warnings' => ['buttons.txt not found or not readable.'],
                ];
            }
        }

        if (empty($rows)) {
            $rows[] = [
                'type'     => 'Members',
                'found'    => 0,
                'import'   => 0,
                'skip'     => 0,
                'warnings' => ['No data types selected for import.'],
            ];
        }

        return new ImportPreview($rows, 'bellabuffs_flatfile', false);
    }

    // -----------------------------------------------------------------------
    // Run
    // -----------------------------------------------------------------------

    /**
     * Executes the import.
     *
     * IMPORTANT: $source is ignored. $target is the Luster PDO. Both are
     * the same connection, as set by the controller for this source.
     */
    public function run(PDO $source, PDO $target, ImportOptions $options): ImportResult
    {
        $startTime = microtime(true);
        $rows      = [];
        $imageRows = [];
        $this->runLockLost = false;

        // A listing that isn't there (or has no usable member table) refuses with
        // nothing written.
        try {
            [$fanlistingId, $dbtable] = $this->resolveTargetListing($target, $options->bbTargetListingId);
        } catch (ImportFailure $e) {
            throw ImportRefused::from($e);
        }

        $migrator = $options->bbButtonsDir !== ''
            ? new ImageMigrator(dirname(__DIR__, 2) . '/public')
            : null;

        $today = date('Y-m-d');

        // --- Approved members
        if ($options->bbImportApproved && $options->bbMembersPath !== '') {
            $approved = $this->parseMemberFile($options->bbMembersPath);
            $rows[]   = $this->insertMembers($target, $fanlistingId, $dbtable, $approved, 0, $today);
        }

        // --- Pending members
        if ($options->bbImportPending && $options->bbNewbiesPath !== '' && !$this->runLockLost) {
            $pending = $this->parseMemberFile($options->bbNewbiesPath);
            $rows[]  = $this->insertMembers($target, $fanlistingId, $dbtable, $pending, 1, $today);
        }

        // The run lock gone means another import could be writing too, so nothing
        // after it runs, and the results end saying why.
        $stopped = $this->runLockLost;

        // --- Affiliates
        if ($options->bbImportAffiliates && $options->bbAffiliatesPath !== '' && !$stopped) {
            [$affRow, $affImageRow] = $this->insertAffiliates($target, $fanlistingId, $options, $migrator);
            $rows[] = $affRow;
            if ($affImageRow !== []) {
                $imageRows[] = $affImageRow;
            }
        }

        // --- Codes / Buttons
        if ($options->bbImportCodes && $options->bbButtonsPath !== '' && !$stopped) {
            [$codeRow, $codeImageRow] = $this->insertCodes($target, $fanlistingId, $options, $migrator);
            $rows[] = $codeRow;
            if ($codeImageRow !== []) {
                $imageRows[] = $codeImageRow;
            }
        }

        if ($stopped) {
            $rows[] = ['type' => 'Import stopped', 'imported' => 0, 'skipped' => 0, 'warnings' => [],
                       'errors' => [ImportLocks::RUN_LOCK_LOST_MEMBERS], 'skipped_items' => []];
        }

        if (empty($rows)) {
            $rows[] = [
                'type'          => 'Members',
                'imported'      => 0,
                'skipped'       => 0,
                'warnings'      => ['No data types were selected.'],
                'errors'        => [],
                'skipped_items' => [],
            ];
        }

        return new ImportResult(
            $rows,
            $imageRows,
            microtime(true) - $startTime,
            'bellabuffs_flatfile',
            $stopped ? ImportResult::STOPPED : null,
        );
    }

    // -----------------------------------------------------------------------
    // Member insertion
    // -----------------------------------------------------------------------

    /**
     * Adds one file's members to the listing. A BellaBuffs import is Skip only:
     * someone already there is left as they are.
     *
     * Each member is saved holding the address lock for their address in this listing,
     * the one Join and Update take, so a fan joining or updating there at that moment
     * can't cross with the import (ImportLocks::forAddresses(), MemberImportWrite::save()):
     *  - someone already there is left as they are ("Email already exists");
     *  - someone new gets Join's clean start first: what was left at that free address
     *    (an unused reset link, a request that isn't held, the Collective Update link)
     *    is cleared, then they're added;
     *  - a busy address costs that member only (skipped, listed);
     *  - a read or write that fails costs that member only (an error, not added);
     *  - the run lock gone after any attempt, or uncheckable, sets runLockLost and
     *    nothing more is imported.
     * The table is the listing's own, picked on the Options step, so it can have a
     * required text column BellaBuffs knows nothing about: that gets an empty string,
     * as RequiredColumns does for listings. Without the locks, or with them on another
     * connection, no member is imported.
     *
     * @return array{type:string,imported:int,skipped:int,warnings:string[],errors:string[],skipped_items:array<array{label:string,reason:string}>}
     */
    private function insertMembers(
        PDO $pdo, int $fanlistingId, string $dbtable, array $members, int $pending, string $today
    ): array {
        $imported     = 0;
        $skipped      = 0;
        $errors       = [];
        $skippedItems = [];
        $label        = $pending === 0 ? 'Members (approved)' : 'Members (pending)';

        $locks = $this->locks;
        if ($locks === null || !$locks->isOn($pdo)) {
            return self::membersRow($label, 0, 0, [ImportLocks::MEMBERS_NEED_LOCKS], []);
        }
        // The address clean-up asks whether the member table is there, and the answer
        // may have been remembered from earlier in the request.
        $locks->forgetTables();
        $writer = new MemberImportWrite($locks);

        $columns = ['email', 'name', 'url', 'country', 'pending', 'password', 'showemail', 'showurl', 'added'];
        try {
            $required = RequiredColumns::missingFrom($pdo, $dbtable, $columns);
        } catch (\Throwable $e) {
            return self::membersRow($label, 0, 0, ["Member table {$dbtable} couldn't be read, so these members weren't imported: " . ImportError::detail($e)], []);
        }

        foreach ($members as $m) {
            if ($m['email'] === '') {
                $skipped++;
                $skippedItems[] = ['label' => $m['name'] ?: '(blank)', 'reason' => 'Empty email after decoding'];
                continue;
            }

            $insert = [
                'email'     => $m['email'],
                'name'      => $m['name'],
                'url'       => $m['url'],
                'country'   => \Luster\Core\Countries::canonical((string) $m['country']),
                'pending'   => $pending,
                'password'  => '',
                'showemail' => $m['dispemail'] === 'yes' ? 1 : 0,
                'showurl'   => $m['url'] !== '' ? 1 : 0,
                'added'     => $today,
            ];
            foreach ($required as $column) {
                $insert[$column] = '';
            }

            try {
                [$locked, $saved] = $locks->forAddresses(
                    [[$fanlistingId, $m['email']]],
                    static fn(): string => $writer->save($pdo, $dbtable, $fanlistingId, $dbtable, $m['email'], $insert, null),
                );
            } catch (\Throwable $e) {
                // This member wasn't added; the rest go on.
                $errors[] = $m['email'] . ': ' . ImportError::detail($e);
                continue;
            }

            if ($locked === ImportLocks::LOST) {
                $this->runLockLost = true;
                break;
            }
            if ($locked === ImportLocks::BUSY) {
                $skipped++;
                $skippedItems[] = ['label' => $m['email'], 'reason' => ImportLocks::MEMBER_ADDRESS_BUSY];
                continue;
            }
            if ($saved === MemberImportWrite::KEPT) {
                $skipped++;
                $skippedItems[] = ['label' => $m['email'], 'reason' => 'Email already exists'];
                continue;
            }
            $imported++;
        }

        return self::membersRow($label, $imported, $skipped, $errors, $skippedItems);
    }

    /**
     * One members pass's result row.
     *
     * @param string[] $errors
     * @param array<array{label:string,reason:string}> $skippedItems
     * @return array{type:string,imported:int,skipped:int,warnings:string[],errors:string[],skipped_items:array<array{label:string,reason:string}>}
     */
    private static function membersRow(string $label, int $imported, int $skipped, array $errors, array $skippedItems): array
    {
        return [
            'type'          => $label,
            'imported'      => $imported,
            'skipped'       => $skipped,
            'warnings'      => [],
            'errors'        => $errors,
            'skipped_items' => $skippedItems,
        ];
    }

    // -----------------------------------------------------------------------
    // Affiliate insertion
    // -----------------------------------------------------------------------

    /** @return array{array,array} [data row, image row] */
    private function insertAffiliates(
        PDO $pdo, int $fanlistingId, ImportOptions $options, ?ImageMigrator $migrator
    ): array {
        $affiliates   = $this->parseAffiliateFile($options->bbAffiliatesPath);
        $imported     = 0;
        $skipped      = 0;
        $errors       = [];
        $skippedItems = [];
        $imgCopied    = 0;
        $imgFailed    = 0;
        $imgErrors    = [];

        $sortBase = (int) $pdo->query(
            'SELECT COALESCE(MAX(sort_order), 0) FROM lstr_affiliates WHERE fanlisting_id = ' . $fanlistingId
        )->fetchColumn();

        foreach ($affiliates as $aff) {
            try {
                $url = $aff['url'];
                if ($url === '') {
                    $skipped++;
                    $skippedItems[] = ['label' => $aff['sitename'] ?: '(blank)', 'reason' => 'Empty URL'];
                    continue;
                }

                $check = $pdo->prepare(
                    'SELECT id FROM lstr_affiliates WHERE fanlisting_id = :fid AND url = :url'
                );
                $check->execute(['fid' => $fanlistingId, 'url' => $url]);
                if ($check->fetchColumn() !== false) {
                    $skipped++;
                    $skippedItems[] = ['label' => $url, 'reason' => 'URL already exists for this listing'];
                    continue;
                }

                $image = null;
                if ($migrator !== null && $aff['button'] !== '' && $options->bbButtonsDir !== '') {
                    $srcPath = rtrim($options->bbButtonsDir, '/\\') . '/' . $aff['button'];
                    $newName = $migrator->copyFromPath($srcPath, 'affiliates', 'bb_af_');
                    if ($newName !== null) {
                        $image = $newName;
                        $imgCopied++;
                    } else {
                        $imgFailed++;
                        $imgErrors[] = 'Image not copied: ' . $aff['button'];
                    }
                }

                $name = $aff['sitename'] !== '' ? $aff['sitename']
                    : ($aff['affname'] !== '' ? $aff['affname'] : $url);

                $stmt = $pdo->prepare(
                    'INSERT INTO lstr_affiliates (fanlisting_id, name, url, email, image, sort_order)
                     VALUES (:fid, :name, :url, :email, :image, :sort_order)'
                );
                $stmt->execute([
                    'fid'        => $fanlistingId,
                    'name'       => $name,
                    'url'        => $url,
                    'email'      => $aff['email'],
                    'image'      => $image,
                    'sort_order' => ++$sortBase,
                ]);
                $imported++;
            } catch (\Throwable $e) {
                $errors[] = ($aff['url'] ?: '?') . ': ' . ImportError::detail($e);
            }
        }

        $dataRow = [
            'type'          => 'Affiliates',
            'imported'      => $imported,
            'skipped'       => $skipped,
            'warnings'      => [],
            'errors'        => $errors,
            'skipped_items' => $skippedItems,
        ];

        $imgRow = $migrator !== null ? [
            'type'   => 'Images (affiliates)',
            'copied' => $imgCopied,
            'skipped' => $imgFailed,
            'errors' => $imgErrors,
        ] : [];

        return [$dataRow, $imgRow];
    }

    // -----------------------------------------------------------------------
    // Code / Button insertion
    // -----------------------------------------------------------------------

    /** @return array{array,array} [data row, image row] */
    private function insertCodes(
        PDO $pdo, int $fanlistingId, ImportOptions $options, ?ImageMigrator $migrator
    ): array {
        $buttons      = $this->parseButtonFile($options->bbButtonsPath);
        $imported     = 0;
        $skipped      = 0;
        $errors       = [];
        $skippedItems = [];
        $imgCopied    = 0;
        $imgFailed    = 0;
        $imgErrors    = [];
        $sizeCache    = [];
        $donorCache   = [];
        $droppedUrls  = []; // donor websites that aren't http(s), not kept

        // Codes are tracked by their full filename (Migration 104's column). If that can't
        // be checked, the step stops rather than falling back to weaker matching.
        try {
            $hasSourceColumn = $this->codesHaveSourceColumn($pdo);
        } catch (\Throwable $e) {
            return [[
                'type'          => 'Codes / Buttons',
                'imported'      => 0,
                'skipped'       => 0,
                'warnings'      => [],
                'errors'        => ["Couldn't check how Luster keeps track of imported codes, so no codes were imported. " . ImportError::detail($e)],
                'skipped_items' => [],
            ], []];
        }

        $colliding = $this->collidingButtons($buttons);
        // Each size's stored codes, read once when first needed, and kept up to date as
        // this import writes.
        $known = [];

        $sortBase = (int) $pdo->query(
            'SELECT COALESCE(MAX(sort_order), 0) FROM lstr_codes WHERE fanlisting_id = ' . $fanlistingId
        )->fetchColumn();

        foreach ($buttons as $btn) {
            try {
                $origName = $btn['filename'];
                $w        = $btn['width'];
                $h        = $btn['height'];

                if ($origName === '') {
                    $skipped++;
                    $skippedItems[] = ['label' => '(blank)', 'reason' => 'Empty filename'];
                    continue;
                }

                $cantTrack = CodeIdentity::cantTrack($origName, $hasSourceColumn);
                if ($cantTrack !== null) {
                    $skipped++;
                    $skippedItems[] = ['label' => PictureLabel::of($origName), 'reason' => $cantTrack];
                    continue;
                }

                // A code is its source filename and dimensions. A failed read lands in
                // the catch below: it costs this code, and never counts as "not found".
                $dimensions = "{$w}x{$h}";
                $known[$dimensions] ??= $this->codesAtDimensions($pdo, $fanlistingId, $w, $h, $hasSourceColumn);
                $decision = CodeIdentity::decide($origName, $hasSourceColumn, isset($colliding[$dimensions][$origName]), $known[$dimensions]);
                if ($decision['action'] === CodeIdentity::SKIP) {
                    $skipped++;
                    $skippedItems[] = ['label' => PictureLabel::of($origName), 'reason' => (string) $decision['reason']];
                    continue;
                }

                $existingId = $decision['id'];
                if ($existingId !== null && $options->conflictStrategy !== 'overwrite') {
                    $skipped++;
                    $skippedItems[] = ['label' => PictureLabel::of($origName), 'reason' => self::CODE_ALREADY_EXISTS];
                    continue;
                }

                // Image copy — required; skip code if image cannot be copied. Under
                // Overwrite that leaves the code already there as it is.
                $newFilename = null;
                if ($migrator !== null && $options->bbButtonsDir !== '') {
                    $srcPath     = $this->buttonImagePath($options, $origName);
                    $newFilename = $migrator->copyFromPath($srcPath, 'codes', 'bb_code_');
                    if ($newFilename !== null) {
                        $imgCopied++;
                    } else {
                        $imgFailed++;
                        $imgErrors[] = 'Image not copied: ' . PictureLabel::of($origName);
                    }
                }

                if ($newFilename === null) {
                    $skipped++;
                    $skippedItems[] = ['label' => PictureLabel::of($origName), 'reason' => self::CODE_IMAGE_MISSING];
                    continue;
                }

                // Size upsert (cached per WxH)
                $sizeKey = "{$w}x{$h}";
                if (!isset($sizeCache[$sizeKey])) {
                    $sizeCache[$sizeKey] = $this->upsertSize($pdo, $fanlistingId, $w, $h);
                }
                $sizeId = $sizeCache[$sizeKey];

                // Only an http(s) website is kept (WebLink); another is noted for the report.
                if ($btn['donatorUrl'] !== '' && WebLink::http($btn['donatorUrl']) === null) {
                    $droppedUrls[$btn['donatorUrl']] = true;
                    $btn['donatorUrl'] = '';
                }

                // Donor upsert (cached by name||url)
                $donorId = null;
                if ($btn['donated'] && ($btn['donator'] !== '' || $btn['donatorUrl'] !== '')) {
                    $donorKey = $btn['donator'] . '||' . $btn['donatorUrl'];
                    if (!isset($donorCache[$donorKey])) {
                        $donorCache[$donorKey] = $this->upsertDonor(
                            $pdo, $fanlistingId, $btn['donator'], $btn['donatorUrl']
                        );
                    }
                    $donorId = $donorCache[$donorKey];
                }

                $fromFile = [
                    'filename'       => $newFilename,
                    'size_id'        => $sizeId,
                    'donor_id'       => $donorId,
                    'submitter_name' => $btn['donated'] ? $btn['donator'] : null,
                    'submitter_url'  => $btn['donated'] ? $btn['donatorUrl'] : null,
                ];

                if ($existingId !== null) {
                    // Overwrite: what the file says. The name, status and position belong
                    // to the code in Luster, so an admin's changes to those stay.
                    if ($decision['tag']) {
                        $fromFile['import_source_file'] = $origName;
                    }
                    $set = implode(', ', array_map(static fn(string $col): string => "{$col} = :{$col}", array_keys($fromFile)));
                    $pdo->prepare("UPDATE lstr_codes SET {$set} WHERE id = :id")->execute($fromFile + ['id' => $existingId]);
                    if ($decision['tag']) {
                        $known[$dimensions] = CodeIdentity::afterTagging($known[$dimensions], $existingId, $origName);
                    }
                } else {
                    $fields = $fromFile + [
                        'fanlisting_id' => $fanlistingId,
                        'name'          => CodeIdentity::cappedName($origName),
                        'width'         => $w,
                        'height'        => $h,
                        'sort_order'    => ++$sortBase,
                        'status'        => 'approved',
                    ];
                    if ($hasSourceColumn) {
                        $fields['import_source_file'] = $origName;
                    }
                    $cols = implode(', ', array_keys($fields));
                    $vals = implode(', ', array_map(static fn(string $col): string => ':' . $col, array_keys($fields)));
                    $pdo->prepare("INSERT INTO lstr_codes ({$cols}) VALUES ({$vals})")->execute($fields);
                    $known[$dimensions] = CodeIdentity::afterInsert($known[$dimensions], (int) $pdo->lastInsertId(), $origName, $hasSourceColumn);
                }
                $imported++;
            } catch (\Throwable $e) {
                $errors[] = PictureLabel::of($btn['filename'] ?: '?') . ': ' . ImportError::detail($e);
            }
        }

        $dataRow = [
            'type'          => 'Codes / Buttons',
            'imported'      => $imported,
            'skipped'       => $skipped,
            'warnings'      => array_values(array_filter([WebLink::notKept(count($droppedUrls), 'donor website', 'donor websites')])),
            'errors'        => $errors,
            'skipped_items' => $skippedItems,
        ];

        $imgRow = $migrator !== null ? [
            'type'   => 'Images (codes)',
            'copied' => $imgCopied,
            'skipped' => $imgFailed,
            'errors' => $imgErrors,
        ] : [];

        return [$dataRow, $imgRow];
    }

    // -----------------------------------------------------------------------
    // Database helpers
    // -----------------------------------------------------------------------

    /**
     * @return array{int, string} [fanlistingId, dbtable]
     * @throws RuntimeException
     */
    private function resolveTargetListing(PDO $pdo, int $listingId): array
    {
        $stmt = $pdo->prepare('SELECT listingid, dbtable FROM owned WHERE listingid = :id');
        $stmt->execute(['id' => $listingId]);
        $row = $stmt->fetch();

        if (!is_array($row) || !isset($row['dbtable'])) {
            throw new ImportFailure("Listing #{$listingId} not found in `owned` table.");
        }

        $dbtable = (string) $row['dbtable'];
        if (!preg_match('/^[A-Za-z0-9_]+$/', $dbtable)) {
            throw new ImportFailure("Invalid member table name '{$dbtable}' for listing #{$listingId}.");
        }

        // Verify the table exists before writing to it
        try {
            $pdo->query("SELECT 1 FROM `{$dbtable}` LIMIT 1");
        } catch (\Throwable) {
            throw new ImportFailure("Member table `{$dbtable}` does not exist or is not accessible.");
        }

        return [(int) $row['listingid'], $dbtable];
    }

    private function countMemberDupes(PDO $pdo, string $dbtable, array $members): int
    {
        $dupes = 0;
        foreach ($members as $m) {
            if ($m['email'] === '') {
                continue;
            }
            $stmt = $pdo->prepare("SELECT COUNT(*) FROM `{$dbtable}` WHERE email = :email");
            $stmt->execute(['email' => $m['email']]);
            if ((int) $stmt->fetchColumn() > 0) {
                $dupes++;
            }
        }
        return $dupes;
    }

    private function countAffiliateDupes(PDO $pdo, int $fanlistingId, array $affiliates): int
    {
        $dupes = 0;
        foreach ($affiliates as $aff) {
            if ($aff['url'] === '') {
                continue;
            }
            $stmt = $pdo->prepare(
                'SELECT COUNT(*) FROM lstr_affiliates WHERE fanlisting_id = :fid AND url = :url'
            );
            $stmt->execute(['fid' => $fanlistingId, 'url' => $aff['url']]);
            if ((int) $stmt->fetchColumn() > 0) {
                $dupes++;
            }
        }
        return $dupes;
    }

    /**
     * What insertCodes() will do with these buttons, walking them the same way but
     * writing nothing and copying nothing. What an earlier button would add or tag is
     * tracked as it goes, so a repeated one counts the way the import counts it.
     *
     * @param list<array<string,mixed>> $buttons From parseButtonFile().
     * @return array{import: int, skip: int, warnings: list<string>}
     * @throws \Throwable If Luster's codes can't be read.
     */
    private function previewCodes(PDO $pdo, int $fanlistingId, array $buttons, ImportOptions $options): array
    {
        $hasSourceColumn = $this->codesHaveSourceColumn($pdo);
        $migrator        = $options->bbButtonsDir !== '' ? new ImageMigrator(dirname(__DIR__, 2) . '/public') : null;
        $colliding       = $this->collidingButtons($buttons);

        $known         = [];
        $newId         = 0;
        $import        = 0;
        $skip          = 0;
        $missingImages = 0;
        $warnings      = [];
        foreach ($buttons as $btn) {
            $file = $btn['filename'];
            if ($file === '') {
                $skip++;
                continue;
            }

            $cantTrack = CodeIdentity::cantTrack($file, $hasSourceColumn);
            if ($cantTrack !== null) {
                $skip++;
                $warnings[] = 'Code "' . PictureLabel::of($file) . "\" will be skipped. {$cantTrack}";
                continue;
            }

            $dimensions = "{$btn['width']}x{$btn['height']}";
            $known[$dimensions] ??= $this->codesAtDimensions($pdo, $fanlistingId, $btn['width'], $btn['height'], $hasSourceColumn);
            $decision = CodeIdentity::decide($file, $hasSourceColumn, isset($colliding[$dimensions][$file]), $known[$dimensions]);
            if ($decision['action'] === CodeIdentity::SKIP) {
                $skip++;
                $warnings[] = 'Code "' . PictureLabel::of($file) . "\" will be skipped. {$decision['reason']}";
                continue;
            }
            if ($decision['id'] !== null && $options->conflictStrategy !== 'overwrite') {
                $skip++;
                continue;
            }

            if ($migrator === null) {
                $skip++;
                continue;
            }
            if (!$migrator->canCopyFromPath($this->buttonImagePath($options, $file))) {
                $skip++;
                $missingImages++;
                continue;
            }

            $import++;
            if ($decision['id'] === null) {
                $known[$dimensions] = CodeIdentity::afterInsert($known[$dimensions], --$newId, $file, $hasSourceColumn);
            } elseif ($decision['tag']) {
                $known[$dimensions] = CodeIdentity::afterTagging($known[$dimensions], $decision['id'], $file);
            }
        }

        if ($missingImages > 0) {
            $warnings[] = "{$missingImages} code(s) will be skipped because their image file is missing or isn't an image.";
        }

        return ['import' => $import, 'skip' => $skip, 'warnings' => $warnings];
    }

    /** Where a button's image should be. */
    private function buttonImagePath(ImportOptions $options, string $file): string
    {
        return rtrim($options->bbButtonsDir, '/\\') . '/' . $file;
    }

    /**
     * Which buttons share their first 150 characters with a different one at the same
     * dimensions.
     *
     * @param list<array<string,mixed>> $buttons
     * @return array<string, array<string, true>> [WxH][file] => true
     */
    private function collidingButtons(array $buttons): array
    {
        $files = [];
        foreach ($buttons as $btn) {
            if ($btn['filename'] !== '') {
                $files["{$btn['width']}x{$btn['height']}"][] = $btn['filename'];
            }
        }

        $colliding = [];
        foreach ($files as $dimensions => $names) {
            $colliding[$dimensions] = CodeIdentity::colliding($names);
        }

        return $colliding;
    }

    /**
     * The stored codes at these dimensions.
     *
     * @return list<array{id: int, name: ?string, src: ?string}>
     * @throws \Throwable If they can't be read.
     */
    private function codesAtDimensions(PDO $pdo, int $fanlistingId, int $w, int $h, bool $hasSourceColumn): array
    {
        $columns = $hasSourceColumn ? 'id, name, import_source_file' : 'id, name';
        $stmt    = $pdo->prepare("SELECT {$columns} FROM lstr_codes WHERE fanlisting_id = :fid AND width = :w AND height = :h ORDER BY id");
        $stmt->execute(['fid' => $fanlistingId, 'w' => $w, 'h' => $h]);

        $rows = [];
        foreach ($stmt->fetchAll() as $row) {
            $rows[] = [
                'id'   => (int) $row['id'],
                'name' => $row['name'] !== null ? (string) $row['name'] : null,
                'src'  => isset($row['import_source_file']) ? (string) $row['import_source_file'] : null,
            ];
        }

        return $rows;
    }

    /**
     * Whether lstr_codes has Migration 104's import_source_file column.
     *
     * @throws \Throwable If that can't be checked, which isn't the same as it being missing.
     */
    private function codesHaveSourceColumn(PDO $pdo): bool
    {
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            $stmt = $pdo->query('PRAGMA table_info(`lstr_codes`)');
            if ($stmt === false) {
                throw new ImportFailure("Couldn't read the columns of lstr_codes.");
            }

            return in_array('import_source_file', array_column($stmt->fetchAll(), 'name'), true);
        }

        $stmt = $pdo->prepare(
            "SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'lstr_codes' AND COLUMN_NAME = 'import_source_file'
             LIMIT 1"
        );
        if ($stmt === false || !$stmt->execute()) {
            throw new ImportFailure("Couldn't read the columns of lstr_codes.");
        }

        return $stmt->fetchColumn() !== false;
    }

    private function upsertSize(PDO $pdo, int $fanlistingId, int $w, int $h): int
    {
        $stmt = $pdo->prepare(
            'SELECT id FROM lstr_code_sizes WHERE fanlisting_id = :fid AND width = :w AND height = :h'
        );
        $stmt->execute(['fid' => $fanlistingId, 'w' => $w, 'h' => $h]);
        $id = $stmt->fetchColumn();
        if ($id !== false) {
            return (int) $id;
        }

        $sortMax = (int) $pdo->query(
            "SELECT COALESCE(MAX(sort_order), 0) FROM lstr_code_sizes WHERE fanlisting_id = {$fanlistingId}"
        )->fetchColumn();

        $ins = $pdo->prepare(
            'INSERT INTO lstr_code_sizes (fanlisting_id, label, width, height, sort_order)
             VALUES (:fid, :label, :w, :h, :sort)'
        );
        $ins->execute([
            'fid'   => $fanlistingId,
            'label' => "{$w}x{$h}",
            'w'     => $w,
            'h'     => $h,
            'sort'  => $sortMax + 1,
        ]);
        return (int) $pdo->lastInsertId();
    }

    private function upsertDonor(PDO $pdo, int $fanlistingId, string $name, string $url): int
    {
        $stmt = $pdo->prepare(
            'SELECT id FROM lstr_code_donors WHERE fanlisting_id = :fid AND name = :name'
        );
        $stmt->execute(['fid' => $fanlistingId, 'name' => $name]);
        $id = $stmt->fetchColumn();
        if ($id !== false) {
            return (int) $id;
        }

        $ins = $pdo->prepare(
            'INSERT INTO lstr_code_donors (fanlisting_id, name, url) VALUES (:fid, :name, :url)'
        );
        $ins->execute(['fid' => $fanlistingId, 'name' => $name, 'url' => $url]);
        return (int) $pdo->lastInsertId();
    }

    // -----------------------------------------------------------------------
    // Parsers
    // -----------------------------------------------------------------------

    /**
     * @return list<array{name:string,email:string,dispemail:string,url:string,country:string,fave:string}>
     */
    private function parseMemberFile(string $path): array
    {
        if (!is_readable($path)) {
            return [];
        }
        $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines === false || empty($lines)) {
            return [];
        }

        $rows = [];
        foreach ($lines as $line) {
            $parsed = $this->parseMemberLine($line);
            if ($parsed !== null) {
                $rows[] = $parsed;
            }
        }
        return $rows;
    }

    /**
     * @return array{name:string,email:string,dispemail:string,url:string,country:string,fave:string}|null
     */
    private function parseMemberLine(string $line): ?array
    {
        $line = trim($line);
        if ($line === '') {
            return null;
        }

        // BellaBuffs splits on comma but stores pipe-escaped commas inside fields.
        // preg_split('/,(?! )/' mirrors BellaBuffs's own join.php parsing.
        $parts = preg_split('/,(?! )/', $line);
        if (!is_array($parts) || count($parts) < 2) {
            return null;
        }

        if ($this->looksCanonical($parts)) {
            return [
                'name'      => self::decodeText($parts[0] ?? ''),
                'email'     => self::decodeEmail($parts[1] ?? ''),
                'dispemail' => strtolower(trim($parts[2] ?? '')) === 'yes' ? 'yes' : 'no',
                'url'       => self::normalizeUrl($parts[3] ?? ''),
                'country'   => self::decodeText($parts[4] ?? ''),
                'fave'      => self::decodeText($parts[5] ?? ''),
            ];
        }

        return $this->parseMemberLineFallback($parts);
    }

    /**
     * Canonical check: column 2 is dispemail (yes/no/blank) and at least 5 fields.
     */
    private function looksCanonical(array $parts): bool
    {
        if (count($parts) < 5) {
            return false;
        }
        return in_array(strtolower(trim($parts[2] ?? '')), ['yes', 'no', ''], true);
    }

    /**
     * Fallback parser for non-canonical BellaBuffs files.
     * Detects the URL column by scanning for the first URL-like value at column ≥ 2
     * (skipping cells that look like a dispemail yes/no value).
     * Country is taken from the column immediately after the URL column.
     */
    private function parseMemberLineFallback(array $parts): ?array
    {
        if (count($parts) < 2) {
            return null;
        }

        $urlCol = count($parts) >= 3 ? 2 : count($parts) - 1;
        foreach ($parts as $i => $val) {
            if ($i < 2) {
                continue;
            }
            $val = trim($val);
            if ($val === 'yes' || $val === 'no') {
                continue;
            }
            if (preg_match('#^https?://#i', $val) || preg_match('#^www\.#i', $val)) {
                $urlCol = $i;
                break;
            }
        }

        return [
            'name'      => self::decodeText($parts[0] ?? ''),
            'email'     => self::decodeEmail($parts[1] ?? ''),
            'dispemail' => 'no',
            'url'       => self::normalizeUrl($parts[$urlCol] ?? ''),
            'country'   => self::decodeText($parts[$urlCol + 1] ?? ''),
            'fave'      => '',
        ];
    }

    /**
     * @return list<array{button:string,affname:string,email:string,url:string,sitename:string}>
     */
    private function parseAffiliateFile(string $path): array
    {
        if (!is_readable($path)) {
            return [];
        }
        $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines === false) {
            return [];
        }

        $rows = [];
        foreach ($lines as $line) {
            $line  = trim($line);
            $parts = explode(',', $line);
            if (count($parts) < 4) {
                continue;
            }
            $rows[] = [
                'button'   => trim($parts[0]),
                'affname'  => self::decodeText($parts[1] ?? ''),
                'email'    => self::decodeEmail($parts[2] ?? ''),
                'url'      => trim($parts[3] ?? ''),
                'sitename' => self::decodeText($parts[4] ?? ''),
            ];
        }
        return $rows;
    }

    /**
     * @return list<array{filename:string,width:int,height:int,donated:bool,donator:string,donatorUrl:string}>
     */
    private function parseButtonFile(string $path): array
    {
        if (!is_readable($path)) {
            return [];
        }
        $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines === false) {
            return [];
        }

        $rows = [];
        foreach ($lines as $line) {
            $line  = trim($line);
            $parts = explode(',', $line);
            if (count($parts) < 3) {
                continue;
            }
            $rows[] = [
                'filename'   => trim($parts[0]),
                'width'      => max(0, (int) trim($parts[1] ?? '0')),
                'height'     => max(0, (int) trim($parts[2] ?? '0')),
                'donated'    => strtolower(trim($parts[3] ?? '')) === 'yes',
                'donator'    => self::decodeText($parts[4] ?? ''),
                'donatorUrl' => trim($parts[5] ?? ''),
            ];
        }
        return $rows;
    }

    // -----------------------------------------------------------------------
    // Static decoding helpers (public so tests can call them directly)
    // -----------------------------------------------------------------------

    public static function decodeEmail(string $e): string
    {
        return str_ireplace(self::EMAIL_SEARCH, self::EMAIL_REPLACE, trim($e));
    }

    public static function decodeText(string $t): string
    {
        $t = trim($t);
        $t = stripslashes($t);
        $t = html_entity_decode($t, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $t = str_replace('|', ',', $t);
        return $t;
    }

    public static function normalizeUrl(string $u): string
    {
        $u = trim($u);
        if (in_array($u, ['', 'http://', 'https://'], true)) {
            return '';
        }
        return $u;
    }
}
