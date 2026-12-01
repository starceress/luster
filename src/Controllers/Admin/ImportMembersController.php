<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Targeted member-only import wizard. Accepts an uploaded SQL dump containing a
 single member table (Enthusiast or Listing Admin format), loads it into a
 temporary table, lets the admin select the target listing, previews the row
 counts and column mapping, then merges the members into the listing's member
 table. Separate from the main import wizard, which handles full-database
 migrations.
*/

declare(strict_types=1);

namespace Luster\Controllers\Admin;

use Luster\Core\Application;
use Luster\Core\Database;
use Luster\Core\Request;
use Luster\Core\Response;
use Luster\Import\MemberFileImport;
use Luster\Import\SqlDumpLoader;
use Luster\Models\Listing;
use Luster\Repositories\ActivityRepo;
use Luster\Repositories\FieldRepo;
use Luster\Repositories\ListingRepo;
use Luster\Repositories\MemberRepo;
use Luster\Support\MemberStorageUnavailable;

/**
 * Standalone member-only import wizard.
 *
 * Accepts an uploaded SQL dump containing a single member table (Enthusiast or
 * Listing Admin format), loads it into temporary prefixed tables, auto-detects
 * the column mapping, shows a preview with row counts and a sample, then adds
 * the members to the selected listing's member table through MemberFileImport,
 * on either member-table layout. A member already in the listing is skipped, not
 * overwritten. Separate from the full import wizard; does not touch listings,
 * categories, or any other data type.
 */
final class ImportMembersController
{
    private const SESS_LISTING_ID  = 'lstr_imembers_listing_id';
    private const SESS_TEMP_TABLES = 'lstr_imembers_temp_tables';
    private const SESS_TEMP_PREFIX = 'lstr_imembers_temp_prefix';
    private const SESS_FORMAT      = 'lstr_imembers_format';
    private const SESS_MAPPING     = 'lstr_imembers_mapping';
    private const SESS_COUNTS      = 'lstr_imembers_counts';
    private const SESS_SAMPLES     = 'lstr_imembers_samples';
    private const SESS_RESULT      = 'lstr_imembers_result';
    /** The file's member tables: name => format and row count. */
    private const SESS_TABLES      = 'lstr_imembers_tables';
    /** Listing Admin listing number => its members, for the chosen table. */
    private const SESS_LISTINGS    = 'lstr_imembers_listings';
    private const SESS_REFUSED     = 'lstr_imembers_refused';

    public function __construct(private readonly Application $app) {}

    // -----------------------------------------------------------------------
    // GET /admin/import-members
    // -----------------------------------------------------------------------

    /**
     * Renders the landing page where the admin selects a target listing and uploads the SQL file.
     *
     * Only listings with a configured dbprefix (i.e., an actual member table) appear
     * in the selector. Flash errors from a failed upload step are consumed here.
     */
    public function landing(Request $request, array $params): Response
    {
        $db          = $this->app->getDatabase();
        $config      = $this->app->getConfig();
        $session     = $this->app->getSession();
        $listingRepo = new ListingRepo($db, $config);
        $memberRepo  = new MemberRepo($db, $config);
        $listings    = array_filter($listingRepo->getAll(), static fn($l) => $memberRepo->hasTable($l->dbprefix));

        $error = (string) $session->get('lstr_flash_error', '');
        $session->remove('lstr_flash_error');

        return $this->layout('admin/import/import-members/index.php', 'Import Members', [
            'listings' => array_values($listings),
            'error'    => $error,
        ]);
    }

    // -----------------------------------------------------------------------
    // POST /admin/import-members/upload
    // -----------------------------------------------------------------------

    /**
     * Processes the uploaded SQL file and stores metadata for the preview step.
     *
     * Validates the listing selection and the uploaded .sql file (max 10 MB).
     * Loads the SQL into temporary tables via SqlDumpLoader, then auto-detects
     * which table is the member table and what column-name format it uses
     * (Enthusiast: email/name/country/...; Listing Admin: mEmail/mName/mCountry/...).
     * Stores counts, sample rows, and the column mapping in session for the preview
     * page, then redirects to /admin/import-members/preview.
     */
    public function upload(Request $request, array $params): Response
    {
        $this->app->getCSRF()->validate($request->post('_csrf', ''));

        $session     = $this->app->getSession();
        $db          = $this->app->getDatabase();
        $config      = $this->app->getConfig();
        $listingRepo = new ListingRepo($db, $config);
        $baseUrl     = $this->app->getBaseUrl();

        $listingId = (int) $request->post('listing_id', 0);
        $listing   = $listingId > 0 ? $listingRepo->getById($listingId) : null;

        if ($listing === null || !(new MemberRepo($db, $config))->hasTable($listing->dbprefix)) {
            $session->set('lstr_flash_error', 'Please select a valid listing with a member table.');
            return Response::redirect($baseUrl . '/admin/import-members');
        }

        $file = $_FILES['sql_file'] ?? null;
        if (
            $file === null
            || !isset($file['tmp_name'], $file['error'])
            || $file['error'] !== UPLOAD_ERR_OK
            || !is_uploaded_file($file['tmp_name'])
        ) {
            $session->set('lstr_flash_error', 'No file was uploaded or upload failed.');
            return Response::redirect($baseUrl . '/admin/import-members');
        }

        $name = (string) ($file['name'] ?? '');
        if (!str_ends_with(strtolower($name), '.sql')) {
            $session->set('lstr_flash_error', 'Only .sql files are accepted.');
            return Response::redirect($baseUrl . '/admin/import-members');
        }

        if (($file['size'] ?? 0) > 10 * 1024 * 1024) {
            $session->set('lstr_flash_error', 'File must be 10 MB or smaller.');
            return Response::redirect($baseUrl . '/admin/import-members');
        }

        $pdo = $db->pdo();

        // Clean up any previous temp tables from this session
        $this->cleanupSession($session, $pdo);

        $tempPrefix = 'lstr_im_' . bin2hex(random_bytes(4)) . '_';
        $loader     = new SqlDumpLoader();

        try {
            $createdTables = $loader->load($file['tmp_name'], $pdo, $tempPrefix);
        } catch (\RuntimeException $e) {
            $session->set('lstr_flash_error', 'SQL load error: ' . $e->getMessage());
            return Response::redirect($baseUrl . '/admin/import-members');
        }

        if (empty($createdTables)) {
            $session->set('lstr_flash_error', 'No tables were found in the SQL dump.');
            return Response::redirect($baseUrl . '/admin/import-members');
        }

        $candidates = $this->detectMembersTables($db, $tempPrefix, $createdTables);

        if ($candidates === []) {
            $loader->cleanup($createdTables, $tempPrefix, $pdo);
            $session->set('lstr_flash_error', 'Could not find a recognisable member table. Expected columns: email + name (Enthusiast) or mEmail + mName (Listing Admin).');
            return Response::redirect($baseUrl . '/admin/import-members');
        }

        // A file can hold more than one table that looks like members (a KIM table has an
        // email and a name too). The likeliest is used first and the preview lets the
        // owner pick another; with one, there's nothing to pick.
        // PHP turns an all-digit table name (`123`) into a number when it's an array key,
        // so the names go back to strings here.
        $memberTable = MemberFileImport::likeliestMembersTable(array_map('strval', array_keys($candidates)));
        $choices     = [];
        foreach ($candidates as $table => $detected) {
            $choices[$table] = [
                'format' => $detected['format'],
                'total'  => $this->countRows($pdo, $db->validatePrefix($tempPrefix . $table), $detected['status'])['total'],
            ];
        }

        $session->set(self::SESS_LISTING_ID,  $listingId);
        $session->set(self::SESS_TEMP_TABLES, $createdTables);
        $session->set(self::SESS_TEMP_PREFIX, $tempPrefix);
        $session->set(self::SESS_TABLES,      $choices);
        // Rows anywhere in the file the loader couldn't put in, which the preview mentions
        // so they aren't lost without a word.
        $session->set(self::SESS_REFUSED,     $loader->refusedRows());
        $this->useTable($memberTable, $candidates[$memberTable], null);

        return Response::redirect($baseUrl . '/admin/import-members/preview');
    }

    // -----------------------------------------------------------------------
    // POST /admin/import-members/choose
    // -----------------------------------------------------------------------

    /**
     * The preview's choices: which of the file's member tables to bring in, and, for
     * Listing Admin's central members table, which of its listings' members. Each is
     * checked against what the upload found (a table from this file, a listing number
     * that's in that table), then the preview's counts and sample rows are worked out
     * again for it. Nothing is imported here.
     */
    public function choose(Request $request, array $params): Response
    {
        $session = $this->app->getSession();
        $baseUrl = $this->app->getBaseUrl();
        $mapping = (array) $session->get(self::SESS_MAPPING, []);
        $choices = (array) $session->get(self::SESS_TABLES, []);
        $prefix  = (string) $session->get(self::SESS_TEMP_PREFIX, '');

        if ((int) $session->get(self::SESS_LISTING_ID, 0) === 0 || $prefix === '' || !isset($mapping['table'])) {
            $session->set('lstr_flash_error', 'Session expired. Please restart the import.');
            return Response::redirect($baseUrl . '/admin/import-members');
        }

        $table = (string) $request->post('table', (string) $mapping['table']);
        if (!isset($choices[$table])) {
            $table = (string) $mapping['table'];
        }

        $db = $this->app->getDatabase();
        try {
            $detected = MemberFileImport::detect(array_column($db->tableColumns($prefix . $table), 'name'));
        } catch (\RuntimeException | \InvalidArgumentException) {
            $detected = null;
        }
        if ($detected === null) {
            $session->set('lstr_flash_error', "Couldn't read that table from your file. Please restart the import.");
            return Response::redirect($baseUrl . '/admin/import-members');
        }

        // A listing number only counts for the table it came from: changing the table
        // starts that choice again.
        $posted  = trim((string) $request->post('la_listing', ''));
        $listing = $table === (string) $mapping['table'] && preg_match('/^-?\d+$/', $posted) ? (int) $posted : null;

        $this->useTable($table, $detected, $listing);

        return Response::redirect($baseUrl . '/admin/import-members/preview');
    }

    // -----------------------------------------------------------------------
    // GET /admin/import-members/preview
    // -----------------------------------------------------------------------

    /**
     * Renders the preview page showing detected format, column mapping, row counts, and sample rows.
     *
     * All data is read from session (stored by the upload step). If no session state
     * exists (e.g. the admin navigated here directly), redirects to the landing page.
     */
    public function preview(Request $request, array $params): Response
    {
        $session   = $this->app->getSession();
        $listingId = (int) $session->get(self::SESS_LISTING_ID, 0);

        if ($listingId === 0) {
            return Response::redirect($this->app->getBaseUrl() . '/admin/import-members');
        }

        $db          = $this->app->getDatabase();
        $config      = $this->app->getConfig();
        $listingRepo = new ListingRepo($db, $config);
        $listing     = $listingRepo->getById($listingId);

        if ($listing === null) {
            return Response::redirect($this->app->getBaseUrl() . '/admin/import-members');
        }

        $mapping   = (array) $session->get(self::SESS_MAPPING, []);
        $memberRepo = new MemberRepo($db, $config);
        $error      = (string) $session->get('lstr_flash_error', '');
        $session->remove('lstr_flash_error');

        // The preview's list of extra fields is worked out the way run() will, so what
        // it shows is what happens. A read that fails just leaves the list out.
        $fieldPlan = null;
        if (isset($mapping['columns'], $mapping['table'])) {
            try {
                $fieldPlan = $this->fieldPlan($listing, $mapping, (string) $session->get(self::SESS_TEMP_PREFIX, ''));
            } catch (\RuntimeException | \InvalidArgumentException $e) {
                error_log('[Luster] Import Members: working out the fields for listing #' . $listingId . ' failed: ' . $e->getMessage());
            }
        }

        $laListings = (array) $session->get(self::SESS_LISTINGS, []);

        return $this->layout('admin/import/import-members/preview.php', 'Import Members — Preview', [
            'listing'      => $listing,
            'member_table' => $memberRepo->tableNameFor($listing->dbprefix),
            'has_rejected_tab' => $memberRepo->supportsRejectedState(),
            'format'       => (string) $session->get(self::SESS_FORMAT, 'unknown'),
            'mapping'      => $mapping,
            'field_plan'   => $fieldPlan,
            'counts'       => (array)  $session->get(self::SESS_COUNTS,  []),
            'samples'      => (array)  $session->get(self::SESS_SAMPLES, []),
            // The choices (choose()): a table, when the file has more than one, and a
            // Listing Admin listing, when the table holds more than one listing's members.
            'file_tables'  => (array)  $session->get(self::SESS_TABLES,  []),
            'la_listings'  => $laListings,
            'needs_listing' => count($laListings) > 1 && ($mapping['listing'] ?? null) === null,
            'listings_unread' => !empty($mapping['listings_unread']),
            // The Import form says which upload it was drawn for (run(): formMatches()).
            'upload'       => (string) $session->get(self::SESS_TEMP_PREFIX, ''),
            'error'        => $error,
        ]);
    }

    // -----------------------------------------------------------------------
    // POST /admin/import-members/run
    // -----------------------------------------------------------------------

    /**
     * Executes the member merge and redirects to the result page.
     *
     * Reads all rows from the detected temp table and hands them to
     * MemberFileImport::run(), which writes each one to the listing's own member
     * table and status columns (either layout), skipping an address already there.
     * The temp table's name is checked with validatePrefix() before it goes in SQL.
     * Temp tables are dropped in a finally block. Logs the outcome to
     * lstr_activity_log and stores a result summary in session for the result page.
     */
    public function run(Request $request, array $params): Response
    {
        $this->app->getCSRF()->validate($request->post('_csrf', ''));

        $session   = $this->app->getSession();
        $baseUrl   = $this->app->getBaseUrl();
        $listingId = (int) $session->get(self::SESS_LISTING_ID, 0);

        if ($listingId === 0) {
            return Response::redirect($baseUrl . '/admin/import-members');
        }

        $db          = $this->app->getDatabase();
        $config      = $this->app->getConfig();
        $listingRepo = new ListingRepo($db, $config);
        $listing     = $listingRepo->getById($listingId);

        if ($listing === null || !(new MemberRepo($db, $config))->hasTable($listing->dbprefix)) {
            $session->set('lstr_flash_error', 'Listing not found or has no member table.');
            return Response::redirect($baseUrl . '/admin/import-members');
        }

        $pdo        = $db->pdo();
        $tempPrefix = (string) $session->get(self::SESS_TEMP_PREFIX, '');
        $mapping    = (array)  $session->get(self::SESS_MAPPING, []);
        $tempTables = (array)  $session->get(self::SESS_TEMP_TABLES, []);

        // Mappings saved before this version had no 'columns': start again.
        if ($tempPrefix === '' || !isset($mapping['columns'], $mapping['table']) || !is_array($mapping['columns'])) {
            $session->set('lstr_flash_error', 'Session expired. Please restart the import.');
            return Response::redirect($baseUrl . '/admin/import-members');
        }

        // The form says which upload, table and listing its preview showed. If any of them
        // has changed since (another tab picked something else, or uploaded another file),
        // nothing is imported: the preview is drawn again for what would be imported now.
        // A session from before these choices has no table list and no form fields to match.
        if ($session->get(self::SESS_TABLES) !== null && !$this->formMatches($request, $tempPrefix, $mapping)) {
            $session->set('lstr_flash_error', 'That page was out of date: what you see now is what would be imported. Check it, then press Import again.');
            return Response::redirect($baseUrl . '/admin/import-members/preview');
        }

        // A Listing Admin central table holds every listing's members: without a choice,
        // they'd all go into this one listing. Nor can anything come in while it's unknown
        // how many listings the table holds.
        if (!empty($mapping['listings_unread'])) {
            $session->set('lstr_flash_error', 'Luster couldn\'t read which Listing Admin listings your file\'s members belong to, so nothing was imported. Please start the import again.');
            return Response::redirect($baseUrl . '/admin/import-members/preview');
        }
        if (count((array) $session->get(self::SESS_LISTINGS, [])) > 1 && ($mapping['listing'] ?? null) === null) {
            $session->set('lstr_flash_error', 'Your file has members for more than one Listing Admin listing. Pick which listing\'s members to bring over first.');
            return Response::redirect($baseUrl . '/admin/import-members/preview');
        }

        $memberTable = (string) $mapping['table'];
        $sourceTable = $db->validatePrefix($tempPrefix . $memberTable);
        $where       = $this->listingWhere(
            isset($mapping['listing_column']) ? (string) $mapping['listing_column'] : null,
            isset($mapping['listing']) ? (int) $mapping['listing'] : null,
        );

        try {
            $fieldPlan = $this->fieldPlan($listing, $mapping, $tempPrefix);
            $stmt      = $pdo->prepare("SELECT * FROM `{$sourceTable}`{$where[0]}");
            $stmt->execute($where[1]);
            $rows      = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        } catch (\RuntimeException | \InvalidArgumentException $e) {
            (new SqlDumpLoader())->cleanup($tempTables, $tempPrefix, $pdo);
            $this->clearImportSession($session);
            error_log('[Luster] Import Members: reading for listing #' . $listingId . ' failed: ' . $e->getMessage());
            $session->set('lstr_flash_error', "Couldn't read your file's member table or this listing's member table, so nothing was imported.");
            return Response::redirect($baseUrl . '/admin/import-members');
        }

        $import = new MemberFileImport($db, $config, $this->app->getMemberAddressLock());
        try {
            $counts = $import->run(
                $listing,
                ['columns' => $mapping['columns'], 'status' => $mapping['status'] ?? null],
                $fieldPlan['fields'],
                $rows,
            );
        } catch (\RuntimeException $e) {
            // Thrown before any member is saved: no member table, or its columns
            // couldn't be read.
            $this->clearImportSession($session);
            error_log('[Luster] Import Members: listing #' . $listingId . ' failed: ' . $e->getMessage());
            $session->set('lstr_flash_error', $e instanceof MemberStorageUnavailable
                ? MemberStorageUnavailable::refusal($e->table)
                : "Couldn't read this listing's member table, so nothing was imported.");
            return Response::redirect($baseUrl . '/admin/import-members');
        } finally {
            (new SqlDumpLoader())->cleanup($tempTables, $tempPrefix, $pdo);
        }

        $skipped = $counts['existing'] + $counts['no_email'] + $counts['rejected'] + $counts['busy'] + $counts['failed'];

        $activityRepo = new ActivityRepo($db);
        $adminUserId  = (int) $session->get('lstr_admin_id', 0) ?: null;
        $activityRepo->log(
            $adminUserId,
            'import_members',
            "Imported {$counts['imported']} members (skipped {$skipped}) into listing #{$listingId}: {$listing->title}",
            $request->ip()
        );

        $this->clearImportSession($session);

        $session->set(self::SESS_RESULT, [
            'listing_id'    => $listingId,
            'listing_title' => $listing->title,
            'skipped'       => $skipped,
        ] + $counts);

        return Response::redirect($baseUrl . '/admin/import-members/result');
    }

    // -----------------------------------------------------------------------
    // GET /admin/import-members/result
    // -----------------------------------------------------------------------

    /**
     * Renders the result page with imported and skipped member counts.
     *
     * Reads the result array from session (stored by run()) and consumes it.
     * Redirects to the landing page if no result is present.
     */
    public function result(Request $request, array $params): Response
    {
        $session = $this->app->getSession();
        $result  = (array) $session->get(self::SESS_RESULT, []);
        $session->remove(self::SESS_RESULT);

        if (empty($result)) {
            return Response::redirect($this->app->getBaseUrl() . '/admin/import-members');
        }

        return $this->layout('admin/import/import-members/result.php', 'Import Members — Done', [
            'result' => $result,
        ]);
    }

    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

    /**
     * Every loaded table that's a member table (MemberFileImport::detect()), in the
     * file's order.
     *
     * @param  string[] $tables Original table names (without prefix)
     * @return array<string, array{format: string, columns: array<string, string>, status: ?array, listing_column: ?string}>
     *         The table's original name => what detect() found.
     */
    private function detectMembersTables(Database $db, string $tempPrefix, array $tables): array
    {
        $found = [];
        foreach ($tables as $tbl) {
            try {
                $columns = array_column($db->tableColumns($tempPrefix . $tbl), 'name');
            } catch (\RuntimeException | \InvalidArgumentException) {
                continue;
            }

            $detected = MemberFileImport::detect($columns);
            if ($detected !== null) {
                $found[(string) $tbl] = $detected;
            }
        }

        return $found;
    }

    /**
     * Puts one of the file's member tables in the session for the preview and the run:
     * what it holds, which Listing Admin listings it has members for, the chosen one
     * ($listingChoice, kept only when it's one of them), and the counts and sample rows
     * for exactly the rows that would be imported.
     *
     * A table with members for only one listing (or no fNiq column) needs no choice: all
     * its rows come over. One with members for two or more has no choice made until the
     * owner picks, and run() refuses until then.
     *
     * @param array{format: string, columns: array<string, string>, status: ?array, listing_column: ?string} $detected
     */
    private function useTable(string $table, array $detected, ?int $listingChoice): void
    {
        $session   = $this->app->getSession();
        $db        = $this->app->getDatabase();
        $pdo       = $db->pdo();
        $fullTable = $db->validatePrefix((string) $session->get(self::SESS_TEMP_PREFIX, '') . $table);
        $column    = $detected['listing_column'] ?? null;

        // A count that fails can't say how many listings the table holds, so nothing may
        // be imported from it: every listing's members could go into this one.
        $listings = $this->listingCounts($pdo, $fullTable, $column);
        $unread   = $listings === null;
        $listings ??= [];
        $chosen   = count($listings) > 1 && $listingChoice !== null && isset($listings[$listingChoice]) ? $listingChoice : null;
        $where    = $this->listingWhere($column, $chosen);

        $samples = [];
        try {
            $stmt = $pdo->prepare("SELECT * FROM `{$fullTable}`{$where[0]} LIMIT 5");
            $stmt->execute($where[1]);
            $samples = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        } catch (\PDOException) {
        }

        $session->set(self::SESS_FORMAT,   $detected['format']);
        $session->set(self::SESS_MAPPING,  [
            'table'          => $table,
            'columns'        => $detected['columns'],
            'status'         => $detected['status'],
            'listing_column' => $column,
            'listing'        => $chosen,
            'listings_unread' => $unread,
        ]);
        $session->set(self::SESS_LISTINGS, $listings);
        $session->set(self::SESS_COUNTS,   $this->countRows($pdo, $fullTable, $detected['status'], $where)
            + ['refused' => (int) $session->get(self::SESS_REFUSED, 0)]);
        $session->set(self::SESS_SAMPLES,  $samples);
    }

    /**
     * How many members the table has for each Listing Admin listing (its fNiq column), in
     * listing number order. Empty without that column. Null when it can't be read (or the
     * column name isn't letters only): then nothing can be imported from the table.
     *
     * @return array<int, int>|null listing number => members
     */
    private function listingCounts(\PDO $pdo, string $fullTable, ?string $column): ?array
    {
        if ($column === null) {
            return [];
        }
        // detect() only returns its own column names, in the file's capitals: letters only.
        if (!preg_match('/^[a-zA-Z]+$/', $column)) {
            return null;
        }

        $counts = [];
        try {
            $stmt = $pdo->query("SELECT `{$column}` AS l, COUNT(*) AS n FROM `{$fullTable}` GROUP BY `{$column}` ORDER BY `{$column}`");
            foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                $counts[(int) $row['l']] = ($counts[(int) $row['l']] ?? 0) + (int) $row['n'];
            }
        } catch (\PDOException) {
            return null;
        }

        return $counts;
    }

    /**
     * Whether the Import form was drawn for what the session holds now: the same upload
     * (its temporary tables' prefix, new for every upload), the same table and the same
     * Listing Admin listing (none as ''). The preview puts all three in the form.
     *
     * @param array<string, mixed> $mapping
     */
    private function formMatches(Request $request, string $tempPrefix, array $mapping): bool
    {
        $listing = isset($mapping['listing']) ? (string) (int) $mapping['listing'] : '';

        return hash_equals($tempPrefix, (string) $request->post('upload', ''))
            && (string) $request->post('table', "\0") === (string) ($mapping['table'] ?? '')
            && (string) $request->post('la_listing', "\0") === $listing;
    }

    /**
     * The WHERE that keeps only the chosen listing's members, as [SQL, bound values]:
     * nothing when there's no choice to apply.
     *
     * @return array{0: string, 1: array<string, int>}
     */
    private function listingWhere(?string $column, ?int $chosen): array
    {
        if ($column === null || $chosen === null || !preg_match('/^[a-zA-Z]+$/', $column)) {
            return ['', []];
        }

        return [" WHERE `{$column}` = :la_listing", ['la_listing' => $chosen]];
    }

    /**
     * The preview's counts: every row, and how many are approved, pending and rejected,
     * of the rows $where keeps (listingWhere()). A failed status count leaves the total
     * standing (it used to zero both).
     *
     * @param array{column: string, means: string}|null $status
     * @param array{0: string, 1: array<string, int>}    $where
     * @return array{total: int, approved: int, pending: int, rejected: int}
     */
    private function countRows(\PDO $pdo, string $fullTable, ?array $status, array $where = ['', []]): array
    {
        $counts = ['total' => 0, 'approved' => 0, 'pending' => 0, 'rejected' => 0];
        try {
            $stmt = $pdo->prepare("SELECT COUNT(*) FROM `{$fullTable}`{$where[0]}");
            $stmt->execute($where[1]);
            $counts['total'] = (int) $stmt->fetchColumn();
        } catch (\PDOException) {
            return $counts;
        }

        // detect() only returns its own column names, in the file's capitals: letters only.
        if ($status === null || !preg_match('/^[a-zA-Z]+$/', $status['column'])) {
            $counts['approved'] = $counts['total'];
            return $counts;
        }

        try {
            $stmt = $pdo->prepare("SELECT `{$status['column']}` AS s, COUNT(*) AS n FROM `{$fullTable}`{$where[0]} GROUP BY `{$status['column']}`");
            $stmt->execute($where[1]);
            foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $group) {
                $counts[MemberFileImport::statusFrom($group['s'], $status)] += (int) $group['n'];
            }
        } catch (\PDOException) {
            // Without the split, the tiles show the total as approved and nothing else.
            $counts['approved'] = $counts['total'];
            $counts['pending']  = 0;
            $counts['rejected'] = 0;
        }

        return $counts;
    }

    /**
     * Which of the listing's extra fields the file fills, from the file table's columns
     * and the listing's member table as they are right now.
     *
     * @param array{table: string, columns: array<string, string>, status: ?array} $mapping
     * @return array{fields: array<string, array{source: string, target: string, label: string}>, no_column: list<string>, left_out: list<string>}
     * @throws \RuntimeException         if either table's columns can't be read.
     * @throws \InvalidArgumentException if a table name fails validation.
     */
    private function fieldPlan(Listing $listing, array $mapping, string $tempPrefix): array
    {
        $db        = $this->app->getDatabase();
        $fieldRepo = new FieldRepo($db, $this->app->getConfig());
        $fields    = $fieldRepo->getFieldsForListing($listing->id);

        return MemberFileImport::planFields(
            $fields,
            $fieldRepo->fieldColumns($listing->dbprefix, $fields),
            [
                'columns'        => (array) $mapping['columns'],
                'status'         => $mapping['status'] ?? null,
                // Picks the rows, so it isn't listed as "not brought over".
                'listing_column' => isset($mapping['listing_column']) ? (string) $mapping['listing_column'] : null,
            ],
            array_column($db->tableColumns($tempPrefix . (string) $mapping['table']), 'name'),
        );
    }

    /**
     * Clears all member-import session keys (everything except the result key).
     */
    private function clearImportSession(\Luster\Core\Session $session): void
    {
        foreach ([self::SESS_LISTING_ID, self::SESS_TEMP_TABLES, self::SESS_TEMP_PREFIX,
                  self::SESS_FORMAT, self::SESS_MAPPING, self::SESS_COUNTS, self::SESS_SAMPLES,
                  self::SESS_TABLES, self::SESS_LISTINGS, self::SESS_REFUSED] as $key) {
            $session->remove($key);
        }
    }

    /**
     * Drops any leftover temp tables from a previous session run before starting a new one.
     */
    private function cleanupSession(\Luster\Core\Session $session, \PDO $pdo): void
    {
        $tables = (array)  $session->get(self::SESS_TEMP_TABLES, []);
        $prefix = (string) $session->get(self::SESS_TEMP_PREFIX, '');
        if (!empty($tables) && $prefix !== '') {
            (new SqlDumpLoader())->cleanup($tables, $prefix, $pdo);
        }
    }

    /**
     * Renders a page inside the admin layout shell, injecting base_url and csrf_token.
     *
     * Used instead of adminLayout() because this controller does not extend AdminController.
     */
    private function layout(string $template, string $title, array $data): Response
    {
        $config    = $this->app->getConfig();
        $session   = $this->app->getSession();
        $view      = $this->app->getView();
        $baseUrl   = $this->app->getBaseUrl();
        $csrfToken = $this->app->getCSRF()->token();

        $inner = $view->render($template, array_merge($data, [
            'base_url'   => $baseUrl,
            'csrf_token' => $csrfToken,
        ]));

        return Response::html($view->render('admin/layout.php', array_merge([
            'page_title'      => $title,
            'site_name'       => (string) $config->get('site_name', 'Luster'),
            'admin_username'  => (string) $session->get('lstr_admin_username', ''),
            'csrf_token'      => $csrfToken,
            'current_section' => 'import-members',
            'base_url'        => $baseUrl,
            'content'         => $inner,
        ], $this->app->getAdminNavData())));
    }
}
