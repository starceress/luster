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

        [$memberTable, $detected] = $this->detectMembersTable($db, $tempPrefix, $createdTables);

        if ($memberTable === null || $detected === null) {
            $loader->cleanup($createdTables, $tempPrefix, $pdo);
            $session->set('lstr_flash_error', 'Could not find a recognisable member table. Expected columns: email + name (Enthusiast) or mEmail + mName (Listing Admin).');
            return Response::redirect($baseUrl . '/admin/import-members');
        }

        $fullTable = $db->validatePrefix($tempPrefix . $memberTable);
        $counts    = $this->countRows($pdo, $fullTable, $detected['status']);

        $samples = [];
        try {
            $stmt    = $pdo->query("SELECT * FROM `{$fullTable}` LIMIT 5");
            $samples = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        } catch (\PDOException) {
        }

        $session->set(self::SESS_LISTING_ID,  $listingId);
        $session->set(self::SESS_TEMP_TABLES, $createdTables);
        $session->set(self::SESS_TEMP_PREFIX, $tempPrefix);
        $session->set(self::SESS_FORMAT,      $detected['format']);
        $session->set(self::SESS_MAPPING,     ['table' => $memberTable, 'columns' => $detected['columns'], 'status' => $detected['status']]);
        // 'refused': rows anywhere in the file the loader couldn't put in, which the
        // preview mentions so they aren't lost without a word.
        $session->set(self::SESS_COUNTS,      $counts + ['refused' => $loader->refusedRows()]);
        $session->set(self::SESS_SAMPLES,     $samples);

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

        return $this->layout('admin/import/import-members/preview.php', 'Import Members — Preview', [
            'listing'      => $listing,
            'member_table' => $memberRepo->tableNameFor($listing->dbprefix),
            'has_rejected_tab' => $memberRepo->supportsRejectedState(),
            'format'       => (string) $session->get(self::SESS_FORMAT, 'unknown'),
            'mapping'      => $mapping,
            'field_plan'   => $fieldPlan,
            'counts'       => (array)  $session->get(self::SESS_COUNTS,  []),
            'samples'      => (array)  $session->get(self::SESS_SAMPLES, []),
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

        $memberTable = (string) $mapping['table'];
        $sourceTable = $db->validatePrefix($tempPrefix . $memberTable);

        try {
            $fieldPlan = $this->fieldPlan($listing, $mapping, $tempPrefix);
            $rows      = $pdo->query("SELECT * FROM `{$sourceTable}`")->fetchAll(\PDO::FETCH_ASSOC);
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
     * Finds the first loaded table that's a member table (MemberFileImport::detect()).
     *
     * @param  string[] $tables Original table names (without prefix)
     * @return array{0: ?string, 1: ?array} The table's original name and what detect() found, or nulls.
     */
    private function detectMembersTable(Database $db, string $tempPrefix, array $tables): array
    {
        foreach ($tables as $tbl) {
            try {
                $columns = array_column($db->tableColumns($tempPrefix . $tbl), 'name');
            } catch (\RuntimeException | \InvalidArgumentException) {
                continue;
            }

            $detected = MemberFileImport::detect($columns);
            if ($detected !== null) {
                return [(string) $tbl, $detected];
            }
        }

        return [null, null];
    }

    /**
     * The preview's counts: every row, and how many are approved, pending and rejected.
     * A failed status count leaves the total standing (it used to zero both).
     *
     * @param array{column: string, means: string}|null $status
     * @return array{total: int, approved: int, pending: int, rejected: int}
     */
    private function countRows(\PDO $pdo, string $fullTable, ?array $status): array
    {
        $counts = ['total' => 0, 'approved' => 0, 'pending' => 0, 'rejected' => 0];
        try {
            $counts['total'] = (int) $pdo->query("SELECT COUNT(*) FROM `{$fullTable}`")->fetchColumn();
        } catch (\PDOException) {
            return $counts;
        }

        // detect() only returns its own column names, in the file's capitals: letters only.
        if ($status === null || !preg_match('/^[a-zA-Z]+$/', $status['column'])) {
            $counts['approved'] = $counts['total'];
            return $counts;
        }

        try {
            $stmt = $pdo->query("SELECT `{$status['column']}` AS s, COUNT(*) AS n FROM `{$fullTable}` GROUP BY `{$status['column']}`");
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
            ['columns' => (array) $mapping['columns'], 'status' => $mapping['status'] ?? null],
            array_column($db->tableColumns($tempPrefix . (string) $mapping['table']), 'name'),
        );
    }

    /**
     * Clears all member-import session keys (everything except the result key).
     */
    private function clearImportSession(\Luster\Core\Session $session): void
    {
        foreach ([self::SESS_LISTING_ID, self::SESS_TEMP_TABLES, self::SESS_TEMP_PREFIX,
                  self::SESS_FORMAT, self::SESS_MAPPING, self::SESS_COUNTS, self::SESS_SAMPLES] as $key) {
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
