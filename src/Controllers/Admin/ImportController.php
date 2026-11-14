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

use Luster\Core\Request;
use Luster\Core\Response;
use Luster\Import\BellaBuffsImportSource;
use Luster\Import\CodeSortImportSource;
use Luster\Import\EnthusiastImportSource;
use Luster\Import\FanaticallyImportSource;
use Luster\Import\FanaticallyStockTemplates;
use Luster\Import\FanaticallyTemplateTranslator;
use Luster\Import\FanUpdateImportSource;
use Luster\Import\ImageMigrator;
use Luster\Import\ListingAdminImportSource;
use Luster\Import\CodeSortSourceKey;
use Luster\Import\FanaticallySourceKey;
use Luster\Import\ListingAdminSourceKey;
use Luster\Import\ImportOptions;
use Luster\Import\ImportSourceInterface;
use Luster\Import\LegacyConfigReader;
use Luster\Import\MemberConfirmationChanged;
use Luster\Import\SqlDumpLoader;
use Luster\Import\ZipTemplateReader;
use Luster\Repositories\ActivityRepo;
use Luster\Repositories\EmailTemplateRepo;
use Luster\Repositories\ErrorLogRepo;
use Luster\Repositories\ListingRepo;
use Luster\Repositories\ListingSettingsRepo;
use Luster\Repositories\SiteSettingsRepo;
use Luster\Repositories\TemplateRevisionRepo;
use Luster\Support\MemberTableClaims;
use Luster\Support\MemberTablesBusy;
use ZipArchive;

/**
 * Drives the five-step database import wizard for all supported legacy sources.
 *
 * Steps: (1) source selection, (2) connect/upload, (3) scope/options, (4) dry-run
 * preview, (5) run + result. Supported sources: Enthusiast, Listing Admin, FanUpdate,
 * CodeSort, BellaBuffs, and Fanatically. Source credentials are kept only in the
 * session for the wizard's duration: cleared on a successful run(), deliberately kept
 * across a failed run() so the wizard can retry without re-entering them, and cleared
 * unconditionally by clearImportSession() on any fresh visit to the import index (see
 * that method, and run()'s own docblock, for the full reasoning).
 * BellaBuffs is special — it has no SQL source; both source and target PDO point at
 * the Luster database, and uploaded flat-file temp copies live in storage/cache/.
 * SQL dump uploads create temporary prefixed tables in the Luster database that are
 * cleaned up after the import or on returning to step 1.
 */
final class ImportController extends AdminController
{
    private const SESSION_CREDS       = 'lstr_import_credentials';
    private const SESSION_SCOPE       = 'lstr_import_scope';
    private const SESSION_BACK_TO_PREVIEW = 'lstr_import_back_to_preview';
    private const SESSION_RESULT      = 'lstr_import_result';
    private const SESSION_ZIP_PATH    = 'lstr_import_zip_path';
    private const SESSION_DUMP_PREFIX = 'lstr_import_dump_prefix';
    private const SESSION_DUMP_TABLES = 'lstr_import_dump_tables';
    private const SESSION_FN_PREFIX   = 'lstr_import_fn_prefix';
    // Listing Admin installs found in the source (ListingAdminImportSource::detectInstalls())
    private const SESSION_LA_INSTALLS = 'lstr_import_la_installs';
    // BellaBuffs flat-file upload session keys
    private const SESSION_BB_APPROVED = 'lstr_import_bb_approved';
    private const SESSION_BB_PENDING  = 'lstr_import_bb_pending';

    private const SUPPORTED_SOURCES = ['enthusiast', 'listing-admin', 'fanupdate', 'codesort', 'bellabuffs', 'fanatically'];

    /** The largest template rescue ZIP accepted, the same as the picture ZIP. */
    private const TPL_RESCUE_MAX_UPLOAD_BYTES = 50 * 1024 * 1024;

    /**
     * The saved preview's rows at most, as JSON. The reader's caps keep them well
     * below it (no file texts, a few short token warnings each); this backstop
     * refuses a ZIP rather than let the preview page outgrow memory.
     */
    private const TPL_RESCUE_MAX_PREVIEW_BYTES = 16 * 1024 * 1024;

    /** Unrecognised tokens kept per file for the preview, and how long each may be. */
    private const TPL_RESCUE_TOKENS_KEPT = 5;
    private const TPL_RESCUE_TOKEN_CHARS = 64;

    /** No escaped slashes or Unicode, which would grow the saved preview for nothing. */
    private const TPL_RESCUE_JSON = JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

    // Template keys that map to SiteSettingsRepo (collective scope) rather than
    // ListingSettingsRepo or EmailTemplateRepo. Add new collective keys here when
    // FanaticallyTemplateTranslator gains new TYPE_TO_TARGET_KEY entries.
    private const COLLECTIVE_SCOPE_KEYS = [
        'collective_stats_template',
        'owned_template',
        'joined_template',
        'wishlist_template',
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

        return $this->adminLayout('admin/import/import-wizard/settings.php', 'Import Wizard Settings', 'import', [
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
                $submitted = [
                    'host' => trim((string) $request->post('db_host', '')),
                    'name' => trim((string) $request->post('db_name', '')),
                    'user' => trim((string) $request->post('db_user', '')),
                    'pass' => (string) $request->post('db_pass', ''),
                ];

                // Dev bypass: empty creds + debug mode + fanatically skips connection test
                $isDebug = (bool) $this->app->getConfig()->get('app_debug', false);
                if ($isDebug && $source === 'fanatically'
                    && $submitted['host'] === '' && $submitted['name'] === '' && $submitted['user'] === '') {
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

        $submittedCredentials = [
            'host' => trim((string) $request->post('db_host', '')),
            'name' => trim((string) $request->post('db_name', '')),
            'user' => trim((string) $request->post('db_user', '')),
            'pass' => (string) $request->post('db_pass', ''),
        ];

        [$credentials, $guardError] = $this->resolveImportCredentials($submittedCredentials);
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
            return Response::json(['ok' => false, 'message' => $e->getMessage()]);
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
     * in Settings → System. Returns parsed host, name, user, pass, and prefix fields.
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
            return Response::json(['ok' => false, 'message' => $e->getMessage()]);
        }

        $found = count(array_filter(array_values($parsed), fn($v) => $v !== null));

        return Response::json([
            'ok'     => true,
            'found'  => $found,
            'host'   => $parsed['host'],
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
        ], '', [
            $this->crumb('Import Data', $this->adminUrl('/admin/import')),
            $this->crumb($this->sourceName($source), $this->adminUrl("/admin/import/{$source}/connect")),
        ]);
    }

    // -----------------------------------------------------------------------
    // ZIP upload (called from Scope step when image_mode=zip is selected)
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

        $session  = $this->app->getSession();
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
            @unlink($destPath);
            return Response::json(['ok' => false, 'error' => 'Could not open uploaded ZIP — file may be corrupt.'], 422);
        }
        $entryCount = $zip->count();
        $zip->close();

        // Replace any existing stale ZIP
        $oldPath = (string) ($session->get(self::SESSION_ZIP_PATH) ?? '');
        if ($oldPath !== '' && is_file($oldPath)) {
            @unlink($oldPath);
        }

        $session->set(self::SESSION_ZIP_PATH, $destPath);

        return Response::json(['ok' => true, 'files' => $entryCount]);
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

        $dumpPrefix  = $session->get(self::SESSION_DUMP_PREFIX);
        $credentials = $session->get(self::SESSION_CREDS);
        $scopePost   = (array) ($session->get(self::SESSION_SCOPE) ?? []);

        if ($dumpPrefix === null && !is_array($credentials)) {
            return Response::redirect($baseUrl . "/admin/import/{$source}/connect");
        }

        $adapter     = $this->getAdapter($source);
        $previewData = null;
        $error       = '';
        $targetPdo   = $this->app->getDatabase()->pdo();

        // Why the owner was sent back here, if they were. It's shown above the preview.
        $notice = (string) ($session->get('lstr_flash_error') ?? '');
        $session->remove('lstr_flash_error');
        $session->remove(self::SESSION_BACK_TO_PREVIEW);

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

        $scopePost['_source_host'] = (string) (is_array($credentials) ? ($credentials['host'] ?? '') : '');
        unset($scopePost['_member_consent']);

        $options = ImportOptions::fromPost($scopePost);

        try {
            if ($source === 'bellabuffs') {
                $previewData = $adapter->preview($targetPdo, $targetPdo, $options);
            } elseif ($dumpPrefix !== null) {
                $pdo         = $targetPdo;
                $previewData = $adapter->preview($pdo, $targetPdo, $options);
            } else {
                $guardError = $this->validateStoredCredentials($credentials);
                if ($guardError !== null) {
                    throw new \RuntimeException($guardError);
                }
                $pdo         = $adapter->openConnection($credentials);
                $previewData = $adapter->preview($pdo, $targetPdo, $options);
            }
        } catch (\Throwable $e) {
            $error = 'Could not run preview: ' . $e->getMessage();
        }

        // Build summary data for the summary card
        $isSameDb = $source !== 'bellabuffs' && $this->shouldUsePrimaryDatabase($credentials ?? []);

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
            $connHost = (string) $this->app->getConfig()->get('db_host', 'localhost');
            $connDb   = (string) $this->app->getConfig()->get('db_name', '');
        } elseif (is_array($credentials)) {
            $connType = 'Live connection';
            $connHost = (string) ($credentials['host'] ?? '');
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
        ], '', [
            $this->crumb('Import Data', $this->adminUrl('/admin/import')),
            $this->crumb($this->sourceName($source), $this->adminUrl("/admin/import/{$source}/connect")),
        ]);
    }

    // -----------------------------------------------------------------------
    // Step 5 — Run
    // POST /admin/import/{source}/run
    // -----------------------------------------------------------------------

    /**
     * Executes the import and redirects to the result page on success (step 5).
     *
     * Opens the source connection (or uses the Luster PDO for dump/BellaBuffs),
     * calls the adapter's run() method, stores the ImportResult in session, logs
     * a summary to lstr_activity_log, then clears SESSION_CREDS/SESSION_SCOPE/
     * SESSION_ZIP_PATH. On failure, stores the error as a flash message and
     * redirects back to the connect step — SESSION_CREDS is deliberately left
     * in place on failure so the wizard can retry without re-entering
     * host/user/database/password (clearImportSession(), run on any fresh visit
     * to the import index, clears it unconditionally; the wizard's own "← Back"
     * link routes through there, so a deliberate cancel already clears it
     * immediately). Dump temp tables are always dropped in the finally block.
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
        $scopePost['_source_host'] = (string) (is_array($credentials) ? ($credentials['host'] ?? '') : '');
        unset($scopePost['_member_consent']);
        if ($source === 'enthusiast' && (string) $request->post('confirm_member_location', '') !== '') {
            $fingerprint = trim((string) $request->post('member_location_fingerprint', ''));
            $scopePost['_member_consent'] = $fingerprint !== '' ? $fingerprint : 'missing';
        }

        $options = ImportOptions::fromPost($scopePost);

        $result = null;
        $error  = '';
        $backToPreview = false;

        try {
            // An import decides which member tables are free and claims them later, so
            // nothing else can make or record one until it's done.
            $claims = MemberTableClaims::for($this->app->getDatabase(), $this->app->getConfig());

            // The Fanatically import saves each queued request holding that member's
            // address lock, and checks it still holds this one after each attempt.
            // Both are on Luster's own connection, which is the import's target.
            if ($adapter instanceof FanaticallyImportSource) {
                $adapter->useLocks($claims, $this->app->getMemberAddressLock());
            }

            if ($source === 'bellabuffs') {
                $targetPdo = $this->app->getDatabase()->pdo();
                $result    = $claims->run(static fn() => $adapter->run($targetPdo, $targetPdo, $options));
            } elseif ($dumpPrefix !== null) {
                $targetPdo = $this->app->getDatabase()->pdo();
                $result    = $claims->run(static fn() => $adapter->run($targetPdo, $targetPdo, $options));
            } else {
                $guardError = $this->validateStoredCredentials($credentials);
                if ($guardError !== null) {
                    throw new \RuntimeException($guardError);
                }
                $sourcePdo = $adapter->openConnection($credentials);
                $targetPdo = $this->app->getDatabase()->pdo();
                $result    = $claims->run(static fn() => $adapter->run($sourcePdo, $targetPdo, $options));
            }

            $session->set(self::SESSION_RESULT, $result);

            try {
                $activityRepo = new ActivityRepo($this->app->getDatabase());
                $adminId      = (int) $session->get('lstr_admin_id', 0);
                $ip           = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
                $summary      = sprintf(
                    'Import from %s (%s): %d records imported, %d skipped, %d images copied.',
                    $this->sourceName($source),
                    $result->schemaVariant,
                    $result->totalImported(),
                    $result->totalSkipped(),
                    $result->totalImagesCopied(),
                );
                $activityRepo->log($adminId ?: null, 'import.run', $summary, $ip);
            } catch (\Throwable) {
                // Non-fatal: a logging failure must not undo a completed import.
            }
            $session->remove(self::SESSION_CREDS);
            $session->remove(self::SESSION_SCOPE);
            $session->remove(self::SESSION_ZIP_PATH);
            $this->cleanupBbTempFiles();
        } catch (MemberConfirmationChanged | MemberTablesBusy $e) {
            // Nothing was written. An uploaded file's tables stay, to look at again.
            $backToPreview = true;
            $error = $e->getMessage();
        } catch (\Throwable $e) {
            $error = $e->getMessage();

            error_log('[Luster] Import failed: ' . $e::class . ': ' . $e->getMessage() . "\n" . $e->getTraceAsString());
            try {
                (new ErrorLogRepo($this->app->getDatabase()))->log(
                    'Import failed (' . $source . '): ' . $e::class . ': ' . $e->getMessage(),
                    'error',
                    $e->getFile() . ':' . $e->getLine(),
                );
            } catch (\Throwable) {
                // Non-fatal: a logging failure must not mask the original import error.
            }
        } finally {
            // An import can make or adopt member tables on this connection, even one that
            // failed partway, and something earlier in the request may already have asked
            // about them. The next check reads what's really there.
            $this->app->getDatabase()->forgetTables();

            if ($dumpPrefix !== null && !$backToPreview && self::noSaveLeftOpen($this->app->getDatabase()->pdo())) {
                $this->cleanupDumpTables();
                $session->remove(self::SESSION_DUMP_PREFIX);
                $session->remove(self::SESSION_DUMP_TABLES);
            }
        }

        if ($backToPreview) {
            $session->set('lstr_flash_error', $error);
            // The wizard's script posts this form in the background, stops at this
            // redirect and always loads /result next, so /result has to know too.
            $session->set(self::SESSION_BACK_TO_PREVIEW, true);
            return Response::redirect($baseUrl . "/admin/import/{$source}/preview");
        }

        if ($error !== '') {
            $session->set('lstr_flash_error', 'Import failed: ' . $error);
            return Response::redirect($baseUrl . "/admin/import/{$source}/connect");
        }

        return Response::redirect($baseUrl . "/admin/import/{$source}/result");
    }

    // -----------------------------------------------------------------------
    // Step 5 result page
    // GET /admin/import/{source}/result
    // -----------------------------------------------------------------------

    /**
     * Renders the result page after a completed import (step 5).
     *
     * Reads the ImportResult from session. If no result is present (e.g. run() failed
     * and redirected to /connect), redirects to /connect so any flash error from the
     * failed run is visible and the admin has a clear retry path.
     */
    public function result(Request $request, array $params): Response
    {
        $source  = $this->resolveSource($params);
        $session = $this->app->getSession();
        $baseUrl = $this->app->getBaseUrl();

        if ($source === null) {
            return Response::redirect($baseUrl . '/admin/import');
        }

        if ($session->get(self::SESSION_BACK_TO_PREVIEW) !== null) {
            $session->remove(self::SESSION_BACK_TO_PREVIEW);
            return Response::redirect($baseUrl . "/admin/import/{$source}/preview");
        }

        $result = $session->get(self::SESSION_RESULT);
        if ($result === null) {
            // No result data: /run either failed (and redirected to /connect) or was
            // never executed. Send the user to /connect so a flash error from a failed
            // run is visible on the connect form rather than silently dropping them on
            // the import index with no clear path to retry.
            return Response::redirect($baseUrl . "/admin/import/{$source}/connect");
        }

        return $this->adminLayout('admin/import/import-wizard/result.php', 'Import Complete', 'import', [
            'source'      => $source,
            'source_name' => $this->sourceName($source),
            'result'      => $result,
        ], '', [
            $this->crumb('Import Data', $this->adminUrl('/admin/import')),
            $this->crumb($this->sourceName($source)),
        ]);
    }

    // -----------------------------------------------------------------------
    // Report download
    // GET /admin/import/{source}/report
    // -----------------------------------------------------------------------

    /**
     * Streams the import result as a plain-text download.
     *
     * Reads the stored ImportResult from session and calls toText() on it.
     * If no result is available (session expired), redirects to the import index.
     * Sends appropriate Content-Disposition and Content-Length headers.
     */
    public function downloadReport(Request $request, array $params): Response
    {
        $session = $this->app->getSession();
        $result  = $session->get(self::SESSION_RESULT);

        if ($result === null) {
            return Response::redirect($this->app->getBaseUrl() . '/admin/import');
        }

        $text = $result->toText();
        header('Content-Type: text/plain; charset=UTF-8');
        header('Content-Disposition: attachment; filename="luster-import-report.txt"');
        header('Content-Length: ' . strlen($text));
        echo $text;
        exit();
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

        // Clean up any leftover state from a previous run before starting fresh.
        $this->cleanupDumpTables();
        $session->remove(self::SESSION_SCOPE);
        $session->remove(self::SESSION_ZIP_PATH);
        $session->remove(self::SESSION_RESULT);

        set_time_limit(0); // dump parsing + bulk inserts can be slow on large files

        $tempPrefix = 'lstr_tmp_' . bin2hex(random_bytes(8)) . '_';
        $pdo        = $this->app->getDatabase()->pdo();
        $loader     = new SqlDumpLoader();

        try {
            $tables = $loader->load($fileInfo['tmp_name'], $pdo, $tempPrefix);
        } catch (\RuntimeException $e) {
            $session->set('lstr_flash_error', 'SQL dump error: ' . $e->getMessage());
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
            return 'Could not check the Listing Admin tables: ' . $e->getMessage();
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
            default         => throw new \RuntimeException("Unknown import source: {$source}"),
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
            // Start fresh — discard any previous BB temp files / state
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

    /**
     * Deletes any BellaBuffs temp files stored in storage/cache/ and clears their session keys.
     */
    private function cleanupBbTempFiles(): void
    {
        $session = $this->app->getSession();
        foreach ([self::SESSION_BB_APPROVED, self::SESSION_BB_PENDING] as $key) {
            $path = (string) ($session->get($key) ?? '');
            if ($path !== '' && is_file($path)) {
                @unlink($path);
            }
            $session->remove($key);
        }
    }

    /**
     * Removes all import-related session keys and cleans up any dump temp tables and BB temp files.
     *
     * Called at the start of index() so a fresh wizard run starts with a clean slate.
     */
    private function clearImportSession(): void
    {
        $session = $this->app->getSession();
        $session->remove(self::SESSION_CREDS);
        $session->remove(self::SESSION_SCOPE);
        $session->remove(self::SESSION_RESULT);
        $session->remove(self::SESSION_ZIP_PATH);
        $this->cleanupDumpTables();
        $session->remove(self::SESSION_DUMP_PREFIX);
        $session->remove(self::SESSION_DUMP_TABLES);
        $session->remove(self::SESSION_LA_INSTALLS);
        $session->remove(self::SESSION_BACK_TO_PREVIEW);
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
        // Remove internal metadata key before passing to cleanup
        unset($tables['_schema']);

        if (is_string($prefix) && $prefix !== '' && !empty($tables)) {
            (new SqlDumpLoader())->cleanup($tables, $prefix, $this->app->getDatabase()->pdo());
        }
    }

    /** Removes stale pre-import ZIP and BellaBuffs temp files from storage/cache/ (older than 24 h). */
    private function cleanupStaleZips(): void
    {
        $cacheDir = LUSTER_BASE . '/storage/cache';
        if (!is_dir($cacheDir)) {
            return;
        }
        $cutoff  = time() - 86400;
        $patterns = [
            $cacheDir . '/import_zip_*.zip',
            $cacheDir . '/import_bb_approved_*.txt',
            $cacheDir . '/import_bb_pending_*.txt',
        ];
        foreach ($patterns as $pattern) {
            foreach (glob($pattern) ?: [] as $file) {
                if (filemtime($file) < $cutoff) {
                    @unlink($file);
                }
            }
        }
    }

    /**
     * Drops any lstr_tmp_* SQL-dump staging tables older than 24h that were
     * never cleaned up by a completed/cancelled wizard run (e.g. the admin
     * closed the tab mid-wizard after uploading a dump). These tables can
     * contain legacy member emails and password hashes copied verbatim from
     * the uploaded dump, so they shouldn't linger in the production schema
     * indefinitely. Age is read from INFORMATION_SCHEMA rather than parsed
     * out of the table name, since the name itself (lstr_tmp_<16 hex>_...)
     * carries no timestamp.
     */
    private function cleanupStaleDumpTables(): void
    {
        $pdo = $this->app->getDatabase()->pdo();

        try {
            $stmt = $pdo->prepare(
                "SELECT TABLE_NAME FROM INFORMATION_SCHEMA.TABLES
                 WHERE TABLE_SCHEMA = DATABASE()
                 AND TABLE_NAME LIKE 'lstr\\_tmp\\_%'
                 AND CREATE_TIME < (NOW() - INTERVAL 24 HOUR)"
            );
            $stmt->execute();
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
            try {
                $pdo->exec('DROP TABLE IF EXISTS `' . $tableName . '`');
            } catch (\PDOException) {
                // Non-fatal — leave it for the next sweep.
            }
        }
    }

    /**
     * Resolves the credentials to use for the import connection.
     *
     * If all four fields are blank, substitutes the Luster primary database credentials
     * (same-database import). Otherwise validates the submitted credentials and returns
     * them as-is. The second return value is a validation error string, or null on success.
     *
     * @param array{host:string,name:string,user:string,pass:string} $submitted
     * @return array{array{host:string,name:string,user:string,pass:string}, ?string}
     */
    private function resolveImportCredentials(array $submitted): array
    {
        if ($this->shouldUsePrimaryDatabase($submitted)) {
            return [$this->getPrimaryDatabaseCredentials(), null];
        }

        $guardError = $this->validateStoredCredentials($submitted);
        return [$submitted, $guardError];
    }

    /**
     * Returns true when all credential fields are blank, indicating a same-database import.
     */
    private function shouldUsePrimaryDatabase(array $credentials): bool
    {
        return ($credentials['host'] ?? '') === ''
            && ($credentials['name'] ?? '') === ''
            && ($credentials['user'] ?? '') === ''
            && ($credentials['pass'] ?? '') === '';
    }

    /**
     * Returns the Luster primary database credentials from config.
     */
    private function getPrimaryDatabaseCredentials(): array
    {
        $config = $this->app->getConfig();
        return [
            'host' => (string) $config->get('db_host', 'localhost'),
            'name' => (string) $config->get('db_name', ''),
            'user' => (string) $config->get('db_user', ''),
            'pass' => (string) $config->get('db_pass', ''),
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

    /** Step 1 — upload form (GET) and ZIP processing (POST). */
    public function templateImport(Request $request, array $params): Response
    {
        $b       = $this->app->getBaseUrl();
        $session = $this->app->getSession();

        if ($request->isGet()) {
            $error = (string) ($session->get('lstr_flash_error') ?? '');
            $session->remove('lstr_flash_error');
            return $this->adminLayout('admin/import/fanatically-templates.php', 'Import Fanatically Templates', 'import', [
                'error' => $error,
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
            $session->set('lstr_flash_error', 'ZIP file must be 50 MB or smaller. Zip your Fanatically templates folder and your fanlisting folders, not the whole site.');
            return Response::redirect($b . '/admin/import/fanatically/templates');
        }

        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $mime  = $finfo->file($file['tmp_name']);
        if (!in_array($mime, ['application/zip', 'application/x-zip-compressed', 'application/octet-stream'], true)) {
            $session->set('lstr_flash_error', 'Uploaded file does not appear to be a valid ZIP archive.');
            return Response::redirect($b . '/admin/import/fanatically/templates');
        }

        $reader = new ZipTemplateReader();
        $ok     = $reader->read($file['tmp_name']);
        if (!$ok) {
            $session->set('lstr_flash_error', 'Luster can\'t use this ZIP. ' . $reader->getParseError());
            return Response::redirect($b . '/admin/import/fanatically/templates');
        }

        $rejected = $reader->getRejected();

        if ($reader->getEntries() === [] && $rejected === []) {
            $session->set('lstr_flash_error', 'No Fanatically template files were found in the ZIP. Zip your Fanatically templates folder, or the whole Fanatically folder.');
            return Response::redirect($b . '/admin/import/fanatically/templates');
        }

        // Two files. The file texts go in their own, one JSON line each, written one
        // at a time: the preview page never reads them, and the apply and the
        // download read them a line at a time. The preview's rows keep a fingerprint
        // of each translation instead of its text, and a few token warnings each.
        $handle      = bin2hex(random_bytes(16));
        $entriesPath = $this->tplRescueEntriesPath($handle);
        $translator  = new FanaticallyTemplateTranslator();
        $rows        = [];
        $out         = fopen($entriesPath, 'xb');
        if ($out === false) {
            $session->set('lstr_flash_error', 'Luster couldn\'t save the preview. Check that storage/cache can be written to, then upload the ZIP again.');
            return Response::redirect($b . '/admin/import/fanatically/templates');
        }
        try {
            foreach ($reader->getEntries() as $id => $entry) {
                $rows[] = $this->tplRescuePreviewRow($id, $entry, $translator);
                $line   = json_encode($entry, self::TPL_RESCUE_JSON) . "\n";
                // A short write (a full disk) is as bad as a failed one.
                if (fwrite($out, $line) !== strlen($line)) {
                    throw new \RuntimeException('Luster couldn\'t save the preview.');
                }
            }
            if (!fclose($out)) {
                throw new \RuntimeException('Luster couldn\'t save the preview.');
            }
            $installRoot = $reader->getInstallRoot();
            $shipped     = $reader->getShippedDefaultCount();
            unset($reader);

            $meta = json_encode([
                'admin_id'     => (int) $session->get('lstr_admin_id'),
                'created_at'   => time(),
                'install_root' => $installRoot,
                'shipped'      => $shipped,
                'rows'         => $rows,
                'rejected'     => $rejected,
            ], self::TPL_RESCUE_JSON);
            unset($rows, $rejected);

            // The rows are bounded by the reader's caps; this is the backstop.
            if (strlen($meta) > self::TPL_RESCUE_MAX_PREVIEW_BYTES) {
                $this->removeTplRescueFiles($handle);
                $session->set('lstr_flash_error', 'Luster can\'t use this ZIP. Its file names are too long altogether to preview. Zip your Fanatically templates folder and your fanlisting folders, not the whole site.');
                return Response::redirect($b . '/admin/import/fanatically/templates');
            }
            if (file_put_contents($this->tplRescueMetaPath($handle), $meta, LOCK_EX) !== strlen($meta)) {
                throw new \RuntimeException('Luster couldn\'t save the preview.');
            }
        } catch (\Throwable $e) {
            if (is_resource($out)) {
                fclose($out);
            }
            $this->removeTplRescueFiles($handle);
            $session->set('lstr_flash_error', 'Luster couldn\'t save the preview (' . $e->getMessage() . '). Check that storage/cache can be written to, then upload the ZIP again.');
            return Response::redirect($b . '/admin/import/fanatically/templates');
        }

        $session->set('lstr_tpl_rescue_handle', $handle);

        return Response::redirect($b . '/admin/import/fanatically/templates/preview');
    }

    /** Step 2 — preview table. */
    public function templatePreview(Request $request, array $params): Response
    {
        $b       = $this->app->getBaseUrl();
        $session = $this->app->getSession();

        [$payload, $loadError] = $this->loadTplRescuePayload($session);
        if ($loadError !== null) {
            $session->set('lstr_flash_error', $loadError);
            return Response::redirect($b . '/admin/import/fanatically/templates');
        }

        // templateApply() redirects back here with its errors (nothing selected,
        // a database error, or files that changed since the preview), so show them.
        $error = (string) ($session->get('lstr_flash_error') ?? '');
        $session->remove('lstr_flash_error');

        $db       = $this->app->getDatabase();
        $listings = (new ListingRepo($db, $this->app->getConfig()))->getAll();

        return $this->adminLayout('admin/import/fanatically-templates-preview.php', 'Import Fanatically Templates — Preview', 'import', [
            'rows'         => $payload['rows'],
            'rejected'     => $payload['rejected'],
            'install_root' => $payload['install_root'] ?? null,
            'shipped'      => (int) ($payload['shipped'] ?? 0),
            'listings'     => $listings,
            'error'        => $error,
        ]);
    }

    /** Download a preview-only entry as a raw file attachment. */
    public function templateDownload(Request $request, array $params): Response
    {
        $session = $this->app->getSession();
        $b       = $this->app->getBaseUrl();

        [$payload, $loadError] = $this->loadTplRescuePayload($session);
        if ($loadError !== null) {
            $session->set('lstr_flash_error', $loadError);
            return Response::redirect($b . '/admin/import/fanatically/templates');
        }

        $id = filter_var($request->query('id', ''), FILTER_VALIDATE_INT);
        $t  = is_int($id) ? ($payload['rows'][$id] ?? null) : null;
        if (!is_array($t)) {
            $session->set('lstr_flash_error', 'Requested template file not found in the current session.');
            return Response::redirect($b . '/admin/import/fanatically/templates/preview');
        }
        if ($t['importable']) {
            $session->set('lstr_flash_error', 'That template can be imported directly; download is only for preview-only entries.');
            return Response::redirect($b . '/admin/import/fanatically/templates/preview');
        }

        $entry = null;
        try {
            foreach ($this->tplRescueEntries((string) $session->get('lstr_tpl_rescue_handle')) as $entryId => $candidate) {
                if ($entryId === $id) {
                    $entry = $candidate;
                    break;
                }
            }
        } catch (\Throwable) {
            $entry = null;
        }
        if ($entry === null || ($entry['path'] ?? null) !== $t['source_path']) {
            $session->set('lstr_flash_error', 'Requested template file not found in the current session.');
            return Response::redirect($b . '/admin/import/fanatically/templates/preview');
        }
        $text = (string) $this->tplRescueRow($entry, new FanaticallyTemplateTranslator())['translated_content'];

        // Two folders' stats.php mustn't download under one name.
        $path = (string) $t['source_path'];
        $name = ($t['level'] ?? null) === ZipTemplateReader::LEVEL_LISTING
            ? basename((string) ($t['folder'] ?? '')) . '-' . basename($path)
            : basename($path);
        $safe = substr((string) preg_replace('/[^a-zA-Z0-9._-]/', '_', ltrim($name, '-')), -120);

        header('Content-Type: text/plain; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $safe . '"');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: no-store');
        echo $text;
        return Response::html('');
    }

    /** Step 3 — apply selected importable translations. */
    public function templateApply(Request $request, array $params): Response
    {
        $b       = $this->app->getBaseUrl();
        $session = $this->app->getSession();

        [$payload, $loadError] = $this->loadTplRescuePayload($session);
        if ($loadError !== null) {
            $session->set('lstr_flash_error', $loadError);
            return Response::redirect($b . '/admin/import/fanatically/templates');
        }

        // Listing ID is required for per-listing and email keys; collective keys ignore it.
        $listingId = (int) $request->post('listing_id', 0);
        $selected  = [];
        foreach ((array) ($request->postAll()['selected'] ?? []) as $value) {
            $id = filter_var($value, FILTER_VALIDATE_INT);
            if (is_int($id) && isset($payload['rows'][$id])) {
                $selected[$id] = true;
            }
        }

        if ($selected === []) {
            $session->set('lstr_flash_error', 'No templates were selected for import.');
            return Response::redirect($b . '/admin/import/fanatically/templates/preview');
        }

        $db      = $this->app->getDatabase();
        $adminId = (int) $session->get('lstr_admin_id');

        $settingsRepo = new ListingSettingsRepo($db);
        $emailRepo    = new EmailTemplateRepo($db);
        $siteRepo     = new SiteSettingsRepo($db);
        $revisionRepo = new TemplateRevisionRepo($db);

        $savedCollective = 0;
        $savedListing    = 0;

        // The preview is saved for an hour, and Luster may have been updated in
        // between. So each selected file is translated again with today's rules,
        // and only imported when it's still allowed AND comes out exactly as the
        // owner saw it in the preview. Anything else is skipped and reported.
        $translator          = new FanaticallyTemplateTranslator();
        $changedSincePreview = [];
        $found               = [];

        $db->beginTransaction();
        try {
            foreach ($this->tplRescueEntries((string) $session->get('lstr_tpl_rescue_handle')) as $id => $entry) {
                if (!isset($selected[$id])) {
                    continue;
                }
                $found[$id] = true;
                $t = $payload['rows'][$id];
                // The saved texts must line up with the preview's rows.
                if (($entry['path'] ?? null) !== $t['source_path']) {
                    throw new \UnexpectedValueException('A saved file doesn\'t match its preview row.');
                }
                if (!$t['importable'] || $t['target_template_key'] === null) {
                    continue;
                }

                $current = $this->tplRescueRow($entry, $translator);
                if (!$current['importable']
                    || $current['target_template_key'] === null
                    || $current['target_template_key'] !== $t['target_template_key']
                    || !hash_equals((string) ($t['translated_sha256'] ?? ''), hash('sha256', (string) $current['translated_content']))
                ) {
                    $changedSincePreview[] = (string) $t['source_path'];
                    continue;
                }

                $key      = (string) $current['target_template_key'];
                $content  = (string) $current['translated_content'];
                $keyScope = $this->getTemplateKeyScope($key);

                if ($keyScope === 'collective') {
                    $current = $siteRepo->get($key);
                    $revisionRepo->recordChanged(
                        TemplateRevisionRepo::COLLECTIVE_ID,
                        [$key => $current],
                        [$key => $content],
                        $adminId
                    );
                    $siteRepo->setStrict($key, $content);
                    $savedCollective++;
                } elseif ($listingId > 0) {
                    // Email keys use 'email:type' format (e.g. 'email:join').
                    if (str_starts_with($key, 'email:')) {
                        $emailType = substr($key, 6);
                        $current   = $emailRepo->getBody($listingId, $emailType);
                        $revisionRepo->recordChanged(
                            $listingId,
                            [$key => $current],
                            [$key => $content],
                            $adminId
                        );
                        $emailRepo->saveBodyStrict($listingId, $emailType, $content);
                        $savedListing++;
                    } else {
                        $current = $settingsRepo->getTemplateColumn($listingId, $key);
                        $revisionRepo->recordChanged(
                            $listingId,
                            [$key => $current],
                            [$key => $content],
                            $adminId
                        );
                        $settingsRepo->saveTemplateColumnStrict($listingId, $key, $content);
                        $savedListing++;
                    }
                }
                // Per-listing/email keys with no listing selected are silently skipped.
            }
            // Checked before committing: a picked file missing from the saved texts
            // means the preview is incomplete, and nothing may be saved from it.
            if (array_diff_key($selected, $found) !== []) {
                throw new \UnexpectedValueException('A picked file is missing from the saved preview.');
            }
            $db->commit();
        } catch (\Throwable $e) {
            // Any failure, not only a database one, so a save never stays half done
            // with its transaction open.
            if ($db->pdo()->inTransaction()) {
                $db->rollBack();
            }
            if ($e instanceof \UnexpectedValueException || $e instanceof \JsonException) {
                // An incomplete or damaged preview can't be used again.
                $this->removeTplRescueFiles((string) $session->get('lstr_tpl_rescue_handle'));
                $session->remove('lstr_tpl_rescue_handle');
                $session->set('lstr_flash_error', 'Nothing was imported, because the saved preview is incomplete or damaged. Upload the ZIP again.');
                return Response::redirect($b . '/admin/import/fanatically/templates');
            }
            $session->set('lstr_flash_error', 'Nothing was imported, because saving the templates failed: ' . $e->getMessage());
            return Response::redirect($b . '/admin/import/fanatically/templates/preview');
        }

        $changedNote = $changedSincePreview === [] ? '' : sprintf(
            '%d template%s couldn\'t be imported because Luster\'s import rules changed since you uploaded the ZIP: %s. Upload the ZIP again to see the current preview.',
            count($changedSincePreview),
            count($changedSincePreview) === 1 ? '' : 's',
            $this->tplRescueNameList($changedSincePreview),
        );

        $totalSaved = $savedCollective + $savedListing;
        if ($totalSaved === 0) {
            $session->set('lstr_flash_error', $changedNote !== ''
                ? $changedNote
                : 'No templates were applied. Select a listing for per-listing and email templates.');
            return Response::redirect($b . '/admin/import/fanatically/templates/preview');
        }
        if ($changedNote !== '') {
            $session->set('lstr_flash_error', $changedNote);
        }

        // Clean up the saved preview on success.
        $this->removeTplRescueFiles((string) $session->get('lstr_tpl_rescue_handle'));
        $session->remove('lstr_tpl_rescue_handle');

        $session->set('lstr_flash_success', $totalSaved . ' template' . ($totalSaved === 1 ? '' : 's') . ' imported successfully.');

        // Redirect to where the templates actually landed.
        if ($savedListing > 0 && $listingId > 0) {
            $target = $b . '/admin/listings/' . $listingId . '/edit#tab-templates';
        } elseif ($savedCollective > 0) {
            $target = $b . '/admin/collective/templates';
        } else {
            $target = $b . '/admin/import/fanatically/templates';
        }

        return Response::redirect($target);
    }

    // -------------------------------------------------------------------------
    // Template rescue helpers
    // -------------------------------------------------------------------------

    /**
     * Loads and validates the template rescue preview (its rows, not the file texts)
     * from the session-bound cache file.
     *
     * Returns [payload_array, null] on success, or [null, error_string] on failure.
     *
     * @return array{0: array<string,mixed>|null, 1: string|null}
     */
    private function loadTplRescuePayload(\Luster\Core\Session $session): array
    {
        $handle = $session->get('lstr_tpl_rescue_handle');
        if (!is_string($handle) || !preg_match('/^[0-9a-f]{32}$/', $handle)) {
            return [null, 'No template rescue session found. Please upload a ZIP file to start.'];
        }

        $cachePath = $this->tplRescueMetaPath($handle);
        if (!is_file($cachePath) || !is_file($this->tplRescueEntriesPath($handle))) {
            $this->removeTplRescueFiles($handle);
            $session->remove('lstr_tpl_rescue_handle');
            return [null, 'Template rescue session has expired. Please upload the ZIP again.'];
        }

        $raw = file_get_contents($cachePath);
        if ($raw === false) {
            return [null, 'Could not read template rescue session file.'];
        }

        try {
            $payload = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [null, 'Template rescue session file is corrupt. Please upload the ZIP again.'];
        }
        unset($raw);

        $adminId = (int) $session->get('lstr_admin_id');
        if (!is_array($payload) || ($payload['admin_id'] ?? -1) !== $adminId) {
            return [null, 'Template rescue session does not belong to the current admin account.'];
        }

        // A preview saved by an older version has no rows: start again.
        if (($payload['created_at'] ?? 0) < time() - 3600 || !is_array($payload['rows'] ?? null)) {
            $this->removeTplRescueFiles($handle);
            $session->remove('lstr_tpl_rescue_handle');
            return [null, 'Template rescue session has expired (over 1 hour old). Please upload the ZIP again.'];
        }

        return [$payload, null];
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

    /**
     * Removes a template rescue session's files. They're only a cache, so a file that
     * can't be removed is noted in the error log and never stops the page.
     */
    private function removeTplRescueFiles(string $handle): void
    {
        if (preg_match('/^[0-9a-f]{32}$/', $handle) !== 1) {
            return;
        }
        foreach ([$this->tplRescueMetaPath($handle), $this->tplRescueEntriesPath($handle)] as $path) {
            if (is_file($path) && !unlink($path)) {
                error_log('[Luster] Template rescue: could not remove ' . basename($path));
            }
        }
    }

    /**
     * One file's row as the preview keeps it: tplRescueRow() without the text (a
     * fingerprint instead), and with only the first few unrecognised tokens, each
     * cut short, plus how many there were. A file can have hundreds, and keeping
     * every one for every file could outgrow what Luster can hold.
     *
     * @param array<string, mixed> $entry
     * @return array<string, mixed>
     */
    private function tplRescuePreviewRow(int $id, array $entry, FanaticallyTemplateTranslator $translator): array
    {
        $row = $this->tplRescueRow($entry, $translator);

        $tokens = (array) $row['unmapped_tokens'];
        $kept   = [];
        foreach (array_slice($tokens, 0, self::TPL_RESCUE_TOKENS_KEPT) as $token) {
            $token  = (string) $token;
            $kept[] = mb_strlen($token) > self::TPL_RESCUE_TOKEN_CHARS
                ? mb_substr($token, 0, self::TPL_RESCUE_TOKEN_CHARS - 3) . '...'
                : $token;
        }

        $row['id']                = $id;
        $row['unmapped_tokens']   = $kept;
        $row['unmapped_count']    = count($tokens);
        $row['translated_sha256'] = hash('sha256', (string) $row['translated_content']);
        unset($row['translated_content']);

        return $row;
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
     * never used where they are, the stylesheet, and collective versions.
     *
     * @param array<string, mixed> $entry  one of ZipTemplateReader::getEntries()
     * @return array<string, mixed>
     */
    private function tplRescueRow(array $entry, FanaticallyTemplateTranslator $translator): array
    {
        $category = (string) ($entry['category'] ?? '');
        $kind     = (string) ($entry['kind'] ?? '');
        $level    = (string) ($entry['level'] ?? '');
        $content  = (string) ($entry['content'] ?? '');
        $state    = (string) ($entry['state'] ?? FanaticallyStockTemplates::UNKNOWN);

        // Stock first: an untouched stylesheet or collective version is still
        // Fanatically's own default, and listed with the others.
        $stock = !empty($entry['known']) && $state === FanaticallyStockTemplates::UNCHANGED;

        $hold = null;
        if (empty($entry['known'])) {
            $hold = (string) ($entry['note'] ?? 'Luster doesn\'t know this file.');
        } elseif (!$stock && $category === 'style') {
            $hold = 'Fanatically\'s stylesheet styles its own class names (fan-...), not Luster\'s (fl-...), so Luster doesn\'t apply it. Download it to copy any styles you want into your site\'s stylesheet.';
        } elseif (!$stock && $level === ZipTemplateReader::LEVEL_COLLECTIVE) {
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
        ];

        if ($hold !== null || $row['stock']) {
            return $row + [
                'translated_content'    => $content,
                'unmapped_tokens'       => [],
                'contains_php'          => false,
                'unsupported_structure' => false,
                'target_template_key'   => null,
                'importable'            => false,
                'manual_only_reason'    => $hold,
                'key_scope'             => null,
            ];
        }

        $result = $translator->translate(
            ($category === 'email' ? 'templates/email/' : 'templates/display/') . $kind,
            $category,
            $content
        );

        return $row + [
            'translated_content'    => $result->translatedContent,
            'unmapped_tokens'       => $result->unmappedTokens,
            'contains_php'          => $result->containsPhp,
            'unsupported_structure' => $result->unsupportedStructure,
            'target_template_key'   => $result->targetTemplateKey,
            'importable'            => $result->importable,
            'manual_only_reason'    => $result->manualOnlyReason,
            'key_scope'             => $result->importable ? $this->getTemplateKeyScope($result->targetTemplateKey) : null,
        ];
    }

    /**
     * Returns the natural storage scope for a Luster template key.
     *
     * 'collective' — goes to SiteSettingsRepo (collective/site-wide)
     * 'listing'    — goes to ListingSettingsRepo or EmailTemplateRepo (per-listing)
     */
    private function getTemplateKeyScope(?string $key): string
    {
        if ($key === null) {
            return 'listing';
        }
        return in_array($key, self::COLLECTIVE_SCOPE_KEYS, true) ? 'collective' : 'listing';
    }
}
