<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Drives the five-step database import wizard that migrates data from legacy
 fanlisting scripts (Enthusiast, Listing Admin, FanUpdate, CodeSort, BellaBuffs,
 Fanatically) into Luster. Each step has its own GET/POST route pair: source
 selection, credential entry and connection testing, scope/options configuration,
 dry-run preview with counts and warnings, and the final execution run with a
 downloadable report. Credentials live in the session for the wizard's duration:
 cleared on a successful run() or a fresh visit to the import index, deliberately
 kept across a failed run() so the wizard can retry without re-entering them.
*/

declare(strict_types=1);

namespace Luster\Controllers\Admin;

use Luster\Core\Application;
use Luster\Core\BackupRecord;
use Luster\Core\BackupService;
use Luster\Core\Database;
use Luster\Core\Request;
use Luster\Core\Response;
use Luster\Import\BellaBuffsImportSource;
use Luster\Import\CodeSortImportSource;
use Luster\Import\EnthusiastImportSource;
use Luster\Import\FanaticallyDispositions;
use Luster\Import\FanaticallyImportSource;
use Luster\Import\FanaticallyStockTemplates;
use Luster\Import\FanaticallyTemplateTranslator;
use Luster\Import\FanUpdateImportSource;
use Luster\Import\ImageMigrator;
use Luster\Import\ImportBackup;
use Luster\Import\ImportError;
use Luster\Import\ImportFailure;
use Luster\Import\ImportKeep;
use Luster\Import\ImportKeeps;
use Luster\Import\ImportLocks;
use Luster\Import\ImportRefused;
use Luster\Import\ImportReport;
use Luster\Import\ImportResult;
use Luster\Import\ImportRun;
use Luster\Import\ImportRuns;
use Luster\Import\ListingAdminImportSource;
use Luster\Import\MatchesAddresses;
use Luster\Import\CodeSortSourceKey;
use Luster\Import\FanaticallySourceKey;
use Luster\Import\ListingAdminSourceKey;
use Luster\Import\ImportOptions;
use Luster\Import\ImportSourceInterface;
use Luster\Import\LegacyConfigReader;
use Luster\Import\MemberConfirmationChanged;
use Luster\Import\SourceConnection;
use Luster\Import\SqlDumpLoader;
use Luster\Import\TemplateRescueConflict;
use Luster\Import\TemplateAddresses;
use Luster\Import\TemplateCoverage;
use Luster\Import\TemplateRescueGroups;
use Luster\Import\TemplateRescueReportText;
use Luster\Import\TemplateRescueScope;
use Luster\Import\WhatItReads;
use Luster\Import\WritesMembers;
use Luster\Import\ZipTemplateReader;
use Luster\Repositories\ActivityRepo;
use Luster\Repositories\EmailTemplateRepo;
use Luster\Repositories\ErrorLogRepo;
use Luster\Repositories\ImportRunRepo;
use Luster\Repositories\ListingRepo;
use Luster\Repositories\ListingSettingsRepo;
use Luster\Repositories\SiteSettingsRepo;
use Luster\Repositories\TemplateRevisionRepo;
use Luster\Support\EmailTemplateChanges;
use Luster\Support\ExpectedFailure;
use Luster\Support\MemberTableClaims;
use Luster\Support\MemberTablesBusy;
use Luster\Support\SuccessRenderer;
use Luster\Support\TemplateCheck\TemplateCheckRevision;
use ZipArchive;

/**
 * Drives the five-step database import wizard for all supported legacy sources.
 *
 * Steps: (1) source selection, (2) connect/upload, (3) scope/options, (4) dry-run
 * preview, (5) run + result. Supported sources: Enthusiast, Listing Admin, FanUpdate,
 * CodeSort, BellaBuffs, and Fanatically. Source credentials are kept only in the
 * session for the wizard's duration: kept for 2 hours after every run(), with the
 * uploads the import read, so it can be run again (plan E: ImportKeeps, and run()'s
 * own docblock), and cleared by clearImportSession() on any fresh visit to the import
 * index.
 * BellaBuffs is special — it has no SQL source; both source and target PDO point at
 * the Luster database, and uploaded flat-file temp copies live in storage/cache/.
 * SQL dump uploads create temporary prefixed tables in the Luster database that stay
 * as long as the import's keep, and go with it or on returning to step 1.
 */
final class ImportController extends AdminController
{
    /**
     * @param ImportRuns|null       $runs          Where runs and their reports are kept; tests give one
     *                                            with their own lock folder and second connection.
     * @param (\Closure(): \PDO)|null $ownConnection How the Preview opens a connection of its own to
     *                                            Luster's database (MatchesAddresses); tests give one.
     * @param (\Closure(): BackupService)|null $backups How the Preview's backup is made; tests give one
     *                                            with a folder and an export connection of their own.
     * @param ImportKeeps|null      $keeps         Where finished imports keep what they read; tests give
     *                                            one with their own folder and clock.
     */
    public function __construct(
        Application $app,
        private ?ImportRuns $runs = null,
        private ?\Closure $ownConnection = null,
        private ?\Closure $backups = null,
        private ?ImportKeeps $keeps = null,
    )
    {
        parent::__construct($app);
    }

    private const SESSION_CREDS       = 'lstr_import_credentials';
    private const SESSION_SCOPE       = 'lstr_import_scope';
    private const SESSION_BACK_TO_PREVIEW = 'lstr_import_back_to_preview';
    // Set by a Run refused for another source than the wizard's, so /result (which the
    // wizard's script always loads next) goes on to Connect, where the message is.
    private const SESSION_BACK_TO_CONNECT = 'lstr_import_back_to_connect';
    // Where a session from before saved runs kept its result. Only ever removed now.
    private const SESSION_RESULT      = 'lstr_import_result';
    // This session's current run: ['source', 'id' (its lstr_import_runs row, or null),
    // 'report' (the report's JSON, only when the row couldn't hold it), 'why' (why not)].
    private const SESSION_RUN         = 'lstr_import_run';
    // Set by the Preview: ['source', 'admin', 'after' (the highest run id then)], so
    // /result can find a run whose request ended before it could set SESSION_RUN.
    private const SESSION_RUN_AFTER   = 'lstr_import_run_after';
    private const SESSION_ZIP_PATH    = 'lstr_import_zip_path';
    private const SESSION_DUMP_PREFIX = 'lstr_import_dump_prefix';
    private const SESSION_DUMP_TABLES = 'lstr_import_dump_tables';
    private const SESSION_FN_PREFIX   = 'lstr_import_fn_prefix';
    // Listing Admin installs found in the source (ListingAdminImportSource::detectInstalls())
    private const SESSION_LA_INSTALLS = 'lstr_import_la_installs';
    // BellaBuffs flat-file upload session keys
    private const SESSION_BB_APPROVED = 'lstr_import_bb_approved';
    private const SESSION_BB_PENDING  = 'lstr_import_bb_pending';
    // What this session's last import kept (ImportKeeps): ['handle', 'source'].
    private const SESSION_KEEP        = 'lstr_import_keep';

    /** Why the wizard starts again from Connect once what an import kept is gone. */
    private const KEEP_GONE = 'The old database Luster kept after your last import isn\'t connected any more (its 2 hours ran out, or you let go of it). Connect again to import.';

    /** Why the wizard starts again from Connect when an upload went before its first run. */
    private const UPLOAD_GONE = 'What you uploaded for this import isn\'t there any more (Luster removes an upload nobody has used for a day). Connect again and upload it again.';

    /** Why a run didn't start when its keep couldn't be handed to it. */
    private const KEEP_UNWRITABLE = 'Luster couldn\'t note what this import keeps (in its storage/cache folder: the disk may be full, or the folder can\'t be written to), so it didn\'t start. Nothing was imported.';

    private const SUPPORTED_SOURCES = ['enthusiast', 'listing-admin', 'fanupdate', 'codesort', 'bellabuffs', 'fanatically'];

    /** The largest template rescue ZIP accepted, the same as the picture ZIP. */
    private const TPL_RESCUE_MAX_UPLOAD_BYTES = 50 * 1024 * 1024;

    /**
     * The saved preview's rows at most, as JSON. The reader's caps keep them well
     * below it (no file texts, a few short token warnings each); this backstop
     * refuses a ZIP rather than let the preview page outgrow memory.
     */
    private const TPL_RESCUE_MAX_PREVIEW_BYTES = 16 * 1024 * 1024;

    /**
     * How old every file of an upload must be before the sweep removes it. A preview
     * lasts an hour from its upload, and saving the folder matches rewrites its
     * .json, so nothing can still open an upload whose files are all older than this.
     */
    private const TPL_RESCUE_SWEEP_AGE = 2 * 3600;

    /** Unrecognised tokens kept per file for the preview, and how long each may be. */
    private const TPL_RESCUE_TOKENS_KEPT = 5;
    private const TPL_RESCUE_TOKEN_CHARS = 64;

    /**
     * Messages a form page's translation took out (its success text), kept per file
     * for the preview, and how many characters of each. The preview shows their
     * words; the whole text is in the owner's own file.
     */
    private const TPL_RESCUE_TAKEN_KEPT  = 3;
    private const TPL_RESCUE_TAKEN_CHARS = 300;

    /**
     * The addresses kept for the preview, in bytes, across the whole upload. Each
     * file keeps a few (TemplateAddresses::KEPT), but thousands of files could add up
     * to more than the preview's own budget (TPL_RESCUE_MAX_PREVIEW_BYTES), so once
     * this much is kept, later files only keep how many they have.
     */
    private const TPL_RESCUE_ADDRESS_BYTES = 1024 * 1024;

    /**
     * report.txt in the "Download everything" ZIP at most, checked as it's written
     * (TemplateRescueReportText). A backstop like the preview's own budget, which
     * keeps a real report well under it.
     */
    private const TPL_RESCUE_REPORT_TEXT_BYTES = 16 * 1024 * 1024;

    /** No escaped slashes or Unicode, which would grow the saved preview for nothing. */
    private const TPL_RESCUE_JSON = JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

    // Template keys that map to SiteSettingsRepo (collective scope) rather than
    // ListingSettingsRepo or EmailTemplateRepo. Add new collective keys here when
    // FanaticallyTemplateTranslator gains new TYPE_TO_TARGET_KEY entries.
    private const COLLECTIVE_SCOPE_KEYS = [
        'collective_stats_template',
        'owned_template',
        'past_owned_template',
        'joined_template',
        'wishlist_template',
        // Fanatically's kim.php and kim-item.php, drawn two ways (composeKim()).
        'collective_kim_list_grouped_template',
        'collective_kim_list_subject_template',
    ];

    /**
     * The listing templates the template import can save: columns of a listing's
     * lstr_fanlisting_settings row, each with a Global Template of its own
     * (listing_default_<column>). Only names from this list are put in SQL.
     *
     * The Success Message comes from the thank-you messages in up to four files,
     * carried by one row per place in its 'success' part (tplRescueSuccessPart()).
     */
    private const TPL_RESCUE_LISTING_COLUMNS = [
        'stats_template',
        'join_form_template',
        'update_form_template',
        'reset_form_template',
        'affiliates_section_template',
        'codes_template',
        TemplateRescueScope::SUCCESS,
    ];

    /**
     * The listing templates that also have a collective page, and its template.
     * Fanatically's collective affiliates and codes pages showed the collective
     * version of the file (collective-affiliates.php, ...), else the site-wide one.
     * Luster's collective pages never use a Global Template, so a site-wide file is
     * offered for the collective page too when the ZIP has no collective version.
     */
    private const TPL_RESCUE_COLLECTIVE_KEYS = [
        'affiliates_section_template' => 'collective_affiliates_section_template',
        'codes_template'              => 'collective_codes_template',
    ];

    /** The Fanatically files of each of those pages, any of which makes a collective version. */
    private const TPL_RESCUE_COLLECTIVE_FILES = [
        'affiliates_section_template' => ['affiliates.php', 'affiliate-item.php'],
        'codes_template'              => ['codes.php'],
    ];

    /**
     * Fanatically's list pages, each joined from a page file and an item file into
     * one collective template (FanaticallyTemplateTranslator::composeList()).
     * Fanatically only ever shows them for the whole collective, so each half is its
     * collective version, else the site-wide file, else the default. One item file
     * can be half of two pages: then its row has an output for each. The joined page
     * is one file, with no item.
     *
     * 'each' is what the item draws, in words. 'own_page' and 'own_item' name what a
     * missing half becomes when it isn't Luster's own (the KIM pages use Fanatically's
     * defaults). 'site_only' is a page Fanatically drew for one listing, from the
     * ordinary files only: the collective versions are never its halves.
     *
     * @var array<string, array{view: string, page: string, item: ?string, what: string, each: string, own_page?: string, own_item?: string, site_only?: bool}>
     */
    private const TPL_RESCUE_LIST_PAGES = [
        'owned_template'      => ['view' => 'owned',    'page' => 'owned-listings.php',      'item' => 'owned-listing-item.php', 'what' => 'owned page',    'each' => 'listing'],
        'past_owned_template' => ['view' => 'past',     'page' => 'owned-listings-past.php', 'item' => 'owned-listing-item.php', 'what' => 'past page',     'each' => 'listing'],
        'joined_template'     => ['view' => 'joined',   'page' => 'joined.php',              'item' => null,                     'what' => 'joined page',   'each' => 'listing'],
        'wishlist_template'   => ['view' => 'wishlist', 'page' => 'wishlist.php',            'item' => 'wishlist-item.php',      'what' => 'wishlist page', 'each' => 'wishlist entry'],
        // Fanatically's KIM page, which Luster draws two ways from the same two files,
        // each picked on its own: every listing's sign-ups in groups, and one listing's.
        // A pair in a listing folder stays a manual copy: Luster has one of each.
        'collective_kim_list_grouped_template' => ['view' => 'kim_grouped', 'page' => 'kim.php', 'item' => 'kim-item.php', 'what' => 'KIM page', 'each' => 'KIM sign-up',
            'own_page' => 'Fanatically\'s default kim.php', 'own_item' => 'Fanatically\'s default kim-item.php'],
        'collective_kim_list_subject_template' => ['view' => 'kim_subject', 'page' => 'kim.php', 'item' => 'kim-item.php', 'what' => 'KIM page for one listing', 'each' => 'KIM sign-up',
            'own_page' => 'Fanatically\'s default kim.php', 'own_item' => 'Fanatically\'s default kim-item.php', 'site_only' => true],
    ];

    /** Listing folders matched from one ZIP at most. */
    private const TPL_RESCUE_MAX_FOLDERS = 200;

    /**
     * The folder menus' HTML at most, all together. Each menu lists every listing, so
     * past this (many folders and many listings) the listings are listed once on the
     * page and each folder gets a box to pick from that list: the page then grows
     * with folders plus listings, never folders times listings.
     */
    private const TPL_RESCUE_MENU_BYTES = 1024 * 1024;

    /** What each destination is called on the page. */
    private const TPL_RESCUE_LABELS = [
        'stats_template'              => 'Stats',
        'join_form_template'          => 'Join Form',
        'update_form_template'        => 'Update Form',
        'reset_form_template'         => 'Reset Form',
        'affiliates_section_template' => 'Affiliates',
        'codes_template'              => 'Codes',
        'success_template'            => 'Success Message',
        'collective_stats_template'   => 'Stats',
        'collective_affiliates_section_template' => 'Affiliates',
        'collective_codes_template'   => 'Codes',
        'owned_template'              => 'Owned Listings',
        'past_owned_template'         => 'Past Listings',
        'joined_template'             => 'Joined Listings',
        'wishlist_template'           => 'Wishlist',
        'collective_kim_list_grouped_template' => 'KIM Grouped View',
        'collective_kim_list_subject_template' => 'KIM Subject View',
        'join'                        => 'Join Confirmation',
        'approve'                     => 'Approval',
        'update'                      => 'Update Confirmation',
        'remove'                      => 'Removal',
        'reset'                       => 'Password Reset',
        'notify_join'                 => 'Admin Join Notification',
        'notify_update'               => 'Admin Member Update Notification',
        'notify_code'                 => 'Admin Code Donation Notification',
        'code_approved'               => 'Code Approved',
        'affiliate_applied'           => 'Affiliate Application Notification',
        'affiliate_approved'          => 'Affiliate Approved',
        'kim_applied'                 => 'Admin KIM Sign-Up Notification',
        'kim_approved'                => 'KIM Sign-Up Approved',
    ];

    /**
     * The emails Fanatically sent for a listing and for the collective from the
     * same file, where Luster keeps a global email and a collective one. Each such
     * file is offered for both, to tick on its own (C28). donor-code-approved.txt
     * isn't here: Fanatically never sent it for a collective code.
     */
    private const TPL_RESCUE_EMAILS_BOTH_SCOPES = [
        EmailTemplateRepo::TYPE_AFFILIATE_APPLIED,
        EmailTemplateRepo::TYPE_AFFILIATE_APPROVED,
        EmailTemplateRepo::TYPE_NOTIFY_CODE,
    ];

    // -----------------------------------------------------------------------
    // Import Wizard Settings
    // GET  /admin/import/settings
    // POST /admin/import/settings
    // -----------------------------------------------------------------------

    /**
     * Renders and processes the Import Wizard settings page.
     *
     * On GET: displays checkboxes controlling which source cards are visible on the
     * import index, plus the config-reader opt-in toggle. On POST: saves those
     * settings to lstr_site_settings and redirects back.
     */
    public function settings(Request $request, array $params): Response
    {
        $db           = $this->app->getDatabase();
        $session      = $this->app->getSession();
        $baseUrl      = $this->app->getBaseUrl();
        $siteSettings = new SiteSettingsRepo($db);

        $success = '';

        if ($request->isPost()) {
            $this->app->getCSRF()->validate((string) $request->post('_csrf', ''));

            $siteSettings->set('import_show_enthusiast',    $request->post('import_show_enthusiast')    === '1' ? '1' : '0');
            $siteSettings->set('import_show_listing_admin', $request->post('import_show_listing_admin') === '1' ? '1' : '0');
            $siteSettings->set('import_show_fanupdate',     $request->post('import_show_fanupdate')     === '1' ? '1' : '0');
            $siteSettings->set('import_show_codesort',      $request->post('import_show_codesort')      === '1' ? '1' : '0');
            $siteSettings->set('import_show_bellabuffs',    $request->post('import_show_bellabuffs')    === '1' ? '1' : '0');
            $siteSettings->set('import_show_fanatically',   $request->post('import_show_fanatically')   === '1' ? '1' : '0');
            $siteSettings->set('import_allow_config_reader', $request->post('import_allow_config_reader') === '1' ? '1' : '0');

            (new ActivityRepo($db))->log(
                (int) $session->get('lstr_admin_id'),
                'settings.save',
                'Import wizard settings updated',
                $request->ip(),
            );

            $session->set('lstr_flash_success', 'Import wizard settings saved.');
            return Response::redirect($baseUrl . '/admin/import/settings');
        }

        $success = (string) ($session->get('lstr_flash_success') ?? '');
        $session->remove('lstr_flash_success');

        $storedSettings = $siteSettings->getMany([
            'import_show_enthusiast',
            'import_show_listing_admin',
            'import_show_fanupdate',
            'import_show_codesort',
            'import_show_bellabuffs',
            'import_show_fanatically',
            'import_allow_config_reader',
        ]);

        return $this->adminLayout('admin/import/import-wizard/settings.php', 'Import Settings', 'import', [
            'settings'   => $storedSettings,
            'success'    => $success,
            'base_url'   => $baseUrl,
            'csrf_token' => $this->app->getCSRF()->token(),
        ], '', [
            $this->crumb('Import Data', $this->adminUrl('/admin/import')),
            $this->crumb('Settings'),
        ]);
    }

    // -----------------------------------------------------------------------
    // Step 1 — Source selection
    // GET /admin/import
    // -----------------------------------------------------------------------

    /**
     * Renders the source-selection landing page (step 1 of the import wizard).
     *
     * Clears all import session state from any previous wizard run, removes stale
     * ZIP and temp files from storage/cache/, then renders source cards for each
     * enabled source (visibility toggles read from lstr_site_settings).
     */
    public function index(Request $request, array $params): Response
    {
        $this->clearImportSession();
        $this->cleanupStaleZips();
        $this->cleanupStaleDumpTables();

        $visibility = (new SiteSettingsRepo($this->app->getDatabase()))->getMany([
            'import_show_enthusiast',
            'import_show_listing_admin',
            'import_show_fanupdate',
            'import_show_codesort',
            'import_show_bellabuffs',
            'import_show_fanatically',
        ]);

        return $this->adminLayout('admin/import/import-wizard/index.php', 'Import Data', 'import', [
            'base_url'                  => $this->app->getBaseUrl(),
            'import_show_enthusiast'    => ($visibility['import_show_enthusiast']    ?? '1') === '1',
            'import_show_listing_admin' => ($visibility['import_show_listing_admin'] ?? '1') === '1',
            'import_show_fanupdate'     => ($visibility['import_show_fanupdate']     ?? '1') === '1',
            'import_show_codesort'      => ($visibility['import_show_codesort']      ?? '1') === '1',
            'import_show_bellabuffs'    => ($visibility['import_show_bellabuffs']    ?? '1') === '1',
            'import_show_fanatically'   => ($visibility['import_show_fanatically']   ?? '1') === '1',
        ]);
    }

    // -----------------------------------------------------------------------
    // Step 2 — Connect  (backward-compat alias: /configure → /connect)
    // GET  /admin/import/{source}/connect
    // POST /admin/import/{source}/connect
    // -----------------------------------------------------------------------

    /**
     * Handles the credential/connection step (step 2) for SQL-based sources.
     *
     * On GET: renders the credential form, pre-filling from any saved session
     * credentials and indicating whether a SQL dump is already loaded.
     * On POST (live-DB path): validates credentials, tests the connection via the
     * source adapter, stores them in session, and redirects to step 3.
     * On POST (dump path): if a file is attached, delegates to handleDumpUpload()
     * which loads the SQL into temporary tables and redirects to step 3.
     * BellaBuffs is routed to connectBellaBuffs() instead.
     * Fanatically also accepts an optional table-prefix field stored alongside the
     * credentials.
     */
    public function connect(Request $request, array $params): Response
    {
        $source = $this->resolveSource($params);
        if ($source === null) {
            return Response::redirect($this->app->getBaseUrl() . '/admin/import');
        }

        // Here is where a refused Run's /result was sent: done with.
        $this->app->getSession()->remove(self::SESSION_BACK_TO_CONNECT);

        if ($source === 'bellabuffs') {
            return $this->connectBellaBuffs($request);
        }

        $session = $this->app->getSession();
        $baseUrl = $this->app->getBaseUrl();

        // Consume any flash error set by run() on import failure.
        $flashError = (string) ($session->get('lstr_flash_error') ?? '');
        $session->remove('lstr_flash_error');
        $error = $flashError;

        if ($request->isPost()) {
            $error    = ''; // form validation takes over; flash was for GET redirect
            $connMode = (string) $request->post('_conn_mode', 'live');

            // Was a SQL dump uploaded?
            $fileInfo = $request->file('sql_dump') ?? [];
            if (!empty($fileInfo['tmp_name']) && ($fileInfo['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
                // SQL dump path — process the file and redirect to scope
                return $this->handleDumpUpload($request, $source);
            }

            // Dump mode but no file submitted this request.
            if ($connMode === 'dump') {
                if ($session->get(self::SESSION_DUMP_PREFIX) !== null) {
                    // A dump was already uploaded this session — proceed to options.
                    return Response::redirect($baseUrl . "/admin/import/{$source}/options");
                }
                $error = 'Please select a .sql file to upload before continuing.';
            }

            if ($error === '') {
                // Live-DB / same-DB credential path
                $submitted = $this->submittedCredentials($request);

                // Dev bypass: empty creds + debug mode + fanatically skips connection test
                $isDebug = (bool) $this->app->getConfig()->get('app_debug', false);
                if ($isDebug && $source === 'fanatically'
                    && $submitted['host'] === '' && $submitted['name'] === '' && $submitted['user'] === '') {
                    $this->letGoOfSessionKeep();
                    $session->set(self::SESSION_CREDS, [
                        'fn_prefix' => trim((string) $request->post('fn_table_prefix', 'fanatic_')),
                    ]);
                    $session->remove(self::SESSION_DUMP_PREFIX);
                    $session->remove(self::SESSION_DUMP_TABLES);
                    $session->remove(self::SESSION_FN_PREFIX);
                    return Response::redirect($baseUrl . "/admin/import/{$source}/options");
                }

                [$credentials, $guardError] = $this->resolveImportCredentials($submitted);

                if ($guardError !== null) {
                    $error = $guardError;
                } else {
                    if ($source === 'fanatically') {
                        $credentials['fn_prefix'] = trim((string) $request->post('fn_table_prefix', ''));
                    }
                    $adapter   = $this->getAdapter($source);
                    $connError = $adapter->testConnection($credentials);
                    if ($connError !== null) {
                        $error = 'Connection failed: ' . $connError;
                    } else {
                        // A new connection is a new import: what the last one kept goes.
                        $this->letGoOfSessionKeep();
                        $session->set(self::SESSION_CREDS, $credentials);
                        $session->remove(self::SESSION_DUMP_PREFIX);
                        $session->remove(self::SESSION_DUMP_TABLES);
                        $session->remove(self::SESSION_FN_PREFIX);
                        $session->remove(self::SESSION_LA_INSTALLS);
                        if ($source === 'listing-admin') {
                            try {
                                $session->set(
                                    self::SESSION_LA_INSTALLS,
                                    ListingAdminImportSource::detectInstalls($adapter->openConnection($credentials))
                                );
                            } catch (\Throwable) {
                                // Options then asks for the prefix instead of filling it in.
                            }
                        }
                        return Response::redirect($baseUrl . "/admin/import/{$source}/options");
                    }
                }
            }
        }

        $savedCreds   = (array) ($session->get(self::SESSION_CREDS) ?? []);
        // The Port box stays blank for 3306, which is what blank means.
        $savedPort    = (int) ($savedCreds['port'] ?? SourceConnection::DEFAULT_PORT);
        $savedFnPrefix = ($source === 'fanatically')
            ? (string) ($savedCreds['fn_prefix'] ?? 'fanatic_')
            : 'fanatic_';

        $enthNetworks = [];
        if ($source === 'enthusiast') {
            try {
                $stmt = $this->app->getDatabase()->pdo()->query(
                    'SELECT id, name FROM lstr_categories ORDER BY name ASC'
                );
                $enthNetworks = $stmt ? $stmt->fetchAll(\PDO::FETCH_ASSOC) : [];
            } catch (\Throwable) {}
        }

        $siteSettings       = new SiteSettingsRepo($this->app->getDatabase());
        $configReaderEnabled = ($siteSettings->get('import_allow_config_reader') ?? '0') === '1';

        return $this->adminLayout('admin/import/import-wizard/connect.php', 'Connect to Source', 'import', [
            'source'                 => $source,
            'source_name'            => $this->sourceName($source),
            'error'                  => $error,
            'saved_creds'            => $savedCreds,
            'saved_port'             => $savedPort === SourceConnection::DEFAULT_PORT ? '' : (string) $savedPort,
            'saved_fn_prefix'        => $savedFnPrefix,
            'enth_networks'          => $enthNetworks,
            'dump_active'            => $session->get(self::SESSION_DUMP_PREFIX) !== null,
            'config_reader_enabled'  => $configReaderEnabled,
        ], '', [
            $this->crumb('Import Data', $this->adminUrl('/admin/import')),
            $this->crumb($this->sourceName($source)),
        ]);
    }

    // -----------------------------------------------------------------------
    // configure() — backward-compatibility redirect to connect()
    // -----------------------------------------------------------------------

    /**
     * Backward-compatibility alias — redirects /admin/import/{source}/configure
     * to /admin/import/{source}/connect.
     */
    public function configure(Request $request, array $params): Response
    {
        $source = $this->resolveSource($params);
        if ($source === null) {
            return Response::redirect($this->app->getBaseUrl() . '/admin/import');
        }
        return Response::redirect($this->app->getBaseUrl() . "/admin/import/{$source}/connect");
    }

    // -----------------------------------------------------------------------
    // AJAX — Test connection
    // POST /admin/import/{source}/test-connection
    // -----------------------------------------------------------------------

    /**
     * Tests a source database connection and returns JSON with schema detection results.
     *
     * Called by the Connect step's "Test Connection" button. Opens a real connection,
     * detects the schema variant, and optionally counts rows in the listing registry
     * table to give the admin confidence they are connecting to the right database.
     * Returns {"ok":true,"schema":"..."} on success or {"ok":false,"message":"..."}.
     */
    public function testConnection(Request $request, array $params): Response
    {
        $source = $this->resolveSource($params);
        if ($source === null || !$request->isPost()) {
            return Response::json(['ok' => false, 'message' => 'Invalid request.']);
        }

        [$credentials, $guardError] = $this->resolveImportCredentials($this->submittedCredentials($request));
        if ($guardError !== null) {
            return Response::json(['ok' => false, 'message' => $guardError]);
        }

        if ($source === 'fanatically') {
            $credentials['fn_prefix'] = trim((string) $request->post('fn_table_prefix', ''));
        }

        $adapter = $this->getAdapter($source);
        $error   = $adapter->testConnection($credentials);

        if ($error !== null) {
            return Response::json(['ok' => false, 'message' => $error]);
        }

        try {
            $pdo    = $adapter->openConnection($credentials);
            $schema = $adapter->detectSchema($pdo);
        } catch (\Throwable $e) {
            return Response::json(['ok' => false, 'message' => ImportError::message($e)]);
        }

        if ($source === 'listing-admin') {
            return Response::json([
                'ok'      => true,
                'message' => 'Connected.',
                'schema'  => self::laInstallsLabel(ListingAdminImportSource::detectInstalls($pdo)),
            ]);
        }

        $fnPrefix    = $credentials['fn_prefix'] ?? 'fanatic_';
        $schemaLabel = match ($schema) {
            'enthusiast_unprefixed' => 'Enthusiast (unprefixed schema)',
            'enthusiast_enth'       => 'Enthusiast (enth_ prefix schema)',
            'fanatically_1x'        => "Fanatically 1.x (prefix: {$fnPrefix})",
            default                 => 'Unknown schema — import may not work correctly',
        };

        $registryCount = null;
        $registryTable = match ($schema) {
            'enthusiast_unprefixed' => 'owned',
            'enthusiast_enth'       => 'enth_fanlistings',
            'fanatically_1x'        => $fnPrefix . 'listings',
            default                 => null,
        };
        if ($registryTable !== null) {
            try {
                $stmt          = $pdo->query("SELECT COUNT(*) FROM `{$registryTable}`");
                $registryCount = (int) $stmt->fetchColumn();
            } catch (\Throwable) {}
        }

        $countLabel = $registryCount !== null
            ? " ({$registryCount} listing(s) found in `{$registryTable}`)"
            : '';

        return Response::json(['ok' => true, 'message' => 'Connected.', 'schema' => $schemaLabel . $countLabel]);
    }

    // -----------------------------------------------------------------------
    // AJAX — Auto-detect credentials from a legacy config.php
    // POST /admin/import/{source}/detect-config
    // -----------------------------------------------------------------------

    /**
     * Reads a legacy script's config.php by path and returns extracted credentials as JSON.
     *
     * The file is never require()d — it is read as plain text and parsed with regex
     * to avoid executing arbitrary code. This feature is gated behind the
     * import_allow_config_reader site setting, which the admin must opt into explicitly
     * in Settings → System. Returns parsed host, port, name, user, pass, and prefix fields.
     */
    public function detectConfig(Request $request, array $params): Response
    {
        if (!$request->isPost()) {
            return Response::json(['ok' => false, 'message' => 'Invalid request.']);
        }

        // Gate: feature must be explicitly enabled by the admin in Settings → System.
        $siteSettings = new SiteSettingsRepo($this->app->getDatabase());
        if (($siteSettings->get('import_allow_config_reader') ?? '0') !== '1') {
            return Response::json(['ok' => false, 'message' => 'Config auto-detect is not enabled.']);
        }

        $source = $this->resolveSource($params);
        if ($source === null || $source === 'bellabuffs') {
            return Response::json(['ok' => false, 'message' => 'Not available for this source.']);
        }

        $path = trim((string) $request->post('config_path', ''));
        if ($path === '') {
            return Response::json(['ok' => false, 'message' => 'No path provided.']);
        }

        try {
            $parsed = LegacyConfigReader::parse($path);
        } catch (\RuntimeException $e) {
            return Response::json(['ok' => false, 'message' => ImportError::message($e)]);
        }

        $found = count(array_filter(array_values($parsed), fn($v) => $v !== null));

        return Response::json([
            'ok'     => true,
            'found'  => $found,
            'host'   => $parsed['host'],
            'port'   => $parsed['port'],
            'name'   => $parsed['name'],
            'user'   => $parsed['user'],
            'pass'   => $parsed['pass'],
            'prefix' => $parsed['prefix'],
        ]);
    }

    // -----------------------------------------------------------------------
    // Step 3 — Scope
    // GET  /admin/import/{source}/options
    // POST /admin/import/{source}/options
    // -----------------------------------------------------------------------

    /**
     * Renders and processes the scope/options step (step 3) of the import wizard.
     *
     * On GET: renders checkboxes for data types to import and image migration options,
     * pre-filled from any saved session scope. Indicates whether a ZIP is already
     * uploaded and ready for image migration.
     * On POST: stores the submitted options in the session, carries over any dump
     * metadata or ZIP path, and redirects to step 4 (preview).
     * BellaBuffs is routed to scopeBellaBuffs() which shows a listing selector
     * instead of SQL options.
     */
    public function scope(Request $request, array $params): Response
    {
        $source  = $this->resolveSource($params);
        $session = $this->app->getSession();
        $baseUrl = $this->app->getBaseUrl();

        if ($source === null) {
            return Response::redirect($baseUrl . '/admin/import');
        }

        if ($this->sessionKeepGone()) {
            $session->set('lstr_flash_error', self::KEEP_GONE);
            return Response::redirect($baseUrl . "/admin/import/{$source}/connect");
        }

        // Another source's Options would save over the import whose things are kept.
        $setUpFor = $this->wizardSetUpForAnother($source, false);
        if ($setUpFor !== null) {
            $session->set('lstr_flash_error', $this->setUpForAnotherMessage($setUpFor, $source, ''));
            return Response::redirect($baseUrl . "/admin/import/{$source}/connect");
        }

        if ($source === 'bellabuffs') {
            return $this->scopeBellaBuffs($request);
        }

        // Must have gone through connect step first
        $hasCreds = is_array($session->get(self::SESSION_CREDS));
        $hasDump  = $session->get(self::SESSION_DUMP_PREFIX) !== null;
        if (!$hasCreds && !$hasDump) {
            return Response::redirect($baseUrl . "/admin/import/{$source}/connect");
        }

        $scopeError = '';

        if ($request->isPost()) {
            $scopePost           = $request->postAll();
            $scopePost['source'] = $source;
            // Never accept _zip_path from POST — derive it exclusively from session so a
            // crafted request cannot point the importer at an arbitrary server path.
            // The source host and a member location yes are never accepted here either.
            unset($scopePost['_zip_path'], $scopePost['_source_host'], $scopePost['_member_consent']);

            // Carry over dump metadata so ImportOptions can find it
            if ($hasDump) {
                $scopePost['_dump_table_prefix']   = (string) $session->get(self::SESSION_DUMP_PREFIX, '');
                $scopePost['_dump_schema_variant'] = (string) ($session->get(self::SESSION_DUMP_TABLES)['_schema'] ?? '');
            }

            // Fanatically: carry the prefix from session into scope.
            // Live-connection mode: read from SESSION_CREDS['fn_prefix'].
            // SQL-dump mode: SESSION_CREDS is cleared; use SESSION_FN_PREFIX instead.
            if ($source === 'fanatically') {
                if ($hasDump) {
                    $scopePost['fn_table_prefix'] ??= (string) ($session->get(self::SESSION_FN_PREFIX) ?? '');
                } else {
                    $fnCreds = (array) ($session->get(self::SESSION_CREDS) ?? []);
                    $scopePost['fn_table_prefix'] ??= (string) ($fnCreds['fn_prefix'] ?? '');
                }
            }

            // Carry over pre-uploaded ZIP path from session only; validate it is still
            // inside storage/cache/ so a tampered session value cannot escape the sandbox.
            $zipPath    = (string) ($session->get(self::SESSION_ZIP_PATH) ?? '');
            $cacheDir   = str_replace('\\', '/', LUSTER_BASE . '/storage/cache');
            $realZip    = $zipPath !== '' ? realpath($zipPath) : false;
            $realZipFwd = $realZip !== false ? str_replace('\\', '/', $realZip) : '';
            if ($realZipFwd !== '' && is_file($realZipFwd) && str_starts_with($realZipFwd, $cacheDir . '/')) {
                $scopePost['_zip_path'] = $realZipFwd;
            }

            if ($source === 'listing-admin') {
                $scopeError = $this->checkLaTables($scopePost, $hasDump);
            }

            $session->set(self::SESSION_SCOPE, $scopePost);
            if ($scopeError === '') {
                return Response::redirect($baseUrl . "/admin/import/{$source}/preview");
            }
            // Otherwise show Options again, choices kept, with the error.
        }

        $savedScope = (array) ($session->get(self::SESSION_SCOPE) ?? []);
        $zipPath    = (string) ($session->get(self::SESSION_ZIP_PATH) ?? '');
        $zipReady   = $zipPath !== '' && is_file($zipPath);

        $enthNetworks = [];
        if ($source === 'enthusiast') {
            try {
                $stmt = $this->app->getDatabase()->pdo()->query(
                    'SELECT id, name FROM lstr_categories ORDER BY name ASC'
                );
                $enthNetworks = $stmt ? $stmt->fetchAll(\PDO::FETCH_ASSOC) : [];
            } catch (\Throwable) {}
        }

        // Source IDs used by earlier Listing Admin imports, so one can be reused
        // after a domain move (see ListingAdminSourceKey).
        $laKnownSources = $source === 'listing-admin'
            ? ListingAdminSourceKey::knownSources($this->app->getDatabase()->pdo())
            : [];
        // The same for CodeSort (see CodeSortSourceKey).
        $csKnownSources = $source === 'codesort'
            ? CodeSortSourceKey::knownSources($this->app->getDatabase()->pdo())
            : [];
        // And for Fanatically (see FanaticallySourceKey).
        $fnKnownSources = $source === 'fanatically'
            ? FanaticallySourceKey::knownSources($this->app->getDatabase()->pdo())
            : [];

        return $this->adminLayout('admin/import/import-wizard/options.php', 'Import Options', 'import', [
            'source'           => $source,
            'source_name'      => $this->sourceName($source),
            'old'              => $savedScope,
            'zip_ready'        => $zipReady,
            'zip_url'          => $baseUrl . "/admin/import/{$source}/zip-upload",
            'enth_networks'    => $enthNetworks,
            'la_known_sources' => $laKnownSources,
            'cs_known_sources' => $csKnownSources,
            'fn_known_sources' => $fnKnownSources,
            'la_installs'      => $source === 'listing-admin'
                ? (array) ($session->get(self::SESSION_LA_INSTALLS) ?? [])
                : [],
            'scope_error'      => $scopeError,
            'dump_refused'     => $hasDump ? (int) (((array) $session->get(self::SESSION_DUMP_TABLES))['_refused'] ?? 0) : 0,
        ], '', [
            $this->crumb('Import Data', $this->adminUrl('/admin/import')),
            $this->crumb($this->sourceName($source), $this->adminUrl("/admin/import/{$source}/connect")),
        ]);
    }

    // -----------------------------------------------------------------------
    // ZIP upload (called from the Options step's Upload File box)
    // POST /admin/import/{source}/zip-upload
    // -----------------------------------------------------------------------

    /**
     * Accepts a ZIP archive upload for the "ZIP image migration" mode.
     *
     * Validates the file (extension must be .zip, max 50 MB, must be a valid
     * ZIP archive). Stores the file in storage/cache/ with a random name and
     * records the path in the session. Replaces any previously uploaded ZIP.
     * Returns JSON with the entry count on success, or an error string on failure.
     */
    public function uploadZip(Request $request, array $params): Response
    {
        $source = $this->resolveSource($params);
        if ($source === null || !$request->isPost()) {
            return Response::json(['ok' => false, 'error' => 'Invalid request.'], 400);
        }

        $fileInfo = $request->file('import_zip') ?? [];

        if (empty($fileInfo['tmp_name']) || ($fileInfo['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            return Response::json(['ok' => false, 'error' => 'No ZIP file was uploaded.'], 422);
        }

        // 50 MB limit
        if (($fileInfo['size'] ?? 0) > 52428800) {
            return Response::json(['ok' => false, 'error' => 'ZIP file exceeds the 50 MB limit.'], 422);
        }

        $ext = strtolower((string) pathinfo((string) ($fileInfo['name'] ?? ''), PATHINFO_EXTENSION));
        if ($ext !== 'zip') {
            return Response::json(['ok' => false, 'error' => 'Only .zip files are accepted.'], 422);
        }

        $destPath = LUSTER_BASE . '/storage/cache/import_zip_' . bin2hex(random_bytes(8)) . '.zip';

        if (!move_uploaded_file($fileInfo['tmp_name'], $destPath)) {
            return Response::json(['ok' => false, 'error' => 'Could not save uploaded file.'], 500);
        }

        $zip = new ZipArchive();
        if ($zip->open($destPath) !== true) {
            ExpectedFailure::run(static fn (): bool => unlink($destPath));
            return Response::json(['ok' => false, 'error' => 'Could not open uploaded ZIP — file may be corrupt.'], 422);
        }
        $entryCount = $zip->count();
        $zip->close();

        $this->replaceSessionZip($destPath);

        return Response::json(['ok' => true, 'files' => $entryCount]);
    }

    /**
     * Makes $path the session's picture ZIP. The one it replaces is removed, unless a
     * finished import still keeps it: that one goes with its keep. The look and the
     * removal happen with the keeps' list locked (ImportKeeps::withNoneMade()).
     */
    private function replaceSessionZip(string $path): void
    {
        $session = $this->app->getSession();
        $oldPath = (string) ($session->get(self::SESSION_ZIP_PATH) ?? '');
        if ($oldPath !== '' && $oldPath !== $path && is_file($oldPath)) {
            $this->keeps()->withNoneMade(static function (array $kept) use ($oldPath): void {
                if (!in_array(basename($oldPath), $kept['files'], true)) {
                    ExpectedFailure::run(static fn (): bool => unlink($oldPath));
                }
            });
        }

        $session->set(self::SESSION_ZIP_PATH, $path);
    }

    // -----------------------------------------------------------------------
    // Step 4 — Preview
    // POST /admin/import/{source}/preview
    // -----------------------------------------------------------------------

    /**
     * Runs a dry-run preview and renders the summary page (step 4).
     *
     * Calls the source adapter's preview() method with the session-stored scope
     * options. For dump-mode sources, the Luster PDO is used as the source (data
     * lives in temp tables). For BellaBuffs, both source and target are the Luster
     * PDO. An exception from preview() is caught and displayed as an inline error
     * rather than crashing, so the admin can adjust options and retry.
     */
    public function preview(Request $request, array $params): Response
    {
        $source  = $this->resolveSource($params);
        $session = $this->app->getSession();
        $baseUrl = $this->app->getBaseUrl();

        if ($source === null) {
            return Response::redirect($baseUrl . '/admin/import');
        }

        if ($this->sessionKeepGone()) {
            $session->set('lstr_flash_error', self::KEEP_GONE);
            return Response::redirect($baseUrl . "/admin/import/{$source}/connect");
        }

        // The wizard holds one import at a time: another source's Preview would read this
        // one's connection and uploads. Nothing's read.
        $setUpFor = $this->wizardSetUpForAnother($source);
        if ($setUpFor !== null) {
            $session->set('lstr_flash_error', $this->setUpForAnotherMessage($setUpFor, $source, ''));
            return Response::redirect($baseUrl . "/admin/import/{$source}/connect");
        }

        $dumpPrefix  = $session->get(self::SESSION_DUMP_PREFIX);
        $credentials = $session->get(self::SESSION_CREDS);
        $scopePost   = (array) ($session->get(self::SESSION_SCOPE) ?? []);

        if ($dumpPrefix === null && !is_array($credentials)) {
            return Response::redirect($baseUrl . "/admin/import/{$source}/connect");
        }

        // After a run, its keep is held shared while the Preview reads what it holds, so
        // nothing removes them halfway (a removal, or a run, waits). Nothing's read while a
        // run holds it.
        $held = $this->holdSessionKeep($source);
        if ($held instanceof Response) {
            return $held;
        }

        $adapter     = $this->getAdapter($source);
        $previewData = null;
        $error       = is_string($held) ? $held : '';
        $held        = $held instanceof ImportKeep ? $held : null;
        $targetPdo   = $this->app->getDatabase()->pdo();

        // Why the owner was sent back here, if they were. It's shown above the preview.
        $notice = (string) ($session->get('lstr_flash_error') ?? '');
        $session->remove('lstr_flash_error');
        $session->remove(self::SESSION_BACK_TO_PREVIEW);

        // A run started from this page is newer than every run so far. If its request
        // ends before it can save which run it was (the host stops it), /result still
        // finds it by this (currentRun()).
        $lastRun = $this->runs()->lastId();
        if ($lastRun !== null) {
            $session->set(self::SESSION_RUN_AFTER, ['source' => $source, 'admin' => (int) $session->get('lstr_admin_id', 0), 'after' => $lastRun]);
        }

        // BellaBuffs: no SQL source — use target PDO, inject session file paths
        if ($source === 'bellabuffs') {
            $approvedPath = (string) ($session->get(self::SESSION_BB_APPROVED) ?? '');
            $pendingPath  = (string) ($session->get(self::SESSION_BB_PENDING)  ?? '');
            if ($approvedPath !== '') {
                $scopePost['_bb_approved_path'] = $approvedPath;
            }
            if ($pendingPath !== '') {
                $scopePost['_bb_pending_path'] = $pendingPath;
            }
        }

        $scopePost['_source_host'] = is_array($credentials) ? SourceConnection::label($credentials) : '';
        unset($scopePost['_member_consent']);

        $options = ImportOptions::fromPost($scopePost);

        // An importer whose Preview compares addresses the way the database does keeps
        // the ones it pretends to add on a connection of its own.
        if ($adapter instanceof MatchesAddresses) {
            $adapter->useOwnConnection($this->ownConnection());
        }

        try {
            if ($error !== '') {
                // Nothing's read: the keep is in use.
            } elseif ($source === 'bellabuffs') {
                $previewData = $adapter->preview($targetPdo, $targetPdo, $options);
            } elseif ($dumpPrefix !== null) {
                $pdo         = $targetPdo;
                $previewData = $adapter->preview($pdo, $targetPdo, $options);
            } else {
                $guardError = $this->validateStoredCredentials($credentials);
                if ($guardError !== null) {
                    throw new ImportFailure($guardError);
                }
                $pdo         = $adapter->openConnection($credentials);
                $previewData = $adapter->preview($pdo, $targetPdo, $options);
            }
        } catch (\Throwable $e) {
            $error = 'Could not run preview: ' . ImportError::detail($e);
        } finally {
            $held?->release();
        }

        // Build summary data for the summary card
        $isSameDb = $source !== 'bellabuffs' && $this->readsLustersOwnDatabase($credentials);

        $connType = 'bellabuffs';
        $connHost = '';
        $connDb   = '';

        if ($source === 'bellabuffs') {
            $bbCreds  = (array) ($session->get(self::SESSION_CREDS) ?? []);
            $connType = ($bbCreds['bb_mode'] ?? '') === 'upload' ? 'File upload' : 'Server path';
            $connHost = ($bbCreds['bb_mode'] ?? '') === 'upload'
                ? '(uploaded files)'
                : ($bbCreds['bb_path'] ?? '');
        } elseif ($dumpPrefix !== null) {
            $connType = 'SQL dump';
            $connHost = 'SQL dump';
        } elseif ($isSameDb) {
            $connType = 'Same database';
            $connHost = SourceConnection::label($this->getPrimaryDatabaseCredentials());
            $connDb   = (string) $this->app->getConfig()->get('db_name', '');
        } elseif (is_array($credentials)) {
            $connType = 'Live connection';
            $connHost = SourceConnection::label($credentials);
            $connDb   = (string) ($credentials['name'] ?? '');
        }

        return $this->adminLayout('admin/import/import-wizard/preview.php', 'Preview Import', 'import', [
            'source'      => $source,
            'source_name' => $this->sourceName($source),
            'preview'     => $previewData,
            'options'     => $options,
            'error'       => $error,
            'notice'      => $notice,
            'conn_type'   => $connType,
            'conn_host'   => $connHost,
            'conn_db'     => $connDb,
            'reads'       => $this->whatItReads($source, $options),
            'backup'      => $this->backupCard($source, $options),
        ], '', [
            $this->crumb('Import Data', $this->adminUrl('/admin/import')),
            $this->crumb($this->sourceName($source), $this->adminUrl("/admin/import/{$source}/connect")),
        ]);
    }

    // -----------------------------------------------------------------------
    // Step 4 — the backup before Run
    // POST /admin/import/{source}/backup
    // -----------------------------------------------------------------------

    /**
     * Makes the backup this import needs (ImportBackup::kindFor()) and downloads it.
     * BackupService checks it and notes it (BackupRecord), which is what Run looks for.
     * The kind comes from the Options in the session, never from the form, so it's the
     * one Run checks for. A backup that can't be made goes back to the Preview with why.
     */
    public function backup(Request $request, array $params): Response
    {
        $source  = $this->resolveSource($params);
        $session = $this->app->getSession();
        $baseUrl = $this->app->getBaseUrl();

        if ($source === null || !$request->isPost()) {
            return Response::redirect($baseUrl . '/admin/import');
        }

        $scopePost = (array) ($session->get(self::SESSION_SCOPE) ?? []);
        $kind      = ImportBackup::kindFor($source, ImportOptions::fromPost($scopePost));

        try {
            $service = $this->backups();
            $service->cleanupStale();
            $backup = $service->createZip($kind);
        } catch (\Throwable $e) {
            $session->set('lstr_flash_error', 'Backup failed: ' . ImportError::message($e));
            return Response::redirect($baseUrl . "/admin/import/{$source}/preview");
        }

        return Response::streamFile($backup['path'], $backup['filename'], 'application/zip');
    }

    /**
     * The Preview's "Back Up Luster First" card: the kind this import needs and why,
     * when Luster last made a checked backup of each kind (null when it can't say), the
     * one that counts for Run if there is one, and the tables a backup can't read at one
     * moment (null when it can't tell).
     *
     * @return array{needed: string, why: string, made: array<string, array{at: int, bytes: int}>|null, counting: array{profile: string, at: int, bytes: int}|null, outside: list<string>|null}
     */
    private function backupCard(string $source, ImportOptions $options): array
    {
        $needed = ImportBackup::kindFor($source, $options);
        try {
            $made = $this->backupRecord()->made();
        } catch (\Throwable) {
            $made = null;
        }
        try {
            $outside = $this->backups()->tablesOutsideTheSnapshot();
        } catch (\Throwable) {
            $outside = null;
        }

        return [
            'needed'   => $needed,
            'why'      => ImportBackup::why($source, $options),
            'made'     => $made,
            'counting' => $made === null ? null : BackupRecord::counting($made, $needed, time()),
            'outside'  => $outside,
        ];
    }

    /**
     * Why Run can't start yet for want of a backup (S3), or null when it can: the owner
     * ticked "I have my own backup from before this import", or Luster made and checked
     * a backup covering this import in the last 24 hours (BackupRecord::counting()).
     */
    private function backupMissing(string $source, ImportOptions $options, bool $ownBackup): ?string
    {
        if ($ownBackup) {
            return null;
        }
        $needed = ImportBackup::kindFor($source, $options);
        try {
            $made = $this->backupRecord()->made();
        } catch (\Throwable) {
            return "Luster couldn't read when it last made a backup, so it can't tell whether you have one. Download a backup below, or tick \"I have my own backup from before this import\", then run the import again.";
        }
        if (BackupRecord::counting($made, $needed, time()) !== null) {
            return null;
        }

        return $needed === 'complete'
            ? 'Back up Luster first: this import needs a complete backup (with your uploads) from the last 24 hours. Download one below, or tick "I have my own backup from before this import".'
            : 'Back up Luster first: download a backup below (Luster needs one from the last 24 hours), or tick "I have my own backup from before this import".';
    }

    private function backupRecord(): BackupRecord
    {
        return new BackupRecord(new SiteSettingsRepo($this->app->getDatabase()));
    }

    /** The backup service: on Luster's own database and folder, unless a test gave one. */
    private function backups(): BackupService
    {
        return $this->backups !== null
            ? ($this->backups)()
            : new BackupService($this->app->getDatabase(), $this->app->getBasePath(), (string) $this->app->getConfig()->get('enth_table_prefix', ''));
    }

    // -----------------------------------------------------------------------
    // Step 5 — Run
    // POST /admin/import/{source}/run
    // -----------------------------------------------------------------------

    /**
     * Executes the import and redirects to the result page (step 5).
     *
     * Every run keeps a history row and a saved report (ImportRuns, Migration 117):
     * 1. Its lock and its row (`running`) come first, and it becomes the session's run
     *    (SESSION_RUN), so /result can never show an earlier one.
     * 2. The importer runs inside MemberTableClaims, as before. The row is never part
     *    of its work or its transactions.
     * 3. Then the tidying, in this order: a save the importer left open is rolled back
     *    if it can be (noSaveLeftOpen(), for every source); the dump's tables are
     *    dropped; the activity log and Luster's error log are written. While a save is
     *    still open, none of that runs SQL (the PHP error log still gets a failure).
     * 4. Then the row is finalized with the outcome and report (through a separate
     *    connection while a save is open), and the lock let go. A report that couldn't
     *    be saved is kept in the session instead.
     * 5. Last, what the import read is kept (plan E, S5 = A): its keep (ImportKeeps),
     *    held exclusively from before the row was written, now belongs to this run and
     *    expires KEEP_SECONDS from now. The session keeps the connection details and the
     *    Options as long, so Run again is the Preview again. Only the keep removes what
     *    it names: at its expiry, by Forget, or as a new import starts.
     *
     * Without a keep (its record couldn't be written), the run tidies up as it always
     * did: SESSION_CREDS is cleared once the importer has given back a result, and
     * kept when it threw, so the wizard can retry without re-entering them, and the
     * dump's tables and the uploaded files go. clearImportSession(), on any visit to
     * the import index, lets go of all of it either way.
     * A changed member confirmation and busy member tables go back to the Preview;
     * everything else, a failure included, goes to /result.
     */
    public function run(Request $request, array $params): Response
    {
        $source  = $this->resolveSource($params);
        $session = $this->app->getSession();
        $baseUrl = $this->app->getBaseUrl();

        if ($source === null || !$request->isPost()) {
            return Response::redirect($baseUrl . '/admin/import');
        }

        $dumpPrefix  = $session->get(self::SESSION_DUMP_PREFIX);
        $credentials = $session->get(self::SESSION_CREDS);
        $scopePost   = (array) ($session->get(self::SESSION_SCOPE) ?? []);

        if ($dumpPrefix === null && !is_array($credentials)) {
            return Response::redirect($baseUrl . "/admin/import/{$source}/connect");
        }

        // The wizard holds one import at a time. A Run form for another source, from an
        // older page (another tab, say), would read this import's connection and uploads,
        // and make a second keep over what this one's keep holds: whichever keep went
        // first would take them from the other. So nothing starts.
        $setUpFor = $this->wizardSetUpForAnother($source);
        if ($setUpFor !== null) {
            $session->set('lstr_flash_error', $this->setUpForAnotherMessage($setUpFor, $source, 'Nothing was imported: that Run button was on an older page, and '));
            $session->set(self::SESSION_BACK_TO_CONNECT, true);
            return Response::redirect($baseUrl . "/admin/import/{$source}/connect");
        }

        $adapter = $this->getAdapter($source);

        // BellaBuffs: inject session file paths before building ImportOptions
        if ($source === 'bellabuffs') {
            $approvedPath = (string) ($session->get(self::SESSION_BB_APPROVED) ?? '');
            $pendingPath  = (string) ($session->get(self::SESSION_BB_PENDING)  ?? '');
            if ($approvedPath !== '') {
                $scopePost['_bb_approved_path'] = $approvedPath;
            }
            if ($pendingPath !== '') {
                $scopePost['_bb_pending_path'] = $pendingPath;
            }
        }

        // Set here, so neither can come from the Options step. A tick only counts with
        // the fingerprint of the Preview it was ticked on: no fingerprint can't match.
        $scopePost['_source_host'] = is_array($credentials) ? SourceConnection::label($credentials) : '';
        unset($scopePost['_member_consent']);
        if ($source === 'enthusiast' && (string) $request->post('confirm_member_location', '') !== '') {
            $fingerprint = trim((string) $request->post('member_location_fingerprint', ''));
            $scopePost['_member_consent'] = $fingerprint !== '' ? $fingerprint : 'missing';
        }

        $options = ImportOptions::fromPost($scopePost);

        // S3: a backup of the kind this import needs, made and checked by Luster in the
        // last 24 hours, or the owner's tick that they have their own. Nothing has started
        // yet, so there's no run row. The wizard's script always loads /result next, so
        // /result is told to come back here too.
        $needsBackup = $this->backupMissing($source, $options, (string) $request->post('own_backup', '') === '1');
        if ($needsBackup !== null) {
            $session->set('lstr_flash_error', $needsBackup);
            $session->set(self::SESSION_BACK_TO_PREVIEW, true);
            return Response::redirect($baseUrl . "/admin/import/{$source}/preview");
        }

        // What the import reads stays for a while after it (plan E, S5 = A): this session's
        // keep from its last import of this source, or a new one, held exclusively until
        // the run is done, so nothing removes what the importer reads. One that's in use
        // or gone refuses here, before the run's row, like the backup step.
        $adminId = (int) $session->get('lstr_admin_id', 0);
        $things  = $this->runThings($options, $dumpPrefix);
        $keep    = $this->keepForRun($source, $adminId, $things, $this->connectionKind($source, $credentials, $dumpPrefix !== null));
        if ($keep instanceof Response) {
            return $keep;
        }

        // 1. The run's lock and row, before anything else, and it's the session's run
        // from now on. Its keep belongs to it from now on too.
        $runs    = $this->runs();
        $report  = $this->startingReport($source, $options, $credentials, $dumpPrefix !== null, $adminId);
        $run     = $runs->start($report, $adminId);
        $session->remove(self::SESSION_RESULT);
        $session->set(self::SESSION_RUN, ['source' => $source, 'id' => $run->id, 'report' => null, 'why' => $run->noRow, 'floor' => null]);
        // A keep whose record can't be changed can't promise anything about this run, so
        // the run doesn't start (below, before the importer), and the keep stays as it was.
        $handedOn = $keep === null || $this->keeps()->handOn($keep, $run->id);

        $result        = null;
        $error         = '';
        $backToPreview = false;
        $refused       = false; // nothing can have been written
        $failure       = null;
        $started       = false; // the importer's run() was reached

        // 2. The importer.
        try {
            if (!$handedOn) {
                throw new ImportFailure(self::KEEP_UNWRITABLE);
            }

            // An import decides which member tables are free and claims them later, so
            // nothing else can make or record one until it's done.
            $claims = MemberTableClaims::for($this->app->getDatabase(), $this->app->getConfig());

            // An importer that changes members does it holding each member's address
            // lock, and checks it still holds this one after each attempt. All of it
            // is on Luster's own connection, which is the import's target.
            if ($adapter instanceof WritesMembers) {
                $adapter->useLocks(ImportLocks::for($this->app, $claims));
            }

            // Inside the run lock: the template check revision moves on before the
            // importer's first write and again when it ends, however it ends.
            $db         = $this->app->getDatabase();
            $runAdapter = static function (\PDO $sourcePdo, \PDO $targetPdo) use ($adapter, $options, &$started, $db): ImportResult {
                $started = true;
                return TemplateCheckRevision::duringImport(
                    $db,
                    static fn(): ImportResult => $adapter->run($sourcePdo, $targetPdo, $options),
                );
            };

            if ($source === 'bellabuffs' || $dumpPrefix !== null) {
                $targetPdo = $this->app->getDatabase()->pdo();
                $result    = $claims->run(static function () use ($runAdapter, $targetPdo): ImportResult {
                    return $runAdapter($targetPdo, $targetPdo);
                });
            } else {
                $guardError = $this->validateStoredCredentials($credentials);
                if ($guardError !== null) {
                    throw new ImportFailure($guardError);
                }
                $sourcePdo = $adapter->openConnection($credentials);
                $targetPdo = $this->app->getDatabase()->pdo();
                $result    = $claims->run(static function () use ($runAdapter, $sourcePdo, $targetPdo): ImportResult {
                    return $runAdapter($sourcePdo, $targetPdo);
                });
            }
        } catch (MemberConfirmationChanged | MemberTablesBusy $e) {
            // Nothing was written. An uploaded file's tables stay, to look at again.
            $backToPreview = true;
            $refused       = true;
            $error         = ImportError::message($e);
        } catch (\Throwable $e) {
            // Refused: the importer said so, or it never started (the connection
            // failed, say). Either way nothing was written.
            $error   = ImportError::message($e);
            $refused = $e instanceof ImportRefused || !$started;
            $failure = $e;

            // PHP's error log is a file, so this is fine even with a save left open.
            error_log('[Luster] Import failed: ' . $e::class . ': ' . $e->getMessage() . "\n" . $e->getTraceAsString());
        } finally {
            // An import can make or adopt member tables on this connection, even one that
            // failed partway, and something earlier in the request may already have asked
            // about them. The next check reads what's really there.
            $this->app->getDatabase()->forgetTables();
        }

        // 3. Tidying. A save the importer couldn't undo can still be open on Luster's
        // connection, and any statement there (a DROP TABLE commits) could save it.
        try {
            $leftOpen = !self::noSaveLeftOpen($this->app->getDatabase()->pdo());
        } catch (\Throwable) {
            $leftOpen = false; // no connection, so nothing open on it
        }

        // A kept import's tables and files stay (its keep removes them); without a keep,
        // they're tidied away as soon as the import is done with them.
        if ($keep === null && $dumpPrefix !== null && !$backToPreview && !$leftOpen) {
            $this->cleanupDumpTables();
            $session->remove(self::SESSION_DUMP_PREFIX);
            $session->remove(self::SESSION_DUMP_TABLES);
        }

        if (!$leftOpen) {
            if ($result !== null) {
                $this->logImport($source, $result, $adminId);
            }
            if ($failure !== null) {
                try {
                    (new ErrorLogRepo($this->app->getDatabase()))->log(
                        'Import failed (' . $source . '): ' . $failure::class . ': ' . $failure->getMessage(),
                        'error',
                        $failure->getFile() . ':' . $failure->getLine(),
                    );
                } catch (\Throwable) {
                    // Non-fatal: a logging failure must not mask the original import error.
                }
            }
        }

        if ($keep === null && $result !== null) {
            $session->remove(self::SESSION_CREDS);
            $session->remove(self::SESSION_SCOPE);
            $session->remove(self::SESSION_ZIP_PATH);
            $this->cleanupBbTempFiles();
        }

        // 4. The row, then its lock. A report the row couldn't take stays in the session.
        $final = (new ImportReport(
            $report->header,
            ImportReport::outcomeOf($result, $refused),
            $result,
            $result === null ? $error : '',
            $report->dispositions,
        ))->finishedAt(gmdate('Y-m-d\TH:i:s\Z'));
        $kept = $runs->finish($run, $final);
        if (!$kept['saved']) {
            $session->set(self::SESSION_RUN, [
                'source' => $source,
                'id'     => $run->id,
                'report' => $kept['json'],
                'why'    => $run->noRow !== '' ? $run->noRow : ImportRun::NOT_WRITTEN,
                // A run with no row: the highest row as it finished, so /result can
                // tell a later run (one whose request ended before it saved this) from
                // an earlier one.
                'floor'  => $kept['floor'],
            ]);
        }

        // 5. What it read is kept for KEEP_SECONDS from now, then its keep is let go of.
        // The session keeps the connection details and Options for as long (Run again is
        // the Preview again).
        // One that couldn't be handed on stays as it was (the run didn't start).
        if ($keep !== null) {
            try {
                if ($handedOn && $this->keeps()->keepAfterRun($keep, $run->id, $things, $this->app->getDatabase()->pdo())) {
                    // The Options this run read with, for its Compare: the Options step can
                    // change the session's afterwards (another Source ID, another table
                    // prefix), and a Compare has to read what this run read.
                    $ranWith = $scopePost;
                    unset($ranWith['_member_consent']);
                    $session->set(self::SESSION_KEEP, ['handle' => $keep->handle, 'source' => $source, 'run' => $run->id, 'options' => $ranWith]);
                }
            } finally {
                $keep->release();
            }
        }

        if ($backToPreview) {
            $session->set('lstr_flash_error', $error);
            // The wizard's script posts this form in the background, stops at this
            // redirect and always loads /result next, so /result has to know too.
            $session->set(self::SESSION_BACK_TO_PREVIEW, true);
            return Response::redirect($baseUrl . "/admin/import/{$source}/preview");
        }

        return Response::redirect($baseUrl . "/admin/import/{$source}/result");
    }

    /** Where runs are kept (ImportRuns::for() unless a test gave one). */
    private function runs(): ImportRuns
    {
        return $this->runs ??= ImportRuns::for($this->app);
    }

    /**
     * How the Preview opens a connection of its own to Luster's database: a new one
     * each time (Database connects when asked), unless a test gave its own. It's never
     * the import's connection, so nobody else sees what the Preview keeps there
     * (AddressMatcher's temporary tables), and it goes when the connection closes.
     *
     * @return \Closure(): \PDO
     */
    private function ownConnection(): \Closure
    {
        if ($this->ownConnection !== null) {
            return $this->ownConnection;
        }
        $config = $this->app->getConfig();
        return static fn(): \PDO => (new Database($config))->pdo();
    }

    /**
     * The report a run starts with: its header, from what the wizard knows now. The
     * connection and picture places are named by kind only, never an address, a
     * path or a login.
     */
    private function startingReport(string $source, ImportOptions $options, mixed $credentials, bool $dump, int $adminId): ImportReport
    {
        $connection = $this->connectionKind($source, $credentials, $dump);

        if ($source === 'bellabuffs') {
            $pictures = $options->bbButtonsDir !== '' ? 'server_folder' : 'none';
            $places   = [];
        } else {
            $pictures = match ($options->imageMode) {
                'zip'   => 'zip',
                'auto'  => 'auto',
                default => 'none',
            };
            $places = $pictures === 'auto'
                ? array_keys(array_filter(['server_path' => $options->imagePath !== '', 'web_address' => $options->imageUrl !== '']))
                : [];
        }

        $header = ImportReport::header(
            $source,
            $this->sourceName($source),
            $adminId,
            (string) $this->app->getSession()->get('lstr_admin_username', ''),
            $connection,
            $options->pickedSteps(),
            $options->conflictStrategy,
            $pictures,
            $places,
            gmdate('Y-m-d\TH:i:s\Z'),
        );

        return new ImportReport($header, ImportReport::RUNNING, null, '', $source === 'fanatically' ? FanaticallyDispositions::all() : []);
    }

    /** How the import reaches the old data, by kind only: files, sql_file, same_database or live. */
    private function connectionKind(string $source, mixed $credentials, bool $dump): string
    {
        return match (true) {
            $source === 'bellabuffs' => 'files',
            $dump                    => 'sql_file',
            $this->readsLustersOwnDatabase($credentials) => 'same_database',
            default                  => 'live',
        };
    }

    /** The activity log's line for an import that gave back a result. Never fails the import. */
    private function logImport(string $source, ImportResult $result, int $adminId): void
    {
        try {
            $summary = sprintf(
                'Import from %s (%s): %d records imported, %d skipped, %d images copied.',
                $this->sourceName($source),
                $result->schemaVariant,
                $result->totalImported(),
                $result->totalSkipped(),
                $result->totalImagesCopied(),
            );
            (new ActivityRepo($this->app->getDatabase()))->log($adminId ?: null, 'import.run', $summary, (string) ($_SERVER['REMOTE_ADDR'] ?? ''));
        } catch (\Throwable) {
            // Non-fatal: a logging failure must not undo a completed import.
        }
    }

    /**
     * The session's current run for $source, read for /result and the download.
     *
     * Usually that's SESSION_RUN: its row, or the session's copy when the row
     * couldn't hold the report. A later run of this source by this admin, whose
     * request ended before it could say so (the host stopped it), wins: a row above
     * both the session's run and the last Preview (SESSION_RUN_AFTER). The session's
     * run is placed by its row id, or, for a run with no row, by the highest row as
     * it finished ('floor').
     *
     * A run with no row whose floor couldn't be read can't be placed: a row started
     * since the last Preview may be a later run, or another browser's run from before
     * this one. So nothing is swapped in. Its own report is shown, and that row is
     * named ('other') so the page can say Luster couldn't tell which came first.
     *
     * @return array{report: ImportReport|null, state: string, error: string, saved: bool, why: string, other: ?int, id: ?int, row: array<string,mixed>|null}|null
     *         null when this session has no run of $source
     */
    private function currentRun(string $source): ?array
    {
        $session = $this->app->getSession();
        $adminId = (int) $session->get('lstr_admin_id', 0);

        $pointer = $session->get(self::SESSION_RUN);
        $pointer = is_array($pointer) && ($pointer['source'] ?? null) === $source ? $pointer : null;
        $runId   = is_int($pointer['id'] ?? null) ? $pointer['id'] : null;
        $floor   = $runId ?? (is_int($pointer['floor'] ?? null) ? $pointer['floor'] : null);

        $after = $session->get(self::SESSION_RUN_AFTER);
        $after = is_array($after) && ($after['source'] ?? null) === $source && ($after['admin'] ?? null) === $adminId
            && is_int($after['after'] ?? null) ? $after['after'] : null;

        $unplaced = $pointer !== null && $runId === null && $floor === null;
        $since    = $unplaced ? null : ($after === null ? $floor : max($after, $floor ?? 0));
        if ($since !== null) {
            $newer = $this->newestRunSince($adminId, $source, $since);
            if ($newer !== null) {
                return $this->savedRun($newer);
            }
        }

        if ($pointer === null) {
            return null;
        }

        if (is_string($pointer['report'] ?? null)) {
            try {
                $report = ImportReport::fromJson($pointer['report']);
                $error  = '';
            } catch (ImportFailure $e) {
                $report = null;
                $error  = $e->getMessage();
            }
            return [
                'report' => $report,
                'state'  => '',
                'error'  => $error,
                'saved'  => false,
                'why'    => (string) ($pointer['why'] ?? ''),
                'other'  => $unplaced && $after !== null ? $this->newestRunSince($adminId, $source, $after) : null,
                'id'     => $runId,
                'row'    => null,
            ];
        }

        return $runId !== null ? $this->savedRun($runId) : null;
    }

    /** This admin's newest run of $source above $afterId, or null (also when that can't be read). */
    private function newestRunSince(int $adminId, string $source, int $afterId): ?int
    {
        try {
            return $this->runs()->newestSince($adminId, $source, $afterId);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * A run from its row (ImportRuns::load()).
     *
     * @return array{report: ImportReport|null, state: string, error: string, saved: bool, why: string, other: ?int, id: ?int, row: array<string,mixed>|null}
     */
    private function savedRun(int $id): array
    {
        try {
            $loaded = $this->runs()->load($id);
        } catch (\Throwable $e) {
            error_log('[Luster] Import history: run #' . $id . ' could not be read: ' . $e::class . ': ' . $e->getMessage());
            return ['report' => null, 'state' => '', 'error' => "Luster couldn't read this import's report.", 'saved' => true, 'why' => '', 'other' => null, 'id' => $id, 'row' => null];
        }
        if ($loaded === null) {
            return ['report' => null, 'state' => '', 'error' => "Luster couldn't find this import's report.", 'saved' => true, 'why' => '', 'other' => null, 'id' => $id, 'row' => null];
        }
        return ['report' => $loaded['report'], 'state' => $loaded['state'], 'error' => $loaded['error'], 'saved' => true, 'why' => '', 'other' => null, 'id' => $id, 'row' => $loaded['row']];
    }

    // -----------------------------------------------------------------------
    // Step 5 result page
    // GET /admin/import/{source}/result
    // -----------------------------------------------------------------------

    /**
     * Renders the session's current run (step 5), whatever its outcome (currentRun()).
     *
     * A run the importer gave a result for shows the result page; one with none (it
     * failed, it was refused before it started, or its row still says running) shows
     * the run's status page, with what its lock says (runPage()). With no run at all,
     * it goes to /connect, the wizard's retry path. A run that said to go back to the
     * Preview sends you there, once.
     */
    public function result(Request $request, array $params): Response
    {
        $source  = $this->resolveSource($params);
        $session = $this->app->getSession();
        $baseUrl = $this->app->getBaseUrl();

        if ($source === null) {
            return Response::redirect($baseUrl . '/admin/import');
        }

        if ($session->get(self::SESSION_BACK_TO_CONNECT) !== null) {
            $session->remove(self::SESSION_BACK_TO_CONNECT);
            return Response::redirect($baseUrl . "/admin/import/{$source}/connect");
        }

        if ($session->get(self::SESSION_BACK_TO_PREVIEW) !== null) {
            $session->remove(self::SESSION_BACK_TO_PREVIEW);
            return Response::redirect($baseUrl . "/admin/import/{$source}/preview");
        }

        $current = $this->currentRun($source);
        if ($current === null) {
            // No run in this session: nothing has been run yet. /connect is where the
            // wizard starts again.
            return Response::redirect($baseUrl . "/admin/import/{$source}/connect");
        }

        return $this->runPage($current, $source, true, [
            $this->crumb('Import Data', $this->adminUrl('/admin/import')),
            $this->crumb($this->sourceName($source)),
        ]);
    }

    /**
     * One run's page, for the wizard's step 5 and for the history: the result page
     * when the importer gave a result (its banner follows the outcome), else the
     * run's status page. A Fanatically run's page also has the Templates line.
     *
     * @param array{report: ImportReport|null, state: string, error: string, saved: bool, why: string, other: ?int, id: ?int} $current
     * @param list<array{label:string,url?:string|null}> $crumbs
     */
    private function runPage(array $current, string $source, bool $inWizard, array $crumbs): Response
    {
        $report   = $current['report'];
        $runId    = $current['saved'] ? $current['id'] : null;
        $notSaved = $current['saved'] ? '' : ($current['why'] === ImportRun::NO_TABLE ? ImportRun::NO_TABLE : 'not_saved');
        $data     = [
            'source'      => $source,
            'source_name' => $this->sourceName($source),
            'report'      => $report,
            'outcome'     => $report?->outcome ?? '',
            'error'       => $report !== null ? $report->error : $current['error'],
            'state'       => $current['state'],
            'not_saved'   => $notSaved,
            'other_run'   => $current['other'],
            'run_id'      => $runId,
            'in_wizard'   => $inWizard,
            'report_url'  => $runId !== null ? '/admin/import/runs/' . $runId . '/report' : '/admin/import/' . $source . '/report',
            // The wizard's step 5 only: what's still kept for this run, and what Forget said.
            'kept'          => $inWizard ? $this->keptFor($source, $current) : null,
            // A Fanatically run with a row: its Compare card (_compare.php).
            'compare'       => $source === 'fanatically' && $runId !== null ? $this->compareCard($runId, $inWizard) : null,
            'flash_success' => '',
            'flash_error'   => '',
        ];
        // What Forget or a Compare said, on whichever page they came back to.
        $session = $this->app->getSession();
        $data['flash_success'] = (string) ($session->get('lstr_flash_success') ?? '');
        $data['flash_error']   = (string) ($session->get('lstr_flash_error') ?? '');
        $session->remove('lstr_flash_success');
        $session->remove('lstr_flash_error');

        if ($report !== null && $report->result !== null) {
            $data['result']    = $report->result;
            $data['templates'] = $source === 'fanatically' ? $this->templateLine($report->result) : null;
            return $this->adminLayout('admin/import/import-wizard/result.php', 'Import Results', 'import', $data, '', $crumbs);
        }

        return $this->adminLayout('admin/import/import-wizard/run-status.php', 'Import Results', 'import', $data, '', $crumbs);
    }

    /**
     * The Templates line of a Fanatically import's page (plan B, and G.5's rule):
     * for each listing it brought (its listing map), the last template import that
     * saved a template for that listing, and for the site-wide templates the last
     * one that saved any. A listing with none has no saved record: none was made, or
     * its record was deleted. A template upload isn't tied to one data import, so
     * every template import's coverage counts.
     *
     * A report too big for its budget keeps only part of its listing map
     * (ImportReport::encode()): then the line is about the listings the report kept,
     * and says how many more it left out ('cut'), which it never counts either way.
     *
     * @return array{readable: bool, listings: int, cut: int, covered: list<array{title: string, run: int, date: ?string}>, none: list<string>, site: ?array{run: int, date: ?string}}
     */
    private function templateLine(ImportResult $result): array
    {
        $listings = [];
        foreach ($result->listingMap as $entry) {
            if ($entry['luster_id'] !== null && $entry['outcome'] !== 'not_imported') {
                $listings[(int) $entry['luster_id']] = (string) $entry['title'];
            }
        }

        try {
            $imports = $this->runs()->templateCoverage();
        } catch (\Throwable $e) {
            error_log('[Luster] Import history: template imports could not be read: ' . $e::class . ': ' . $e->getMessage());
            return ['readable' => false, 'listings' => count($listings), 'cut' => $result->listingMapCut, 'covered' => [], 'none' => [], 'site' => null];
        }

        // Oldest first, so the last one that reached a place is the one kept.
        $byListing = [];
        $site      = null;
        foreach ($imports as $import) {
            $at = ['run' => $import['id'], 'date' => $import['finished_at']];
            foreach (array_keys($import['coverage']->listings()) as $listingId) {
                $byListing[$listingId] = $at;
            }
            if ($import['coverage']->siteWide()) {
                $site = $at;
            }
        }

        $covered = [];
        $none    = [];
        foreach ($listings as $listingId => $title) {
            if (isset($byListing[$listingId])) {
                $covered[] = ['title' => $title] + $byListing[$listingId];
            } else {
                $none[] = $title;
            }
        }

        return ['readable' => true, 'listings' => count($listings), 'cut' => $result->listingMapCut, 'covered' => $covered, 'none' => $none, 'site' => $site];
    }

    // -----------------------------------------------------------------------
    // Report download
    // GET /admin/import/{source}/report
    // -----------------------------------------------------------------------

    /**
     * The session's current run's report (currentRun()) as a plain-text download
     * (ImportReport::toText()). With no run, or a report that can't be read, it goes
     * back to the import index.
     */
    public function downloadReport(Request $request, array $params): Response
    {
        $source  = $this->resolveSource($params);
        $current = $source !== null ? $this->currentRun($source) : null;

        if ($current === null || $current['report'] === null) {
            return Response::redirect($this->app->getBaseUrl() . '/admin/import');
        }

        return Response::download($this->reportText($current, $current['saved'] ? $current['id'] : null), 'luster-import-report.txt', 'text/plain; charset=UTF-8');
    }

    // -----------------------------------------------------------------------
    // Forget the old database now
    // POST /admin/import/{source}/forget
    // -----------------------------------------------------------------------

    /**
     * Removes what this session's last import of $source kept (its keep: the staging
     * tables and uploaded files), if nobody's using it, and lets go of the connection
     * details and Options with it. Back to /result, which says what happened. One in use
     * stays until it's let go of or its time is up.
     */
    public function forgetKept(Request $request, array $params): Response
    {
        $source  = $this->resolveSource($params);
        $session = $this->app->getSession();
        $baseUrl = $this->app->getBaseUrl();

        if ($source === null || !$request->isPost()) {
            return Response::redirect($baseUrl . '/admin/import');
        }

        $handle = $this->sessionKeepHandle($source);
        $why    = $handle !== null
            ? $this->keeps()->forget($handle, (int) $session->get('lstr_admin_id', 0), $this->app->getDatabase()->pdo())
            : ImportKeeps::GONE;

        if ($why === ImportKeeps::BUSY || $why === ImportKeeps::SAVE_OPEN) {
            $session->set('lstr_flash_error', 'Luster is using the old database for something else right now (a Preview or a Compare in another tab), so it can\'t let go of it yet. Try again in a moment. It lets go of it by itself once its time is up.');
        } else {
            $this->endKeptSession();
            $session->set('lstr_flash_success', 'Luster has let go of the old database: the connection details and anything you uploaded for this import are gone. To import again, connect again.');
        }

        return Response::redirect($baseUrl . "/admin/import/{$source}/result");
    }

    // -----------------------------------------------------------------------
    // Import history
    // GET  /admin/import/history
    // GET  /admin/import/runs/{id}
    // GET  /admin/import/runs/{id}/report
    // POST /admin/import/runs/{id}/delete
    // -----------------------------------------------------------------------

    /** How many runs one page of the history shows. */
    private const HISTORY_PER_PAGE = 50;

    /**
     * Every import Luster kept, newest first, 50 a page: when, what, how it ended,
     * its totals, who ran it, and links to its page and report. Template imports are
     * in it too. Every admin sees every import, as with the activity log.
     */
    public function history(Request $request, array $params): Response
    {
        $session = $this->app->getSession();
        $success = (string) ($session->get('lstr_flash_success') ?? '');
        $error   = (string) ($session->get('lstr_flash_error') ?? '');
        $session->remove('lstr_flash_success');
        $session->remove('lstr_flash_error');

        $page = filter_var($request->query('page', '1'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $page = is_int($page) ? $page : 1;

        $history    = null;
        $unreadable = false;
        try {
            $history = $this->runs()->history($page, self::HISTORY_PER_PAGE);
        } catch (\Throwable $e) {
            error_log('[Luster] Import history could not be read: ' . $e::class . ': ' . $e->getMessage());
            $unreadable = true;
        }

        $runs = [];
        foreach ($history['rows'] ?? [] as $row) {
            $runs[] = $row + ['source_name' => $this->sourceName((string) $row['source'])];
        }
        $total = (int) ($history['total'] ?? 0);

        return $this->adminLayout('admin/import/history.php', 'Import History', 'import', [
            'runs'       => $runs,
            'total'      => $total,
            'page'       => $page,
            'pages'      => max(1, (int) ceil($total / self::HISTORY_PER_PAGE)),
            'per_page'   => self::HISTORY_PER_PAGE,
            'kept'       => $history !== null,
            'unreadable' => $unreadable,
            'success'    => $success,
            'error'      => $error,
        ], '', [
            $this->crumb('Import Data', $this->adminUrl('/admin/import')),
            $this->crumb('Import History'),
        ]);
    }

    /** One run's page from its saved report (runPage()). One that isn't there goes back to the history. */
    public function showRun(Request $request, array $params): Response
    {
        $id      = self::runIdOf($params);
        $current = $id !== null ? $this->savedRun($id) : null;
        if ($current === null || $current['row'] === null) {
            $this->app->getSession()->set('lstr_flash_error', $current['error'] ?? "Luster couldn't find this import's report.");
            return Response::redirect($this->app->getBaseUrl() . '/admin/import/history');
        }

        $source = (string) $current['row']['source'];

        return $this->runPage($current, $source, false, [
            $this->crumb('Import Data', $this->adminUrl('/admin/import')),
            $this->crumb('Import History', $this->adminUrl('/admin/import/history')),
            $this->crumb($this->sourceName($source) . ' #' . $id),
        ]);
    }

    /** One run's report as a plain-text download (ImportReport::toText()). */
    public function runReport(Request $request, array $params): Response
    {
        $id      = self::runIdOf($params);
        $current = $id !== null ? $this->savedRun($id) : null;
        if ($current === null || $current['report'] === null) {
            $this->app->getSession()->set('lstr_flash_error', $current['error'] ?? "Luster couldn't find this import's report.");
            return Response::redirect($this->app->getBaseUrl() . '/admin/import/history');
        }

        return Response::download($this->reportText($current, $id), 'luster-import-report-' . $id . '.txt', 'text/plain; charset=UTF-8');
    }

    // -----------------------------------------------------------------------
    // Compare with Fanatically
    // POST /admin/import/runs/{id}/compare
    // -----------------------------------------------------------------------

    /**
     * Compares the old Fanatically database with what's in Luster now (plan design F)
     * and saves the result in the run's checks, then goes back to the page it came
     * from (step 5, or the run's page in the history).
     *
     * It reads the old database the way the run did, through this session's keep, and
     * only while that keep belongs to this run: a connection kept for one run is never
     * used for another's Compare. It holds the keep shared while it reads, so nothing
     * removes what it reads halfway. Once the keep is gone, the page says to connect
     * again and import again (Skip adds only what's new), then compare from that one.
     */
    public function compareRun(Request $request, array $params): Response
    {
        $session = $this->app->getSession();
        $baseUrl = $this->app->getBaseUrl();
        $id      = self::runIdOf($params);
        if ($id === null || !$request->isPost()) {
            return Response::redirect($baseUrl . '/admin/import/history');
        }
        $back = $baseUrl . ((string) $request->post('from', '') === 'wizard' ? '/admin/import/fanatically/result' : '/admin/import/runs/' . $id);

        $current = $this->savedRun($id);
        if ($current['row'] === null || $current['row']['source'] !== 'fanatically') {
            $session->set('lstr_flash_error', $current['row'] === null ? ($current['error'] !== '' ? $current['error'] : "Luster couldn't find this import's report.") : 'Only a Fanatically import can be compared with Fanatically.');
            return Response::redirect($back);
        }

        $adminId = (int) $session->get('lstr_admin_id', 0);
        $handle  = $this->sessionKeepHandle('fanatically');
        $ranWith = $this->optionsRunWith($id);
        $keep    = $handle !== null && $ranWith !== null && $this->wizardSetUpForAnother('fanatically') === null
            ? $this->keeps()->use($handle, $adminId, 'fanatically', $id, $this->app->getDatabase()->pdo())
            : ImportKeeps::GONE;
        if (!$keep instanceof ImportKeep) {
            $session->set('lstr_flash_error', match ($keep) {
                ImportKeeps::BUSY      => 'Luster is running this import right now, or tidying away what it kept, so it can\'t compare yet. Try again in a moment.',
                ImportKeeps::OTHER_RUN => 'The old database Luster keeps belongs to a later import now. Compare from that import\'s page.',
                default                => self::COMPARE_NEEDS_CONNECTION,
            });
            return Response::redirect($back);
        }

        try {
            set_time_limit(0); // like Run: a big site takes a while to read
            $options     = ImportOptions::fromPost($ranWith);
            $credentials = $session->get(self::SESSION_CREDS);
            $target      = $this->app->getDatabase()->pdo();
            $adapter     = new FanaticallyImportSource();
            // Members are matched the way the database matches addresses, in temporary
            // tables on a connection of its own (AddressMatcher), as in the Preview.
            $adapter->useOwnConnection($this->ownConnection());
            if ($session->get(self::SESSION_DUMP_PREFIX) !== null) {
                $sourcePdo = $target;
            } else {
                $guardError = $this->validateStoredCredentials($credentials);
                if ($guardError !== null) {
                    throw new ImportFailure($guardError);
                }
                $sourcePdo = $adapter->openConnection($credentials);
            }
            $reads      = $this->whatItReads('fanatically', $options);
            $comparison = $adapter->compare(
                $sourcePdo,
                $target,
                $options,
                ['at' => gmdate('Y-m-d\TH:i:s\Z'), 'copy' => ['kind' => $reads['kind'], 'where' => $reads['where'], 'uploaded' => $reads['uploaded']]],
                $current['report']?->result?->listingMap ?? [],
            );
        } catch (\Throwable $e) {
            $session->set('lstr_flash_error', "Luster couldn't compare: " . ImportError::message($e));
            return Response::redirect($back);
        } finally {
            $keep->release();
        }

        // Under another Source ID, Compare would look for another site's records.
        $runKey = (string) $current['row']['source_key'];
        if ($runKey !== '' && $comparison->sourceKey() !== '' && $comparison->sourceKey() !== $runKey) {
            $session->set('lstr_flash_error', "Luster didn't compare: this import was for Source ID {$runKey}, but the old database gives {$comparison->sourceKey()} now (its address in Fanatically may have changed), and its listings in Luster are under {$runKey}.");
            return Response::redirect($back);
        }

        if ($this->runs()->saveCompare($id, $comparison)) {
            $session->set('lstr_flash_success', 'Compared with Fanatically. What Luster found is below.');
        } else {
            $session->set('lstr_flash_error', "Luster compared, but couldn't save what it found (the details are in your server's PHP error log). Try again.");
        }

        return Response::redirect($back);
    }

    /**
     * A Fanatically run page's Compare card: its last Compare (or why it can't be read),
     * and whether Compare can run now: this session's keep is this admin's, belongs to
     * this run and hasn't run out, and the wizard is set up for Fanatically.
     *
     * @return array{run_id: int, last: ?FanaticallyComparison, error: string, can: bool, from: string}
     */
    private function compareCard(int $runId, bool $inWizard): array
    {
        $last   = $this->runs()->lastCompare($runId);
        $handle = $this->sessionKeepHandle('fanatically');
        $record = $handle !== null ? $this->keeps()->read($handle) : null;
        $can    = $record !== null
            && $record['run'] === $runId
            && $record['admin'] === (int) $this->app->getSession()->get('lstr_admin_id', 0)
            && $record['expires'] > $this->keeps()->now()
            && $this->optionsRunWith($runId) !== null
            && $this->wizardSetUpForAnother('fanatically') === null;

        return ['run_id' => $runId, 'last' => $last['compare'], 'error' => $last['error'], 'can' => $can, 'from' => $inWizard ? 'wizard' : 'history'];
    }

    /**
     * The Options run $id read with (run() keeps them with the session's keep), while
     * that keep still belongs to it; null otherwise. Compare reads with these, never the
     * session's Options, which the Options step can change after the run.
     *
     * @return array<string, mixed>|null
     */
    private function optionsRunWith(int $id): ?array
    {
        $kept = $this->app->getSession()->get(self::SESSION_KEEP);
        return is_array($kept) && ($kept['run'] ?? null) === $id && is_array($kept['options'] ?? null) ? $kept['options'] : null;
    }

    /** Why a run's Compare can't read the old database now (its keep is gone). */
    private const COMPARE_NEEDS_CONNECTION = 'Compare reads the old database, which Luster keeps connected for 2 hours after an import, and that time is over for this one. To compare, connect again and import again (Skip adds only what\'s new), then compare from that import\'s page.';

    /**
     * A saved run's report as text (ImportReport::toText()), with its last Compare when
     * it has one.
     *
     * @param array{report: ImportReport|null, state: string} $current
     */
    private function reportText(array $current, ?int $id): string
    {
        $text = $current['report']->toText($current['state']);
        if ($id === null) {
            return $text;
        }
        $compare = $this->runs()->lastCompare($id)['compare'];

        return $compare === null ? $text : rtrim($text) . "\n\n" . implode("\n", $compare->textLines()) . "\n";
    }

    /**
     * Deletes one run's report (Star's S2: kept until you delete it), never one that's
     * still running (ImportRuns::delete()). Back to the history either way.
     */
    public function deleteRun(Request $request, array $params): Response
    {
        $session = $this->app->getSession();
        $back    = $this->app->getBaseUrl() . '/admin/import/history';
        $id      = self::runIdOf($params);
        if ($id === null || !$request->isPost()) {
            return Response::redirect($back);
        }

        try {
            $done = $this->runs()->delete($id);
        } catch (\Throwable $e) {
            $session->set('lstr_flash_error', "Luster couldn't delete that report: " . ImportError::detail($e));
            return Response::redirect($back);
        }

        if ($done === ImportRuns::DELETED) {
            $session->set('lstr_flash_success', 'Import report #' . $id . ' deleted.');
            try {
                $adminId = (int) $session->get('lstr_admin_id', 0);
                (new ActivityRepo($this->app->getDatabase()))->log($adminId ?: null, 'import.report_deleted', 'Deleted import report #' . $id . '.', (string) ($_SERVER['REMOTE_ADDR'] ?? ''));
            } catch (\Throwable) {
                // Non-fatal: the report is gone either way.
            }
        } elseif ($done === ImportRuns::STILL_RUNNING) {
            $session->set('lstr_flash_error', "That import is still running. Its report can be deleted once it's done.");
        } else {
            $session->set('lstr_flash_error', "That report isn't in the history any more.");
        }

        return Response::redirect($back);
    }

    /** A run id from the address, or null when it isn't a whole number above zero. */
    private static function runIdOf(array $params): ?int
    {
        $id = filter_var($params['id'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        return is_int($id) ? $id : null;
    }

    // -----------------------------------------------------------------------
    // SQL dump upload (called from Connect step)
    // POST /admin/import/{source}/upload-dump
    // -----------------------------------------------------------------------

    /**
     * Dedicated route for SQL dump uploads, delegating to handleDumpUpload().
     *
     * Provided as a separate POST endpoint for cases where the Connect step
     * form separates the dump upload from the credential form.
     */
    public function uploadDump(Request $request, array $params): Response
    {
        $source  = $this->resolveSource($params);
        $session = $this->app->getSession();
        $baseUrl = $this->app->getBaseUrl();

        if ($source === null || !$request->isPost()) {
            return Response::redirect($baseUrl . '/admin/import');
        }

        $result = $this->handleDumpUpload($request, $source);
        return $result;
    }

    // -----------------------------------------------------------------------
    // Internal helpers
    // -----------------------------------------------------------------------

    /**
     * Processes a SQL dump upload and redirects to the scope step on success.
     * Used by both connect() (inline) and uploadDump() (dedicated route).
     */
    private function handleDumpUpload(Request $request, string $source): Response
    {
        $session = $this->app->getSession();
        $baseUrl = $this->app->getBaseUrl();

        $fileInfo = $request->file('sql_dump') ?? [];
        if (empty($fileInfo['tmp_name']) || ($fileInfo['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            $session->set('lstr_flash_error', 'No valid SQL file was uploaded.');
            return Response::redirect($baseUrl . "/admin/import/{$source}/connect");
        }

        // Clean up any leftover state from a previous run before starting fresh, what the
        // last import kept included.
        $this->letGoOfSessionKeep();
        $this->cleanupDumpTables();
        $session->remove(self::SESSION_SCOPE);
        $session->remove(self::SESSION_ZIP_PATH);
        $session->remove(self::SESSION_RESULT);
        $session->remove(self::SESSION_RUN);

        set_time_limit(0); // dump parsing + bulk inserts can be slow on large files

        $tempPrefix = 'lstr_tmp_' . bin2hex(random_bytes(8)) . '_';
        $pdo        = $this->app->getDatabase()->pdo();
        $loader     = new SqlDumpLoader();

        try {
            $tables = $loader->load($fileInfo['tmp_name'], $pdo, $tempPrefix);
        } catch (\RuntimeException $e) {
            $session->set('lstr_flash_error', 'SQL dump error: ' . ImportError::detail($e));
            return Response::redirect($baseUrl . "/admin/import/{$source}/connect");
        }

        if (empty($tables)) {
            $session->set('lstr_flash_error', 'No tables could be loaded from the SQL file.');
            return Response::redirect($baseUrl . "/admin/import/{$source}/connect");
        }

        $schemaVariant = SqlDumpLoader::inferSchemaVariant($tables);

        // inferSchemaVariant() only sees names; finding a Listing Admin install needs its
        // columns, which can only be read here, while the loaded tables are at hand.
        $session->remove(self::SESSION_LA_INSTALLS);
        if ($source === 'listing-admin') {
            $installs = ListingAdminImportSource::detectInstalls($pdo, $tables, $tempPrefix);
            $session->set(self::SESSION_LA_INSTALLS, $installs);
            if ($installs !== []) {
                $schemaVariant = 'listing_admin_3x';
            }
        }

        $session->set(self::SESSION_DUMP_PREFIX, $tempPrefix);
        $tables['_schema'] = $schemaVariant;
        // Rows the file had that couldn't be loaded, for the Options step to mention.
        // Kept with the tables, so it goes when they do.
        $tables['_refused'] = $loader->refusedRows();
        // When it was uploaded: the file is a copy of the old site from then, and the
        // Preview and step 5 say so (WhatItReads).
        $tables['_uploaded'] = time();
        $session->set(self::SESSION_DUMP_TABLES, $tables);
        $session->remove(self::SESSION_CREDS);

        // For Fanatically dump uploads, save the user-supplied prefix so the scope
        // step can carry it forward (SESSION_CREDS is cleared above for dump mode).
        if ($source === 'fanatically') {
            $session->set(self::SESSION_FN_PREFIX, trim((string) $request->post('fn_table_prefix', '')));
        }

        return Response::redirect($baseUrl . "/admin/import/{$source}/options");
    }

    /**
     * The Options step's check of the chosen Listing Admin prefix against the ticked
     * steps. preview() and run() repeat the same check (ListingAdminImportSource::
     * missingTables()). Returns the error to show, or '' when the tables are there.
     */
    private function checkLaTables(array $scopePost, bool $hasDump): string
    {
        $options = ImportOptions::fromPost($scopePost);
        $adapter = new ListingAdminImportSource();

        try {
            if ($hasDump) {
                $pdo = $this->app->getDatabase()->pdo();
            } else {
                $credentials = (array) ($this->app->getSession()->get(self::SESSION_CREDS) ?? []);
                $guardError  = $this->validateStoredCredentials($credentials);
                if ($guardError !== null) {
                    return $guardError;
                }
                $pdo = $adapter->openConnection($credentials);
            }
            $missing = $adapter->missingTables($pdo, $options);
        } catch (\Throwable $e) {
            return 'Could not check the Listing Admin tables: ' . ImportError::detail($e);
        }

        return $missing === [] ? '' : ListingAdminImportSource::missingTablesMessage($missing, $options->laTablePrefix);
    }

    /**
     * What Test Connection says about the Listing Admin installs it found.
     *
     * @param list<array{prefix: string, registry: string, listings: int}> $installs
     */
    private static function laInstallsLabel(array $installs): string
    {
        if ($installs === []) {
            return 'No Listing Admin tables found in this database.';
        }

        if (count($installs) === 1) {
            $install = $installs[0];
            $which   = $install['prefix'] !== '' ? "table prefix {$install['prefix']}" : 'no table prefix';
            return "Listing Admin ({$which}) — {$install['listings']} listing(s) found in `{$install['registry']}`";
        }

        $list = array_map(
            static fn(array $i): string => ($i['prefix'] !== '' ? $i['prefix'] : 'no prefix') . " ({$i['listings']} listings)",
            $installs
        );
        return 'Listing Admin — ' . count($installs) . ' installs found: ' . implode(', ', $list)
            . ". You'll choose one on the next step.";
    }

    /**
     * Returns the validated source slug from route params, or null if unrecognised.
     */
    private function resolveSource(array $params): ?string
    {
        $s = $params['source'] ?? '';
        return in_array($s, self::SUPPORTED_SOURCES, true) ? $s : null;
    }

    /**
     * Instantiates the correct ImportSourceInterface adapter for a given source slug.
     */
    private function getAdapter(string $source): ImportSourceInterface
    {
        return match ($source) {
            'enthusiast'    => new EnthusiastImportSource(),
            'listing-admin' => new ListingAdminImportSource(),
            'fanupdate'     => new FanUpdateImportSource(),
            'codesort'      => new CodeSortImportSource(),
            'bellabuffs'    => new BellaBuffsImportSource(),
            'fanatically'   => new FanaticallyImportSource(),
            default         => throw new ImportFailure("Unknown import source: {$source}"),
        };
    }

    /**
     * Returns the human-readable display name for a source slug.
     */
    private function sourceName(string $source): string
    {
        return match ($source) {
            'enthusiast'    => 'Enthusiast',
            'listing-admin' => 'Listing Admin',
            'fanupdate'     => 'FanUpdate',
            'codesort'      => 'CodeSort',
            'bellabuffs'    => 'BellaBuffs',
            'fanatically'   => 'Fanatically',
            ImportRunRepo::TEMPLATES => 'Fanatically templates',
            default         => $source,
        };
    }

    // -----------------------------------------------------------------------
    // BellaBuffs-specific flow
    // -----------------------------------------------------------------------

    /**
     * Handles the BellaBuffs connect step (step 2) — server-path or file-upload mode.
     *
     * In path mode, validates the folder path by calling BellaBuffsImportSource::testConnection().
     * In upload mode, moves members.txt (required) and newbies.txt (optional) to
     * storage/cache/ and records the paths in session. Both modes redirect to step 3
     * on success. On POST error, re-renders the form with the error message.
     */
    private function connectBellaBuffs(Request $request): Response
    {
        $session = $this->app->getSession();
        $baseUrl = $this->app->getBaseUrl();

        // Consume any flash error set by run() on import failure (same as shared connect()).
        $flashError = (string) ($session->get('lstr_flash_error') ?? '');
        $session->remove('lstr_flash_error');
        $error = $flashError;

        if ($request->isPost()) {
            // Start fresh — discard any previous BB temp files / state, and what the last
            // import kept
            $this->letGoOfSessionKeep();
            $this->cleanupBbTempFiles();
            $session->remove(self::SESSION_CREDS);
            $session->remove(self::SESSION_SCOPE);

            $connMode = (string) $request->post('bb_conn_mode', 'path');

            if ($connMode === 'upload') {
                // --- File upload mode
                $membersFile = $request->file('members_file') ?? [];
                if (empty($membersFile['tmp_name']) || ($membersFile['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                    $error = 'Please upload a members.txt file.';
                } elseif (strtolower(pathinfo((string) ($membersFile['name'] ?? ''), PATHINFO_EXTENSION)) !== 'txt') {
                    $error = 'The approved members file must be a .txt file.';
                } else {
                    $approvedDest = LUSTER_BASE . '/storage/cache/import_bb_approved_' . bin2hex(random_bytes(8)) . '.txt';
                    if (!move_uploaded_file($membersFile['tmp_name'], $approvedDest)) {
                        $error = 'Could not save uploaded members.txt.';
                    } else {
                        $session->set(self::SESSION_BB_APPROVED, $approvedDest);

                        // Optional newbies.txt upload
                        $newbiesFile = $request->file('newbies_file') ?? [];
                        if (!empty($newbiesFile['tmp_name']) && ($newbiesFile['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
                            $ext2 = strtolower(pathinfo((string) ($newbiesFile['name'] ?? ''), PATHINFO_EXTENSION));
                            if ($ext2 === 'txt') {
                                $pendingDest = LUSTER_BASE . '/storage/cache/import_bb_pending_' . bin2hex(random_bytes(8)) . '.txt';
                                if (move_uploaded_file($newbiesFile['tmp_name'], $pendingDest)) {
                                    $session->set(self::SESSION_BB_PENDING, $pendingDest);
                                }
                            }
                        } else {
                            $session->remove(self::SESSION_BB_PENDING);
                        }

                        $session->set(self::SESSION_CREDS, ['bb_mode' => 'upload']);
                        return Response::redirect($baseUrl . '/admin/import/bellabuffs/options');
                    }
                }
            } else {
                // --- Server path mode
                $folderPath = rtrim(trim((string) $request->post('bb_folder_path', '')), '/\\');
                $adapter    = new BellaBuffsImportSource();
                $connError  = $adapter->testConnection(['bb_path' => $folderPath, 'bb_mode' => 'path']);
                if ($connError !== null) {
                    $error = $connError;
                } else {
                    $session->set(self::SESSION_CREDS, [
                        'bb_mode'    => 'path',
                        'bb_path'    => $folderPath,
                    ]);
                    return Response::redirect($baseUrl . '/admin/import/bellabuffs/options');
                }
            }
        }

        return $this->adminLayout(
            'admin/import/import-wizard/connect-bellabuffs.php',
            'Connect to BellaBuffs',
            'import',
            [
                'source'      => 'bellabuffs',
                'source_name' => 'BellaBuffs',
                'error'       => $error,
                'conn_mode'   => $connMode ?? 'path',
            ],
            '',
            [
                $this->crumb('Import Data', $this->adminUrl('/admin/import')),
                $this->crumb('BellaBuffs'),
            ]
        );
    }

    /**
     * Handles the BellaBuffs scope step (step 3).
     *
     * Renders a target-listing selector and checkboxes for which data types to
     * import (approved members, pending members, affiliates, codes/buttons). For
     * server-path mode, probes the folder to determine which optional files
     * (newbies.txt, affiliates.txt, buttons.txt) are present so the template can
     * show only available options.
     */
    private function scopeBellaBuffs(Request $request): Response
    {
        $session = $this->app->getSession();
        $baseUrl = $this->app->getBaseUrl();

        $bbCreds = $session->get(self::SESSION_CREDS);
        if (!is_array($bbCreds)) {
            return Response::redirect($baseUrl . '/admin/import/bellabuffs/connect');
        }

        $bbMode = (string) ($bbCreds['bb_mode'] ?? 'path');

        if ($request->isPost()) {
            $scopePost = $request->postAll();
            $scopePost['source']          = 'bellabuffs';
            $scopePost['bb_mode']         = $bbMode;
            $scopePost['bb_folder_path']  = (string) ($bbCreds['bb_path'] ?? '');
            $session->set(self::SESSION_SCOPE, $scopePost);
            return Response::redirect($baseUrl . '/admin/import/bellabuffs/preview');
        }

        // Fetch listings for the selector
        $listings = [];
        try {
            $stmt = $this->app->getDatabase()->pdo()->query(
                "SELECT listingid, dbtable, COALESCE(NULLIF(subject,''), title, dbtable) AS label
                 FROM owned ORDER BY label ASC"
            );
            $listings = $stmt ? $stmt->fetchAll(\PDO::FETCH_ASSOC) : [];
        } catch (\Throwable) {}

        // What optional files are present (server-path mode)
        $hasNewbies    = false;
        $hasAffiliates = false;
        $hasButtons    = false;
        if ($bbMode === 'path') {
            $folder        = rtrim((string) ($bbCreds['bb_path'] ?? ''), '/\\');
            $hasNewbies    = $folder !== '' && is_readable($folder . '/newbies.txt');
            $hasAffiliates = $folder !== '' && is_readable($folder . '/affiliates.txt');
            $hasButtons    = $folder !== '' && is_readable($folder . '/buttons.txt');
        } elseif ($bbMode === 'upload') {
            $hasNewbies = $session->get(self::SESSION_BB_PENDING) !== null;
        }

        $old = (array) ($session->get(self::SESSION_SCOPE) ?? []);

        return $this->adminLayout(
            'admin/import/import-wizard/options-bellabuffs.php',
            'Import Options',
            'import',
            [
                'source'         => 'bellabuffs',
                'source_name'    => 'BellaBuffs',
                'listings'       => $listings,
                'bb_mode'        => $bbMode,
                'has_newbies'    => $hasNewbies,
                'has_affiliates' => $hasAffiliates,
                'has_buttons'    => $hasButtons,
                'old'            => $old,
            ],
            '',
            [
                $this->crumb('Import Data', $this->adminUrl('/admin/import')),
                $this->crumb('BellaBuffs', $this->adminUrl('/admin/import/bellabuffs/connect')),
            ]
        );
    }

    // -----------------------------------------------------------------------
    // What an import keeps (plan E, S5 = A)
    //
    // After every import the session keeps what it read: the connection details (only
    // here, never in a record), the Options, and the uploaded files and staging tables,
    // which a keep record names (ImportKeeps) for KEEP_SECONDS. Run again is the Preview
    // again. Nothing in the session removes a kept file or table itself: the keep does
    // (expiry, Forget, a new import), and every clean-up here leaves what any keep still
    // names.
    // -----------------------------------------------------------------------

    /** Where finished imports' keeps are: storage/cache, unless a test gave its own. */
    private function keeps(): ImportKeeps
    {
        return $this->keeps ??= ImportKeeps::for();
    }

    /**
     * The other source this session's wizard is set up for, when it isn't $source: the
     * source of its keep (from its last import) or, with $optionsToo, of its Options.
     * Null when they're $source's, or there's neither.
     *
     * The Options step asks only about the keep: a new connection keeps the last
     * Options until the new source's Options step saves its own, and only a keep holds
     * what another import read.
     */
    private function wizardSetUpForAnother(string $source, bool $optionsToo = true): ?string
    {
        $session = $this->app->getSession();
        $kept    = $session->get(self::SESSION_KEEP);
        $scope   = $optionsToo ? $session->get(self::SESSION_SCOPE) : null;
        foreach ([is_array($kept) ? ($kept['source'] ?? null) : null, is_array($scope) ? ($scope['source'] ?? null) : null] as $other) {
            if (is_string($other) && $other !== '' && $other !== $source) {
                return $other;
            }
        }

        return null;
    }

    /**
     * What a page for $source says when the wizard is set up for $setUpFor: $lead (Run's
     * "Nothing was imported: ..."), then where to go. The keep is named by its own source:
     * the Options can name another one than the keep's (another tab's Options step).
     */
    private function setUpForAnotherMessage(string $setUpFor, string $source, string $lead): string
    {
        $kept       = $this->app->getSession()->get(self::SESSION_KEEP);
        $keptSource = is_array($kept) && is_string($kept['source'] ?? null) ? $kept['source'] : null;

        return sprintf(
            '%1$sLuster is set up for an import from %2$s now. To import from %3$s, connect below%4$s.',
            $lead,
            $this->sourceName($setUpFor),
            $this->sourceName($source),
            $keptSource !== null ? ' (Luster then lets go of what it kept from the ' . $this->sourceName($keptSource) . ' import)' : '',
        );
    }

    /** This session's keep from its last import of $source, by its handle, or null. */
    private function sessionKeepHandle(string $source): ?string
    {
        $kept = $this->app->getSession()->get(self::SESSION_KEEP);
        return is_array($kept) && ($kept['source'] ?? null) === $source && is_string($kept['handle'] ?? null)
            ? $kept['handle']
            : null;
    }

    /**
     * What a run of $options reads that a keep holds: its picture ZIP and BellaBuffs'
     * uploaded files (by name, and only the wizard's own uploads in the keeps' folder: a
     * BellaBuffs folder on the server is never one) and the uploaded SQL file's staging
     * tables. An upload is named whether or not it's still there: the keep checks that
     * (a sweep may have removed a day-old one), and the run says so.
     *
     * @return array{files: list<string>, prefix: ?string, tables: list<string>}
     */
    private function runThings(ImportOptions $options, mixed $dumpPrefix): array
    {
        $dir   = realpath($this->keeps()->dir());
        $files = [];
        foreach ([$options->zipPath, $options->bbMembersPath, $options->bbNewbiesPath] as $path) {
            $folder = $path !== '' && $dir !== false ? realpath(dirname($path)) : false;
            if ($folder !== false && $folder === $dir && ImportKeeps::isFileName(basename($path))) {
                $files[] = basename($path);
            }
        }

        $prefix = is_string($dumpPrefix) && $dumpPrefix !== '' ? $dumpPrefix : null;
        $tables = [];
        if ($prefix !== null) {
            // The loaded tables' names; the string keys are the upload's notes (_schema, _refused).
            foreach ((array) ($this->app->getSession()->get(self::SESSION_DUMP_TABLES) ?? []) as $key => $name) {
                if (is_int($key) && is_string($name)) {
                    $tables[] = $name;
                }
            }
        }

        return ['files' => array_values(array_unique($files)), 'prefix' => $prefix, 'tables' => $tables];
    }

    /**
     * The keep a run holds, exclusively, while it runs: this session's from its last
     * import of $source, or a new one (null when one can't be made: then the import
     * runs and tidies up after itself as before). A Response when the run can't start:
     * the session's keep is in use (back to the Preview), or it's gone, run out, someone
     * else's or no longer whole, which takes the session's connection and uploads with
     * it (to /result, which says so).
     *
     * @param array{files: list<string>, prefix: ?string, tables: list<string>} $things
     */
    private function keepForRun(string $source, int $adminId, array $things, string $connection): ImportKeep|Response|null
    {
        $session = $this->app->getSession();
        $baseUrl = $this->app->getBaseUrl();

        $handle = $this->sessionKeepHandle($source);
        $pdo    = $this->app->getDatabase()->pdo();
        if ($handle === null) {
            $keep = $this->keeps()->make($adminId, $source, $connection, $things, $pdo);
            if ($keep instanceof ImportKeep) {
                $session->set(self::SESSION_KEEP, ['handle' => $keep->handle, 'source' => $source]);
                return $keep;
            }
            if ($keep === ImportKeeps::BUSY) {
                $session->set('lstr_flash_error', 'Luster is tidying away old uploads right now. Run the import again in a moment.');
                $session->set(self::SESSION_BACK_TO_PREVIEW, true);
                return Response::redirect($baseUrl . "/admin/import/{$source}/preview");
            }
            if ($keep === ImportKeeps::MISSING) {
                // A sweep removed it: an upload nobody used for a day.
                $this->endKeptSession();
                $session->set('lstr_flash_error', self::UPLOAD_GONE);
                return Response::redirect($baseUrl . "/admin/import/{$source}/result");
            }
            return null;
        }

        $keep = $this->keeps()->takeForRun($handle, $adminId, $source, $pdo);
        if ($keep instanceof ImportKeep) {
            // It holds what this run reads too from now on (a ZIP uploaded since, say).
            $also = $this->keeps()->alsoHold($keep, $things, $pdo);
            if ($also === true) {
                return $keep;
            }
            $keep->release();
            if ($also === ImportKeeps::BUSY) {
                $session->set('lstr_flash_error', 'Luster is tidying away old uploads right now. Run the import again in a moment.');
                $session->set(self::SESSION_BACK_TO_PREVIEW, true);
                return Response::redirect($baseUrl . "/admin/import/{$source}/preview");
            }
            if ($also === false) {
                $session->set('lstr_flash_error', self::KEEP_UNWRITABLE);
                $session->set(self::SESSION_BACK_TO_PREVIEW, true);
                return Response::redirect($baseUrl . "/admin/import/{$source}/preview");
            }
            // Something this run reads went (a sweep removed a day-old upload).
            $this->keeps()->forget($handle, $adminId, $pdo);
            $this->endKeptSession();
            $session->set('lstr_flash_error', self::UPLOAD_GONE);
            return Response::redirect($baseUrl . "/admin/import/{$source}/result");
        }
        if ($keep === ImportKeeps::BUSY) {
            $session->set('lstr_flash_error', 'Luster is using the old database for something else right now (a Preview or a Compare in another tab). Run the import again in a moment.');
            $session->set(self::SESSION_BACK_TO_PREVIEW, true);
            return Response::redirect($baseUrl . "/admin/import/{$source}/preview");
        }

        $this->keeps()->forget($handle, $adminId, $pdo);
        $this->endKeptSession();
        $session->set('lstr_flash_error', self::KEEP_GONE);
        return Response::redirect($baseUrl . "/admin/import/{$source}/result");
    }

    /**
     * Lets go of this session's keep as a new import starts (a new connection or upload,
     * the import index): it's removed now if nobody's using it, else left to its expiry.
     * Either way the session lets go of everything the keep held too, the connection,
     * the Options and the uploads' names (endKeptSession()), so the new import never
     * names a file an old keep still holds (it would be removed with that keep). The
     * caller then sets what the new import has.
     */
    private function letGoOfSessionKeep(): void
    {
        $session = $this->app->getSession();
        $kept    = $session->get(self::SESSION_KEEP);
        $session->remove(self::SESSION_KEEP);
        if (!is_array($kept) || !is_string($kept['handle'] ?? null)) {
            return;
        }
        $this->endKeptSession();

        try {
            $this->keeps()->forget($kept['handle'], (int) $session->get('lstr_admin_id', 0), $this->app->getDatabase()->pdo());
        } catch (\Throwable $e) {
            error_log('[Luster] Import: the last import\'s kept files could not be let go of: ' . $e::class . ': ' . $e->getMessage());
        }
    }

    /**
     * Whether this session names a keep that's gone (run out, forgotten, someone else's):
     * then the wizard's connection and uploads went with it, so the session lets go of
     * them too (endKeptSession()). One that's run out is removed now unless someone's
     * still using it; then its expiry takes it once they're done.
     */
    private function sessionKeepGone(): bool
    {
        $session = $this->app->getSession();
        $kept    = $session->get(self::SESSION_KEEP);
        if (!is_array($kept) || !is_string($kept['handle'] ?? null)) {
            return false;
        }

        $adminId = (int) $session->get('lstr_admin_id', 0);
        $record  = $this->keeps()->read($kept['handle']);
        if ($record !== null && $record['admin'] === $adminId && $record['expires'] > $this->keeps()->now()) {
            return false;
        }

        if ($record !== null) {
            try {
                $this->keeps()->forget($kept['handle'], $adminId, $this->app->getDatabase()->pdo());
            } catch (\Throwable $e) {
                error_log('[Luster] Import: the last import\'s kept files could not be let go of: ' . $e::class . ': ' . $e->getMessage());
            }
        }
        $this->endKeptSession();
        return true;
    }

    /**
     * The wizard's session without what an import kept: the connection details, the
     * Options and the uploads' names. The run stays, for /result. Nothing is removed
     * here: the keep removes what it names, and an upload it doesn't name is left to the
     * 24-hour sweep, as one never used always was.
     */
    private function endKeptSession(): void
    {
        $session = $this->app->getSession();
        foreach ([
            self::SESSION_CREDS, self::SESSION_SCOPE, self::SESSION_ZIP_PATH, self::SESSION_DUMP_PREFIX,
            self::SESSION_DUMP_TABLES, self::SESSION_FN_PREFIX, self::SESSION_LA_INSTALLS,
            self::SESSION_BB_APPROVED, self::SESSION_BB_PENDING, self::SESSION_KEEP,
        ] as $key) {
            $session->remove($key);
        }
    }

    /**
     * What step 5 says is kept for the run it shows: until when, and how the old data
     * was reached. Null when this session keeps nothing for that run.
     *
     * @param array{id: ?int} $current
     * @return array{until: int, connection: string}|null
     */
    private function keptFor(string $source, array $current): ?array
    {
        if ($this->sessionKeepGone()) {
            return null;
        }
        $handle = $this->sessionKeepHandle($source);
        $record = $handle !== null ? $this->keeps()->read($handle) : null;
        if ($record === null || $record['run'] !== ($current['id'] ?? null)) {
            return null;
        }

        $scope = (array) ($this->app->getSession()->get(self::SESSION_SCOPE) ?? []);
        return [
            'until'      => $record['expires'],
            'connection' => $record['connection'],
            'reads'      => $this->whatItReads($source, ImportOptions::fromPost($scope)),
        ];
    }

    /**
     * The Preview's hold on this session's keep of $source (after a run): shared, taken
     * without waiting, so nothing removes what it holds while the Preview reads it. Null
     * when there's no keep (before a first run). The Preview's error when it can't be had
     * now (a run, or a removal, holds it): then nothing's read. A Response when it's gone,
     * run out, someone else's or no longer whole: the session's connection and uploads go
     * with it (endKeptSession()), as for Run.
     */
    private function holdSessionKeep(string $source): ImportKeep|Response|string|null
    {
        $handle = $this->sessionKeepHandle($source);
        if ($handle === null) {
            return null;
        }
        $session = $this->app->getSession();
        $adminId = (int) $session->get('lstr_admin_id', 0);
        $pdo     = $this->app->getDatabase()->pdo();

        $keep = $this->keeps()->use($handle, $adminId, $source, null, $pdo);
        if ($keep instanceof ImportKeep) {
            return $keep;
        }
        if ($keep === ImportKeeps::BUSY) {
            return 'Luster is running this import right now, or tidying away what it kept, so the Preview can\'t read the old data yet. Open the Preview again in a moment.';
        }

        $this->keeps()->forget($handle, $adminId, $pdo);
        $this->endKeptSession();
        $session->set('lstr_flash_error', self::KEEP_GONE);
        return Response::redirect($this->app->getBaseUrl() . "/admin/import/{$source}/connect");
    }

    /**
     * What an import of $source reads as the session stands now (WhatItReads), so what
     * the Preview and Run again read: the connection by kind (a live one's host by kind
     * too: this server, Luster's database server or another one), or an upload and when
     * it was uploaded, and the picture ZIP the Options name. Never an address or a path.
     *
     * @return array{kind: string, where: ?string, uploaded: ?int, zip: bool, zip_at: ?int}
     */
    private function whatItReads(string $source, ImportOptions $options): array
    {
        $session     = $this->app->getSession();
        $credentials = $session->get(self::SESSION_CREDS);
        $where       = null;
        $uploaded    = null;

        if ($source === 'bellabuffs') {
            $upload   = is_array($credentials) && ($credentials['bb_mode'] ?? '') === 'upload';
            $kind     = $upload ? WhatItReads::FILES : WhatItReads::FOLDER;
            $uploaded = $upload ? self::fileTime((string) ($session->get(self::SESSION_BB_APPROVED) ?? '')) : null;
        } elseif ($session->get(self::SESSION_DUMP_PREFIX) !== null) {
            $kind     = WhatItReads::SQL_FILE;
            $at       = ((array) ($session->get(self::SESSION_DUMP_TABLES) ?? []))['_uploaded'] ?? null;
            $uploaded = is_int($at) ? $at : null;
        } elseif ($this->readsLustersOwnDatabase($credentials)) {
            $kind = WhatItReads::SAME_DATABASE;
        } else {
            $kind  = WhatItReads::LIVE;
            $where = $this->hostKind(is_array($credentials) ? (string) ($credentials['host'] ?? '') : '');
        }

        $zip = $source !== 'bellabuffs' && $options->imageMode === 'zip' && $options->zipPath !== '' && is_file($options->zipPath);

        return ['kind' => $kind, 'where' => $where, 'uploaded' => $uploaded, 'zip' => $zip, 'zip_at' => $zip ? self::fileTime($options->zipPath) : null];
    }

    /** Where a live database's host is, by kind only (WhatItReads), never its address. */
    private function hostKind(string $host): string
    {
        $host = strtolower(trim($host, " []"));
        if (in_array($host, ['', 'localhost', '127.0.0.1', '::1'], true)) {
            return WhatItReads::THIS_SERVER;
        }
        $lusters = strtolower(trim((string) $this->app->getConfig()->get('db_host', ''), " []"));

        return $host === $lusters ? WhatItReads::LUSTERS_SERVER : WhatItReads::ANOTHER_SERVER;
    }

    /** When a file was last written (an upload: when it was uploaded), or null. */
    private static function fileTime(string $path): ?int
    {
        $at = $path !== '' && is_file($path) ? filemtime($path) : false;
        return $at === false ? null : $at;
    }

    /**
     * Deletes the session's BellaBuffs temp files from storage/cache/ and clears their
     * session keys. A file a finished import still keeps is left to its keep (looked at
     * and removed with the keeps' list locked).
     */
    private function cleanupBbTempFiles(): void
    {
        $session = $this->app->getSession();
        $paths   = [];
        foreach ([self::SESSION_BB_APPROVED, self::SESSION_BB_PENDING] as $key) {
            $paths[] = (string) ($session->get($key) ?? '');
            $session->remove($key);
        }
        $this->keeps()->withNoneMade(static function (array $kept) use ($paths): void {
            foreach ($paths as $path) {
                if ($path !== '' && is_file($path) && !in_array(basename($path), $kept['files'], true)) {
                    ExpectedFailure::run(static fn (): bool => unlink($path));
                }
            }
        });
    }

    /**
     * Removes all import-related session keys and cleans up any dump temp tables and BB temp files.
     *
     * Called at the start of index() so a fresh wizard run starts with a clean slate. What
     * the last import kept goes first (letGoOfSessionKeep()); anything still kept because
     * it's in use is left to its keep.
     */
    private function clearImportSession(): void
    {
        $this->letGoOfSessionKeep();
        $session = $this->app->getSession();
        $session->remove(self::SESSION_CREDS);
        $session->remove(self::SESSION_SCOPE);
        $session->remove(self::SESSION_RESULT);
        $session->remove(self::SESSION_RUN);
        $session->remove(self::SESSION_RUN_AFTER);
        $session->remove(self::SESSION_ZIP_PATH);
        $this->cleanupDumpTables();
        $session->remove(self::SESSION_DUMP_PREFIX);
        $session->remove(self::SESSION_DUMP_TABLES);
        $session->remove(self::SESSION_FN_PREFIX);
        $session->remove(self::SESSION_LA_INSTALLS);
        $session->remove(self::SESSION_BACK_TO_PREVIEW);
        $session->remove(self::SESSION_BACK_TO_CONNECT);
        $this->cleanupBbTempFiles();
    }

    /**
     * Drops all temporary tables created by a SQL dump upload from the Luster database.
     *
     * Reads the prefix and table list from the session. The _schema metadata key is
     * removed before passing to SqlDumpLoader::cleanup() so it is not treated as a
     * table name.
     */
    /**
     * Whether nothing is left half-saved on $pdo. An import that couldn't undo a
     * failed save stops with its transaction still open, and the dump clean-up's
     * DROP TABLEs would commit it. Rolls back first if it can; if it's still
     * open, the clean-up waits (the session keeps the dump's tables, so the next
     * run cleans them up).
     */
    private static function noSaveLeftOpen(\PDO $pdo): bool
    {
        if ($pdo->inTransaction()) {
            try {
                $pdo->rollBack();
            } catch (\Throwable) {}
        }
        return !$pdo->inTransaction();
    }

    private function cleanupDumpTables(): void
    {
        $session = $this->app->getSession();
        $prefix  = $session->get(self::SESSION_DUMP_PREFIX);
        $tables  = (array) ($session->get(self::SESSION_DUMP_TABLES) ?? []);
        // Remove internal metadata keys before passing to cleanup
        unset($tables['_schema'], $tables['_refused'], $tables['_uploaded']);

        if (!is_string($prefix) || $prefix === '' || empty($tables)) {
            return;
        }
        // Tables a finished import still keeps go with its keep (looked at and dropped
        // with the keeps' list locked).
        $pdo = $this->app->getDatabase()->pdo();
        $this->keeps()->withNoneMade(static function (array $kept) use ($prefix, $tables, $pdo): void {
            if (!in_array($prefix, $kept['prefixes'], true)) {
                (new SqlDumpLoader())->cleanup($tables, $prefix, $pdo);
            }
        });
    }

    /**
     * Removes stale pre-import ZIP and BellaBuffs temp files from storage/cache/ (older
     * than 24 h). Finished imports' keeps that have run out go first, with what they
     * name; a file a keep still names stays. The look at what's kept and the removal
     * happen with the keeps' list locked, so no run makes its keep in between.
     */
    private function cleanupStaleZips(): void
    {
        $cacheDir = $this->keeps()->dir(); // storage/cache, where the wizard's uploads are
        if (!is_dir($cacheDir)) {
            return;
        }
        $this->keeps()->removeExpired($this->app->getDatabase()->pdo());
        $cutoff   = time() - 86400;
        $patterns = [
            $cacheDir . '/import_zip_*.zip',
            $cacheDir . '/import_bb_approved_*.txt',
            $cacheDir . '/import_bb_pending_*.txt',
        ];
        $this->keeps()->withNoneMade(static function (array $kept) use ($patterns, $cutoff): void {
            foreach ($patterns as $pattern) {
                foreach (glob($pattern) ?: [] as $file) {
                    if (filemtime($file) < $cutoff && !in_array(basename($file), $kept['files'], true)) {
                        ExpectedFailure::run(static fn (): bool => unlink($file));
                    }
                }
            }
        });
    }

    /**
     * Drops any lstr_tmp_* SQL-dump staging tables older than 24h that were
     * never cleaned up by a completed/cancelled wizard run (e.g. the admin
     * closed the tab mid-wizard after uploading a dump). These tables can
     * contain legacy member emails and password hashes copied verbatim from
     * the uploaded dump, so they shouldn't linger in the production schema
     * indefinitely. Age is read from INFORMATION_SCHEMA rather than parsed
     * out of the table name, since the name itself (lstr_tmp_<16 hex>_...)
     * carries no timestamp. A finished import's keep that has run out goes first, with
     * its tables; the tables a keep still names (by their prefix) stay.
     */
    private function cleanupStaleDumpTables(): void
    {
        $this->dropDumpTablesOlderThan(self::STALE_DUMP_HOURS);
    }

    /** How old an upload's staging tables must be before the sweep drops them, in hours. */
    private const STALE_DUMP_HOURS = 24;

    /**
     * cleanupStaleDumpTables() for tables made over $hours hours ago (the real-database
     * check gives a negative number, so every staging table counts).
     */
    private function dropDumpTablesOlderThan(int $hours): void
    {
        $pdo = $this->app->getDatabase()->pdo();
        $this->keeps()->removeExpired($pdo);
        // The look at what's kept and the drops happen with the keeps' list locked, so no
        // run makes its keep in between.
        $this->keeps()->withNoneMade(function (array $kept) use ($pdo, $hours): void {
            $this->dropStaleDumpTables($pdo, $hours, $kept['prefixes']);
        });
    }

    /**
     * The staging tables made over $hours hours ago, dropped, apart from those whose
     * prefix is in $kept. Only ever with the keeps' list locked.
     *
     * @param list<string> $kept the prefixes a keep still names
     */
    private function dropStaleDumpTables(\PDO $pdo, int $hours, array $kept): void
    {
        try {
            $stmt = $pdo->prepare(
                "SELECT TABLE_NAME FROM INFORMATION_SCHEMA.TABLES
                 WHERE TABLE_SCHEMA = DATABASE()
                 AND TABLE_NAME LIKE 'lstr\\_tmp\\_%'
                 AND CREATE_TIME < (NOW() - INTERVAL ? HOUR)"
            );
            $stmt->execute([$hours]);
            $tableNames = $stmt->fetchAll(\PDO::FETCH_COLUMN);
        } catch (\Throwable) {
            return;
        }

        foreach ($tableNames as $tableName) {
            // Defense in depth: only drop names matching the exact format
            // this feature ever generates, even though they came from
            // INFORMATION_SCHEMA rather than user input.
            if (!is_string($tableName) || !preg_match('/^lstr_tmp_[0-9a-f]{16}_[a-zA-Z0-9_]+$/', $tableName)) {
                continue;
            }
            // Its prefix is lstr_tmp_ and the 16 hex characters, with the underscore.
            if (in_array(substr($tableName, 0, 26), $kept, true)) {
                continue;
            }
            try {
                $pdo->exec('DROP TABLE IF EXISTS `' . $tableName . '`');
            } catch (\PDOException) {
                // Non-fatal — leave it for the next sweep.
            }
        }
    }

    /**
     * The Connect step's boxes, as typed (the Port box as text, blank when left empty).
     *
     * @return array{host:string,port:string,name:string,user:string,pass:string}
     */
    private function submittedCredentials(Request $request): array
    {
        return [
            'host' => trim((string) $request->post('db_host', '')),
            'port' => trim((string) $request->post('db_port', '')),
            'name' => trim((string) $request->post('db_name', '')),
            'user' => trim((string) $request->post('db_user', '')),
            'pass' => (string) $request->post('db_pass', ''),
        ];
    }

    /**
     * Resolves the credentials to use for the import connection.
     *
     * If every box is blank, substitutes the Luster primary database credentials
     * (same-database import), port included. Otherwise reads the host and port
     * (SourceConnection::hostAndPort(): blank is 3306, "host:port" works too) and
     * validates the host. The second return value is a validation error string, or
     * null on success.
     *
     * @param array{host:string,port:string,name:string,user:string,pass:string} $submitted
     * @return array{array{host:string,port:int,name:string,user:string,pass:string,same_database?:true}, ?string}
     */
    private function resolveImportCredentials(array $submitted): array
    {
        if ($this->shouldUsePrimaryDatabase($submitted)) {
            return [$this->getPrimaryDatabaseCredentials(), null];
        }

        [$host, $port, $portError] = SourceConnection::hostAndPort($submitted['host'], $submitted['port']);
        $credentials = [
            'host' => $host,
            'port' => $port,
            'name' => $submitted['name'],
            'user' => $submitted['user'],
            'pass' => $submitted['pass'],
        ];

        return [$credentials, $this->validateStoredCredentials($credentials) ?? $portError];
    }

    /**
     * Returns true when all credential fields are blank, indicating a same-database import.
     */
    private function shouldUsePrimaryDatabase(array $credentials): bool
    {
        return ($credentials['host'] ?? '') === ''
            && ($credentials['port'] ?? '') === ''
            && ($credentials['name'] ?? '') === ''
            && ($credentials['user'] ?? '') === ''
            && ($credentials['pass'] ?? '') === '';
    }

    /**
     * Whether the session's connection details are Luster's own database: Connect puts
     * Luster's own login in when its boxes were left blank, marked 'same_database'
     * (resolveImportCredentials()), and debug mode's shortcut leaves them blank.
     */
    private function readsLustersOwnDatabase(mixed $credentials): bool
    {
        return is_array($credentials)
            && (($credentials['same_database'] ?? false) === true || $this->shouldUsePrimaryDatabase($credentials));
    }

    /**
     * Returns the Luster primary database credentials from config, with the port
     * Luster itself connects on, marked so SourceConnection connects exactly the way
     * Database::connect() does (a "localhost" stays the socket file, as it is for Luster).
     *
     * @return array{host:string,port:int,name:string,user:string,pass:string,same_database:true}
     */
    private function getPrimaryDatabaseCredentials(): array
    {
        $config = $this->app->getConfig();
        return [
            'host'          => (string) $config->get('db_host', 'localhost'),
            'port'          => (int) $config->get('db_port', SourceConnection::DEFAULT_PORT),
            'name'          => (string) $config->get('db_name', ''),
            'user'          => (string) $config->get('db_user', ''),
            'pass'          => (string) $config->get('db_pass', ''),
            'same_database' => true,
        ];
    }

    /**
     * Validates that stored credentials contain a usable database host.
     *
     * Returns null on success or an error string if the host is missing or contains
     * characters that would break the PDO DSN (spaces, semicolons, quotes).
     */
    private function validateStoredCredentials(array $credentials): ?string
    {
        $host = trim((string) ($credentials['host'] ?? ''));
        if ($host === '') {
            return 'A database host is required.';
        }

        // Only reject characters that would break the DSN or indicate injection.
        // localhost and private IPs are valid and common for self-hosted installs.
        if (preg_match('/[\s;\'"]/', $host)) {
            return 'Database host contains invalid characters.';
        }

        return null;
    }

    // -------------------------------------------------------------------------
    // Fanatically template rescue (Plan A)
    // -------------------------------------------------------------------------

    /**
     * The uploads' lock files this request holds shared (tplRescueLockShared()),
     * released when its step is done (tplRescueHolding()).
     *
     * @var list<resource>
     */
    private array $tplRescueLocks = [];

    /** Step 1 — upload form (GET) and ZIP processing (POST). */
    public function templateImport(Request $request, array $params): Response
    {
        $b       = $this->app->getBaseUrl();
        $session = $this->app->getSession();

        if ($request->isGet()) {
            // The apply comes back here when it's done, with what it imported.
            $error   = (string) ($session->get('lstr_flash_error') ?? '');
            $success = (string) ($session->get('lstr_flash_success') ?? '');
            $session->remove('lstr_flash_error');
            $session->remove('lstr_flash_success');
            return $this->adminLayout('admin/import/fanatically-templates.php', 'Import Fanatically Templates', 'import', [
                'error'   => $error,
                'success' => $success,
            ]);
        }

        // POST — validate upload and process ZIP
        $file = $request->file('template_zip');
        if ($file === null || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            $session->set('lstr_flash_error', 'Please select a ZIP file to upload.');
            return Response::redirect($b . '/admin/import/fanatically/templates');
        }

        $file = (array) $file;
        if ($file['size'] > self::TPL_RESCUE_MAX_UPLOAD_BYTES) {
            $session->set('lstr_flash_error', 'ZIP file must be 50 MB or smaller. Zip your Fanatically templates folder and your listing folders, not the whole site.');
            return Response::redirect($b . '/admin/import/fanatically/templates');
        }

        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $mime  = $finfo->file($file['tmp_name']);
        if (!in_array($mime, ['application/zip', 'application/x-zip-compressed', 'application/octet-stream'], true)) {
            $session->set('lstr_flash_error', 'Uploaded file does not appear to be a valid ZIP archive.');
            return Response::redirect($b . '/admin/import/fanatically/templates');
        }

        // Uploads nobody can use any more go first, apart from the one this session
        // still names (its preview page refuses it on its own once it's too old).
        $this->tplRescueSweep((string) ($session->get('lstr_tpl_rescue_handle') ?? ''));

        $reader = new ZipTemplateReader();
        $ok     = $reader->read($file['tmp_name']);
        if (!$ok) {
            $session->set('lstr_flash_error', 'Luster can\'t use this ZIP. ' . $reader->getParseError());
            return Response::redirect($b . '/admin/import/fanatically/templates');
        }

        // The affiliates page is joined from two files, so every row of it needs both
        // halves of its level, and a site-wide page needs to know whether there's a
        // collective version of it: worked out once, from the files already read.
        $shared   = self::tplRescueShared($reader->getEntries(), $reader->getRejected());
        $rejected = self::tplRescueMarkUnusedItems($reader->getRejected(), $shared['halves']);

        if ($reader->getEntries() === [] && $rejected === []) {
            $session->set('lstr_flash_error', 'No Fanatically template files were found in the ZIP. Zip your Fanatically templates folder, or the whole Fanatically folder.');
            return Response::redirect($b . '/admin/import/fanatically/templates');
        }

        // Two files. The file texts go in their own, one JSON line each, written one
        // at a time: the preview page never reads them, and the apply and the
        // download read them a line at a time. The preview's rows keep a fingerprint
        // of each translation instead of its text, and a few token warnings each.
        //
        // The upload's lock file comes first, held exclusively while the two files are
        // written: no other request can read a half-written upload, and if writing
        // fails, this request removes what it wrote under that same lock.
        $handle      = bin2hex(random_bytes(16));
        $entriesPath = $this->tplRescueEntriesPath($handle);
        $translator  = new FanaticallyTemplateTranslator();
        $lock        = $this->tplRescueCreateLock($handle);
        $out         = $lock === null ? false : fopen($entriesPath, 'xb');
        if ($out === false) {
            if ($lock !== null) {
                $this->tplRescueRemoveUpload($lock, $handle);
            }
            $session->set('lstr_flash_error', 'Luster couldn\'t save the preview. Check that storage/cache can be written to, then upload the ZIP again.');
            return Response::redirect($b . '/admin/import/fanatically/templates');
        }
        // A short write (a full disk) is as bad as a failed one.
        $write = static function ($file, string $text): void {
            if (fwrite($file, $text) !== strlen($text)) {
                throw new ImportFailure('Luster couldn\'t save the preview.');
            }
        };
        $meta = null;
        try {
            // The preview's rows go into their file one at a time, as each is made, so
            // the whole preview is never in memory at once, and one too big to show
            // (TPL_RESCUE_MAX_PREVIEW_BYTES) is refused as soon as it passes the
            // budget, not after it's all been built. The reader's caps keep the rows
            // well below it; this is the backstop.
            $meta = fopen($this->tplRescueMetaPath($handle), 'xb');
            if ($meta === false) {
                throw new ImportFailure('Luster couldn\'t save the preview.');
            }
            $text   = '{"admin_id":' . (int) $session->get('lstr_admin_id') . ',"created_at":' . time() . ',"rows":[';
            $bytes  = strlen($text);
            $tooBig = false;
            $write($meta, $text);
            $first     = true;
            $addresses = self::TPL_RESCUE_ADDRESS_BYTES;
            $root      = $reader->getInstallRoot();
            foreach ($reader->getEntries() as $id => $entry) {
                $text   = ($first ? '' : ',') . json_encode($this->tplRescuePreviewRow($id, $entry, $translator, $shared, $addresses, $root), self::TPL_RESCUE_JSON);
                $bytes += strlen($text);
                if ($bytes > self::TPL_RESCUE_MAX_PREVIEW_BYTES) {
                    $tooBig = true;
                    break;
                }
                $write($meta, $text);
                $write($out, json_encode($entry, self::TPL_RESCUE_JSON) . "\n");
                $first = false;
            }
            $installRoot = $reader->getInstallRoot();
            $shipped     = $reader->getShippedDefaultCount();
            unset($reader, $shared);
            if (!$tooBig) {
                $text = '],"install_root":' . json_encode($installRoot, self::TPL_RESCUE_JSON) . ',"shipped":' . (int) $shipped
                    . ',"rejected":' . json_encode($rejected, self::TPL_RESCUE_JSON) . '}';
                $bytes += strlen($text);
                $tooBig = $bytes > self::TPL_RESCUE_MAX_PREVIEW_BYTES;
                if (!$tooBig) {
                    $write($meta, $text);
                }
            }
            unset($rejected);
            $closed = fclose($meta) && fclose($out);
            $meta   = null;
            if ($tooBig) {
                $this->tplRescueRemoveUpload($lock, $handle);
                $session->set('lstr_flash_error', 'Luster can\'t use this ZIP. There\'s too much in it to preview at once: its file names, and the words of its messages, are too long altogether. Zip your Fanatically templates folder and your listing folders, not the whole site.');
                return Response::redirect($b . '/admin/import/fanatically/templates');
            }
            if (!$closed) {
                throw new ImportFailure('Luster couldn\'t save the preview.');
            }
        } catch (\Throwable $e) {
            foreach ([$out, $meta] as $file) {
                if (is_resource($file)) {
                    fclose($file);
                }
            }
            $this->tplRescueRemoveUpload($lock, $handle);
            $session->set('lstr_flash_error', 'Luster couldn\'t save the preview (' . ImportError::detail($e) . '). Check that storage/cache can be written to, then upload the ZIP again.');
            return Response::redirect($b . '/admin/import/fanatically/templates');
        }

        // Written: other requests may read it now.
        self::tplRescueUnlock($lock);
        $session->set('lstr_tpl_rescue_handle', $handle);

        return Response::redirect($b . '/admin/import/fanatically/templates/preview');
    }

    /** Step 2 — preview table. */
    public function templatePreview(Request $request, array $params): Response
    {
        return $this->tplRescueHolding(fn(): Response => $this->tplRescuePreviewPage());
    }

    private function tplRescuePreviewPage(): Response
    {
        $b       = $this->app->getBaseUrl();
        $session = $this->app->getSession();

        [$payload, $loadError] = $this->loadTplRescuePayload($session);
        if ($loadError !== null) {
            $session->set('lstr_flash_error', $loadError);
            return Response::redirect($b . '/admin/import/fanatically/templates');
        }
        // One import per upload: after it, the preview is its report.
        if (isset($payload['imported'])) {
            return Response::redirect($this->tplRescueReportUrl((string) $session->get('lstr_tpl_rescue_handle')));
        }

        // templateApply() and templateFolders() redirect back here with what
        // happened (nothing selected, something changed since the preview, a
        // database error, the folder matches saved), so show it.
        $error   = (string) ($session->get('lstr_flash_error') ?? '');
        $success = (string) ($session->get('lstr_flash_success') ?? '');
        $session->remove('lstr_flash_error');
        $session->remove('lstr_flash_success');

        $db           = $this->app->getDatabase();
        $listings     = (new ListingRepo($db, $this->app->getConfig()))->getAll();
        $listingNames = $this->tplRescueListingNames($listings);
        $rows         = $payload['rows'];

        // Folder matches first: a listing folder's templates go wherever the owner
        // said that folder belongs, so the destinations depend on them.
        [$folders, $moreFolders] = $this->tplRescueFolders($rows, $payload['rejected']);
        $folderListings = $this->tplRescueFolderListings($payload, $folders);
        $choices        = $this->tplRescueListingChoices($listingNames);
        $folderRows     = [];
        foreach ($folders as $i => $folder) {
            $saved        = $folderListings === null ? null : (int) ($payload['mapping'][$i] ?? 0);
            $listingId    = $saved ?? $this->tplRescueSuggest($folder, $listings);
            $folderRows[] = [
                'index'      => $i,
                'folder'     => $folder,
                'listing_id' => $listingId,
                'choice'     => $choices[$listingId] ?? '',
            ];
        }

        // Each folder's menu lists every listing, so many folders and many listings
        // would make a page of tens of MB. Past TPL_RESCUE_MENU_BYTES of menus, the
        // listings are listed once instead, and each folder gets a box to pick from it.
        $menuBytes = 40; // "Don't import"
        foreach ($listingNames as $name) {
            $menuBytes += strlen(\Luster\Core\View::e($name)) + 40;
        }
        $picker = count($folders) * $menuBytes > self::TPL_RESCUE_MENU_BYTES ? 'list' : 'menu';

        // A Global Template waits until every folder with its own version of it is
        // matched or set to "Don't import", since that decides which listings it
        // won't reach. Its pins aren't shown until then: they'd be a guess.
        $deciding     = TemplateRescueScope::foldersDeciding($rows, $payload['rejected'], self::TPL_RESCUE_LISTING_COLUMNS);
        $blocks       = $this->tplRescueGlobalBlocks($deciding, $folders, $folderListings);
        $destinations = $this->tplRescueDestinations($rows, $folderListings ?? []);
        $pins         = array_diff_key(
            TemplateRescueScope::pins($rows, $payload['rejected'], $folderListings ?? [], self::TPL_RESCUE_LISTING_COLUMNS),
            $blocks,
        );
        $readError    = null;
        try {
            $current = $this->tplRescueCurrent($db, $destinations, $listingNames, $pins);
        } catch (\Throwable $e) {
            $current   = [];
            $readError = 'Luster couldn\'t read your current templates, so nothing can be imported right now (' . ImportError::detail($e) . ').';
        }
        foreach ($destinations as $id => $dest) {
            $destinations[$id] += ['label' => $this->tplRescueDestinationLabel($dest, $listingNames), 'blocked' => null] + ($current[$id] ?? [
                'fingerprint' => null,
                'replaces'    => false,
                'notes'       => [],
                'pins'        => [],
            ]);
        }
        foreach ($deciding as $column => $deciders) {
            $id = 'site:listing_default_' . $column;
            if (!isset($destinations[$id])) {
                continue;
            }
            if (isset($blocks[$column])) {
                $destinations[$id]['blocked'] = $blocks[$column];
                continue;
            }
            // A folder set to "Don't import" gets no pin, so its listing, if it's one
            // of the owner's, will show the Global Template. Said before it's saved.
            $leftOut = array_values(array_filter($deciders, static fn(string $folder): bool => !isset($folderListings[$folder])));
            $what    = self::TPL_RESCUE_LABELS[$column];
            $names   = array_map(static fn(string $folder): string => $folder === '' ? '(top of the ZIP)' : $folder, $leftOut);
            if (count($leftOut) === 1) {
                $destinations[$id]['notes'][] = sprintf('The folder %s is set to "Don\'t import" but has its own %s, so if it belongs to one of your listings, that listing will show this one.', $this->tplRescueNameList($names), $what);
            } elseif ($leftOut !== []) {
                $destinations[$id]['notes'][] = sprintf('These folders are set to "Don\'t import" but have their own %s, so a listing one of them belongs to will show this one: %s.', $what, $this->tplRescueNameList($names));
            }
        }

        // What happens to every file, part by part: the import form lists the ones
        // that can come over somewhere, and the lists under it the rest.
        $lines = TemplateRescueGroups::lines($rows, $payload['rejected'], $destinations);

        return $this->adminLayout('admin/import/fanatically-templates-preview.php', 'Import Fanatically Templates — Preview', 'import', [
            'rows'              => $rows,
            'rejected'          => $payload['rejected'],
            'install_root'      => $payload['install_root'] ?? null,
            'shipped'           => (int) ($payload['shipped'] ?? 0),
            'listings'          => $listings,
            'folders'           => $folderRows,
            'folder_picker'     => $picker,
            'listing_choices'   => $picker === 'list' ? $choices : [],
            'folders_confirmed' => $folderListings !== null,
            'more_folders'      => $moreFolders,
            'max_folders'       => self::TPL_RESCUE_MAX_FOLDERS,
            'destinations'      => $destinations,
            'scope'             => self::tplRescueScopeFingerprint((string) $session->get('lstr_tpl_rescue_handle'), $payload),
            'same_rows'         => TemplateRescueScope::sameAsSiteWide($rows, self::TPL_RESCUE_LISTING_COLUMNS),
            'lines'             => $lines,
            // A joined file's page, in words, for its "part of" line.
            'page_names'        => ['' => 'affiliates page'] + array_map(static fn(array $spec): string => (string) $spec['what'], self::TPL_RESCUE_LIST_PAGES),
            'error'             => $error,
            'success'           => $success,
            'read_error'        => $readError,
            // Every download link names this upload, so a page left open while another
            // ZIP is uploaded still downloads its own files.
            'upload'            => (string) $session->get('lstr_tpl_rescue_handle'),
        ]);
    }

    /**
     * Step 2a — saves which Luster listing each listing folder in the ZIP
     * belongs to. A folder set to "Don't import" (0) brings nothing over.
     *
     * The form says what it was drawn from (scope: tplRescueScopeFingerprint()), and
     * nothing is saved when that isn't the session's upload and matches as they are
     * now. Folders are posted by their place in the list, so a form left open from
     * an older upload would otherwise save its choices onto the newer upload's
     * folders, and one from another tab would undo matches saved since.
     */
    public function templateFolders(Request $request, array $params): Response
    {
        return $this->tplRescueHolding(fn(): Response => $this->tplRescueSaveFolders($request));
    }

    private function tplRescueSaveFolders(Request $request): Response
    {
        $b       = $this->app->getBaseUrl();
        $session = $this->app->getSession();

        [$payload, $loadError] = $this->loadTplRescuePayload($session);
        if ($loadError !== null) {
            $session->set('lstr_flash_error', $loadError);
            return Response::redirect($b . '/admin/import/fanatically/templates');
        }
        if (isset($payload['imported'])) {
            $session->set('lstr_flash_error', 'Nothing was saved, because these templates were already imported. Upload the ZIP again to import more.');
            return Response::redirect($this->tplRescueReportUrl((string) $session->get('lstr_tpl_rescue_handle')));
        }

        // Checked before anything else is read from the form.
        $scope = $request->post('scope');
        if (!is_string($scope) || !hash_equals(self::tplRescueScopeFingerprint((string) $session->get('lstr_tpl_rescue_handle'), $payload), $scope)) {
            $session->set('lstr_flash_error', 'Nothing was saved, because another ZIP was uploaded, or the folder matches were changed, after this page was shown. Check the folders again, then save.');
            return Response::redirect($b . '/admin/import/fanatically/templates/preview');
        }

        $names = $this->tplRescueListingNames((new ListingRepo($this->app->getDatabase(), $this->app->getConfig()))->getAll());

        // Menus send a listing's number (listing[]), boxes the words typed in
        // (listing_name[]), so a listing named "24" is never read as listing #24.
        [$folders] = $this->tplRescueFolders($payload['rows'], $payload['rejected']);
        $post      = $request->postAll();
        $menus     = is_array($post['listing'] ?? null) ? $post['listing'] : [];
        $boxes     = is_array($post['listing_name'] ?? null) ? $post['listing_name'] : [];
        $mapping   = [];
        $unclear   = [];
        foreach ($folders as $i => $folder) {
            $inMenu = array_key_exists($i, $menus);
            $inBox  = array_key_exists($i, $boxes);
            $id     = match (true) {
                $inMenu && !$inBox => $this->tplRescueMenuListing($menus[$i], $names),
                $inBox && !$inMenu => $this->tplRescueNamedListing($boxes[$i], $names),
                default            => null, // not this page's form
            };
            if ($id === null) {
                $unclear[] = $folder === '' ? '(top of the ZIP)' : $folder;
                continue;
            }
            $mapping[] = $id;
        }
        if ($unclear !== []) {
            $session->set('lstr_flash_error', 'Nothing was saved, because Luster couldn\'t tell which listing you meant for ' . $this->tplRescueNameList($unclear) . '. Pick a listing from the list, or leave the box empty to not import that folder.');
            return Response::redirect($b . '/admin/import/fanatically/templates/preview');
        }
        $payload['mapping'] = $mapping;

        try {
            $this->saveTplRescueMeta((string) $session->get('lstr_tpl_rescue_handle'), $payload);
        } catch (\Throwable $e) {
            $session->set('lstr_flash_error', 'Luster couldn\'t save the folder matches (' . ImportError::detail($e) . '). Check that storage/cache can be written to, then try again.');
            return Response::redirect($b . '/admin/import/fanatically/templates/preview');
        }

        $matched = count(array_filter($mapping));
        $session->set('lstr_flash_success', sprintf(
            'Folder matches saved: %d of %d folder%s will be imported.',
            $matched,
            count($mapping),
            count($mapping) === 1 ? '' : 's',
        ));

        return Response::redirect($b . '/admin/import/fanatically/templates/preview');
    }

    /**
     * Downloads one file from the preview as a plain-text attachment: translated
     * when it translates, as it is otherwise. Any row can be downloaded, since one
     * that would import can still have nowhere to go yet (an unmatched folder, or a
     * site-wide template Luster can't save as a Global Template yet).
     *
     * The link names its upload (?upload=), and that upload is the one read, never
     * the session's: a page left open while another ZIP was uploaded still downloads
     * its own files.
     */
    public function templateDownload(Request $request, array $params): Response
    {
        return $this->tplRescueHolding(fn(): Response => $this->tplRescueSendDownload($request));
    }

    private function tplRescueSendDownload(Request $request): Response
    {
        $session = $this->app->getSession();
        $b       = $this->app->getBaseUrl();

        $handle = $request->query('upload', '');
        $handle = is_string($handle) ? $handle : '';
        [$payload, $loadError, $gone] = $this->loadTplRescuePayloadFor($handle, (int) $session->get('lstr_admin_id'));
        if ($loadError !== null) {
            if ($gone && $session->get('lstr_tpl_rescue_handle') === $handle) {
                $session->remove('lstr_tpl_rescue_handle');
            }
            $session->set('lstr_flash_error', $loadError);
            return Response::redirect($b . '/admin/import/fanatically/templates');
        }

        $id = filter_var($request->query('id', ''), FILTER_VALIDATE_INT);
        $t  = is_int($id) ? ($payload['rows'][$id] ?? null) : null;
        if (!is_array($t)) {
            $session->set('lstr_flash_error', 'Requested template file not found in the current session.');
            return Response::redirect($b . '/admin/import/fanatically/templates/preview');
        }
        // The whole file is read: an affiliates page is made from two files, so the
        // halves of every level are kept on the way, with the collective versions
        // (only those).
        $entry  = null;
        $others = [];
        try {
            foreach ($this->tplRescueEntries($handle) as $entryId => $candidate) {
                if ($entryId === $id) {
                    $entry = $candidate;
                }
                if (self::tplRescueAffiliatesHalf($candidate) !== null || self::tplRescueListFile($candidate)
                    || self::tplRescueSuccessPlace($candidate) !== null
                    || ($candidate['level'] ?? null) === ZipTemplateReader::LEVEL_COLLECTIVE) {
                    $others[$entryId] = $candidate;
                }
            }
        } catch (\Throwable) {
            $entry = null;
        }
        if ($entry === null || ($entry['path'] ?? null) !== $t['source_path']) {
            $session->set('lstr_flash_error', 'Requested template file not found in the current session.');
            return Response::redirect($b . '/admin/import/fanatically/templates/preview');
        }
        // A saved line without its text is damaged: never an empty file, or the
        // translation of one, in its place.
        if (!is_string($entry['content'] ?? null)) {
            $session->set('lstr_flash_error', 'Luster couldn\'t read the saved preview. Upload the ZIP again.');
            return Response::redirect($b . '/admin/import/fanatically/templates/preview');
        }
        // A file that imports downloads as it would be saved. One that can't comes as
        // the owner wrote it, comments and all, to copy over by hand.
        $row = $this->tplRescueRow($entry, new FanaticallyTemplateTranslator(), self::tplRescueShared($others, $payload['rejected']));
        unset($others);
        // A list page's file can have two outputs (two pages): ?dest= says which, and
        // must be one the file has. A file carrying its place's Success Message has
        // that as its second (?dest=success_template): as it would be saved, or, when
        // it can't come over, the file as the owner wrote it, with its words in.
        // Any other file has no such choice.
        $dest = (string) $request->query('dest', '');
        if ($dest === TemplateRescueScope::SUCCESS) {
            if (!isset($row['success'], $t['success'])) {
                $session->set('lstr_flash_error', 'Requested template file not found in the current session.');
                return Response::redirect($b . '/admin/import/fanatically/templates/preview');
            }
            $part  = $row['success'];
            $saved = $t['success'];
        } elseif (isset($row['outputs'])) {
            if ($dest === '' && count((array) $row['outputs']) === 1) {
                $dest = (string) array_key_first((array) $row['outputs']);
            }
            if (!isset($row['outputs'][$dest], $t['outputs'][$dest])) {
                $session->set('lstr_flash_error', 'Pick which page of this file to download, from the preview.');
                return Response::redirect($b . '/admin/import/fanatically/templates/preview');
            }
            $part  = $row['outputs'][$dest];
            $saved = $t['outputs'][$dest];
        } elseif ($dest !== '') {
            $session->set('lstr_flash_error', 'Requested template file not found in the current session.');
            return Response::redirect($b . '/admin/import/fanatically/templates/preview');
        } else {
            [$part, $saved] = [$row, $t];
        }
        if (($row['components'] ?? []) !== ($t['components'] ?? []) || ($part['components'] ?? []) !== ($saved['components'] ?? [])) {
            $session->set('lstr_flash_error', 'A file this page is made from is missing from the saved preview, or different. Upload the ZIP again.');
            return Response::redirect($b . '/admin/import/fanatically/templates/preview');
        }
        $text = !empty($part['importable']) ? (string) $part['translated_content'] : (string) ($entry['content'] ?? '');

        // Two folders' stats.php mustn't download under one name, nor one file's two pages.
        $path = (string) $t['source_path'];
        $name = ($t['level'] ?? null) === ZipTemplateReader::LEVEL_LISTING
            ? basename((string) ($t['folder'] ?? '')) . '-' . basename($path)
            : basename($path);
        if ((isset($row['outputs']) && count((array) $row['outputs']) > 1) || $dest === TemplateRescueScope::SUCCESS) {
            $name = substr($name, 0, -4) . '-' . str_replace('_template', '', $dest) . '.php';
        }
        $safe = substr((string) preg_replace('/[^a-zA-Z0-9._-]/', '_', ltrim($name, '-')), -120);

        header('Content-Type: text/plain; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $safe . '"');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: no-store');
        echo $text;
        // The file is sent: nothing more may follow, not even a header.
        return Response::alreadySent();
    }

    /**
     * Step 3 — saves the picked templates, each to its own destination, all in one
     * transaction: everything is saved, or nothing is.
     *
     * The form posts one pick per destination (pick[<destination>] = row number), the
     * fingerprint of what the preview showed there (expect[<destination>]), and what
     * the page was drawn from (scope: tplRescueScopeFingerprint()). Nothing is saved
     * when a pick doesn't match the preview as it stands, when the folder matches
     * changed after the page was drawn, when a Global Template still waits for its
     * folders (tplRescueGlobalBlocks()), when a translation would come out
     * differently now, when a destination changed since the preview, or when a
     * listing was deleted. See tplRescueSave().
     */
    public function templateApply(Request $request, array $params): Response
    {
        return $this->tplRescueHolding(fn(): Response => $this->tplRescueApply($request));
    }

    private function tplRescueApply(Request $request): Response
    {
        $b         = $this->app->getBaseUrl();
        $session   = $this->app->getSession();
        $preview   = $b . '/admin/import/fanatically/templates/preview';
        $started   = gmdate('Y-m-d\TH:i:s\Z');
        $startedAt = microtime(true);

        [$payload, $loadError] = $this->loadTplRescuePayload($session);
        if ($loadError !== null) {
            $session->set('lstr_flash_error', $loadError);
            return Response::redirect($b . '/admin/import/fanatically/templates');
        }
        $handle = (string) $session->get('lstr_tpl_rescue_handle');
        // One import per upload: a second one would be checked against a preview that
        // no longer says what's in Luster, and its report would have to track both.
        if (isset($payload['imported'])) {
            $session->set('lstr_flash_error', 'Nothing was imported, because these templates were already imported. Upload the ZIP again to import more.');
            return Response::redirect($this->tplRescueReportUrl($handle));
        }

        $db           = $this->app->getDatabase();
        $listingRepo  = new ListingRepo($db, $this->app->getConfig());
        $listingNames = $this->tplRescueListingNames($listingRepo->getAll());

        [$folders]      = $this->tplRescueFolders($payload['rows'], $payload['rejected']);
        $matches        = $this->tplRescueFolderListings($payload, $folders); // null until saved
        $folderListings = $matches ?? [];
        $destinations   = $this->tplRescueDestinations($payload['rows'], $folderListings);
        $blocks         = $this->tplRescueGlobalBlocks(
            TemplateRescueScope::foldersDeciding($payload['rows'], $payload['rejected'], self::TPL_RESCUE_LISTING_COLUMNS),
            $folders,
            $matches,
        );

        $post   = $request->postAll();
        $picks  = is_array($post['pick'] ?? null) ? $post['pick'] : [];
        $expect = is_array($post['expect'] ?? null) ? $post['expect'] : [];
        // Row number => the destinations picked for it: a site-wide affiliates or codes
        // page can go to its Global Template and to the collective page, each picked
        // on its own.
        $chosen = [];
        foreach ($picks as $destId => $value) {
            if ($value === '') {
                continue; // "Don't import"
            }
            $destId = (string) $destId;
            $dest   = $destinations[$destId] ?? null;
            $rowId  = is_string($value) ? filter_var($value, FILTER_VALIDATE_INT) : false;
            $seen   = $expect[$destId] ?? null;
            if ($dest === null || !is_int($rowId) || !in_array($rowId, $dest['candidates'], true)
                || !is_string($seen) || preg_match('/^[0-9a-f]{64}$/', $seen) !== 1) {
                // The folder matches changed in another tab, or the form is old.
                $session->set('lstr_flash_error', 'Nothing was imported, because what was sent doesn\'t match the preview as it is now. Check the preview, then import again.');
                return Response::redirect($preview);
            }
            $chosen[$rowId][] = $destId;
        }

        if ($chosen === []) {
            $session->set('lstr_flash_error', 'No templates were selected for import.');
            return Response::redirect($preview);
        }
        $picked = array_merge(...array_values($chosen)); // every destination picked

        // The page was drawn from this upload and these folder matches. If the
        // matches were changed (or a new ZIP uploaded) in another tab since, what it
        // promised, like which listings a Global Template won't reach, may not be
        // what would be saved now. So nothing is saved from it.
        $scope = $post['scope'] ?? null;
        if (!is_string($scope) || !hash_equals(self::tplRescueScopeFingerprint($handle, $payload), $scope)) {
            $session->set('lstr_flash_error', 'Nothing was imported, because the folder matches changed (or another ZIP was uploaded) after this page was shown, so what it said about your listings may not be true any more. Check the preview again, then import.');
            return Response::redirect($preview);
        }

        // A Global Template waits until every folder with its own version of it is
        // decided. The preview doesn't offer one that's waiting, so this only stops a
        // form that wasn't drawn by it.
        foreach ($picked as $destId) {
            $dest   = $destinations[$destId];
            $column = $dest['type'] === 'site' && str_starts_with($dest['key'], 'listing_default_') ? substr($dest['key'], strlen('listing_default_')) : null;
            if ($column !== null && isset($blocks[$column])) {
                $session->set('lstr_flash_error', sprintf(
                    'Nothing was imported, because %s can\'t be saved yet. %s',
                    $this->tplRescueDestinationLabel($dest, $listingNames),
                    $blocks[$column],
                ));
                return Response::redirect($preview);
            }
        }

        // The preview is saved for an hour, and Luster may have been updated in
        // between. So each picked file is translated again with today's rules,
        // and only imported when it's still allowed, still goes to the same place,
        // and comes out exactly as the owner saw it. Otherwise nothing is imported.
        $translator = new FanaticallyTemplateTranslator();
        $changed    = [];
        $found      = [];
        $contents   = []; // destination id => new text
        $labels     = array_map(fn(string $id): string => $this->tplRescueDestinationLabel($destinations[$id], $listingNames), $picked);

        $db->beginTransaction();
        try {
            // An affiliates page is made from two files: both halves of every level,
            // and which pages have a collective version, from the saved texts, before
            // any row is worked out again.
            $shared = self::tplRescueShared($this->tplRescueEntries($handle), $payload['rejected']);

            foreach ($this->tplRescueEntries($handle) as $id => $entry) {
                if (!isset($chosen[$id])) {
                    continue;
                }
                $found[$id] = true;
                $t = $payload['rows'][$id];
                // The saved texts must line up with the preview's rows.
                if (($entry['path'] ?? null) !== $t['source_path']) {
                    throw new \UnexpectedValueException('A saved file doesn\'t match its preview row.');
                }

                $current = $this->tplRescueRow($entry, $translator, $shared);
                // The files a page was made from must all still be there, unchanged. A
                // part that's gone would otherwise fall back quietly to another one.
                if (($current['components'] ?? []) !== ($t['components'] ?? [])) {
                    throw new \UnexpectedValueException('A file an affiliates page is made from is missing from the saved preview, or different.');
                }
                // Whether a site-wide page is also the collective one comes from the
                // other saved files too: one appearing or going can't move it.
                if (($current['also_collective'] ?? null) !== ($t['also_collective'] ?? null)) {
                    throw new \UnexpectedValueException('A collective version of a page is missing from the saved preview, or new.');
                }
                // It must still go to every destination it was picked for.
                $goes = array_column($this->tplRescueDestinationsOf($current, $folderListings), 'id');
                if (array_diff($chosen[$id], $goes) !== []) {
                    $changed[] = (string) $t['source_path'];
                    continue;
                }
                // Each one from its own output (a list page's row can have two, and a
                // form page's row its place's Success Message), made of the same parts
                // and coming out the same as the preview showed it.
                $same = true;
                foreach ($chosen[$id] as $destId) {
                    $key = $destinations[$destId]['key'];
                    [$out, $seen] = match (true) {
                        in_array($key, [TemplateRescueScope::SUCCESS, 'listing_default_' . TemplateRescueScope::SUCCESS], true)
                                                          => [$current['success'] ?? null, $t['success'] ?? null],
                        isset($current['outputs'][$key])  => [$current['outputs'][$key], $t['outputs'][$key] ?? null],
                        default                           => [$current, $t],
                    };
                    if ($out === null || $seen === null || ($out['components'] ?? []) !== ($seen['components'] ?? [])) {
                        throw new \UnexpectedValueException('A file a page is made from is missing from the saved preview, or different.');
                    }
                    if (!hash_equals((string) ($seen['translated_sha256'] ?? ''), hash('sha256', (string) $out['translated_content']))) {
                        $same = false;
                        break;
                    }
                    $contents[$destId] = (string) $out['translated_content'];
                }
                if (!$same) {
                    $changed[] = (string) $t['source_path'];
                }
            }
            // Checked before saving anything: a picked file missing from the saved
            // texts means the preview is incomplete, and nothing may be saved from it.
            if (array_diff_key($chosen, $found) !== []) {
                throw new \UnexpectedValueException('A picked file is missing from the saved preview.');
            }
            if ($changed !== []) {
                throw new TemplateRescueConflict(sprintf(
                    'Nothing was imported, because Luster\'s import rules changed since you uploaded the ZIP, so %s would come out differently now. Upload the ZIP again to see the current preview.',
                    $this->tplRescueNameList($changed),
                ));
            }

            // A listing folder row that comes out the same as the site-wide one adds
            // nothing where the listing has no template of its own, when both import.
            // Decided per template: a row's form page can match while its Success
            // Message doesn't, or the other way round.
            $same      = TemplateRescueScope::sameAsSiteWide($payload['rows'], self::TPL_RESCUE_LISTING_COLUMNS);
            $sameDests = [];
            foreach ($chosen as $rowId => $destIds) {
                foreach ($destIds as $destId) {
                    $dest = $destinations[$destId];
                    if ($dest['type'] === 'listing' && isset($same[$rowId][$dest['key']]) && in_array('site:listing_default_' . $dest['key'], $picked, true)) {
                        $sameDests[$destId] = true;
                    }
                }
            }

            $saved = $this->tplRescueSave(
                $db,
                $listingRepo,
                $destinations,
                $contents,
                $expect,
                (int) $session->get('lstr_admin_id'),
                $listingNames,
                TemplateRescueScope::pins($payload['rows'], $payload['rejected'], $folderListings, self::TPL_RESCUE_LISTING_COLUMNS),
                $sameDests,
            );
            if ($saved['refused'] !== []) {
                throw new TemplateRescueConflict(sprintf(
                    'Nothing was imported, because something changed since the preview: %s. Check the preview again, then import.',
                    $this->tplRescueNameList($saved['refused']),
                ));
            }
            // What it wrote moves the template check revision on, in the same transaction.
            TemplateCheckRevision::bump($db);
            $db->commit();
        } catch (\Throwable $e) {
            // Any failure, not only a database one, so a save never stays half done
            // with its transaction open.
            if (!$this->tplRescueRollBack($db)) {
                // The preview stays, so the owner can look again.
                $session->set('lstr_flash_error', 'Saving the templates failed (' . ImportError::detail($e) . '), and Luster couldn\'t be sure it undid everything. Check these before importing again: ' . $this->tplRescueNameList(array_values($labels)) . '.');
                return Response::redirect($preview);
            }
            if ($e instanceof \UnexpectedValueException || $e instanceof \JsonException) {
                // An incomplete or damaged preview can't be used again. Its files are
                // left for the sweep: another request may still be reading them.
                $session->remove('lstr_tpl_rescue_handle');
                $session->set('lstr_flash_error', 'Nothing was imported, because the saved preview is incomplete or damaged. Upload the ZIP again.');
                return Response::redirect($b . '/admin/import/fanatically/templates');
            }
            $session->set('lstr_flash_error', $e instanceof TemplateRescueConflict
                ? ImportError::detail($e)
                : 'Nothing was imported, because saving the templates failed: ' . ImportError::detail($e));
            return Response::redirect($preview);
        }

        // What happened, kept with the upload as its report: each destination saved,
        // each one skipped as the same as the Global Template saved with it, and the
        // pins kept. The upload's files stay (the report's downloads read them), and
        // the report lasts an hour from now.
        $skipped  = array_fill_keys($saved['skipped'], true);
        $imported = ['at' => time(), 'admin_id' => (int) $session->get('lstr_admin_id'), 'saved' => [], 'skipped' => [], 'pinned' => $saved['pinned']];
        foreach ($chosen as $rowId => $destIds) {
            foreach ($destIds as $destId) {
                $imported[isset($skipped[$destId]) ? 'skipped' : 'saved'][$destId] = [
                    'row'   => (int) $rowId,
                    'label' => $this->tplRescueDestinationLabel($destinations[$destId], $listingNames),
                ];
            }
        }
        $line = $this->tplRescueImportedLine($imported);

        // Its history row, kept until it's deleted, whatever happens to the hour-long
        // report below.
        $this->tplRescueRecordRun($payload, $destinations, $imported, $listingNames, $started, $startedAt);

        $payload['imported'] = $imported;
        try {
            $this->saveTplRescueMeta($handle, $payload);
        } catch (\Throwable $e) {
            // The templates are saved, whatever happens to the report. The session
            // forgets the upload, and its files are left for the sweep.
            error_log('[Luster] Template rescue: the report of an import couldn\'t be saved: ' . $e->getMessage());
            $session->remove('lstr_tpl_rescue_handle');
            $session->set('lstr_flash_success', $line . ' Luster couldn\'t save the report of this import (' . ImportError::detail($e) . '), so its list of what\'s left to copy by hand is gone. Upload the ZIP again to see it.');
            return Response::redirect($b . '/admin/import/fanatically/templates');
        }

        $session->set('lstr_flash_success', $line);

        return Response::redirect($this->tplRescueReportUrl($handle));
    }

    /**
     * A template import's history row (plan A, "A template import gets a history row
     * too"), written once the templates are saved: its report, which says what it
     * saved, what it didn't and what's left to do, by file name and place and never
     * with a template's text, and its coverage (TemplateCoverage: every destination
     * it saved, never cut). Never refuses or undoes the import. Without the
     * migration, or when the row can't be written, there's just no row
     * (ImportRuns::recordTemplateImport()).
     *
     * @param array<string, mixed>                $payload
     * @param array<string, array<string, mixed>> $destinations the apply's, by id
     * @param array<string, mixed>                $imported     the import's record
     * @param array<int, string>                  $listingNames
     */
    private function tplRescueRecordRun(array $payload, array $destinations, array $imported, array $listingNames, string $started, float $startedAt): void
    {
        $session = $this->app->getSession();
        $adminId = (int) $session->get('lstr_admin_id', 0);

        try {
            $reportDests = $this->tplRescueReportDestinations($payload, $listingNames);
            $lines       = TemplateRescueGroups::lines($payload['rows'], $payload['rejected'], $reportDests, $imported);
            $items       = TemplateRescueReportText::items($payload['rows'], $payload['rejected'], $lines, $reportDests, $imported, self::tplRescuePageNames());

            $notes = [];
            foreach ($imported['saved'] as $record) {
                $notes[] = 'Saved: ' . $record['label'];
            }
            foreach ($imported['pinned'] as $label) {
                $notes[] = 'Kept ' . $label . ' looking the way it did, with a template of its own.';
            }
            $rows = [[
                'type'          => 'Templates saved',
                'imported'      => count($imported['saved']),
                'skipped'       => count($items['skipped']),
                'warnings'      => $notes,
                'errors'        => [],
                'skipped_items' => $items['skipped'],
            ]];
            $groups = [
                'copy'       => 'Copy by hand',
                'ready'      => 'Ready, not picked',
                'waiting'    => 'Global Templates waiting for their folders',
                'unmatched'  => 'Not matched to a listing',
                'unreadable' => "Files Luster couldn't read",
            ];
            foreach ($groups as $group => $type) {
                if ($items[$group] !== []) {
                    $rows[] = ['type' => $type, 'imported' => 0, 'skipped' => count($items[$group]), 'warnings' => [], 'errors' => [], 'skipped_items' => $items[$group]];
                }
            }

            $report = (new ImportReport(
                ImportReport::header(
                    ImportRunRepo::TEMPLATES,
                    $this->sourceName(ImportRunRepo::TEMPLATES),
                    $adminId,
                    (string) $session->get('lstr_admin_username', ''),
                    'template_zip',
                    [],
                    '',
                    'none',
                    [],
                    $started,
                ),
                ImportReport::FINISHED,
                new ImportResult($rows, [], max(0.0, microtime(true) - $startedAt), 'fanatically_templates'),
            ))->finishedAt(gmdate('Y-m-d\TH:i:s\Z'));

            $this->runs()->recordTemplateImport($report, TemplateCoverage::ofImport($destinations, $imported), $adminId);
        } catch (\Throwable $e) {
            error_log('[Luster] Import history: a template import\'s row could not be put together: ' . $e::class . ': ' . $e->getMessage());
        }
    }

    /**
     * Step 4 -- what an import did, kept for an hour after it: every file of the
     * upload, by what happened to it (TemplateRescueGroups, with the import's
     * record). What came over, where; what could have but wasn't picked; what still
     * waits for a folder; and the rest, as the preview listed it, with its downloads.
     *
     * The address names its upload (?upload=), which must be this admin's and
     * imported. An upload that isn't imported yet is the session's preview.
     */
    public function templateReport(Request $request, array $params): Response
    {
        return $this->tplRescueHolding(fn(): Response => $this->tplRescueReportPage($request));
    }

    private function tplRescueReportPage(Request $request): Response
    {
        $session = $this->app->getSession();

        [$payload, $elsewhere, $handle] = $this->tplRescueImportedUpload($request);
        if ($payload === null) {
            return $elsewhere;
        }

        $error   = (string) ($session->get('lstr_flash_error') ?? '');
        $success = (string) ($session->get('lstr_flash_success') ?? '');
        $session->remove('lstr_flash_error');
        $session->remove('lstr_flash_success');

        $listingNames = $this->tplRescueListingNames((new ListingRepo($this->app->getDatabase(), $this->app->getConfig()))->getAll());
        $rows         = $payload['rows'];
        $destinations = $this->tplRescueReportDestinations($payload, $listingNames);
        $imported     = $payload['imported'];

        return $this->adminLayout('admin/import/fanatically-templates-report.php', 'Import Fanatically Templates — Report', 'import', [
            'rows'         => $rows,
            'rejected'     => $payload['rejected'],
            'install_root' => $payload['install_root'] ?? null,
            'destinations' => $destinations,
            'imported'     => $imported,
            'lines'        => TemplateRescueGroups::lines($rows, $payload['rejected'], $destinations, $imported),
            'page_names'   => self::tplRescuePageNames(),
            'error'        => $error,
            'success'      => $success,
            'upload'       => $handle,
        ]);
    }

    /**
     * The imported upload a link names (?upload=), for its report and its download:
     * this admin's, not expired, and imported. Otherwise, where to go instead: an
     * upload that's gone or isn't this admin's goes back to the upload page, and one
     * not imported yet is the session's preview.
     *
     * @return array{0: ?array<string, mixed>, 1: ?Response, 2: string} the upload, or where to go; its handle
     */
    private function tplRescueImportedUpload(Request $request): array
    {
        $b       = $this->app->getBaseUrl();
        $session = $this->app->getSession();

        $handle = $request->query('upload', '');
        $handle = is_string($handle) ? $handle : '';
        [$payload, $loadError, $gone] = $this->loadTplRescuePayloadFor($handle, (int) $session->get('lstr_admin_id'));
        if ($loadError !== null) {
            if ($gone && $session->get('lstr_tpl_rescue_handle') === $handle) {
                $session->remove('lstr_tpl_rescue_handle');
            }
            $session->set('lstr_flash_error', $loadError);
            return [null, Response::redirect($b . '/admin/import/fanatically/templates'), $handle];
        }
        if (!is_array($payload['imported'] ?? null)) {
            if ($session->get('lstr_tpl_rescue_handle') === $handle) {
                return [null, Response::redirect($b . '/admin/import/fanatically/templates/preview'), $handle];
            }
            $session->set('lstr_flash_error', 'Nothing has been imported from that upload, so it has no report.');
            return [null, Response::redirect($b . '/admin/import/fanatically/templates'), $handle];
        }

        return [$payload, null, $handle];
    }

    /**
     * The report's "Download everything to copy by hand": a ZIP of each file left to
     * copy by hand, once, at its path in the owner's ZIP, exactly as they wrote it,
     * with report.txt (tplRescueBuildBundle()). The link names its upload (?upload=),
     * like every download.
     *
     * Built in storage/cache while this request holds the upload's lock (so the
     * sweep leaves it), sent, and removed in a finally, sent or not.
     */
    public function templateBundle(Request $request, array $params): Response
    {
        return $this->tplRescueHolding(fn(): Response => $this->tplRescueSendBundle($request));
    }

    private function tplRescueSendBundle(Request $request): Response
    {
        [$payload, $elsewhere, $handle] = $this->tplRescueImportedUpload($request);
        if ($payload === null) {
            return $elsewhere;
        }

        $listingNames = $this->tplRescueListingNames((new ListingRepo($this->app->getDatabase(), $this->app->getConfig()))->getAll());
        $destinations = $this->tplRescueReportDestinations($payload, $listingNames);
        $lines        = TemplateRescueGroups::lines($payload['rows'], $payload['rejected'], $destinations, $payload['imported']);
        $path         = $this->tplRescueBundlePath($handle);
        try {
            try {
                $this->tplRescueBuildBundle($path, $handle, $payload, $lines, TemplateRescueReportText::write(
                    $payload['rows'],
                    $payload['rejected'],
                    $lines,
                    $destinations,
                    $payload['imported'],
                    self::tplRescuePageNames(),
                    self::TPL_RESCUE_REPORT_TEXT_BYTES,
                ));
            } catch (\Throwable $e) {
                $this->app->getSession()->set('lstr_flash_error', 'Luster couldn\'t put the download together (' . ImportError::detail($e) . '). Each file still has its own Download on this page.');
                return Response::redirect($this->tplRescueReportUrl($handle));
            }

            header('Content-Type: application/zip');
            header('Content-Disposition: attachment; filename="fanatically-templates-to-copy.zip"');
            header('Content-Length: ' . (string) filesize($path));
            header('X-Content-Type-Options: nosniff');
            header('Cache-Control: no-store');
            readfile($path);
        } finally {
            $this->tplRescueRemoveBundle($path);
        }

        // The ZIP is sent: nothing more may follow, not even a header.
        return Response::alreadySent();
    }

    /**
     * Writes the "Download everything" ZIP to $path: each of the upload's files on a
     * line left to copy by hand (ready but not picked, waiting, copy by hand, never
     * used) once, at its path in the owner's ZIP, exactly as they wrote it, and
     * report.txt. Never a translation: one file can have two, which couldn't share
     * its path, and one shared message could come out once per folder. Files Luster
     * couldn't read were never read, so they aren't in it; report.txt names them.
     *
     * Each path was checked as safe when the ZIP was read (no "..", no leading "/",
     * no backslash, no hidden parts) and is unique, so unzipping this can't write
     * outside its folder or put one file over another. The texts are read a line at
     * a time; ZipArchive keeps what's added until close(), so it holds at most the
     * originals (the reader's 10 MB) and report.txt.
     *
     * Every file it should hold must be in the saved texts, whole. One that's missing,
     * or missing its text, stops it: never a ZIP without that file, or with an empty
     * one in its place.
     *
     * @param array<string, mixed>       $payload
     * @param list<array<string, mixed>> $lines
     */
    private function tplRescueBuildBundle(string $path, string $handle, array $payload, array $lines, string $report): void
    {
        $wanted = [];
        foreach ($lines as $line) {
            if (!in_array($line['group'], [TemplateRescueGroups::READY, TemplateRescueGroups::WAITING, TemplateRescueGroups::COPY, TemplateRescueGroups::UNUSED], true)) {
                continue;
            }
            foreach ($line['files'] as $ref) {
                if (str_starts_with($ref, 'e')) {
                    $wanted[(int) substr($ref, 1)] = true;
                }
            }
        }

        $zip = new \ZipArchive();
        if ($zip->open($path, \ZipArchive::CREATE | \ZipArchive::EXCL) !== true) {
            throw new ImportFailure('it couldn\'t be started in storage/cache');
        }
        foreach ($this->tplRescueEntries($handle) as $id => $entry) {
            if (!isset($wanted[$id])) {
                continue;
            }
            if (($entry['path'] ?? null) !== ($payload['rows'][$id]['source_path'] ?? false)) {
                throw new ImportFailure('a saved file doesn\'t match the report');
            }
            // A saved line without its text is damaged: never an empty file in its place.
            if (!is_string($entry['content'] ?? null)) {
                throw new ImportFailure('a saved file is missing its text');
            }
            $zip->addFromString((string) $entry['path'], $entry['content']);
            unset($wanted[$id]);
        }
        // Each one must have turned up. Saved texts that stop early would otherwise
        // make a ZIP without them, while its report.txt still lists them.
        if ($wanted !== []) {
            throw new ImportFailure('a saved file is missing');
        }
        $zip->addFromString('report.txt', $report);
        if (!$zip->close()) {
            throw new ImportFailure('it couldn\'t be written to storage/cache');
        }
    }

    /**
     * A new bundle's file, named after its upload, so the upload's lock covers it and
     * the sweep removes one a request left behind with the rest of the upload.
     */
    private function tplRescueBundlePath(string $handle): string
    {
        return LUSTER_BASE . '/storage/cache/tpl_rescue_' . $handle . '.' . bin2hex(random_bytes(8)) . '.zip';
    }

    /** Removes a bundle once it's sent, or failed: only ever a bundle's own file. */
    private function tplRescueRemoveBundle(string $path): void
    {
        if (preg_match('/^tpl_rescue_[0-9a-f]{32}\.[0-9a-f]{16}\.zip$/', basename($path)) === 1 && is_file($path) && !unlink($path)) {
            error_log('[Luster] Template rescue: could not remove ' . basename($path));
        }
    }

    /**
     * A joined file's page, in words, by the part of the row carrying it: the
     * affiliates page (''), or a list page's.
     *
     * @return array<string, string>
     */
    private static function tplRescuePageNames(): array
    {
        return ['' => 'affiliates page'] + array_map(static fn(array $spec): string => (string) $spec['what'], self::TPL_RESCUE_LIST_PAGES);
    }

    /**
     * The places in Luster an imported upload's files could go, as the import saw
     * them: the same folder matches give the same destinations, and the same Global
     * Templates still waiting for their folders ('blocked'). Each with its 'label'.
     *
     * @param array<string, mixed> $payload
     * @param array<int, string>   $listingNames
     * @return array<string, array<string, mixed>>
     */
    private function tplRescueReportDestinations(array $payload, array $listingNames): array
    {
        $rows           = $payload['rows'];
        [$folders]      = $this->tplRescueFolders($rows, $payload['rejected']);
        $folderListings = $this->tplRescueFolderListings($payload, $folders);
        $blocks         = $this->tplRescueGlobalBlocks(
            TemplateRescueScope::foldersDeciding($rows, $payload['rejected'], self::TPL_RESCUE_LISTING_COLUMNS),
            $folders,
            $folderListings,
        );
        $destinations = $this->tplRescueDestinations($rows, $folderListings ?? []);
        foreach ($destinations as $id => $dest) {
            $column = $dest['type'] === 'site' && str_starts_with($dest['key'], 'listing_default_') ? substr($dest['key'], strlen('listing_default_')) : null;
            $destinations[$id] += [
                'label'   => $this->tplRescueDestinationLabel($dest, $listingNames),
                'blocked' => $column !== null ? ($blocks[$column] ?? null) : null,
            ];
        }

        return $destinations;
    }

    /** An upload's report, by its number. */
    private function tplRescueReportUrl(string $handle): string
    {
        return $this->app->getBaseUrl() . '/admin/import/fanatically/templates/report?upload=' . rawurlencode($handle);
    }

    /**
     * What an import did, in one line: what was saved, what wasn't because it came
     * out the same as the Global Template saved with it, and the pins kept.
     *
     * @param array{saved: array<string, array{row: int, label: string}>, skipped: array<string, array{row: int, label: string}>, pinned: list<string>} $imported
     */
    private function tplRescueImportedLine(array $imported): string
    {
        $saved   = array_column($imported['saved'], 'label');
        $skipped = array_column($imported['skipped'], 'label');
        $pinned  = $imported['pinned'];

        return sprintf('Imported %d template%s: %s.', count($saved), count($saved) === 1 ? '' : 's', $this->tplRescueNameList($saved))
            . ($skipped === [] ? '' : sprintf(
                count($skipped) === 1
                    ? ' Not saved: %s, which came out the same as the Global Template you imported, for a listing with no template of its own.'
                    : ' Not saved: %s, which came out the same as the Global Templates you imported, for listings with no template of their own.',
                $this->tplRescueNameList($skipped),
            ))
            . ($pinned === [] ? '' : sprintf(
                ' Kept %s looking the way %s did, with a template of %s own.',
                $this->tplRescueNameList($pinned),
                count($pinned) === 1 ? 'it' : 'they',
                count($pinned) === 1 ? 'its' : 'their',
            ));
    }

    // -------------------------------------------------------------------------
    // Template rescue helpers
    // -------------------------------------------------------------------------

    /**
     * Loads and validates the session's template rescue upload (its rows, not the
     * file texts): loadTplRescuePayloadFor() with the session's handle. One that's
     * expired or gone is forgotten by the session; its files are left for the sweep.
     *
     * Returns [payload_array, null] on success, or [null, error_string] on failure.
     *
     * @return array{0: array<string,mixed>|null, 1: string|null}
     */
    private function loadTplRescuePayload(\Luster\Core\Session $session): array
    {
        $handle = $session->get('lstr_tpl_rescue_handle');
        if (!is_string($handle)) {
            return [null, 'No template rescue session found. Please upload a ZIP file to start.'];
        }

        [$payload, $error, $gone] = $this->loadTplRescuePayloadFor($handle, (int) $session->get('lstr_admin_id'));
        if ($gone) {
            $session->remove('lstr_tpl_rescue_handle');
        }

        return [$payload, $error];
    }

    /**
     * Loads and validates one upload, named by its handle: the session's, or the one
     * a link names (?upload=). It must be this admin's and under an hour old: from
     * its upload, or, once it's imported, from the import (its report).
     *
     * The upload's lock file is held shared for the rest of this step
     * (tplRescueLockShared()), so the sweep can't remove its files while they're
     * read or rewritten. Nothing here removes anything, not even an expired upload:
     * another request may still be reading one that's just run out, and only the
     * sweep, holding the lock exclusively, removes files.
     *
     * Returns [payload, null, false] on success, or [null, error, gone], where gone
     * says the upload can't be used any more (expired, or its files are gone).
     *
     * @return array{0: array<string,mixed>|null, 1: string|null, 2: bool}
     */
    private function loadTplRescuePayloadFor(string $handle, int $adminId): array
    {
        if (preg_match('/^[0-9a-f]{32}$/', $handle) !== 1) {
            return [null, 'No template rescue session found. Please upload a ZIP file to start.', false];
        }

        $lock = $this->tplRescueLockShared($handle);
        if ($lock === null) {
            return [null, 'Template rescue session has expired. Please upload the ZIP again.', true];
        }
        $this->tplRescueLocks[] = $lock;

        // Checked with the lock held: the sweep only removes files while it holds it
        // exclusively, so files there now stay until this step is done.
        $cachePath = $this->tplRescueMetaPath($handle);
        if (!is_file($cachePath) || !is_file($this->tplRescueEntriesPath($handle))) {
            return [null, 'Template rescue session has expired. Please upload the ZIP again.', true];
        }

        $raw = file_get_contents($cachePath);
        if ($raw === false) {
            return [null, 'Could not read template rescue session file.', false];
        }

        try {
            $payload = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [null, 'Template rescue session file is corrupt. Please upload the ZIP again.', false];
        }
        unset($raw);

        if (!is_array($payload) || ($payload['admin_id'] ?? -1) !== $adminId) {
            return [null, 'Template rescue session does not belong to the current admin account.', false];
        }

        // A preview saved by an older version has no rows: start again.
        if (!is_array($payload['rows'] ?? null)) {
            return [null, 'Template rescue session has expired (over 1 hour old). Please upload the ZIP again.', true];
        }
        // A report lasts an hour from its import, since that's when copying by hand starts.
        if (isset($payload['imported']['at'])) {
            if ((int) $payload['imported']['at'] < time() - 3600) {
                return [null, 'The report of that import has expired: it\'s kept for an hour after the import. Upload the ZIP again to see its files.', true];
            }
        } elseif (($payload['created_at'] ?? 0) < time() - 3600) {
            return [null, 'Template rescue session has expired (over 1 hour old). Please upload the ZIP again.', true];
        }

        return [$payload, null, false];
    }

    /** The saved preview: rows, rejected files, where the install is. */
    private function tplRescueMetaPath(string $handle): string
    {
        return LUSTER_BASE . '/storage/cache/tpl_rescue_' . $handle . '.json';
    }

    /** The saved file texts, one JSON line per file, in row order. */
    private function tplRescueEntriesPath(string $handle): string
    {
        return LUSTER_BASE . '/storage/cache/tpl_rescue_' . $handle . '.entries';
    }

    /**
     * The saved files, one at a time, by row id. Only one is held in memory at once.
     *
     * @return \Generator<int, array<string, mixed>>
     */
    private function tplRescueEntries(string $handle): \Generator
    {
        $in = preg_match('/^[0-9a-f]{32}$/', $handle) === 1 ? fopen($this->tplRescueEntriesPath($handle), 'rb') : false;
        if ($in === false) {
            // The texts are gone or unreadable: the preview is incomplete.
            throw new \UnexpectedValueException('Luster couldn\'t read the saved preview. Upload the ZIP again.');
        }
        try {
            $id = 0;
            while (($line = fgets($in)) !== false) {
                $entry = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
                yield $id++ => is_array($entry) ? $entry : [];
            }
        } finally {
            fclose($in);
        }
    }

    // -------------------------------------------------------------------------
    // Template rescue uploads: locks and clean-up
    //
    // Each upload has a lock file next to its two files. A request using an upload
    // holds it shared while it works; the sweep removes an upload only while holding
    // it exclusively, taken without waiting, so it never removes files a request is
    // reading. Nothing else removes them, apart from an upload cleaning up after its
    // own failed write, which holds its lock exclusively from the start.
    // -------------------------------------------------------------------------

    /** The lock file an upload's two files share. */
    private function tplRescueLockPath(string $handle): string
    {
        return LUSTER_BASE . '/storage/cache/tpl_rescue_' . $handle . '.lock';
    }

    /**
     * A new upload's lock file, made and held exclusively, or null when it can't be
     * made. The upload holds it while it writes its files.
     *
     * @return resource|null
     */
    private function tplRescueCreateLock(string $handle): mixed
    {
        $lock = fopen($this->tplRescueLockPath($handle), 'xb');
        if ($lock === false) {
            return null;
        }
        if (!flock($lock, LOCK_EX)) {
            fclose($lock);
            return null;
        }

        return $lock;
    }

    /**
     * An upload's lock file, held shared, or null when it's gone (the sweep removed
     * the upload, or it was made before uploads had one). The lock file is never
     * made here.
     *
     * @return resource|null
     */
    private function tplRescueLockShared(string $handle): mixed
    {
        $path = $this->tplRescueLockPath($handle);
        $lock = is_file($path) ? fopen($path, 'rb') : false;
        if ($lock === false) {
            return null;
        }
        if (!flock($lock, LOCK_SH)) {
            fclose($lock);
            return null;
        }

        return $lock;
    }

    /** @param resource $lock */
    private static function tplRescueUnlock(mixed $lock): void
    {
        flock($lock, LOCK_UN);
        fclose($lock);
    }

    /**
     * Runs one template rescue step, then lets go of every upload lock it took
     * (loadTplRescuePayloadFor()), whatever happened.
     *
     * @param callable(): Response $step
     */
    private function tplRescueHolding(callable $step): Response
    {
        try {
            return $step();
        } finally {
            foreach ($this->tplRescueLocks as $lock) {
                self::tplRescueUnlock($lock);
            }
            $this->tplRescueLocks = [];
        }
    }

    /**
     * Removes the uploads nobody can use any more: each one whose files were all last
     * written over TPL_RESCUE_SWEEP_AGE ago, both at a first look and again once its
     * lock file is held exclusively (taken without waiting). An upload a request is
     * still using is left for the next sweep, and so is $keep, the one this session
     * still names.
     *
     * Only files named exactly like an upload's are looked at. One that can't be
     * removed is noted in the error log and never stops the upload.
     */
    private function tplRescueSweep(string $keep): void
    {
        $this->tplRescueRemoveOld($this->tplRescueOldUploads($keep));
    }

    /**
     * The sweep's first look, without any lock: the uploads whose files were all last
     * written over TPL_RESCUE_SWEEP_AGE ago, apart from $keep. Only a quick filter.
     * A request can still write one of them before the sweep holds its lock, so
     * tplRescueRemoveOld() looks again then.
     *
     * @return list<string> their handles
     */
    private function tplRescueOldUploads(string $keep): array
    {
        $dir   = LUSTER_BASE . '/storage/cache';
        $names = is_dir($dir) ? scandir($dir) : false;
        if ($names === false) {
            return [];
        }

        $uploads = [];
        foreach ($names as $name) {
            if (preg_match('/^tpl_rescue_([0-9a-f]{32})\.(?:json|entries|lock|json\.tmp|[0-9a-f]{16}\.zip)$/', $name, $m) === 1) {
                $uploads[$m[1]][] = $dir . '/' . $name;
            }
        }

        $cutoff = time() - self::TPL_RESCUE_SWEEP_AGE;
        $old    = [];
        foreach ($uploads as $handle => $paths) {
            if ($handle === $keep) {
                continue;
            }
            // Every file, the lock file too: it's never written, so it's as old as
            // the upload. A file changed or gone since the folder was read waits.
            foreach ($paths as $path) {
                $written = is_file($path) ? filemtime($path) : false;
                if ($written === false || $written > $cutoff) {
                    continue 2;
                }
            }
            $old[] = (string) $handle;
        }

        return $old;
    }

    /**
     * Removes the uploads tplRescueOldUploads() found, each only if its lock can be
     * held exclusively without waiting and, looked at again with it held, its files
     * are still all old. A request that wrote the upload between the first look and
     * the lock (saving its folder matches, say) has let go of it by then, so the
     * lock alone would say nothing about that.
     *
     * @param list<string> $handles
     */
    private function tplRescueRemoveOld(array $handles): void
    {
        $cutoff = time() - self::TPL_RESCUE_SWEEP_AGE;
        foreach ($handles as $handle) {
            $lock = $this->tplRescueLockForRemoval($handle);
            if ($lock === null) {
                continue;
            }
            if (!$this->tplRescueStillOld($handle, $cutoff)) {
                self::tplRescueUnlock($lock);
                continue;
            }
            $this->tplRescueRemoveUpload($lock, $handle);
        }
    }

    /**
     * Whether an upload's files, as they are now, were all last written before
     * $cutoff. The lock file isn't one of them here: nothing writes it, and the sweep
     * may have only just made it, for an upload from before lock files.
     */
    private function tplRescueStillOld(string $handle, int $cutoff): bool
    {
        // PHP keeps what it last read about a file; the first look's ages are stale.
        clearstatcache();
        $meta = $this->tplRescueMetaPath($handle);
        foreach ([$meta, $this->tplRescueEntriesPath($handle), $meta . '.tmp', ...$this->tplRescueBundles($handle)] as $path) {
            if (!is_file($path)) {
                continue;
            }
            $written = filemtime($path);
            if ($written === false || $written > $cutoff) {
                return false;
            }
        }

        return true;
    }

    /**
     * The bundles an upload's requests left in storage/cache (one that died before its
     * finally): files named exactly like a bundle of this upload's.
     *
     * @return list<string>
     */
    private function tplRescueBundles(string $handle): array
    {
        $bundles = [];
        foreach (glob(LUSTER_BASE . '/storage/cache/tpl_rescue_' . $handle . '.*.zip') ?: [] as $path) {
            if (preg_match('/^tpl_rescue_' . $handle . '\.[0-9a-f]{16}\.zip$/', basename($path)) === 1) {
                $bundles[] = $path;
            }
        }

        return $bundles;
    }

    /**
     * An old upload's lock file, held exclusively, or null while a request holds it
     * (it's never waited for). An upload made before uploads had lock files gets one
     * here, so its removal holds the lock like any other.
     *
     * @return resource|null
     */
    private function tplRescueLockForRemoval(string $handle): mixed
    {
        $path = $this->tplRescueLockPath($handle);
        $lock = fopen($path, is_file($path) ? 'rb' : 'xb');
        if ($lock === false) {
            return null;
        }
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);
            return null;
        }

        return $lock;
    }

    /**
     * Removes one upload: its preview, its texts and a half-written preview, then its
     * lock file. The only thing that removes an upload's files (saveTplRescueMeta()
     * only ever removes its own unfinished copy), and only ever called with $lock,
     * the upload's lock file, held exclusively: by the sweep, which takes
     * it without waiting, or by an upload whose write failed, which has held it from
     * the start. So no request is reading them. Lets go of $lock before removing the
     * lock file, which Windows can't remove while it's open.
     *
     * @param resource $lock
     */
    private function tplRescueRemoveUpload(mixed $lock, string $handle): void
    {
        $meta = $this->tplRescueMetaPath($handle);
        foreach ([$meta, $this->tplRescueEntriesPath($handle), $meta . '.tmp', ...$this->tplRescueBundles($handle)] as $path) {
            if (is_file($path) && !unlink($path)) {
                error_log('[Luster] Template rescue: could not remove ' . basename($path));
            }
        }
        self::tplRescueUnlock($lock);
        $lockPath = $this->tplRescueLockPath($handle);
        if (is_file($lockPath) && !unlink($lockPath)) {
            error_log('[Luster] Template rescue: could not remove ' . basename($lockPath));
        }
    }

    /**
     * One file's row as the preview keeps it: tplRescueRow() without the text (a
     * fingerprint instead), and with only the first few unrecognised tokens, each
     * cut short, plus how many there were. A file can have hundreds, and keeping
     * every one for every file could outgrow what Luster can hold. The same for the
     * addresses in it ('addresses', each with its marks from the whole address, as
     * the install root makes them; 'address_count'), which also share one budget
     * across the upload ($addressBytes, what's left of TPL_RESCUE_ADDRESS_BYTES): a
     * file past it keeps only its count ('addresses_cut').
     *
     * @param array<string, mixed> $entry
     * @param array<string, mixed> $shared what the ZIP's other files say (tplRescueShared())
     * @return array<string, mixed>
     */
    private function tplRescuePreviewRow(int $id, array $entry, FanaticallyTemplateTranslator $translator, array $shared, int &$addressBytes, ?string $installRoot): array
    {
        $row = $this->tplRescueRow($entry, $translator, $shared);

        // The row, and each of a list page's outputs, the same way.
        $shorten = static function (array $part): array {
            $tokens = (array) ($part['unmapped_tokens'] ?? []);
            $kept   = [];
            foreach (array_slice($tokens, 0, self::TPL_RESCUE_TOKENS_KEPT) as $token) {
                $token  = (string) $token;
                $kept[] = mb_strlen($token) > self::TPL_RESCUE_TOKEN_CHARS
                    ? mb_substr($token, 0, self::TPL_RESCUE_TOKEN_CHARS - 3) . '...'
                    : $token;
            }
            $part['unmapped_tokens']   = $kept;
            $part['unmapped_count']    = count($tokens);
            $part['translated_sha256'] = hash('sha256', (string) ($part['translated_content'] ?? ''));
            unset($part['translated_content']);

            return $part;
        };
        $row       = $shorten($row);
        $row['id'] = $id;
        foreach ((array) ($row['outputs'] ?? []) as $key => $output) {
            $row['outputs'][$key] = $shorten($output);
        }
        // A place's Success Message the same way, with the words of each moment.
        if (isset($row['success'])) {
            $moments        = self::tplRescueSuccessMoments((string) ($row['success']['translated_content'] ?? ''));
            $row['success'] = ['moments' => $moments] + $shorten((array) $row['success']);
        }

        // A taken-out message keeps only its words, cut short, for the same reason.
        $taken = (array) $row['taken_out'];
        $row['taken_out'] = [];
        foreach (array_slice($taken, 0, self::TPL_RESCUE_TAKEN_KEPT) as $piece) {
            $row['taken_out'][] = [
                'label' => (string) $piece['label'],
                'words' => self::tplRescueWords((string) $piece['text'], self::TPL_RESCUE_TAKEN_CHARS),
            ];
        }
        $row['taken_out_count'] = count($taken);

        // The addresses the owner wrote into it, which may point into the old install
        // (TemplateAddresses): only in their own text, and only where Fanatically
        // used the file. Kept short like the rest (KEPT of them, CHARS each).
        if (($entry['state'] ?? null) !== FanaticallyStockTemplates::UNCHANGED && empty($row['unused'])) {
            $category = (string) ($entry['category'] ?? '');
            [$addresses, $count] = TemplateAddresses::find(
                (string) ($entry['content'] ?? ''),
                $category,
                FanaticallyTemplateTranslator::knownTokens($category, (string) ($entry['kind'] ?? '')),
                $installRoot,
            );
            if ($count > 0) {
                $kept = [];
                foreach ($addresses as $address) {
                    if (strlen($address['address']) > $addressBytes) {
                        $row['addresses_cut'] = true;
                        break;
                    }
                    $addressBytes -= strlen($address['address']);
                    $kept[]        = $address;
                }
                $row['addresses']     = $kept;
                $row['address_count'] = $count;
            }
        }

        return $row;
    }

    /**
     * The words of a piece of a template, as a visitor would read them: no HTML,
     * runs of spaces and line breaks made one space, and cut to $chars characters
     * with "..." when longer. Tokens stay as written.
     */
    private static function tplRescueWords(string $html, int $chars): string
    {
        $words = trim((string) preg_replace('/\s+/u', ' ', strip_tags($html)));

        return mb_strlen($words) > $chars ? rtrim(mb_substr($words, 0, $chars - 3)) . '...' : $words;
    }

    /**
     * Paths for a message: the first few, each cut short, and how many more.
     *
     * @param list<string> $paths
     */
    private function tplRescueNameList(array $paths): string
    {
        $shown = [];
        foreach (array_slice($paths, 0, 10) as $path) {
            $shown[] = mb_strlen($path) > 120 ? '...' . mb_substr($path, -117) : $path;
        }
        $more = count($paths) - count($shown);

        return implode(', ', $shown) . ($more > 0 ? ' and ' . $more . ' more' : '');
    }

    /**
     * One file's preview row: what it is, whether it's Fanatically's stock text, and
     * its translation. The apply builds the row again from the stored file and only
     * imports it when it still comes out as the owner saw it, so both must use this.
     *
     * Not offered for import, whatever the translator says: Fanatically's untouched
     * defaults (Luster keeps its own), files Luster doesn't know or that Fanatically
     * never used where they are, the stylesheet, and collective versions other than
     * the affiliates and codes pages' (TPL_RESCUE_COLLECTIVE_FILES).
     *
     * A site-wide affiliates or codes page with no collective version in the ZIP is
     * marked 'also_collective': Fanatically's collective page showed it too.
     *
     * @param array<string, mixed> $entry  one of ZipTemplateReader::getEntries()
     * @param array<string, mixed> $shared what the ZIP's other files say (tplRescueShared())
     * @return array<string, mixed>
     */
    private function tplRescueRow(array $entry, FanaticallyTemplateTranslator $translator, array $shared = []): array
    {
        $category = (string) ($entry['category'] ?? '');
        $kind     = (string) ($entry['kind'] ?? '');
        $level    = (string) ($entry['level'] ?? '');
        $content  = (string) ($entry['content'] ?? '');
        $state    = (string) ($entry['state'] ?? FanaticallyStockTemplates::UNKNOWN);
        $halves   = (array) ($shared['halves'] ?? []);

        // Stock first: an untouched stylesheet or collective version is still
        // Fanatically's own default, and listed with the others.
        $stock = !empty($entry['known']) && $state === FanaticallyStockTemplates::UNCHANGED;

        $hold = null;
        if (empty($entry['known'])) {
            $hold = (string) ($entry['note'] ?? 'Luster doesn\'t know this file.');
        } elseif (!$stock && $category === 'style') {
            $hold = 'Fanatically\'s stylesheet styles its own class names (fan-...), not Luster\'s (fl-...), so Luster doesn\'t apply it. Download it to copy any styles you want into your site\'s stylesheet.';
        } elseif (!$stock && $kind === 'head.php') {
            $hold = 'Fanatically put this inside each page\'s head: the page title, description and keywords. Luster\'s embeds go inside your page, not its head, and Luster never runs PHP from a template, so set these in your page itself.';
        } elseif (!$stock && $level === ZipTemplateReader::LEVEL_COLLECTIVE
            && !in_array($kind, array_merge(...array_values(self::TPL_RESCUE_COLLECTIVE_FILES)), true)
            && !self::tplRescueListFile($entry)) {
            $hold = 'This is Fanatically\'s collective version of ' . $kind . '. Luster can\'t import collective versions yet, so download it to copy by hand.';
        }

        $row = [
            'source_path' => (string) ($entry['path'] ?? ''),
            'category'    => $category,
            'kind'        => $kind,
            'level'       => $level,
            'folder'      => $entry['folder'] ?? null,
            'known'       => !empty($entry['known']),
            'state'       => $state,
            'reference'   => $entry['reference'] ?? null,
            'conflict'    => $entry['conflict'] ?? null,
            'stock'       => $stock,
            // Fanatically never read this copy where it is (TemplateRescueGroups::UNUSED).
            'unused'      => !empty($entry['unused']),
        ];

        // Fanatically's affiliates page is two files, which Luster joins into one.
        // Decided before the stock check: a default file can carry a page that comes
        // over because it uses another file the owner changed.
        if ($hold === null && self::tplRescueAffiliatesHalf($entry) !== null) {
            return $this->tplRescueAffiliatesRow($entry, $row, $halves, $translator);
        }
        // The list pages too, the same way, an item file perhaps half of two pages.
        if ($hold === null && self::tplRescueListFile($entry)) {
            return $this->tplRescueListRow($entry, $row, (array) ($shared['lists'] ?? []), $translator);
        }

        // A page with a thank-you message is also part of its place's Success
        // Message, whatever its own file can do: a Fanatically default join.php can
        // carry a message made from the other files there (tplRescueSuccessFor()).
        $success = $hold === null ? $this->tplRescueSuccessFor($entry, (array) ($shared['forms'] ?? []), $translator) : [];

        if ($hold !== null || $row['stock']) {
            return $row + $success + [
                'translated_content'    => $content,
                'unmapped_tokens'       => [],
                'contains_php'          => false,
                'unsupported_structure' => false,
                'target_template_key'   => null,
                'importable'            => false,
                'manual_only_reason'    => $hold,
                'comments_removed'      => false,
                'left_out'              => [],
                'taken_out'             => [],
                'notes'                 => [],
            ];
        }

        $result = $translator->translate(
            ($category === 'email' ? 'templates/email/' : 'templates/display/') . $kind,
            $category,
            $content
        );
        $target = (string) $result->targetTemplateKey;
        if ($level === ZipTemplateReader::LEVEL_SITE && isset(self::TPL_RESCUE_COLLECTIVE_KEYS[$target])) {
            $row['also_collective'] = self::tplRescueCollectiveIsSiteWide($target, $halves, (array) ($shared['collective'] ?? []));
        }
        // What shows differently on Luster's collective codes page (Star's S7).
        if ($target === 'codes_template' && ($level === ZipTemplateReader::LEVEL_COLLECTIVE || !empty($row['also_collective']))) {
            $row['collective_words'] = self::tplRescueCollectiveWords($result->translatedContent);
        }

        return $row + $success + [
            'translated_content'    => $result->translatedContent,
            'unmapped_tokens'       => $result->unmappedTokens,
            'contains_php'          => $result->containsPhp,
            'unsupported_structure' => $result->unsupportedStructure,
            'target_template_key'   => $result->targetTemplateKey,
            'importable'            => $result->importable,
            'manual_only_reason'    => $result->manualOnlyReason,
            // What the translation took out, for the preview to say before it's ticked.
            'comments_removed'      => $result->commentsRemoved,
            'left_out'              => $result->leftOut,
            'taken_out'             => $result->takenOut,
            'notes'                 => $result->notes,
            // And what Luster put in (an approval email's set-password sentence).
            'added'                 => $result->added,
        ];
    }

    /**
     * What a row may need from the ZIP's other files, in one pass: every level's
     * affiliates halves (tplRescueAffiliatesHalves()), and the file names that have
     * a collective version (collective-<name>.php, readable or not).
     *
     * And the list pages' files (TPL_RESCUE_LIST_PAGES), site-wide and collective,
     * readable or not, as 'lists': level => file name => half, like the halves.
     *
     * And the pages with a thank-you message, site-wide and in each listing
     * folder, readable or not, as 'forms': place (tplRescueSuccessPlace()) => file
     * name => file, for each place's Success Message. Each file has a 'ref': 'e' and
     * its row number, or 'r' and its place in the list of files that couldn't be
     * read, which is how a Success Message names the files it was made from.
     *
     * @param iterable<int, array<string, mixed>> $entries  the saved files, by row number
     * @param list<array<string, mixed>>          $rejected the files that couldn't be read
     * @return array{halves: array<string, array<string, array<string, mixed>>>, collective: array<string, true>, lists: array<string, array<string, array<string, mixed>>>, forms: array<string, array<string, array<string, mixed>>>}
     */
    private static function tplRescueShared(iterable $entries, array $rejected): array
    {
        $halfEntries = [];
        $collective  = [];
        $lists       = [];
        $forms       = [];
        foreach ($entries as $id => $entry) {
            if (self::tplRescueAffiliatesHalf($entry) !== null) {
                $halfEntries[$id] = $entry;
            }
            if (!empty($entry['known']) && ($entry['level'] ?? null) === ZipTemplateReader::LEVEL_COLLECTIVE && is_string($entry['kind'] ?? null)) {
                $collective[$entry['kind']] = true;
            }
            if (self::tplRescueListFile($entry)) {
                $lists[(string) $entry['level']][(string) $entry['kind']] = [
                    'id'         => (int) $id,
                    'path'       => (string) ($entry['path'] ?? ''),
                    'level'      => (string) $entry['level'],
                    'unreadable' => false,
                    'stock'      => ($entry['state'] ?? null) === FanaticallyStockTemplates::UNCHANGED,
                    'content'    => (string) ($entry['content'] ?? ''),
                ];
            }
            $place = self::tplRescueSuccessPlace($entry);
            if ($place !== null) {
                $forms[$place][(string) $entry['kind']] = [
                    'id'         => (int) $id,
                    'ref'        => 'e' . (int) $id,
                    'path'       => (string) ($entry['path'] ?? ''),
                    'level'      => (string) $entry['level'],
                    'unreadable' => false,
                    'stock'      => ($entry['state'] ?? null) === FanaticallyStockTemplates::UNCHANGED,
                    'content'    => (string) ($entry['content'] ?? ''),
                ];
            }
        }
        foreach ($rejected as $index => $entry) {
            if (!(array_key_exists('known', $entry) && empty($entry['known']))
                && ($entry['level'] ?? null) === ZipTemplateReader::LEVEL_COLLECTIVE && is_string($entry['kind'] ?? null)) {
                $collective[$entry['kind']] = true;
            }
            if (self::tplRescueListFile($entry) && !isset($lists[(string) $entry['level']][(string) $entry['kind']])) {
                $lists[(string) $entry['level']][(string) $entry['kind']] = [
                    'id' => null, 'path' => (string) ($entry['path'] ?? ''), 'level' => (string) $entry['level'],
                    'unreadable' => true, 'stock' => false, 'content' => '',
                ];
            }
            $place = self::tplRescueSuccessPlace($entry);
            if ($place !== null && !isset($forms[$place][(string) $entry['kind']])) {
                $forms[$place][(string) $entry['kind']] = [
                    'id' => null, 'ref' => 'r' . (int) $index, 'path' => (string) ($entry['path'] ?? ''), 'level' => (string) $entry['level'],
                    'unreadable' => true, 'stock' => false, 'content' => '',
                ];
            }
        }

        return ['halves' => self::tplRescueAffiliatesHalves($halfEntries, $rejected), 'collective' => $collective, 'lists' => $lists, 'forms' => $forms];
    }

    /**
     * Where a file stands as one of the pages with a thank-you message
     * (FanaticallyTemplateTranslator::SUCCESS_FILES): 'site', or 'listing:<folder>',
     * the places a Success Message is made for. Null for any other file, and for
     * these at the collective level, which Fanatically never read them from.
     *
     * @param array<string, mixed> $entry a saved file, or one that couldn't be read
     */
    private static function tplRescueSuccessPlace(array $entry): ?string
    {
        if (array_key_exists('known', $entry) && empty($entry['known'])) {
            return null;
        }
        if (!is_string($entry['kind'] ?? null) || !isset(FanaticallyTemplateTranslator::SUCCESS_FILES[$entry['kind']])) {
            return null;
        }
        $level = $entry['level'] ?? null;
        if ($level === ZipTemplateReader::LEVEL_SITE) {
            return 'site';
        }
        if ($level === ZipTemplateReader::LEVEL_LISTING && is_string($entry['folder'] ?? null)) {
            return 'listing:' . $entry['folder'];
        }

        return null;
    }

    /**
     * A page with a thank-you message, as part of its place's Success Message. One
     * file per place carries the message: the first readable one in
     * FanaticallyTemplateTranslator::SUCCESS_FILES's order (join.php, update.php,
     * lostpass.php, delete.php), which gets it as its 'success' part. The others
     * there name that file ('success_note'), since their words come over in it.
     * Nothing for any other file.
     *
     * The part stands on its own: whether it can come over, where it goes and
     * whether it's the same as the site-wide one never depend on the file's own
     * translation (a join.php refused for a form of its own still brings its words).
     *
     * @param array<string, mixed> $entry
     * @param array<string, array<string, array<string, mixed>>> $forms tplRescueShared()'s 'forms'
     * @return array<string, mixed> ['success' => part], ['success_note' => words], or []
     */
    private function tplRescueSuccessFor(array $entry, array $forms, FanaticallyTemplateTranslator $translator): array
    {
        $place = self::tplRescueSuccessPlace($entry);
        if ($place === null) {
            return [];
        }
        $here = $forms[$place] ?? [];
        // The row's own file is always one of its place's.
        // (Never needed with every file read; with no reference, it can't match the
        // preview's, so the import refuses rather than guess.)
        $here[(string) $entry['kind']] ??= [
            'id' => null, 'ref' => null, 'path' => (string) ($entry['path'] ?? ''), 'level' => (string) ($entry['level'] ?? ''), 'unreadable' => false,
            'stock' => ($entry['state'] ?? null) === FanaticallyStockTemplates::UNCHANGED, 'content' => (string) ($entry['content'] ?? ''),
        ];

        $carrier = null;
        foreach (array_keys(FanaticallyTemplateTranslator::SUCCESS_FILES) as $kind) {
            if (isset($here[$kind]) && !$here[$kind]['unreadable']) {
                $carrier = $here[$kind];
                break;
            }
        }
        if ($carrier === null) {
            return [];
        }
        if ($carrier['path'] !== (string) ($entry['path'] ?? '')) {
            return ['success_note' => sprintf('Its thank-you message is part of the Success Message that comes with %s.', self::tplRescueShortPath((string) $carrier['path']))];
        }

        return ['success' => $this->tplRescueSuccessPart($place, $here, $forms, $translator)];
    }

    /**
     * A path as it's named inside a sentence of the preview (a reason, a note): long
     * ones keep their start and their file name, the same as the page shows paths.
     * A Success Message's words can name the same site-wide files in every folder's
     * message, so they mustn't grow with the paths.
     */
    private static function tplRescueShortPath(string $path): string
    {
        return mb_strlen($path) <= 160 ? $path : mb_substr($path, 0, 78) . '...' . mb_substr($path, -78);
    }

    /**
     * A place's Success Message, from the thank-you messages in the files
     * Fanatically used there: for a listing folder, each page from the folder
     * when it has one, else the site-wide one, as Fanatically looked them up
     * (FanaticallyTemplateTranslator::composeSuccess()). Shaped like a list page's
     * output, with 'stock' when there are no words of the owner's to bring. Each
     * file it was made from is in 'components', so the import can refuse if one is
     * missing or different later, rather than fall back quietly.
     *
     * A component names its file by reference ('file': tplRescueShared()'s 'ref'),
     * with its content's sha and whether it's Fanatically's default, not by path:
     * every folder's message can be made from the same site-wide files, and their
     * paths can be long, so the saved preview would otherwise repeat them for each
     * folder. The preview page names them from the rows (its "made from" line).
     *
     * @param array<string, array<string, mixed>> $here  the place's own files, by name
     * @param array<string, array<string, array<string, mixed>>> $forms every place's
     * @return array<string, mixed>
     */
    private function tplRescueSuccessPart(string $place, array $here, array $forms, FanaticallyTemplateTranslator $translator): array
    {
        $site       = $place === 'site' ? [] : ($forms['site'] ?? []);
        $files      = [];
        $components = [];
        foreach (FanaticallyTemplateTranslator::SUCCESS_FILES as $kind => $type) {
            $file = $here[$kind] ?? $site[$kind] ?? null;
            if ($file === null) {
                continue;
            }
            $components[] = [
                'part'    => $kind,
                'file'    => $file['ref'],
                'default' => (bool) $file['stock'],
                'sha'     => $file['unreadable'] ? null : hash('sha256', (string) $file['content']),
            ];
            $files[] = [
                'type'    => $type,
                // Only for the words of a reason or a note, which every folder's
                // message can repeat: shortened like the page shortens paths. The
                // file's identity is the component's reference above.
                'name'    => self::tplRescueShortPath((string) $file['path']),
                'state'   => $file['unreadable'] ? 'unreadable' : ($file['stock'] ? 'default' : 'text'),
                'content' => (string) $file['content'],
            ];
        }

        $out = [
            'translated_content' => '', 'importable' => false, 'stock' => false, 'manual_only_reason' => null,
            'unmapped_tokens' => [], 'contains_php' => false, 'notes' => [], 'components' => $components,
        ];
        $result = $translator->composeSuccess($files);
        if ($result === null) {
            return ['stock' => true] + $out;
        }

        return [
            'translated_content' => $result->translatedContent,
            'importable'         => $result->importable,
            'manual_only_reason' => $result->manualOnlyReason,
            'unmapped_tokens'    => $result->unmappedTokens,
            'contains_php'       => $result->containsPhp,
            'notes'              => $result->notes,
        ] + $out;
    }

    /**
     * A Success Message's parts, each as its moment and its words, for the preview
     * (composeSuccess() writes one {if_x} part per moment, and no piece of it can
     * hold a condition of its own).
     *
     * @return list<array{label: string, words: string}>
     */
    private static function tplRescueSuccessMoments(string $message): array
    {
        preg_match_all('/^\{if_(\w+)\}\n(.*?)\n\{\/if_\1\}$/ms', $message, $parts, PREG_SET_ORDER);
        $moments = [];
        foreach ($parts as [, $condition, $html]) {
            $action    = str_replace('_', '-', $condition);
            $moments[] = [
                'label' => SuccessRenderer::LISTING_ACTION_LABELS[$action] ?? $action,
                'words' => self::tplRescueWords($html, self::TPL_RESCUE_TAKEN_CHARS),
            ];
        }

        return $moments;
    }

    /**
     * Whether a file is half of one of the list pages (TPL_RESCUE_LIST_PAGES):
     * site-wide or collective, since Fanatically never reads them from a listing
     * folder.
     *
     * @param array<string, mixed> $entry a saved file, or one that couldn't be read
     */
    private static function tplRescueListFile(array $entry): bool
    {
        if (array_key_exists('known', $entry) && empty($entry['known'])) {
            return false;
        }
        if (!in_array($entry['level'] ?? null, [ZipTemplateReader::LEVEL_SITE, ZipTemplateReader::LEVEL_COLLECTIVE], true)) {
            return false;
        }
        $kind = $entry['kind'] ?? null;
        if (!is_string($kind)) {
            return false;
        }
        foreach (self::TPL_RESCUE_LIST_PAGES as $spec) {
            if ($kind === $spec['page'] || $kind === $spec['item']) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether Fanatically's collective page for this listing template was the
     * site-wide one, because the ZIP has no collective version of it. A collective
     * file that can't be read counts as one (Luster can't tell what it showed),
     * except an affiliate-item.php the page never drew, which changes nothing.
     *
     * @param array<string, array<string, array<string, mixed>>> $halves
     * @param array<string, true>                                 $collective
     */
    private static function tplRescueCollectiveIsSiteWide(string $key, array $halves, array $collective): bool
    {
        if (!isset(self::TPL_RESCUE_COLLECTIVE_KEYS[$key])) {
            return false;
        }
        if ($key === 'affiliates_section_template') {
            $own = $halves['collective'] ?? [];
            if (isset($own['page'])) {
                return false;
            }
            if (!isset($own['item'])) {
                return true;
            }
            if (!$own['item']['unreadable']) {
                return false;
            }
            $page = $halves['site']['page'] ?? null;

            return $page !== null && !$page['unreadable'] && !$page['stock']
                && !FanaticallyTemplateTranslator::affiliatesUsesItem((string) $page['content']);
        }
        foreach (self::TPL_RESCUE_COLLECTIVE_FILES[$key] as $file) {
            if (isset($collective[$file])) {
                return false;
            }
        }

        return true;
    }

    /**
     * The tokens of a translated codes page that show differently on Luster's
     * collective codes page (Star's S7): Fanatically's {title} and {subject} were
     * empty there, with no listing; Luster's are the website's name. Its
     * {listing_url} is empty in both.
     *
     * @return list<string> as the owner wrote them
     */
    private static function tplRescueCollectiveWords(string $translated): array
    {
        $words = [];
        foreach (['{title}' => '{site_name}', '{subject}' => '{listing_subject_or_title}'] as $written => $luster) {
            if (str_contains($translated, $luster)) {
                $words[] = $written;
            }
        }

        return $words;
    }

    /**
     * Where a file stands as half of Fanatically's affiliates page: its level ('site',
     * 'collective' or 'listing:<folder>') and its part ('page' for affiliates.php,
     * 'item' for affiliate-item.php), or null when it's neither. The collective
     * level is the collective-affiliates.php and collective-affiliate-item.php,
     * which Fanatically's collective affiliates page used before the site-wide ones.
     *
     * @param array<string, mixed> $entry a saved file, or one that couldn't be read
     * @return array{0: string, 1: string}|null
     */
    private static function tplRescueAffiliatesHalf(array $entry): ?array
    {
        if (array_key_exists('known', $entry) && empty($entry['known'])) {
            return null;
        }
        $part = match ($entry['kind'] ?? null) {
            'affiliates.php'     => 'page',
            'affiliate-item.php' => 'item',
            default              => null,
        };
        if ($part === null) {
            return null;
        }
        $level = $entry['level'] ?? null;
        if ($level === ZipTemplateReader::LEVEL_SITE) {
            return ['site', $part];
        }
        if ($level === ZipTemplateReader::LEVEL_COLLECTIVE) {
            return ['collective', $part];
        }
        if ($level === ZipTemplateReader::LEVEL_LISTING && is_string($entry['folder'] ?? null)) {
            return ['listing:' . $entry['folder'], $part];
        }

        return null;
    }

    /**
     * Every level's affiliates halves, readable or not, for joining them into one
     * page. Only those files are kept (at most the reader's 10 MB of templates).
     *
     * @param iterable<int, array<string, mixed>> $entries  the saved files, by row number
     * @param list<array<string, mixed>>          $rejected the files that couldn't be read
     * @return array<string, array<string, array{id: ?int, rejected: ?int, path: string, unreadable: bool, stock: bool, content: string}>>
     *         level => part => half; 'rejected' is an unreadable half's place in $rejected
     */
    private static function tplRescueAffiliatesHalves(iterable $entries, array $rejected): array
    {
        $halves = [];
        foreach ($entries as $id => $entry) {
            $where = self::tplRescueAffiliatesHalf($entry);
            if ($where !== null) {
                $halves[$where[0]][$where[1]] = [
                    'id'         => (int) $id,
                    'rejected'   => null,
                    'path'       => (string) ($entry['path'] ?? ''),
                    'unreadable' => false,
                    'stock'      => ($entry['state'] ?? null) === FanaticallyStockTemplates::UNCHANGED,
                    'content'    => (string) ($entry['content'] ?? ''),
                ];
            }
        }
        foreach ($rejected as $index => $entry) {
            $where = self::tplRescueAffiliatesHalf($entry);
            if ($where !== null && !isset($halves[$where[0]][$where[1]])) {
                $halves[$where[0]][$where[1]] = ['id' => null, 'rejected' => (int) $index, 'path' => (string) ($entry['path'] ?? ''), 'unreadable' => true, 'stock' => false, 'content' => ''];
            }
        }

        return $halves;
    }

    /**
     * The affiliates pages that would draw a level's affiliate-item.php, as their
     * halves: the level's own page, else (a folder, or the collective level) the
     * site-wide one, where null is Luster's own page, which uses it. A site-wide item
     * is also the item of every other level with a page of its own and no item: a
     * listing folder's page, or the collective page, draws it from there.
     *
     * @param array<string, array<string, array<string, mixed>>> $halves
     * @return list<?array<string, mixed>>
     */
    private static function tplRescueItemPages(string $level, array $halves): array
    {
        $pages = [$halves[$level]['page'] ?? ($level !== 'site' ? ($halves['site']['page'] ?? null) : null)];
        if ($level === 'site') {
            foreach ($halves as $other => $its) {
                if ($other !== 'site' && isset($its['page']) && !isset($its['item'])) {
                    $pages[] = $its['page'];
                }
            }
        }

        return $pages;
    }

    /**
     * The files that couldn't be read, with an affiliate-item.php marked 'unused'
     * where every affiliates page that would draw it (tplRescueItemPages()) shows a
     * plain list of links instead. Such a file can't change what any page looked
     * like, so it mustn't decide a listing's pin (TemplateRescueScope::listingFiles()).
     *
     * @param list<array<string, mixed>> $rejected
     * @param array<string, array<string, array<string, mixed>>> $halves
     * @return list<array<string, mixed>>
     */
    private static function tplRescueMarkUnusedItems(array $rejected, array $halves): array
    {
        foreach ($rejected as $i => $entry) {
            $where = self::tplRescueAffiliatesHalf($entry);
            if ($where === null || $where[1] !== 'item') {
                continue;
            }
            foreach (self::tplRescueItemPages($where[0], $halves) as $page) {
                // An unreadable page might use it, and Luster's or Fanatically's default page does.
                if ($page === null || $page['unreadable'] || $page['stock']
                    || FanaticallyTemplateTranslator::affiliatesUsesItem($page['content'])) {
                    continue 2;
                }
            }
            $rejected[$i]['unused'] = true;
            $rejected[$i]['note']   = 'Every affiliates page that would use it shows a plain list of links instead, so it doesn\'t change anything.';
        }

        return $rejected;
    }

    /**
     * A row of Fanatically's affiliates page, which Luster joins from two files into
     * one template (FanaticallyTemplateTranslator::composeAffiliates()).
     *
     * Each level (the site, or one listing folder) has one page, drawn as
     * Fanatically drew it: each half from that level's file, else (a folder) the
     * site-wide one, else Fanatically's default. One row carries it: the level's
     * affiliates.php when it can be read, else its affiliate-item.php. The other file
     * there is joined to it: it has no destination of its own, and the listing-file
     * checks skip it. The carrying row's state is the page's, not its own file's: it's
     * a default only when every part that's used is, so a Fanatically default file can
     * carry a page that comes over because of another file the owner changed. An item
     * the page doesn't use (it shows {affiliates_list}) is named, never checked.
     *
     * Each row records the files its page was made from ('components'), so the import
     * can refuse if one is missing or different later, rather than fall back quietly.
     *
     * The collective level (collective-affiliates.php, collective-affiliate-item.php)
     * is drawn like a folder: each half from its collective file, else the site-wide
     * one. With no collective version at all, the site-wide row is also the
     * collective page's ('also_collective').
     *
     * @param array<string, mixed> $row the file's own fields
     * @param array<string, array<string, array<string, mixed>>> $halves
     * @return array<string, mixed>
     */
    private function tplRescueAffiliatesRow(array $entry, array $row, array $halves, FanaticallyTemplateTranslator $translator): array
    {
        [$level, $part] = (array) self::tplRescueAffiliatesHalf($entry);
        $isSite       = $level === 'site';
        $isCollective = $level === 'collective';
        $here         = $halves[$level] ?? [];
        if ($isSite) {
            $row['also_collective'] = self::tplRescueCollectiveIsSiteWide('affiliates_section_template', $halves, []);
        }
        // The row's own file is always one of its level's halves.
        $here[$part] ??= [
            'id' => null, 'path' => (string) ($entry['path'] ?? ''), 'unreadable' => false,
            'stock' => !empty($row['stock']), 'content' => (string) ($entry['content'] ?? ''),
        ];
        $site = $isSite ? [] : ($halves['site'] ?? []);

        $base = $row + [
            'unmapped_tokens' => [], 'contains_php' => false, 'unsupported_structure' => false, 'manual_only_reason' => null,
            'comments_removed' => false, 'left_out' => [], 'taken_out' => [], 'notes' => [],
            'components' => [], 'made_of' => null, 'joined_to' => null, 'joined_pages' => [],
        ];

        // The level's affiliates.php carries its page; the item there is joined to it,
        // and to every other page that draws it (a site-wide item is also each folder's
        // and the collective page's, where they have no item of their own). Each page
        // is its row's own translation (''), or one Luster couldn't read, which might
        // use it.
        if ($part === 'item' && isset($here['page']) && !$here['page']['unreadable']) {
            $pages = [];
            foreach (self::tplRescueItemPages($level, $halves) as $page) {
                if ($page !== null) {
                    $pages[] = $page['unreadable']
                        ? ['row' => null, 'rejected' => (int) $page['rejected'], 'part' => '']
                        : ['row' => (int) $page['id'], 'rejected' => null, 'part' => ''];
                }
            }

            return [
                'translated_content'  => (string) ($entry['content'] ?? ''),
                'target_template_key' => null,
                'importable'          => false,
                'joined_to'           => $here['page']['id'],
                'joined_pages'        => $pages,
                'made_of'             => 'Comes over as part of ' . $here['page']['path'] . ', the affiliates page it belongs to.',
            ] + $base;
        }

        // Each half as Fanatically drew it for this level, and how to name it.
        $pick = static function (string $which, string $file) use ($here, $site, $isSite, $isCollective): array {
            if (isset($here[$which])) {
                return match (true) {
                    $isSite       => [$here[$which], 'the site-wide ' . $file, 'site-wide'],
                    $isCollective => [$here[$which], 'the collective-' . $file, 'collective'],
                    default       => [$here[$which], 'its ' . $file, 'here'],
                };
            }
            if (isset($site[$which])) {
                return [$site[$which], 'the site-wide ' . $file, 'site-wide'];
            }
            return [null, 'Luster\'s own', ''];
        };
        [$page, $pageName, $pageWhere] = $pick('page', 'affiliates.php');
        [$item, $itemName, $itemWhere] = $pick('item', 'affiliate-item.php');

        $pageText = ($page === null || $page['stock'] || $page['unreadable']) ? null : (string) $page['content'];
        $usesItem = ($page !== null && $page['unreadable']) || FanaticallyTemplateTranslator::affiliatesUsesItem($pageText);

        $components = [];
        foreach (['page' => $page, 'item' => $item] as $which => $half) {
            if ($half !== null) {
                $components[] = [
                    'part'       => $which,
                    'path'       => (string) $half['path'],
                    'unreadable' => (bool) $half['unreadable'],
                    'default'    => (bool) $half['stock'],
                    'used'       => $which === 'page' || $usesItem,
                    'sha'        => $half['unreadable'] ? null : hash('sha256', (string) $half['content']),
                ];
            }
        }
        $madeOf = self::tplRescueAffiliatesMadeOf($page, $pageWhere, $item, $itemWhere, $usesItem);

        $refused = static fn(string $reason): array => [
            'stock'               => false,
            'translated_content'  => (string) ($entry['content'] ?? ''),
            'target_template_key' => 'affiliates_section_template',
            'importable'          => false,
            'manual_only_reason'  => $reason,
            'components'          => $components,
            'made_of'             => $madeOf,
        ] + $base;
        foreach ([[$page, $pageName, true], [$item, $itemName, $usesItem]] as [$half, $name, $used]) {
            if ($half !== null && $half['unreadable'] && $used) {
                return $refused(sprintf('%s couldn\'t be read, so Luster can\'t tell what this affiliates page looked like. Copy it by hand.', ucfirst($name)));
            }
        }

        $itemText = ($item === null || $item['stock'] || $item['unreadable']) ? null : (string) $item['content'];
        $notes    = [];
        if (!$usesItem && $item !== null && $item['unreadable']) {
            $notes[] = ucfirst($itemName) . ' couldn\'t be read, but this affiliates page shows {affiliates_list}, a plain list of links, which never drew the item.';
        }

        // Every part Fanatically drew is its default: Luster keeps its own.
        if ($pageText === null && $itemText === null) {
            return [
                'stock'               => true,
                'translated_content'  => (string) ($entry['content'] ?? ''),
                'target_template_key' => null,
                'importable'          => false,
                'components'          => $components,
                'made_of'             => $madeOf,
            ] + $base;
        }

        $result = $translator->composeAffiliates($pageText, $itemText, $pageName, $itemName);
        // A default file carrying a page that comes over: say it wasn't edited (C12).
        if ($result->importable && !empty($here[$part]['stock'])) {
            $madeOf .= ' You didn\'t change this file: the page comes over because of the other part.';
        }

        return [
            'stock'                 => false,
            'translated_content'    => $result->translatedContent,
            'unmapped_tokens'       => $result->unmappedTokens,
            'contains_php'          => $result->containsPhp,
            'target_template_key'   => $result->targetTemplateKey,
            'importable'            => $result->importable,
            'manual_only_reason'    => $result->manualOnlyReason,
            'comments_removed'      => $result->commentsRemoved,
            'notes'                 => array_merge($notes, $result->notes),
            'components'            => $components,
            'made_of'               => $madeOf,
        ] + $base;
    }

    /**
     * What an affiliates page row is made of, in words, for the preview.
     *
     * @param array<string, mixed>|null $page
     * @param array<string, mixed>|null $item
     */
    private static function tplRescueAffiliatesMadeOf(?array $page, string $pageWhere, ?array $item, string $itemWhere, bool $usesItem): string
    {
        $describe = static function (?array $half, string $where, string $file, string $lusters): string {
            if ($half === null) {
                return $lusters;
            }
            if ($where === 'collective') {
                [$file, $where] = ['collective-' . $file, ''];
            } else {
                $where = $where === 'here' ? ' in this folder' : ' (the site-wide one)';
            }
            if ($half['unreadable']) {
                return 'the ' . $file . $where . ', which Luster couldn\'t read';
            }
            return ($half['stock'] ? 'Fanatically\'s default ' : 'your ') . $file . $where;
        };
        $pageText = $describe($page, $pageWhere, 'affiliates.php', 'Luster\'s own affiliates page');
        $itemText = $describe($item, $itemWhere, 'affiliate-item.php', 'Luster\'s own layout');

        return $usesItem
            ? sprintf('Made of %s, with %s for each affiliate.', $pageText, $itemText)
            : sprintf('Made of %s, which shows a plain list of links%s.', $pageText, $item !== null ? ', so ' . $itemText . ' isn\'t used' : '');
    }

    /**
     * A row of one of the list pages (TPL_RESCUE_LIST_PAGES), which Luster joins from
     * a page file and an item file into one collective template each.
     *
     * Each page's halves are drawn as Fanatically drew them: the collective version,
     * else the site-wide file, else the default. For each page, a file is one of:
     * - its carrier: the page file used when it can be read, else the item file used.
     *   The row then has an 'output' for that page: its own translation, fingerprint,
     *   parts ('components') and reasons, picked and checked on its own. An item file
     *   with no page file of the owner's for either page carries both;
     * - part of it, carried by the other file ('joined_to', "Comes over as part of");
     * - replaced, by its collective version: Fanatically never showed it.
     * A file replaced for every page it's half of is listed as never shown.
     *
     * The row's own fields say what's shown for the file as a whole: importable when
     * any of its outputs is, a default only when none is.
     *
     * @param array<string, mixed> $row the file's own fields
     * @param array<string, array<string, array<string, mixed>>> $lists level => file name => half
     * @return array<string, mixed>
     */
    private function tplRescueListRow(array $entry, array $row, array $lists, FanaticallyTemplateTranslator $translator): array
    {
        $path = (string) ($entry['path'] ?? '');
        $kind = (string) ($entry['kind'] ?? '');
        $base = $row + [
            'translated_content' => (string) ($entry['content'] ?? ''), 'target_template_key' => null, 'importable' => false,
            'unmapped_tokens' => [], 'contains_php' => false, 'unsupported_structure' => false, 'manual_only_reason' => null,
            'comments_removed' => false, 'left_out' => [], 'taken_out' => [], 'notes' => [], 'made_of' => null, 'joined_to' => null, 'joined_pages' => [],
        ];

        $outputs    = [];
        $partOf     = []; // page => the half that carries it
        $replacedBy = null;
        foreach (self::TPL_RESCUE_LIST_PAGES as $key => $spec) {
            $part = $kind === $spec['page'] ? 'page' : ($kind === $spec['item'] ? 'item' : null);
            if ($part === null) {
                continue;
            }
            // Fanatically draws one listing's page with the ordinary files, never the
            // collective versions ('site_only': the KIM subject view).
            $levels = empty($spec['site_only']) ? ['collective', 'site'] : ['site'];
            $half   = static function (string $file) use ($lists, $levels): ?array {
                foreach ($levels as $level) {
                    if (isset($lists[$level][$file])) {
                        return $lists[$level][$file];
                    }
                }
                return null;
            };
            $page = $half($spec['page']);
            // The joined page has no item file.
            $item = $spec['item'] === null ? null : $half($spec['item']);
            $mine = $part === 'page' ? $page : $item;
            if ($mine === null || $mine['path'] !== $path) {
                $replacedBy = $mine['path'] ?? $replacedBy;
                continue;
            }
            $carrier = ($page !== null && !$page['unreadable']) ? $page : ($item ?? $page);
            if ($carrier['path'] !== $path) {
                $partOf[$key] = $carrier;
                continue;
            }
            $outputs[$key] = $this->tplRescueListOutput($key, $spec, $page, $item, !empty($row['stock']), $translator);
        }

        if ($outputs !== []) {
            $importable = array_filter($outputs, static fn(array $o): bool => !empty($o['importable'])) !== [];
            $first      = $outputs[array_key_first($outputs)];
            $notes      = [];
            foreach ($partOf as $key => $carrier) {
                $notes[] = sprintf('Its %s comes over as part of %s.', self::TPL_RESCUE_LIST_PAGES[$key]['what'], $carrier['path']);
            }

            return [
                // A default file only stays one when none of its pages comes over.
                'stock'               => !empty($row['stock']) && !$importable && array_filter($outputs, static fn(array $o): bool => empty($o['stock'])) === [],
                'target_template_key' => array_key_first($outputs),
                'importable'          => $importable,
                'manual_only_reason'  => $first['manual_only_reason'],
                'made_of'             => $first['made_of'],
                'notes'               => $notes,
                'joined_to'           => $partOf !== [] ? $partOf[array_key_first($partOf)]['id'] : null,
                'joined_pages'        => self::tplRescueJoinedPages($partOf),
                'outputs'             => $outputs,
            ] + $base;
        }
        if ($partOf !== []) {
            // Each page with the file that carries it: an owned-listing-item.php both
            // owned pages use can be carried by owned-listings.php for one and by
            // owned-listings-past.php for the other.
            $byCarrier = [];
            foreach ($partOf as $key => $carrier) {
                $byCarrier[(string) $carrier['path']][] = 'your ' . self::TPL_RESCUE_LIST_PAGES[$key]['what'];
            }
            $named = [];
            foreach ($byCarrier as $path => $pages) {
                $named[] = sprintf('%s (%s)', $path, implode(' and ', $pages));
            }

            return [
                'joined_to'    => $partOf[array_key_first($partOf)]['id'],
                'joined_pages' => self::tplRescueJoinedPages($partOf),
                'made_of'      => 'Comes over as part of ' . implode(' and ', $named) . '.',
            ] + $base;
        }

        return [
            // Replaced by its collective version for every page it's half of.
            'unused'             => true,
            'manual_only_reason' => sprintf(
                'Fanatically never showed this file: your %s is used instead. It\'s here only so nothing in your ZIP goes unmentioned.',
                basename((string) $replacedBy),
            ),
        ] + $base;
    }

    /**
     * The pages a file comes over inside, each with the row that carries it and which
     * of that row's pages it is (TemplateRescueGroups follows each one's outcome).
     *
     * @param array<string, array<string, mixed>> $partOf page => the half that carries it
     * @return list<array{row: int, rejected: null, part: string}>
     */
    private static function tplRescueJoinedPages(array $partOf): array
    {
        $pages = [];
        foreach ($partOf as $key => $carrier) {
            if (isset($carrier['id'])) {
                $pages[] = ['row' => (int) $carrier['id'], 'rejected' => null, 'part' => (string) $key];
            }
        }

        return $pages;
    }

    /**
     * One list page, joined from the halves Fanatically drew, as a row's output.
     *
     * @param array{view: string, page: string, item: ?string, what: string, each: string} $spec
     * @param array<string, mixed>|null $page
     * @param array<string, mixed>|null $item
     * @return array<string, mixed>
     */
    private function tplRescueListOutput(string $key, array $spec, ?array $page, ?array $item, bool $ownStock, FanaticallyTemplateTranslator $translator): array
    {
        $name = static fn(?array $half, string $file): string
            => $half === null ? '' : ($half['level'] === ZipTemplateReader::LEVEL_COLLECTIVE ? 'the collective-' . $file : 'the site-wide ' . $file);
        $itemFile = (string) $spec['item']; // '' for the joined page, which has no item
        $pageName = $name($page, $spec['page']);
        $itemName = $name($item, $itemFile);

        $components = [];
        foreach (['page' => $page, 'item' => $item] as $which => $half) {
            if ($half !== null) {
                $components[] = [
                    'part'       => $which,
                    'path'       => (string) $half['path'],
                    'unreadable' => (bool) $half['unreadable'],
                    'default'    => (bool) $half['stock'],
                    'sha'        => $half['unreadable'] ? null : hash('sha256', (string) $half['content']),
                ];
            }
        }
        $out = [
            'translated_content' => '', 'importable' => false, 'stock' => false, 'manual_only_reason' => null,
            'unmapped_tokens' => [], 'contains_php' => false, 'comments_removed' => false, 'left_out' => [], 'notes' => [],
            'components' => $components, 'made_of' => self::tplRescueListMadeOf($spec, $page, $item),
        ];

        foreach ([[$page, $pageName], [$item, $itemName]] as [$half, $halfName]) {
            if ($half !== null && $half['unreadable']) {
                return ['manual_only_reason' => sprintf('%s couldn\'t be read, so Luster can\'t tell what your %s looked like. Copy it by hand.', ucfirst($halfName), $spec['what'])] + $out;
            }
        }
        $pageText = ($page === null || $page['stock']) ? null : (string) $page['content'];
        $itemText = ($item === null || $item['stock']) ? null : (string) $item['content'];
        // Every part Fanatically drew is its default: Luster keeps its own.
        if ($pageText === null && $itemText === null) {
            return ['stock' => true] + $out;
        }

        $result = $translator->composeList($spec['view'], $pageText, $itemText, $pageName ?: 'its ' . $spec['page'], $itemName ?: 'its ' . $itemFile);
        $madeOf = $out['made_of'];
        // A default file carrying a page that comes over: say it wasn't edited (C12).
        if ($result->importable && $ownStock) {
            $madeOf .= ' You didn\'t change this file: the page comes over because of the other part.';
        }

        return [
            'translated_content' => $result->translatedContent,
            'importable'         => $result->importable,
            'manual_only_reason' => $result->manualOnlyReason,
            'unmapped_tokens'    => $result->unmappedTokens,
            'contains_php'       => $result->containsPhp,
            'comments_removed'   => $result->commentsRemoved,
            'left_out'           => $result->leftOut,
            'notes'              => $result->notes,
            'made_of'            => $madeOf,
        ] + $out;
    }

    /**
     * What a list page is made of, in words, for the preview.
     *
     * @param array{view: string, page: string, item: ?string, what: string, each: string} $spec
     * @param array<string, mixed>|null $page
     * @param array<string, mixed>|null $item
     */
    private static function tplRescueListMadeOf(array $spec, ?array $page, ?array $item): string
    {
        $describe = static function (?array $half, string $file, string $lusters): string {
            if ($half === null) {
                return $lusters;
            }
            $file = $half['level'] === ZipTemplateReader::LEVEL_COLLECTIVE ? 'collective-' . $file : $file . ' (the site-wide one)';
            if ($half['unreadable']) {
                return 'the ' . $file . ', which Luster couldn\'t read';
            }
            return ($half['stock'] ? 'Fanatically\'s default ' : 'your ') . $file;
        };

        // The joined page is one file: its list is Luster's own.
        if ($spec['item'] === null) {
            return sprintf('Your %s, made of %s, with Luster\'s own list in it.', $spec['what'], $describe($page, $spec['page'], 'Luster\'s own ' . $spec['what']));
        }

        // A KIM page with a half missing uses Fanatically's own default for it (composeKim()).
        return sprintf(
            'Your %s, made of %s, with %s for each %s.',
            $spec['what'],
            $describe($page, $spec['page'], $spec['own_page'] ?? 'Luster\'s own ' . $spec['what']),
            $describe($item, $spec['item'], $spec['own_item'] ?? 'Luster\'s own layout'),
            $spec['each'],
        );
    }

    /**
     * Each listing's name for the page: its subject, or its title when it has none.
     *
     * @param list<\Luster\Models\Listing> $listings
     * @return array<int, string>
     */
    private function tplRescueListingNames(array $listings): array
    {
        $names = [];
        foreach ($listings as $listing) {
            $names[$listing->id] = $listing->subject !== '' ? $listing->subject : $listing->title;
        }

        return $names;
    }

    /**
     * What each listing is called in the folder boxes' list: its name and number,
     * "Moon (#12)", so two listings with one name can still be told apart.
     *
     * @param array<int, string> $listingNames
     * @return array<int, string>
     */
    private function tplRescueListingChoices(array $listingNames): array
    {
        $choices = [];
        foreach ($listingNames as $id => $name) {
            $choices[$id] = $name . ' (#' . $id . ')';
        }

        return $choices;
    }

    /**
     * The listing a folder's menu picked: 0 for "Don't import", otherwise a listing's
     * number. Null when it isn't one. A menu only ever sends numbers.
     *
     * @param array<int, string> $listingNames
     */
    private function tplRescueMenuListing(mixed $value, array $listingNames): ?int
    {
        if (!is_string($value) || !ctype_digit($value)) {
            return null;
        }
        $id = (int) $value;

        return $id === 0 || isset($listingNames[$id]) ? $id : null;
    }

    /**
     * The listing a folder's box names. A box holds words, never a bare number: a
     * listing called "24" is found by that name, not mistaken for listing #24. The
     * text picks a listing when it's exactly one of the list's choices ("Moon
     * (#12)"), or a name (any capitals) that listing has, and nothing else matches
     * the same way: a listing actually called "Moon (#12)" makes that text name two
     * listings, so it's refused. Empty is "Don't import" (0). Null when it names no
     * listing, or more than one.
     *
     * @param array<int, string> $listingNames
     */
    private function tplRescueNamedListing(mixed $value, array $listingNames): ?int
    {
        if (!is_string($value)) {
            return null;
        }
        $value = trim($value);
        if ($value === '') {
            return 0;
        }

        $matches = [];
        foreach ($this->tplRescueListingChoices($listingNames) as $id => $choice) {
            if ($choice === $value || mb_strtolower(trim($listingNames[$id])) === mb_strtolower($value)) {
                $matches[] = $id;
            }
        }

        return count($matches) === 1 ? (int) $matches[0] : null;
    }

    /**
     * The listing folders worth matching to a listing, in the order the ZIP lists
     * them, up to TPL_RESCUE_MAX_FOLDERS: ones with a template that imports, and ones
     * whose file decides how a site-wide template that imports reaches that listing
     * (Fanatically's own default, or a file that can't come over; TemplateRescueScope).
     *
     * @param list<array<string, mixed>> $rows
     * @param list<array<string, mixed>> $rejected
     * @return array{0: list<string>, 1: int} the folders, and how many more there were
     */
    private function tplRescueFolders(array $rows, array $rejected): array
    {
        $siteWide = TemplateRescueScope::siteWide($rows, self::TPL_RESCUE_LISTING_COLUMNS);
        $folders  = [];
        foreach (TemplateRescueScope::listingFiles($rows, $rejected, self::TPL_RESCUE_LISTING_COLUMNS) as $file) {
            if ($file['state'] === 'import' || isset($siteWide[$file['column']])) {
                $folders[$file['folder']] = true;
            }
        }
        // A folder called "12" is an int key now.
        $folders = array_map('strval', array_keys($folders));

        return [array_slice($folders, 0, self::TPL_RESCUE_MAX_FOLDERS), max(0, count($folders) - self::TPL_RESCUE_MAX_FOLDERS)];
    }

    /**
     * The listing each folder goes to, from the matches the owner saved, or null
     * when they haven't saved any yet. A folder set to "Don't import" isn't in it.
     *
     * @param array<string, mixed> $payload
     * @param list<string>         $folders
     * @return array<string, int>|null
     */
    private function tplRescueFolderListings(array $payload, array $folders): ?array
    {
        $mapping = $payload['mapping'] ?? null;
        if (!is_array($mapping) || count($mapping) !== count($folders)) {
            return null;
        }
        $listings = [];
        foreach ($folders as $i => $folder) {
            $id = (int) ($mapping[$i] ?? 0);
            if ($id > 0) {
                $listings[$folder] = $id;
            }
        }

        return $listings;
    }

    /**
     * Why a site-wide template can't be saved as the Global Template yet, for each
     * one that can't. Every listing folder with its own version of it decides how
     * it reaches that folder's listing (TemplateRescueScope::foldersDeciding()), so
     * it waits until the folder matches are saved. A folder past
     * TPL_RESCUE_MAX_FOLDERS can never be matched, so then it can't come from this
     * ZIP at all. The preview doesn't offer a blocked one, and the apply refuses it.
     *
     * @param array<string, list<string>> $deciding       column => folders with their own version
     * @param list<string>                $folders        the folders the page matches
     * @param array<string, int>|null     $folderListings the saved matches, or null when there are none yet
     * @return array<string, string> column => why, in the owner's words
     */
    private function tplRescueGlobalBlocks(array $deciding, array $folders, ?array $folderListings): array
    {
        $blocks = [];
        foreach ($deciding as $column => $deciders) {
            $what   = self::TPL_RESCUE_LABELS[$column];
            $beyond = count(array_diff($deciders, $folders));
            if ($beyond > 0) {
                $blocks[$column] = $beyond === 1
                    ? sprintf('1 of your listing folders with its own %s is past the %d Luster can match from one ZIP, so Luster couldn\'t keep its listing looking the way it did. Download it from the preview to copy by hand instead.', $what, self::TPL_RESCUE_MAX_FOLDERS)
                    : sprintf('%d of your listing folders with their own %s are past the %d Luster can match from one ZIP, so Luster couldn\'t keep their listings looking the way they did. Download it from the preview to copy by hand instead.', $beyond, $what, self::TPL_RESCUE_MAX_FOLDERS);
            } elseif ($folderListings === null) {
                $blocks[$column] = count($deciders) === 1
                    ? sprintf('Save the folder matches first: 1 of your listing folders has its own %s, and its match tells Luster which listing to keep looking the way it did.', $what)
                    : sprintf('Save the folder matches first: %d of your listing folders have their own %s, and their matches tell Luster which listings to keep looking the way they did.', count($deciders), $what);
            }
        }

        return $blocks;
    }

    /**
     * What the import form and the folder form were drawn from: this upload, and the
     * folder matches saved with it (or none yet). Which listing each folder's rows go
     * to, and which listings a Global Template won't reach, both follow from the
     * matches. So a form drawn before they changed in another tab, or for an upload
     * since replaced, would promise one thing and save another; the apply and the
     * folder form refuse it instead.
     *
     * @param array<string, mixed> $payload
     */
    private static function tplRescueScopeFingerprint(string $handle, array $payload): string
    {
        return hash('sha256', $handle . ':' . json_encode($payload['mapping'] ?? null, JSON_THROW_ON_ERROR));
    }

    /**
     * The listing a folder most likely is: the one whose address ends in the most
     * of the folder's path (moon/ matches https://site.net/moon/, and
     * public_html/fanlistings/moon/ matches .../fanlistings/moon/). Two listings
     * matching as well as each other means no suggestion (0). It's only a
     * suggestion: the owner confirms every folder.
     *
     * @param list<\Luster\Models\Listing> $listings
     */
    private function tplRescueSuggest(string $folder, array $listings): int
    {
        $parts = static fn(string $path): array => array_values(array_filter(
            explode('/', mb_strtolower($path)),
            static fn(string $part): bool => $part !== '',
        ));

        $folderParts = $parts($folder);
        $best        = 0;
        $bestScore   = 0;
        $tie         = false;
        foreach ($listings as $listing) {
            $path = parse_url($listing->url, PHP_URL_PATH);
            if (!is_string($path)) {
                continue;
            }
            $urlParts = $parts(rawurldecode($path));
            // The listing's own page, not its folder: https://site.net/moon/index.php
            if ($urlParts !== [] && preg_match('/\.(php|html?)$/', end($urlParts)) === 1) {
                array_pop($urlParts);
            }

            $score = 0;
            while ($score < count($urlParts) && $score < count($folderParts)
                && $urlParts[count($urlParts) - 1 - $score] === $folderParts[count($folderParts) - 1 - $score]) {
                $score++;
            }
            if ($score === 0) {
                continue;
            }
            if ($score > $bestScore) {
                [$best, $bestScore, $tie] = [$listing->id, $score, false];
            } elseif ($score === $bestScore) {
                $tie = true;
            }
        }

        return $tie ? 0 : $best;
    }

    /**
     * Where an importable row goes in Luster: none when it has nowhere to go (a
     * listing folder that isn't matched to a listing, or a file that can't import),
     * and two for a site-wide affiliates or codes page with 'also_collective', whose
     * Global Template and collective template are picked separately. Likewise two for
     * an email Fanatically sent for listings and the collective alike
     * (TPL_RESCUE_EMAILS_BOTH_SCOPES).
     *
     * - site:<setting>: a collective template (history under COLLECTIVE_ID), or a
     *   Global Template, listing_default_<column> (history under GLOBAL_DEFAULTS_ID).
     * - listing:<id>:<column>: one listing's own template.
     * - email:<id>:<type>: the global (0) or collective (-1) email. Only the
     *   collective one for an email Luster keeps for the collective alone (KIM).
     *
     * A Global Template comes with pins for the listings whose folder held something
     * else (TemplateRescueScope), so each keeps looking the way it did. A collective
     * template needs none: no listing shows it.
     *
     * A row carrying its place's Success Message ('success') also goes to that
     * place's: the Global Template for the site's, the listing's own for a matched
     * folder's. That's decided from the message alone, whatever the row's own file
     * can do.
     *
     * @param array<string, mixed> $row
     * @param array<string, int>   $folderListings
     * @return list<array{id: string, type: string, key: string, scope: int, also?: bool}>
     */
    private function tplRescueDestinationsOf(array $row, array $folderListings): array
    {
        $dests = $this->tplRescueOwnDestinationsOf($row, $folderListings);
        if (empty($row['success']['importable'])) {
            return $dests;
        }
        $level = (string) ($row['level'] ?? '');
        if ($level === ZipTemplateReader::LEVEL_SITE) {
            $setting = 'listing_default_' . TemplateRescueScope::SUCCESS;
            $dests[] = ['id' => 'site:' . $setting, 'type' => 'site', 'key' => $setting, 'scope' => TemplateRevisionRepo::GLOBAL_DEFAULTS_ID];
        } elseif ($level === ZipTemplateReader::LEVEL_LISTING) {
            $listingId = $folderListings[(string) ($row['folder'] ?? '')] ?? 0;
            if ($listingId > 0) {
                $dests[] = ['id' => 'listing:' . $listingId . ':' . TemplateRescueScope::SUCCESS, 'type' => 'listing', 'key' => TemplateRescueScope::SUCCESS, 'scope' => $listingId];
            }
        }

        return $dests;
    }

    /**
     * Where a row's own translation goes (tplRescueDestinationsOf()).
     *
     * @param array<string, mixed> $row
     * @param array<string, int>   $folderListings
     * @return list<array{id: string, type: string, key: string, scope: int, also?: bool}>
     */
    private function tplRescueOwnDestinationsOf(array $row, array $folderListings): array
    {
        // A list page's row: each of its outputs that comes over is a collective
        // template of its own (tplRescueListRow()).
        if (isset($row['outputs'])) {
            $dests = [];
            foreach ((array) $row['outputs'] as $key => $output) {
                if (!empty($output['importable']) && in_array($key, self::COLLECTIVE_SCOPE_KEYS, true)) {
                    $dests[] = ['id' => 'site:' . $key, 'type' => 'site', 'key' => (string) $key, 'scope' => TemplateRevisionRepo::COLLECTIVE_ID];
                }
            }
            return $dests;
        }

        $key = $row['target_template_key'] ?? null;
        if (empty($row['importable']) || !is_string($key)) {
            return [];
        }
        $level      = (string) ($row['level'] ?? '');
        $collective = static fn(string $setting, bool $also): array
            => ['id' => 'site:' . $setting, 'type' => 'site', 'key' => $setting, 'scope' => TemplateRevisionRepo::COLLECTIVE_ID] + ($also ? ['also' => true] : []);

        if ($level === ZipTemplateReader::LEVEL_SITE) {
            if (str_starts_with($key, 'email:')) {
                $type   = substr($key, 6);
                $scopes = match (true) {
                    in_array($type, EmailTemplateRepo::COLLECTIVE_ONLY_TYPES, true) => [EmailTemplateRepo::COLLECTIVE_ID],
                    in_array($type, self::TPL_RESCUE_EMAILS_BOTH_SCOPES, true)    => [0, EmailTemplateRepo::COLLECTIVE_ID],
                    default                                                        => [0],
                };
                return array_map(
                    static fn(int $scope): array => ['id' => 'email:' . $scope . ':' . $type, 'type' => 'email', 'key' => $type, 'scope' => $scope],
                    $scopes,
                );
            }
            if (in_array($key, self::COLLECTIVE_SCOPE_KEYS, true)) {
                return [$collective($key, false)];
            }
            if (in_array($key, self::TPL_RESCUE_LISTING_COLUMNS, true)) {
                $setting = 'listing_default_' . $key;
                $global  = ['id' => 'site:' . $setting, 'type' => 'site', 'key' => $setting, 'scope' => TemplateRevisionRepo::GLOBAL_DEFAULTS_ID];
                return !empty($row['also_collective']) && isset(self::TPL_RESCUE_COLLECTIVE_KEYS[$key])
                    ? [$global, $collective(self::TPL_RESCUE_COLLECTIVE_KEYS[$key], true)]
                    : [$global];
            }
            return [];
        }

        // A collective version goes to its collective template only.
        if ($level === ZipTemplateReader::LEVEL_COLLECTIVE) {
            return isset(self::TPL_RESCUE_COLLECTIVE_KEYS[$key]) ? [$collective(self::TPL_RESCUE_COLLECTIVE_KEYS[$key], false)] : [];
        }

        if ($level === ZipTemplateReader::LEVEL_LISTING && in_array($key, self::TPL_RESCUE_LISTING_COLUMNS, true)) {
            $listingId = $folderListings[(string) ($row['folder'] ?? '')] ?? 0;
            return $listingId > 0
                ? [['id' => 'listing:' . $listingId . ':' . $key, 'type' => 'listing', 'key' => $key, 'scope' => $listingId]]
                : [];
        }

        return [];
    }

    /**
     * Every destination the preview's rows can go to, with the rows that can fill
     * each one (candidates), in row order. The owner picks one row per destination.
     * A collective codes destination also gathers which of its rows' tokens show
     * differently there ('collective_words'), for the preview to say.
     *
     * @param list<array<string, mixed>> $rows
     * @param array<string, int>         $folderListings
     * @return array<string, array{id: string, type: string, key: string, scope: int, candidates: list<int>, also?: bool, collective_words?: list<string>}>
     */
    private function tplRescueDestinations(array $rows, array $folderListings): array
    {
        $destinations = [];
        foreach ($rows as $row) {
            foreach ($this->tplRescueDestinationsOf($row, $folderListings) as $dest) {
                $destinations[$dest['id']] ??= $dest + ['candidates' => []];
                $destinations[$dest['id']]['candidates'][] = (int) $row['id'];
                if ($dest['key'] === 'collective_codes_template' && !empty($row['collective_words'])) {
                    $destinations[$dest['id']]['collective_words'] = array_values(array_unique(array_merge(
                        $destinations[$dest['id']]['collective_words'] ?? [],
                        (array) $row['collective_words'],
                    )));
                }
            }
        }

        return $destinations;
    }

    /**
     * A destination in the owner's words: "Moon: Stats", "Global email: Approval".
     *
     * @param array{type: string, key: string, scope: int} $dest
     * @param array<int, string> $listingNames
     */
    private function tplRescueDestinationLabel(array $dest, array $listingNames): string
    {
        $key  = str_starts_with($dest['key'], 'listing_default_') ? substr($dest['key'], strlen('listing_default_')) : $dest['key'];
        $what = self::TPL_RESCUE_LABELS[$key] ?? str_replace('_', ' ', ucfirst($key));

        return match (true) {
            $dest['type'] === 'email'   => ($dest['scope'] === EmailTemplateRepo::COLLECTIVE_ID ? 'Collective' : 'Global') . ' email: ' . $what,
            $dest['type'] === 'listing' => ($listingNames[$dest['scope']] ?? 'Listing #' . $dest['scope']) . ': ' . $what,
            $dest['scope'] === TemplateRevisionRepo::GLOBAL_DEFAULTS_ID => 'Global Templates: ' . $what,
            default                     => 'Collective: ' . $what,
        };
    }

    /**
     * What's saved in a template destination, as the preview shows it and the apply
     * expects it. A missing row and a NULL are both "nothing saved". Compared in PHP,
     * so a case-insensitive collation can't call two different texts equal.
     */
    private static function tplRescueFingerprint(?string $value): string
    {
        return hash('sha256', $value === null ? 'nothing saved' : 'saved:' . $value);
    }

    /**
     * What's at each destination now, for the preview: the fingerprint the apply
     * will check, whether there's something there it replaces, and notes the owner
     * should see before ticking it. Read without locks; the apply reads it again,
     * locked. Raises its errors, so the preview never offers a guess.
     *
     * @param array<string, array{id: string, type: string, key: string, scope: int, candidates: list<int>}> $destinations
     * A Global Template's row also lists its pins (TemplateRescueScope): the listings
     * it won't reach, why, and the fingerprint of each one's template now, which the
     * apply checks before saving the pin. A listing that already has a template of
     * its own needs no pin.
     *
     * @param array<int, string> $listingNames
     * @param array<string, array<int, array{kind: string, paths: list<string>}>> $pins
     * @return array<string, array{fingerprint: string, replaces: bool, notes: list<string>, pins: list<array{expect_id: string, fingerprint: string, note: string}>}>
     */
    private function tplRescueCurrent(\Luster\Core\Database $db, array $destinations, array $listingNames, array $pins): array
    {
        $changes     = new EmailTemplateChanges($db);
        $listingRows = [];
        $current     = [];
        foreach ($destinations as $id => $dest) {
            $label   = $this->tplRescueDestinationLabel($dest, $listingNames);
            $what    = substr($label, (int) strpos($label, ': ') + 2);
            $notes   = [];
            $pinList = [];

            if ($dest['type'] === 'email') {
                $row         = $changes->read($dest['scope'], $dest['key']);
                $fingerprint = EmailTemplateChanges::fingerprint($row);
                $replaces    = $row !== null && trim($row->body) !== '';
                if ($row !== null && !$row->enabled) {
                    $notes[] = 'This email is turned off in Luster. Importing changes its words and leaves it off.';
                }
                if ($dest['scope'] === EmailTemplateRepo::COLLECTIVE_ID && in_array($dest['key'], self::TPL_RESCUE_EMAILS_BOTH_SCOPES, true)) {
                    $notes[] = 'Fanatically used the same file for the collective, so it\'s offered for Luster\'s collective email too, to tick on its own.';
                    if ($dest['key'] === EmailTemplateRepo::TYPE_NOTIFY_CODE) {
                        $notes[] = 'For a code donated to the collective, Fanatically left {listing_title} blank. Luster fills it with your website\'s name.';
                    }
                }
                if ($dest['scope'] === 0) {
                    $stmt = $db->prepare(
                        "SELECT COUNT(*) FROM lstr_email_templates
                         WHERE type = :type AND fanlisting_id > 0 AND (enabled = 0 OR TRIM(subject) <> '')"
                    );
                    $stmt->execute(['type' => $dest['key']]);
                    $own = (int) $stmt->fetchColumn();
                    if ($own > 0) {
                        $notes[] = sprintf('%d listing%s %s own %s email, which still wins there.', $own, $own === 1 ? '' : 's', $own === 1 ? 'has its' : 'have their', $what);
                    }
                }
                // The Emails page keeps one undo per email, and this replaces it.
                try {
                    $stmt = $db->prepare('SELECT left_fingerprint FROM lstr_email_template_revisions WHERE fanlisting_id = :fid AND type = :type');
                    $stmt->execute(['fid' => $dest['scope'], 'type' => $dest['key']]);
                    $left = $stmt->fetchColumn();
                    if (is_string($left) && hash_equals($left, $fingerprint)) {
                        $notes[] = 'The Emails page can undo an earlier change to this email. Importing replaces that undo with one for this import.';
                    }
                } catch (\PDOException) {
                    // Before Migration 114 there's no undo to replace; the apply says what's needed.
                }
            } else {
                if ($dest['type'] === 'listing') {
                    $listingRows[$dest['scope']] ??= $this->tplRescueListingRow($db, $dest['scope'], self::TPL_RESCUE_LISTING_COLUMNS, '');
                    $value = $listingRows[$dest['scope']][$dest['key']] ?? null;
                } else {
                    $stmt = $db->prepare('SELECT setting_value FROM lstr_site_settings WHERE setting_key = :key');
                    $stmt->execute(['key' => $dest['key']]);
                    $row   = $stmt->fetch();
                    $value = $row === false || $row['setting_value'] === null ? null : (string) $row['setting_value'];
                }
                $fingerprint = self::tplRescueFingerprint($value);
                $replaces    = $value !== null && trim($value) !== '';

                if ($dest['scope'] === TemplateRevisionRepo::GLOBAL_DEFAULTS_ID && $dest['type'] === 'site') {
                    $column = substr($dest['key'], strlen('listing_default_'));
                    $stmt   = $db->prepare("SELECT COUNT(*) FROM lstr_fanlisting_settings WHERE {$column} IS NOT NULL AND TRIM({$column}) <> ''");
                    $stmt->execute();
                    $own = (int) $stmt->fetchColumn();
                    if ($own > 0) {
                        $notes[] = sprintf('%d listing%s %s own %s template, which still wins there.', $own, $own === 1 ? '' : 's', $own === 1 ? 'has its' : 'have their', $what);
                    }

                    // The listings it won't reach, so each looks the way it did.
                    foreach ($pins[$column] ?? [] as $listingId => $pin) {
                        $listingRows[$listingId] ??= $this->tplRescueListingRow($db, $listingId, self::TPL_RESCUE_LISTING_COLUMNS, '');
                        $ownText = $listingRows[$listingId][$column] ?? null;
                        if ($ownText !== null && trim($ownText) !== '') {
                            continue; // its own template wins anyway
                        }
                        $name     = $listingNames[$listingId] ?? 'Listing #' . $listingId;
                        $standard = $pin['kind'] === TemplateRescueScope::STOCK || !$replaces;
                        // Fanatically had no Success Message of its own: its words were in
                        // up to four of the folder's pages.
                        $note     = match (true) {
                            $column === TemplateRescueScope::SUCCESS && $pin['kind'] === TemplateRescueScope::STOCK
                                => "Won't reach {$name}: its folder's pages had only Fanatically's standard thank-you words, so {$name} gets Luster's standard {$what} as its own.",
                            $column === TemplateRescueScope::SUCCESS
                                => "Won't reach {$name}: its folder's thank-you messages can't come over, so {$name} keeps the {$what} it shows now. Copy them by hand if you want them.",
                            $pin['kind'] === TemplateRescueScope::STOCK
                                => "Won't reach {$name}: its folder had Fanatically's standard {$what}, so {$name} gets Luster's standard {$what} as its own.",
                            default
                                => "Won't reach {$name}: its folder's {$what} can't come over, so {$name} keeps the {$what} it shows now. Copy its file by hand if you want it.",
                        };
                        if ($standard && !in_array($column, TemplateRescueScope::PIN_RENDERS_THE_SAME, true)) {
                            $note .= " {$name}'s {$what} will be Luster's standard one saved as its own template, which looks a little different from the built-in version (for example, a heading). Check it in the Templates tab Preview after importing; History can undo it.";
                        }
                        $pinList[] = [
                            'expect_id'   => 'listing:' . $listingId . ':' . $column,
                            'fingerprint' => self::tplRescueFingerprint($ownText),
                            'note'        => $note,
                        ];
                    }
                }

                if ($dest['type'] === 'listing' && isset($destinations['site:listing_default_' . $dest['key']])) {
                    $notes[] = 'Not ticking this means ' . ($listingNames[$dest['scope']] ?? 'this listing') . ' uses the site-wide ' . $what . ', if you import that.';
                }
                if (!empty($dest['also'])) {
                    $notes[] = sprintf(
                        'Fanatically\'s collective %1$s page showed your site-wide %1$s page too, since your ZIP has no collective version of it. Luster\'s collective page doesn\'t use Global Templates, so it\'s offered here as well, to tick on its own.',
                        strtolower($what),
                    );
                }
                // Star's S7: the same translation, so a few words change there.
                $words = (array) ($dest['collective_words'] ?? []);
                if ($words !== []) {
                    $notes[] = sprintf(
                        'On your collective codes page, %s %s your website\'s name, where Fanatically showed nothing (there\'s no listing there). {listing_url} is still empty there, as it was.',
                        implode(' and ', $words),
                        count($words) === 1 ? 'shows' : 'show',
                    );
                }
            }

            $current[$id] = ['fingerprint' => $fingerprint, 'replaces' => $replaces, 'notes' => $notes, 'pins' => $pinList];
        }

        return $current;
    }

    /**
     * A listing's saved templates (the columns asked for), or [] when it has no
     * settings row. Column names come from TPL_RESCUE_LISTING_COLUMNS only.
     *
     * @param list<string> $columns
     * @return array<string, ?string>
     */
    private function tplRescueListingRow(\Luster\Core\Database $db, int $listingId, array $columns, string $lock): array
    {
        if (array_diff($columns, self::TPL_RESCUE_LISTING_COLUMNS) !== []) {
            throw new \LogicException('Not a listing template column.');
        }
        $stmt = $db->prepare('SELECT ' . implode(', ', $columns) . ' FROM lstr_fanlisting_settings WHERE fanlisting_id = :id' . $lock);
        $stmt->execute(['id' => $listingId]);
        $row = $stmt->fetch();
        if ($row === false) {
            return [];
        }
        $values = [];
        foreach ($columns as $column) {
            $values[$column] = $row[$column] === null ? null : (string) $row[$column];
        }

        return $values;
    }

    /**
     * Saves the picked templates inside the caller's transaction, and says what
     * stopped it. Anything in the list means the caller rolls everything back.
     *
     * Each destination is read with a lock and compared with what the preview
     * showed (its fingerprint) before it's written, and the lock holds until the
     * caller commits, so another save of it waits instead of landing in between. A
     * destination with no row gets a plain INSERT, so a row someone else created
     * since makes it fail as a duplicate instead of being written over. A listing's
     * templates share one settings row, so they're written together: one UPDATE, or
     * one INSERT ... SELECT from the listing registry, which adds nothing when the
     * listing was deleted. History is written strictly; emails get the Emails
     * page's undo (EmailTemplateChanges).
     *
     * A Global Template saved here brings its pins (TemplateRescueScope): each
     * pinned listing gets Luster's standard template (STOCK), or the Global Template
     * it showed until now (CURRENT, read under the same lock; the standard one when
     * there was none), as its own, in the same row write as anything else of its.
     * A pin is checked against the fingerprint the preview showed for that listing.
     * The preview shows no pin for a listing that had a template of its own: if it
     * still has one, nothing's needed; if it lost it since, that's a change. A
     * listing row in $sameDests (the same as the Global Template being saved) is
     * skipped where the listing has no template of its own; 'skipped' lists those
     * destinations, and only those (one whose listing has a template is written).
     *
     * @param array<string, array{id: string, type: string, key: string, scope: int, candidates: list<int>}> $destinations
     * @param array<string, string> $contents     destination id => new text
     * @param array<string, mixed>  $expect       destination id => fingerprint the preview showed
     * @param array<int, string>    $listingNames
     * @param array<string, array<int, array{kind: string, paths: list<string>}>> $pins column => listing id => pin
     * @param array<string, true>   $sameDests    listing destination ids
     * @return array{refused: list<string>, pinned: list<string>, skipped: list<string>} what changed since the preview (or
     *         was deleted), the pins saved, and the destination ids skipped as the same as the Global Template
     */
    private function tplRescueSave(
        \Luster\Core\Database $db,
        ListingRepo $listingRepo,
        array $destinations,
        array $contents,
        array $expect,
        int $adminId,
        array $listingNames,
        array $pins = [],
        array $sameDests = [],
    ): array {
        $types = array_unique(array_map(static fn(string $id): string => $destinations[$id]['type'], array_keys($contents)));
        if (array_diff($types, ['email']) !== []) {
            $this->tplRescueRequireTable($db, 'lstr_template_revisions', 95);
        }
        if (in_array('email', $types, true)) {
            $this->tplRescueRequireTable($db, 'lstr_email_template_revisions', 114);
        }

        $revisions   = new TemplateRevisionRepo($db);
        $emails      = new EmailTemplateChanges($db);
        $refused     = [];
        $pinned      = [];
        $skipped     = [];
        $byListing   = [];
        $oldSettings = [];
        foreach ($contents as $id => $content) {
            $dest     = $destinations[$id];
            $label    = $this->tplRescueDestinationLabel($dest, $listingNames);
            $expected = (string) $expect[$id];

            if ($dest['type'] === 'listing') {
                $byListing[$dest['scope']][$dest['key']] = [$content, $expected, $label, isset($sameDests[$id]) ? 'same' : 'write', $id];
                continue;
            }

            if ($dest['type'] === 'email') {
                $subject = $dest['scope'] === EmailTemplateRepo::COLLECTIVE_ID
                    ? EmailTemplateRepo::collectiveDefaultSubject($dest['key'])
                    : EmailTemplateRepo::defaultSubject($dest['key']);
                try {
                    $outcome = $emails->replaceBodyWithin($dest['scope'], $dest['key'], $expected, $content, $subject);
                } catch (\PDOException $e) {
                    // Someone else's save created the row since the locked read.
                    if (!self::tplRescueIsDuplicate($e)) {
                        throw $e;
                    }
                    $outcome = EmailTemplateChanges::CHANGED;
                }
                if ($outcome !== EmailTemplateChanges::DONE) {
                    $refused[] = $label;
                }
                continue;
            }

            // A collective template or a Global Template: one site setting.
            $stmt = $db->prepare('SELECT setting_value FROM lstr_site_settings WHERE setting_key = :key' . $db->forUpdate());
            $stmt->execute(['key' => $dest['key']]);
            $row = $stmt->fetch();
            $old = $row === false || $row['setting_value'] === null ? null : (string) $row['setting_value'];
            $oldSettings[$dest['key']] = $old;
            if (!hash_equals(self::tplRescueFingerprint($old), $expected)) {
                $refused[] = $label;
                continue;
            }
            $revisions->recordChangedStrict($dest['scope'], [$dest['key'] => $old], [$dest['key'] => $content], $adminId);
            if ($row !== false) {
                $db->prepare('UPDATE lstr_site_settings SET setting_value = :value WHERE setting_key = :key')
                    ->execute(['value' => $content, 'key' => $dest['key']]);
            } elseif (!$this->tplRescueInsert($db, 'INSERT INTO lstr_site_settings (setting_key, setting_value) VALUES (:key, :value)', ['key' => $dest['key'], 'value' => $content])) {
                $refused[] = $label;
            }
        }

        // The pins of each Global Template being saved, written with the rest of
        // each listing's row.
        foreach ($pins as $column => $listings) {
            $setting = 'listing_default_' . $column;
            if (!array_key_exists($setting, $oldSettings)) {
                continue; // that Global Template isn't being saved
            }
            $global = $oldSettings[$setting];
            foreach ($listings as $listingId => $pin) {
                if (isset($byListing[$listingId][$column])) {
                    continue;
                }
                $seen = $expect['listing:' . $listingId . ':' . $column] ?? null;
                $byListing[$listingId][$column] = [
                    $pin['kind'] === TemplateRescueScope::CURRENT && $global !== null && trim($global) !== ''
                        ? $global
                        : TemplateRescueScope::standardText($column),
                    is_string($seen) && preg_match('/^[0-9a-f]{64}$/', $seen) === 1 ? $seen : null,
                    $this->tplRescueDestinationLabel(['type' => 'listing', 'key' => $column, 'scope' => $listingId], $listingNames),
                    'pin',
                    'listing:' . $listingId . ':' . $column,
                ];
            }
        }

        [$registry, $registryId] = $listingRepo->registry();
        foreach ($byListing as $listingId => $columns) {
            $labels = array_column($columns, 2);

            // The listing must still be there. Its lock keeps it there until commit.
            $stmt = $db->prepare("SELECT {$registryId} FROM {$registry} WHERE {$registryId} = :id" . $db->forUpdate());
            $stmt->execute(['id' => $listingId]);
            if ($stmt->fetch() === false) {
                array_push($refused, ...array_map(static fn(string $l): string => $l . ' (the listing was deleted)', $labels));
                continue;
            }

            $saved    = $this->tplRescueListingRow($db, $listingId, array_keys($columns), $db->forUpdate());
            $old      = [];
            $new      = [];
            $mismatch = [];
            $pinsHere = [];
            $skipHere = [];
            foreach ($columns as $column => [$content, $expected, $label, $mode, $destId]) {
                $current = $saved[$column] ?? null;
                $hasOwn  = $current !== null && trim($current) !== '';
                if ($expected === null) {
                    // A pin the preview didn't show, because the listing had a template
                    // of its own then. Still has one: nothing to keep. Lost it: a change.
                    if (!$hasOwn) {
                        $mismatch[] = $label;
                    }
                    continue;
                }
                if (!hash_equals(self::tplRescueFingerprint($current), $expected)) {
                    $mismatch[] = $label;
                    continue;
                }
                if ($mode === 'same' && !$hasOwn) {
                    $skipHere[] = $destId; // it already shows the Global Template being saved
                    continue;
                }
                $old[$column] = $current;
                $new[$column] = $content;
                if ($mode === 'pin') {
                    $pinsHere[] = $label;
                }
            }
            if ($mismatch !== []) {
                array_push($refused, ...$mismatch);
                continue;
            }
            array_push($skipped, ...$skipHere);
            if ($new === []) {
                continue;
            }
            $names = array_keys($new);

            $revisions->recordChangedStrict($listingId, $old, $new, $adminId);

            $params       = ['id' => $listingId];
            $placeholders = [];
            foreach (array_values($new) as $i => $value) {
                $params['c' . $i] = $value;
                $placeholders[]   = ':c' . $i;
            }
            if ($saved !== []) {
                $sets = array_map(static fn(string $column, string $p): string => "{$column} = {$p}", $names, $placeholders);
                $db->prepare('UPDATE lstr_fanlisting_settings SET ' . implode(', ', $sets) . ' WHERE fanlisting_id = :id')->execute($params);
                array_push($pinned, ...$pinsHere);
                continue;
            }
            // No settings row yet: one INSERT holding every column, and only while
            // the listing is in the registry.
            $sql = 'INSERT INTO lstr_fanlisting_settings (fanlisting_id, ' . implode(', ', $names) . ")
                    SELECT {$registryId}, " . implode(', ', $placeholders) . " FROM {$registry} WHERE {$registryId} = :id";
            if (!$this->tplRescueInsert($db, $sql, $params)) {
                array_push($refused, ...$labels);
                continue;
            }
            array_push($pinned, ...$pinsHere);
        }

        return ['refused' => $refused, 'pinned' => $pinned, 'skipped' => $skipped];
    }

    /**
     * Runs an INSERT. False when it added nothing: a duplicate key (someone else
     * created the row first) or an INSERT ... SELECT that found no listing.
     *
     * @param array<string, mixed> $params
     */
    private function tplRescueInsert(\Luster\Core\Database $db, string $sql, array $params): bool
    {
        try {
            $stmt = $db->prepare($sql);
            $stmt->execute($params);
        } catch (\PDOException $e) {
            if (self::tplRescueIsDuplicate($e)) {
                return false;
            }
            throw $e;
        }

        return $stmt->rowCount() > 0;
    }

    /** A unique key refused the row (SQLSTATE class 23: MySQL, MariaDB and SQLite). */
    private static function tplRescueIsDuplicate(\PDOException $e): bool
    {
        return str_starts_with((string) ($e->errorInfo[0] ?? $e->getCode()), '23');
    }

    /**
     * A history table the import must write to, or it refuses before saving anything.
     * Only a real "no such table" refuses; any other database error is raised.
     */
    private function tplRescueRequireTable(\Luster\Core\Database $db, string $table, int $migration): void
    {
        if (!$db->tableExists($table)) {
            throw new TemplateRescueConflict(sprintf(
                'Nothing was imported, because Luster needs a database update before it can keep the history that lets you undo an import. Run the migration page first (Luster needs Migration %d), then import again.',
                $migration,
            ));
        }
    }

    /**
     * Rolls back the import's transaction. False when Luster can't be sure it did:
     * the rollback failed, or a transaction is still open after it.
     */
    private function tplRescueRollBack(\Luster\Core\Database $db): bool
    {
        try {
            if ($db->pdo()->inTransaction()) {
                $db->rollBack();
            }
            return !$db->pdo()->inTransaction();
        } catch (\Throwable $e) {
            error_log('[Luster] Template rescue: rolling back failed: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Saves the preview's rows again (with the owner's folder matches), replacing
     * the file in one step so a reader never sees half of it.
     *
     * @param array<string, mixed> $payload
     */
    private function saveTplRescueMeta(string $handle, array $payload): void
    {
        if (preg_match('/^[0-9a-f]{32}$/', $handle) !== 1) {
            throw new ImportFailure('no preview');
        }
        $meta = json_encode($payload, self::TPL_RESCUE_JSON);
        $path = $this->tplRescueMetaPath($handle);
        $temp = $path . '.tmp';
        if (file_put_contents($temp, $meta, LOCK_EX) !== strlen($meta)) {
            if (is_file($temp) && !unlink($temp)) {
                error_log('[Luster] Template rescue: could not remove ' . basename($temp));
            }
            throw new ImportFailure('the disk may be full');
        }
        if (!rename($temp, $path)) {
            throw new ImportFailure('it couldn\'t replace the old one');
        }
    }
}
