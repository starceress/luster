<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Link checker admin page. Scans affiliate and joined-listing URLs for dead links
 and redirects, displaying results across Active, Moved Links, and Dead Links
 tabs. Moved Links offers one-click "Update URL" to apply the redirect target.
 Runs checks via the LinkChecker service with SSRF protection from
 NetworkAddressGuard. Also supports per-listing member URL checking with
 paginated summary and detail views.
*/

declare(strict_types=1);

namespace Luster\Controllers\Admin;

use Luster\Core\Application;
use Luster\Core\LinkChecker;
use Luster\Core\Request;
use Luster\Core\Response;
use Luster\Core\TflLookupService;
use Luster\Repositories\ActivityRepo;
use Luster\Repositories\AffiliateRepo;
use Luster\Repositories\JoinedListingRepo;
use Luster\Repositories\ListingLifecycleRepo;
use Luster\Repositories\ListingRepo;
use Luster\Repositories\MemberLinkCheckRepo;
use Luster\Repositories\MemberRepo;
use Luster\Repositories\SiteSettingsRepo;
use Luster\Support\AutoLinkCheck;
use Luster\Support\AutoLinkCheckState;
use Luster\Support\ReciprocalUrl;

/**
 * Admin link checker — scans affiliate, joined-listing, and member URLs for dead links
 * and permanent redirects.
 *
 * The index page shows three tabs: Active (all entries with link status), Moved Links
 * (one-click "Update URL" applies the detected redirect target), and Dead Links (entries
 * that returned 4xx/5xx or timed out). Per-listing member URL checking is also supported:
 * an admin first syncs member URLs into lstr_member_link_checks via scanMembers(), then
 * individual rows can be checked with checkMember() and redirect URLs applied with
 * applyRedirectMember(). All live checks use LinkChecker with SSRF protection from
 * NetworkAddressGuard. Display settings (per-page count, default sort) are stored in
 * config/app.php. Cron-based automatic checking is gated behind a shared-secret token
 * stored in lstr_site_settings.
 */
final class LinkCheckerController extends AdminController
{
    /** Skipped members named by the Scan form and the All Listings view; the rest are counted. */
    private const SCAN_SKIPS_SHOWN = 5;

    /**
     * Each Link Checker form action and the page it comes back to. The JSON calls
     * (check-affiliate, tfl-lookup-joined and the like) aren't here: their scripts read
     * the error themselves.
     */
    private const FORM_PAGES = [
        '/admin/link-checker/apply-affiliate-redirect' => '/admin/link-checker',
        '/admin/link-checker/apply-joined-redirect'    => '/admin/link-checker',
        '/admin/link-checker/apply-tfl-url-joined'     => '/admin/link-checker',
        '/admin/link-checker/apply-member-redirect'    => '/admin/link-checker',
        '/admin/link-checker/reset-affiliates'         => '/admin/link-checker',
        '/admin/link-checker/reset-joined'             => '/admin/link-checker',
        '/admin/link-checker/reset-members'            => '/admin/link-checker',
        '/admin/link-checker/scan-members'             => '/admin/link-checker',
        '/admin/link-checker/reset-all'                => '/admin/link-checker/settings',
        '/admin/link-checker/settings'                 => '/admin/link-checker/settings',
        '/admin/link-checker/save-cron-settings'       => '/admin/link-checker/settings',
    ];

    // -----------------------------------------------------------------------
    // Index — summary page with affiliate + joined tables
    // -----------------------------------------------------------------------

    /**
     * Renders the Link Checker index page with all affiliates, joined listings, and
     * (optionally) member URL rows.
     *
     * When a listing_id query parameter is present and positive, loads member link
     * check rows for that specific listing. When listing_id is absent (null), loads
     * aggregate member stats across all listings. When listing_id=0 (Collective), the
     * member section remains empty. Supports server-side sorting and status filtering
     * on all three tables.
     */
    public function index(Request $request): Response
    {
        $session = $this->app->getSession();
        $success = (string) $session->get('lstr_flash_success', '');
        $error   = (string) $session->get('lstr_flash_error',   '');
        // Members the last Scan skipped (scanSkipSummary()), shown until dismissed.
        $scanSkips = $session->get('lstr_flash_link_skips');
        $session->remove('lstr_flash_success');
        $session->remove('lstr_flash_error');
        $session->remove('lstr_flash_link_skips');

        $config      = $this->app->getConfig();
        $perPage     = max(5, min(100, (int) ($config->get('lc_per_page', 10) ?? 10)));
        $defaultSort = (string) ($config->get('lc_default_sort', 'name') ?? 'name');
        if (!in_array($defaultSort, ['name', 'link_status'], true)) { $defaultSort = 'name'; }

        $db         = $this->app->getDatabase();
        $affRepo    = new AffiliateRepo($db);
        $joinedRepo = new JoinedListingRepo($db);

        $listingIdRaw  = (string) $request->query('listing_id', '');
        $listingFilter = ($listingIdRaw !== '' && ctype_digit($listingIdRaw)) ? (int) $listingIdRaw : null;

        $affPage    = max(1, (int) ($request->query('aff_page',    1) ?: 1));
        $joinedPage = max(1, (int) ($request->query('joined_page', 1) ?: 1));
        $memPage    = max(1, (int) ($request->query('mem_page',    1) ?: 1));
        $memSumPage = max(1, (int) ($request->query('mem_sum_page', 1) ?: 1));

        $memSumSortAllowed = ['id', 'listing', 'last_checked'];
        $memSumSortParam   = trim((string) $request->query('mem_sum_sort', 'id'));
        $memSumDirParam    = strtolower(trim((string) $request->query('mem_sum_dir', 'asc')));
        if (!in_array($memSumSortParam, $memSumSortAllowed, true)) { $memSumSortParam = 'id'; }
        if (!in_array($memSumDirParam, ['asc', 'desc'], true)) { $memSumDirParam = 'asc'; }

        $statusValues = ['ok', 'redirect', 'dead', 'unchecked', 'no_url'];
        $statusParam  = trim((string) $request->query('status', ''));
        if (!in_array($statusParam, $statusValues, true)) { $statusParam = ''; }

        $listedFilterParam     = trim((string) $request->query('listed_filter', ''));
        if (!in_array($listedFilterParam, ['listed', 'not_listed'], true)) { $listedFilterParam = ''; }

        $reciprocalFilterParam = trim((string) $request->query('aff_reciprocal_filter', ''));
        if (!in_array($reciprocalFilterParam, ['found', 'missing'], true)) { $reciprocalFilterParam = ''; }

        $searchParam = trim((string) $request->query('search', ''));

        $affListingSub  = self::affiliateListingSubject((string) $config->get('enth_table_prefix', ''));
        $affSortAllowed = ['name' => 'name', 'listing' => $affListingSub, 'link_status' => 'link_status', 'reciprocal' => 'reciprocal_status', 'last_checked' => 'link_checked_at'];
        $affSortParam   = trim((string) $request->query('aff_sort', $defaultSort));
        $affDirParam    = strtolower(trim((string) $request->query('aff_dir', 'asc')));
        if (!isset($affSortAllowed[$affSortParam])) { $affSortParam = $defaultSort; }
        if (!in_array($affDirParam, ['asc', 'desc'], true)) { $affDirParam = 'asc'; }
        $affSortCol = $affSortAllowed[$affSortParam];
        $affSortDir = $affDirParam === 'desc' ? 'DESC' : 'ASC';
        $affOrderBy = $affSortCol . ' ' . $affSortDir . ($affSortCol !== 'name' ? ', name ASC' : '');

        $joinedSortAllowed = ['name' => 'name', 'link_status' => 'link_status', 'last_checked' => 'link_checked_at'];
        $joinedSortParam   = trim((string) $request->query('joined_sort', $defaultSort));
        $joinedDirParam    = strtolower(trim((string) $request->query('joined_dir', 'asc')));
        if (!isset($joinedSortAllowed[$joinedSortParam])) { $joinedSortParam = $defaultSort; }
        if (!in_array($joinedDirParam, ['asc', 'desc'], true)) { $joinedDirParam = 'asc'; }
        $joinedSortCol = $joinedSortAllowed[$joinedSortParam];
        $joinedSortDir = $joinedDirParam === 'desc' ? 'DESC' : 'ASC';
        $joinedOrderBy = $joinedSortCol . ' ' . $joinedSortDir . ($joinedSortCol !== 'name' ? ', name ASC' : '');

        $memSortAllowed = [
            'member_name'     => 'member_name',
            'member_url'      => 'member_url',
            'link_status'     => 'link_status',
            'link_checked_at' => 'link_checked_at',
        ];
        $memSortParam = trim((string) $request->query('mem_sort', 'member_name'));
        $memDirParam  = strtolower(trim((string) $request->query('mem_dir', 'asc')));
        if (!isset($memSortAllowed[$memSortParam])) { $memSortParam = 'member_name'; }
        if (!in_array($memDirParam, ['asc', 'desc'], true)) { $memDirParam = 'asc'; }
        $memSortCol = $memSortAllowed[$memSortParam];
        $memSortDir = $memDirParam;

        $statusArg    = $statusParam !== '' ? $statusParam : null;
        $searchArg    = $searchParam !== '' ? $searchParam : null;
        $affResult    = $affRepo->paginateForLinkCheck($listingFilter, $perPage, $affPage, $affOrderBy, $statusArg, $searchArg, $reciprocalFilterParam !== '' ? $reciprocalFilterParam : null);
        $joinedResult = $joinedRepo->paginateForLinkCheck($perPage, $joinedPage, $joinedOrderBy, $statusArg, $searchArg, $listedFilterParam !== '' ? $listedFilterParam : null);

        $listingRepo  = new ListingRepo($db, $config);
        $allListings  = $listingRepo->getAll();

        $memRepo      = new MemberLinkCheckRepo($db, $config);
        $memItems        = [];
        $memTotal        = 0;
        $memStats        = ['ok' => 0, 'dead' => 0, 'redirect' => 0, 'unchecked' => 0, 'no_url' => 0];
        $backlinkStats   = ['found' => 0, 'missing' => 0, 'unchecked' => 0];
        $movedMembers    = [];
        $deadMembers     = [];
        $memListing      = null;
        $memSummary      = [];
        $listedStats     = ['listed' => 0, 'not_found' => 0, 'unchecked' => 0];

        // Pre-fetch member summary for sorting the overview table by last_checked
        $memSummaryAll = $memRepo->getPerListingSummary();

        // Sort the listing overview table
        if ($memSumSortParam === 'listing') {
            usort($allListings, static fn($a, $b) =>
                strcasecmp($a->subject ?: $a->title, $b->subject ?: $b->title)
            );
            if ($memSumDirParam === 'desc') { $allListings = array_reverse($allListings); }
        } elseif ($memSumSortParam === 'last_checked') {
            usort($allListings, static function ($a, $b) use ($memSummaryAll) {
                $aDate = $memSummaryAll[$a->id]['last_checked'] ?? null;
                $bDate = $memSummaryAll[$b->id]['last_checked'] ?? null;
                if ($aDate === null && $bDate === null) { return 0; }
                if ($aDate === null) { return 1; }
                if ($bDate === null) { return -1; }
                return strcmp($aDate, $bDate);
            });
            if ($memSumDirParam === 'desc') { $allListings = array_reverse($allListings); }
        } else {
            usort($allListings, static fn($a, $b) => $a->id <=> $b->id);
            if ($memSumDirParam === 'desc') { $allListings = array_reverse($allListings); }
        }

        $memSumTotal      = count($allListings);
        $memSumTotalPages = max(1, (int) ceil($memSumTotal / $perPage));
        $memSumPage       = min($memSumPage, $memSumTotalPages);
        $memSumOffset     = ($memSumPage - 1) * $perPage;
        $memSumListings   = array_slice($allListings, $memSumOffset, $perPage);
        $lcLifecycleMap   = (new ListingLifecycleRepo($db))
            ->getMapForListings(array_map(static fn($fl) => $fl->id, $memSumListings));

        if ($listingFilter !== null && $listingFilter > 0) {
            $memListing    = $listingRepo->getById($listingFilter);
            $memResult     = $memRepo->paginate(
                $listingFilter,
                $statusParam,
                $searchParam,
                $memSortCol,
                $memSortDir,
                $perPage,
                $memPage,
            );
            $memItems      = $memResult['items'];
            $memTotal      = $memResult['total'];
            $memStats      = $memRepo->getLinkStats($listingFilter);
            $backlinkStats = $memRepo->getBacklinkStats($listingFilter);
            $movedMembers  = $memRepo->getByLinkStatus('redirect', $listingFilter);
            $deadMembers   = $memRepo->getByLinkStatus('dead', $listingFilter);
        } elseif ($listingFilter === null) {
            $memStats      = $memRepo->getLinkStatsAll();
            $backlinkStats = $memRepo->getBacklinkStatsAll();
            $memSummary    = $memSummaryAll;
            $memTotal      = array_sum($memStats);
            $movedMembers  = $memRepo->getByLinkStatusAll('redirect');
            $deadMembers   = $memRepo->getByLinkStatusAll('dead');
        }
        // listing_id=0 (Collective) has no member table — $mem* defaults stay empty
        $listedStats = $joinedRepo->getListedStats();

        return $this->adminLayout(
            'admin/link-checker/index.php',
            'Link Checker',
            'link-checker',
            [
                // Each action form sends this back, so the action returns to this page.
                'return_to'          => self::currentQuery($request),
                'affiliates'         => $affResult['items'],
                'joined'             => $joinedResult['items'],
                'aff_total'          => $affResult['total'],
                'joined_total'       => $joinedResult['total'],
                'aff_page'           => $affPage,
                'joined_page'        => $joinedPage,
                'aff_total_pages'    => max(1, (int) ceil($affResult['total'] / $perPage)),
                'joined_total_pages' => max(1, (int) ceil($joinedResult['total'] / $perPage)),
                'aff_stats'             => $affRepo->getLinkStats($listingFilter),
                'aff_reciprocal_stats'  => $affRepo->getReciprocalStats($listingFilter),
                'aff_reciprocal_filter' => $reciprocalFilterParam,
                'joined_stats'          => $joinedRepo->getLinkStats(),
                'backlink_stats'     => $backlinkStats,
                'listed_stats'       => $listedStats,
                'aff_scope_counts'   => $affRepo->getScopeCounts(),
                'moved_affiliates'   => $affRepo->getByLinkStatus('redirect', $listingFilter),
                'moved_joined'       => $joinedRepo->getByLinkStatus('redirect'),
                'dead_affiliates'    => $affRepo->getByLinkStatus('dead', $listingFilter),
                'dead_joined'        => $joinedRepo->getByLinkStatus('dead'),
                'members'            => $memItems,
                'mem_total'          => $memTotal,
                'mem_page'           => $memPage,
                'mem_total_pages'    => max(1, (int) ceil($memTotal / $perPage)),
                'mem_stats'          => $memStats,
                'moved_members'      => $movedMembers,
                'dead_members'       => $deadMembers,
                'mem_sort'           => $memSortParam,
                'mem_dir'            => $memDirParam,
                'mem_listing'        => $memListing,
                'mem_summary'        => $memSummary,
                'owner_url'          => $this->resolveReciprocalUrl(),
                'owner_name'         => trim((string) ($this->app->getConfig()->get('owner_name', '') ?? '')),
                'listings'           => $allListings,
                'mem_sum_listings'   => $memSumListings,
                'lifecycle_map'      => $lcLifecycleMap,
                'mem_sum_page'       => $memSumPage,
                'mem_sum_total'      => $memSumTotal,
                'mem_sum_total_pages'=> $memSumTotalPages,
                'mem_sum_sort'       => $memSumSortParam,
                'mem_sum_dir'        => $memSumDirParam,
                'listing_id_filter'  => $listingFilter,
                'status'             => $statusParam,
                'listed_filter'      => $listedFilterParam,
                'search'             => $searchParam,
                'aff_sort'           => $affSortParam,
                'aff_dir'            => $affDirParam,
                'joined_sort'        => $joinedSortParam,
                'joined_dir'         => $joinedDirParam,
                'lc_per_page'        => $perPage,
                'success'            => $success,
                'error'              => $error,
                'scan_skips'         => is_array($scanSkips) ? $scanSkips : null,
            ],
        );
    }

    // -----------------------------------------------------------------------
    // Settings — GET shows page, POST saves display settings
    // -----------------------------------------------------------------------

    /**
     * Renders the Link Checker Settings page and processes its form.
     *
     * On GET: loads current display settings (per-page count, default sort column)
     * from config, generates or reads the auto-check cron token from lstr_site_settings,
     * and renders the settings form with the cron URL pre-built.
     * On POST: validates the submitted options, writes them to config/app.php via
     * writeConfig(), then redirects back. A "Reset to defaults" button restores
     * per-page=10 and default-sort=name without touching cron settings.
     */
    public function settings(Request $request): Response
    {
        $config  = $this->app->getConfig();
        $session = $this->app->getSession();

        $success = (string) $session->get('lstr_flash_success', '');
        $error   = (string) $session->get('lstr_flash_error',   '');
        $session->remove('lstr_flash_success');
        $session->remove('lstr_flash_error');

        if ($request->isPost()) {
            if (!$this->validCsrf($request)) {
                $session->set('lstr_flash_error', 'Invalid security token.');
                return Response::redirect($this->adminUrl('/admin/link-checker/settings'));
            }

            if ($request->post('reset_defaults') === '1') {
                $defaultSort = 'name';
                $perPage     = 10;
            } else {
                $defaultSort = (string) $request->post('lc_default_sort', 'name');
                if (!in_array($defaultSort, ['name', 'link_status'], true)) { $defaultSort = 'name'; }
                $perPage = max(5, min(100, (int) $request->post('lc_per_page', 10)));
            }

            $updated = $config->all();
            $updated['lc_default_sort'] = $defaultSort;
            $updated['lc_per_page']     = $perPage;
            // The box shows the Website Public URL until something else is saved. Saving
            // it unchanged stores nothing, so it keeps following that URL if it changes.
            // toSave() compares before httpsify(), so an http:// site still counts as unchanged.
            $reciprocal = ReciprocalUrl::toSave($request->post('reciprocal_url', ''), $config);
            $updated['reciprocal_url']  = $reciprocal === '' ? '' : self::httpsify($reciprocal);
            $this->writeConfig($updated);

            $msg = $request->post('reset_defaults') === '1' ? 'Settings reset to defaults.' : 'Link Checker settings saved.';
            $session->set('lstr_flash_success', $msg);
            return Response::redirect($this->adminUrl('/admin/link-checker/settings'));
        }

        $db           = $this->app->getDatabase();
        $settingsRepo = new SiteSettingsRepo($db);
        $cronEnabled  = ($settingsRepo->get('auto_link_check_enabled', '0') ?? '0') === '1';
        $cronToken    = (string) ($settingsRepo->get('auto_link_check_token', '') ?? '');
        $cronLastRun  = (string) ($settingsRepo->get('auto_link_check_last_run', '') ?? '');
        // A run part-way: the card shows how far it's got instead of "Due now".
        $cronRun      = AutoLinkCheckState::parse($settingsRepo->get(AutoLinkCheck::STATE_KEY));
        if ($cronToken === '') {
            $cronToken = bin2hex(random_bytes(16));
            $settingsRepo->set('auto_link_check_token', $cronToken);
        }
        $cronUrl = rtrim((string) $config->get('app_url', ''), '/') . '/cron/link-check.php?token=' . urlencode($cronToken);

        return $this->adminLayout(
            'admin/link-checker/settings.php',
            'Link Checker Settings',
            'link-checker',
            [
                'lc_default_sort' => (string) ($config->get('lc_default_sort', 'name') ?? 'name'),
                'lc_per_page'     => max(5, min(100, (int) ($config->get('lc_per_page', 10) ?? 10))),
                'reciprocal_url'  => (string) ($config->get('reciprocal_url', '') ?? ''),
                // What the check uses while no Reciprocal URL is saved: the Website Public URL.
                'reciprocal_default' => ReciprocalUrl::fallback($config),
                'cron_enabled'    => $cronEnabled,
                'cron_token'      => $cronToken,
                'cron_last_run'   => $cronLastRun,
                'cron_run'        => $cronRun,
                'cron_url'        => $cronUrl,
                'success'         => $success,
                'error'           => $error,
                // Reset All sends this back, so it returns to this page.
                'return_to'       => self::currentQuery($request),
            ],
            '',
            [$this->crumb('Link Checker', $this->adminUrl('/admin/link-checker'))],
        );
    }

    // -----------------------------------------------------------------------
    // Save auto link-check cron settings
    // -----------------------------------------------------------------------

    /**
     * Saves the automatic link-check cron configuration to lstr_site_settings.
     *
     * Toggles the enabled flag and, when the "Regenerate token" checkbox is
     * ticked, generates a fresh shared-secret token (the old one becomes invalid
     * immediately). If no token exists yet, one is created on first save.
     * Logs the change to lstr_activity_log.
     */
    public function saveCronSettings(Request $request): Response
    {
        if (!$this->validCsrf($request)) {
            $this->app->getSession()->set('lstr_flash_error', 'Invalid security token.');
            return Response::redirect($this->adminUrl('/admin/link-checker/settings'));
        }

        $settings = new SiteSettingsRepo($this->app->getDatabase());
        $enabled  = $request->post('auto_link_check_enabled') === '1' ? '1' : '0';
        $settings->set('auto_link_check_enabled', $enabled);

        if ($request->post('regenerate_token') === '1') {
            $settings->set('auto_link_check_token', bin2hex(random_bytes(16)));
        } elseif (($settings->get('auto_link_check_token') ?? '') === '') {
            $settings->set('auto_link_check_token', bin2hex(random_bytes(16)));
        }

        $this->app->getSession()->set('lstr_flash_success', 'Auto-check settings saved.');

        (new ActivityRepo($this->app->getDatabase()))->log(
            (int) $this->app->getSession()->get('lstr_admin_id', 0) ?: null,
            'link-checker',
            'Updated auto link check settings',
            $request->ip(),
        );

        return Response::redirect($this->adminUrl('/admin/link-checker/settings'));
    }

    // -----------------------------------------------------------------------
    // AJAX — return all IDs for a panel (used by "Check All" to span pages)
    // -----------------------------------------------------------------------

    /**
     * Returns a JSON array of every record ID for the requested panel.
     *
     * Used by the "Check All" button to collect IDs across all pages in one
     * request before dispatching per-row check calls. The panel= query parameter
     * selects which table to query: 'affiliates', 'joined', or 'members'.
     * For members, listing_id= must be present and positive; listing_id=0 or
     * absent returns an empty array (Collective has no member table).
     */
    public function allIds(Request $request): Response
    {
        $panel = (string) ($request->query('panel', '') ?? '');
        $db    = $this->app->getDatabase();
        $ids   = [];

        if ($panel === 'affiliates') {
            $listingIdRaw  = (string) $request->query('listing_id', '');
            $listingFilter = ($listingIdRaw !== '' && ctype_digit($listingIdRaw)) ? (int) $listingIdRaw : null;
            $ids = array_map(
                static fn($a) => $a->id,
                (new AffiliateRepo($db))->getAllForLinkCheck($listingFilter),
            );
        } elseif ($panel === 'joined') {
            $ids = array_map(
                static fn($j) => $j->id,
                (new JoinedListingRepo($db))->getAllForLinkCheck(),
            );
        } elseif ($panel === 'members') {
            $listingIdRaw = (string) $request->query('listing_id', '');
            $listingId    = ($listingIdRaw !== '' && ctype_digit($listingIdRaw)) ? (int) $listingIdRaw : -1;
            $memRepo      = new MemberLinkCheckRepo($db, $this->app->getConfig());
            if ($listingId > 0) {
                $ids = $memRepo->getAllIds($listingId);
            } elseif ($listingIdRaw === '') {
                $ids = $memRepo->getAllIdsAll();
            }
            // listing_id=0 (Collective) has no member table — $ids stays empty
        } elseif ($panel === 'backlinks') {
            $listingIdRaw = (string) $request->query('listing_id', '');
            $listingId    = ($listingIdRaw !== '' && ctype_digit($listingIdRaw)) ? (int) $listingIdRaw : -1;
            $memRepo      = new MemberLinkCheckRepo($db, $this->app->getConfig());
            if ($listingId > 0) {
                $ids = $memRepo->getAllBacklinkIds($listingId);
            } elseif ($listingIdRaw === '') {
                $ids = $memRepo->getAllBacklinkIdsAll();
            }
        } elseif ($panel === 'listed') {
            $ids = array_map(
                static fn($j) => $j->id,
                (new JoinedListingRepo($db))->getAllForListedCheck(),
            );
        }

        return Response::json(array_values($ids));
    }

    // -----------------------------------------------------------------------
    // AJAX — check a single affiliate
    // -----------------------------------------------------------------------

    /**
     * Checks the URL of a single affiliate and updates its link and reciprocal status.
     *
     * Performs a live HTTP check via LinkChecker::check(), stores the result in
     * lstr_affiliates, then — unless the link is dead — performs a reciprocal
     * check via LinkChecker::checkReciprocalDeep() and stores that result too.
     * Returns JSON with the new statuses and a human-readable checked_at timestamp.
     * Returns 503 if the cURL extension is not available.
     */
    public function checkAffiliate(Request $request): Response
    {
        if (!$this->validCsrf($request)) {
            return Response::json(['error' => 'Invalid CSRF token'], 403);
        }
        if (!function_exists('curl_init')) {
            return Response::json(['error' => 'The link checker requires the PHP cURL extension. Enable cURL on your server and try again.'], 503);
        }

        $id      = (int) ($request->post('id') ?? 0);
        $db      = $this->app->getDatabase();
        $repo    = new AffiliateRepo($db);
        $aff     = $repo->getById($id);

        if ($aff === null) {
            return Response::json(['error' => 'Not found'], 404);
        }

        $result = LinkChecker::check($aff->url);
        $repo->updateLinkStatus($id, $result['status'], $result['redirect_url']);

        $reciprocalStatus = 'unchecked';
        if ($result['status'] !== 'dead') {
            // A listing's affiliate may link to that listing instead (ReciprocalUrl).
            $listingAddresses = ReciprocalUrl::listingAddresses($aff->listingId, new ListingRepo($db, $this->app->getConfig()));
            $reciprocalStatus = LinkChecker::checkReciprocalDeep($aff->url, $this->resolveReciprocalUrl(), null, $listingAddresses);
            $repo->updateReciprocalStatus($id, $reciprocalStatus);
        }

        return Response::json([
            'link_status'       => $result['status'],
            'http_code'         => $result['http_code'],
            'redirect_url'      => $result['redirect_url'],
            'reciprocal_status' => $reciprocalStatus,
            'content_flags'     => $result['content_flags'],
            'checked_at'        => date($this->dateFormat()),
        ]);
    }

    // -----------------------------------------------------------------------
    // AJAX — check a single joined listing
    // -----------------------------------------------------------------------

    /**
     * Checks the URL of a single joined listing and updates its link status.
     *
     * Performs a live HTTP check via LinkChecker::check() and stores the result
     * in lstr_joined. Does not perform a reciprocal check (joined listings are
     * external sites, not affiliates). Returns JSON with the new status and a
     * checked_at timestamp. Returns 503 if cURL is unavailable.
     */
    public function checkJoined(Request $request): Response
    {
        if (!$this->validCsrf($request)) {
            return Response::json(['error' => 'Invalid CSRF token'], 403);
        }
        if (!function_exists('curl_init')) {
            return Response::json(['error' => 'The link checker requires the PHP cURL extension. Enable cURL on your server and try again.'], 503);
        }

        $id     = (int) ($request->post('id') ?? 0);
        $db     = $this->app->getDatabase();
        $repo   = new JoinedListingRepo($db);
        $item   = $repo->getById($id);

        if ($item === null) {
            return Response::json(['error' => 'Not found'], 404);
        }

        $result = LinkChecker::check($item->url);
        $repo->updateLinkStatus($id, $result['status'], $result['redirect_url']);

        $ownerName = trim((string) ($this->app->getConfig()->get('owner_name', '') ?? ''));
        if ($result['status'] !== 'dead' && $item->url !== '' && $ownerName !== '') {
            $listed = LinkChecker::checkOwnerListed($item->url, $ownerName);
            $repo->updateListedStatus($id, $listed['status'], $listed['members_url']);
        } else {
            $listed = ['status' => 'unchecked', 'members_url' => null, 'heuristic' => false];
            $repo->updateListedStatus($id, 'unchecked', null);
        }

        return Response::json([
            'link_status'   => $result['status'],
            'http_code'     => $result['http_code'],
            'redirect_url'  => $result['redirect_url'],
            'content_flags' => $result['content_flags'],
            'listed_status' => $listed['status'],
            'members_url'   => $listed['members_url'],
            'heuristic'     => $listed['heuristic'] ?? false,
            'checked_at'    => date($this->dateFormat()),
        ]);
    }

    // -----------------------------------------------------------------------
    // Apply stored redirect URL to an affiliate record
    // -----------------------------------------------------------------------

    /**
     * Replaces an affiliate's current URL with the redirect target detected during the last check.
     *
     * Delegates to AffiliateRepo::applyRedirectUrl(), which copies the stored
     * redirect_url value into the url column and clears link_status back to
     * 'unchecked' so the admin can re-check the new URL. Logs the change.
     * Returns a flash error if the record is missing or not in redirect state.
     */
    public function applyRedirectAffiliate(Request $request): Response
    {
        if (!$this->validCsrf($request)) {
            $this->app->getSession()->set('lstr_flash_error', 'Invalid security token.');
            return $this->backToPage($request, '/admin/link-checker');
        }

        $id   = (int) ($request->post('id') ?? 0);
        $repo = new AffiliateRepo($this->app->getDatabase());

        if ($id <= 0 || !$repo->applyRedirectUrl($id)) {
            $this->app->getSession()->set('lstr_flash_error', 'Could not update URL — record not found or not in redirect state.');
            return $this->backToPage($request, '/admin/link-checker');
        }

        $this->app->getSession()->set('lstr_flash_success', 'Affiliate URL updated to redirect target and queued for re-check.');

        (new ActivityRepo($this->app->getDatabase()))->log(
            (int) $this->app->getSession()->get('lstr_admin_id', 0) ?: null,
            'link-checker',
            "Applied redirect URL to affiliate #{$id}",
            $request->ip(),
        );

        return $this->backToPage($request, '/admin/link-checker');
    }

    // -----------------------------------------------------------------------
    // Apply stored redirect URL to a joined listing record
    // -----------------------------------------------------------------------

    /**
     * Replaces a joined listing's current URL with the redirect target detected during the last check.
     *
     * Delegates to JoinedListingRepo::applyRedirectUrl(), which copies the stored
     * redirect_url value into the url column and clears link_status back to
     * 'unchecked'. Logs the change. Returns a flash error if the record is missing
     * or not in redirect state.
     */
    public function applyRedirectJoined(Request $request): Response
    {
        if (!$this->validCsrf($request)) {
            $this->app->getSession()->set('lstr_flash_error', 'Invalid security token.');
            return $this->backToPage($request, '/admin/link-checker');
        }

        $id   = (int) ($request->post('id') ?? 0);
        $repo = new JoinedListingRepo($this->app->getDatabase());

        if ($id <= 0 || !$repo->applyRedirectUrl($id)) {
            $this->app->getSession()->set('lstr_flash_error', 'Could not update URL — record not found or not in redirect state.');
            return $this->backToPage($request, '/admin/link-checker');
        }

        $this->app->getSession()->set('lstr_flash_success', 'Joined listing URL updated to redirect target and queued for re-check.');

        (new ActivityRepo($this->app->getDatabase()))->log(
            (int) $this->app->getSession()->get('lstr_admin_id', 0) ?: null,
            'link-checker',
            "Applied redirect URL to joined listing #{$id}",
            $request->ip(),
        );

        return $this->backToPage($request, '/admin/link-checker');
    }

    // -----------------------------------------------------------------------
    // TFL/TAFL URL lookup for dead/moved joined listings (AJAX)
    // -----------------------------------------------------------------------

    /**
     * POST /admin/link-checker/tfl-lookup-joined
     *
     * AJAX endpoint — looks up a joined listing's subject on TFL or TAFL and returns
     * the best-match URL along with candidate suggestions. Uses the same
     * TflLookupService cache as the listing-edit page lookup.
     *
     * Expected POST: joined_id (int), network (tfl|tafl)
     * JSON response: url, candidates, error, cache_age  (same shape as /admin/tfl-lookup)
     */
    public function tflLookupJoined(Request $request): Response
    {
        $session = $this->app->getSession();

        if (!$session->get('lstr_admin_id')) {
            return Response::json(['error' => 'Unauthorized.', 'url' => null, 'candidates' => [], 'cache_age' => null], 401);
        }

        if (!$this->validCsrf($request)) {
            return Response::json(['error' => 'Invalid CSRF token', 'url' => null, 'candidates' => [], 'cache_age' => null], 403);
        }

        $joinedId = (int) ($request->post('joined_id') ?? 0);
        $network  = (string) ($request->post('network') ?? '');

        if ($joinedId <= 0) {
            return Response::json(['error' => 'Missing joined listing ID.', 'url' => null, 'candidates' => [], 'cache_age' => null]);
        }

        if (!in_array($network, ['tfl', 'tafl'], true)) {
            return Response::json(['error' => 'Network must be "tfl" or "tafl".', 'url' => null, 'candidates' => [], 'cache_age' => null]);
        }

        $db         = $this->app->getDatabase();
        $joinedRepo = new JoinedListingRepo($db);
        $joined     = $joinedRepo->getById($joinedId);

        if ($joined === null) {
            return Response::json(['error' => 'Joined listing not found.', 'url' => null, 'candidates' => [], 'cache_age' => null]);
        }

        $siteRepo = new SiteSettingsRepo($db);
        $result   = TflLookupService::lookup($joined->name, $network, $siteRepo, $joined->category);

        return Response::json([
            'url'        => $result['url'],
            'candidates' => $result['candidates'],
            'error'      => $result['error'],
            'cache_age'  => $result['cache_age'],
        ]);
    }

    /**
     * POST /admin/link-checker/apply-tfl-url-joined
     *
     * Applies a URL chosen from a TFL/TAFL lookup result to a joined listing.
     * Delegates to JoinedListingRepo::applyCustomUrl(), which sets url to the
     * supplied value and resets link_status to 'unchecked' so the new URL is
     * re-checked on the next run.
     *
     * Expected POST: joined_id (int), url (http/https string), _csrf
     */
    public function applyTflUrlJoined(Request $request): Response
    {
        if (!$this->validCsrf($request)) {
            $this->app->getSession()->set('lstr_flash_error', 'Invalid security token.');
            return $this->backToPage($request, '/admin/link-checker');
        }

        $joinedId = (int) ($request->post('joined_id') ?? 0);
        $url      = trim((string) ($request->post('url') ?? ''));

        if ($joinedId <= 0) {
            $this->app->getSession()->set('lstr_flash_error', 'Missing joined listing ID.');
            return $this->backToPage($request, '/admin/link-checker');
        }

        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        if (!filter_var($url, FILTER_VALIDATE_URL) || !in_array($scheme, ['http', 'https'], true)) {
            $this->app->getSession()->set('lstr_flash_error', 'URL must be a valid http or https address.');
            return $this->backToPage($request, '/admin/link-checker');
        }

        $db         = $this->app->getDatabase();
        $joinedRepo = new JoinedListingRepo($db);

        if (!$joinedRepo->applyCustomUrl($joinedId, $url)) {
            $this->app->getSession()->set('lstr_flash_error', 'Could not update URL — record not found.');
            return $this->backToPage($request, '/admin/link-checker');
        }

        $this->app->getSession()->set('lstr_flash_success', 'Joined listing URL updated and queued for re-check.');

        (new ActivityRepo($db))->log(
            (int) $this->app->getSession()->get('lstr_admin_id', 0) ?: null,
            'link-checker',
            "Applied TFL/TAFL URL to joined listing #{$joinedId}: {$url}",
            $request->ip(),
        );

        return $this->backToPage($request, '/admin/link-checker');
    }

    // -----------------------------------------------------------------------
    // Reset all affiliate link statuses
    // -----------------------------------------------------------------------

    /**
     * Resets the link_status and redirect_url on every affiliate row back to 'unchecked'.
     *
     * Useful when switching domains or after a server migration, so previous
     * stale check results do not persist. Logs the action and sets a flash
     * success message.
     */
    public function resetAffiliates(Request $request): Response
    {
        if (!$this->validCsrf($request)) {
            return $this->backToPage($request, '/admin/link-checker');
        }

        (new AffiliateRepo($this->app->getDatabase()))->resetLinkStatus();

        $this->app->getSession()->set('lstr_flash_success', 'Affiliate link statuses have been reset.');

        (new ActivityRepo($this->app->getDatabase()))->log(
            (int) $this->app->getSession()->get('lstr_admin_id', 0) ?: null,
            'link-checker',
            'Reset all affiliate link statuses',
            $request->ip(),
        );

        return $this->backToPage($request, '/admin/link-checker?tab=affiliates');
    }

    // -----------------------------------------------------------------------
    // Reset all joined listing link statuses
    // -----------------------------------------------------------------------

    /**
     * Resets the link_status and redirect_url on every joined-listing row back to 'unchecked'.
     *
     * Mirrors resetAffiliates() for the joined-listings table. Logs the action
     * and sets a flash success message.
     */
    public function resetJoined(Request $request): Response
    {
        if (!$this->validCsrf($request)) {
            return $this->backToPage($request, '/admin/link-checker');
        }

        (new JoinedListingRepo($this->app->getDatabase()))->resetLinkStatus();

        $this->app->getSession()->set('lstr_flash_success', 'Joined listing link statuses have been reset.');

        (new ActivityRepo($this->app->getDatabase()))->log(
            (int) $this->app->getSession()->get('lstr_admin_id', 0) ?: null,
            'link-checker',
            'Reset all joined-listing link statuses',
            $request->ip(),
        );

        return $this->backToPage($request, '/admin/link-checker?tab=joined');
    }

    // -----------------------------------------------------------------------
    // Sync member URLs for a listing into the check table
    // -----------------------------------------------------------------------

    /**
     * Rebuilds a listing's member snapshot in lstr_member_link_checks (the "Scan" form).
     *
     * MemberLinkCheckRepo::syncFromListing() replaces the listing's rows with every
     * approved member, including ones with no URL (stored as 'no_url'), so earlier check
     * results for the listing are reset. It's all or nothing: if it fails, the earlier
     * rows are kept and the error is flashed. Members it had to skip go in
     * lstr_flash_link_skips for index() to list. Requires a valid listing with a dbprefix.
     */
    public function scanMembers(Request $request): Response
    {
        if (!$this->validCsrf($request)) {
            $this->app->getSession()->set('lstr_flash_error', 'Invalid security token.');
            return $this->backToPage($request, '/admin/link-checker');
        }

        $listingId = (int) ($request->post('listing_id') ?? 0);
        if ($listingId <= 0) {
            $this->app->getSession()->set('lstr_flash_error', 'Please select a listing to scan.');
            return $this->backToPage($request, '/admin/link-checker');
        }

        $db      = $this->app->getDatabase();
        $config  = $this->app->getConfig();
        $listing = (new ListingRepo($db, $config))->getById($listingId);

        if ($listing === null) {
            $this->app->getSession()->set('lstr_flash_error', 'Listing not found.');
            return $this->backToPage($request, '/admin/link-checker');
        }

        if (!(new MemberRepo($db, $config))->hasTable($listing->dbprefix)) {
            $this->app->getSession()->set('lstr_flash_error', 'This listing has no member table, so it can\'t be scanned.');
            return $this->backToPage($request, '/admin/link-checker?listing_id=' . $listingId);
        }

        try {
            $result = (new MemberLinkCheckRepo($db, $config))->syncFromListing($listingId, $listing->dbprefix);
        } catch (\Throwable $e) {
            $this->app->getSession()->set(
                'lstr_flash_error',
                'Scan failed: ' . rtrim($e->getMessage(), '.') . '. Your earlier results for this listing were kept.'
            );
            return $this->backToPage($request, '/admin/link-checker?listing_id=' . $listingId);
        }

        $session = $this->app->getSession();
        $session->set('lstr_flash_success', self::scanFlashMessage($result));
        if ($result['skipped'] !== []) {
            $session->set('lstr_flash_link_skips', self::scanSkipSummary($result));
        }

        (new ActivityRepo($db))->log(
            (int) $session->get('lstr_admin_id', 0) ?: null,
            'link-checker',
            self::scanActivityMessage($result, $listingId),
            $request->ip(),
        );

        return $this->backToPage($request, '/admin/link-checker?listing_id=' . $listingId);
    }

    // -----------------------------------------------------------------------
    // AJAX — sync one listing's member URLs (used by Scan All and per-row Scan)
    // -----------------------------------------------------------------------

    /**
     * AJAX variant of scanMembers() for use by the "Scan All" batch and per-row Scan buttons.
     *
     * Accepts listing_id as a POST field, rebuilds the listing's snapshot via
     * MemberLinkCheckRepo::syncFromListing(), and returns JSON (scanAjaxPayload()) with
     * the synced count, the updated link-status breakdown, and the members it skipped.
     * Returns JSON error responses (404, 422, 500) instead of redirecting; a failed sync
     * leaves the listing's earlier rows as they were.
     */
    public function scanMemberAjax(Request $request): Response
    {
        if (!$this->validCsrf($request)) {
            return Response::json(['error' => 'Invalid CSRF token'], 403);
        }

        $listingId = (int) ($request->post('listing_id') ?? 0);
        if ($listingId <= 0) {
            return Response::json(['error' => 'Invalid listing ID'], 422);
        }

        $db      = $this->app->getDatabase();
        $config  = $this->app->getConfig();
        $listing = (new ListingRepo($db, $config))->getById($listingId);

        if ($listing === null) {
            return Response::json(['error' => 'Listing not found'], 404);
        }

        if (!(new MemberRepo($db, $config))->hasTable($listing->dbprefix)) {
            return Response::json(['error' => 'Listing has no member table (skipped)'], 422);
        }

        try {
            $memRepo = new MemberLinkCheckRepo($db, $config);
            $result  = $memRepo->syncFromListing($listingId, $listing->dbprefix);
            $stats   = $memRepo->getLinkStats($listingId);
        } catch (\Throwable $e) {
            return Response::json(['error' => $e->getMessage()], 500);
        }

        return Response::json(self::scanAjaxPayload($result, $listingId, $listing->subject ?: $listing->title, $stats));
    }

    /**
     * SQL for an affiliate's listing subject, to sort affiliates by listing. The
     * registry is the one ListingRepo reads: `owned`, or enth_fanlistings on the
     * standard enth_ layout.
     */
    private static function affiliateListingSubject(string $enthTablePrefix): string
    {
        [$table, $idCol] = $enthTablePrefix === '' ? ['owned', 'listingid'] : ['enth_fanlistings', 'id'];
        return "(SELECT subject FROM `{$table}` WHERE `{$idCol}` = lstr_affiliates.fanlisting_id)";
    }

    /**
     * The members a scan skipped, cut down to what's shown: how many, the first few,
     * and how many more there are.
     *
     * @param array{synced: int, skipped: list<array{email: string, reason: string}>} $result
     * @return array{count: int, members: list<array{email: string, reason: string}>, more: int}
     */
    private static function scanSkipSummary(array $result): array
    {
        $count = count($result['skipped']);
        return [
            'count'   => $count,
            'members' => array_slice($result['skipped'], 0, self::SCAN_SKIPS_SHOWN),
            'more'    => max(0, $count - self::SCAN_SKIPS_SHOWN),
        ];
    }

    /**
     * The Scan form's success message; the skipped list itself is shown separately.
     *
     * @param array{synced: int, skipped: list<array{email: string, reason: string}>} $result
     */
    private static function scanFlashMessage(array $result): string
    {
        $synced  = $result['synced'];
        $message = "Scan complete: {$synced} member " . ($synced !== 1 ? 'URLs' : 'URL') . ' imported for checking.';

        $skipped = count($result['skipped']);
        if ($skipped > 0) {
            $message .= " {$skipped} member" . ($skipped !== 1 ? 's' : '') . ' skipped — see the list below.';
        }
        return $message;
    }

    /**
     * The activity-log line for a scan.
     *
     * @param array{synced: int, skipped: list<array{email: string, reason: string}>} $result
     */
    private static function scanActivityMessage(array $result, int $listingId): string
    {
        $message = "Scanned {$result['synced']} member URLs for listing #{$listingId}";
        $skipped = count($result['skipped']);
        return $skipped > 0 ? "{$message} ({$skipped} skipped)" : $message;
    }

    /**
     * The JSON the per-row Scan and Scan All buttons get back. `synced` stays an int,
     * as the row handler reads it.
     *
     * @param array{synced: int, skipped: list<array{email: string, reason: string}>} $result
     * @param array<string, int> $stats
     * @return array{synced: int, listing_id: int, listing_name: string, stats: array<string, int>, skipped: int, skipped_members: list<array{email: string, reason: string}>}
     */
    private static function scanAjaxPayload(array $result, int $listingId, string $listingName, array $stats): array
    {
        $summary = self::scanSkipSummary($result);
        return [
            'synced'          => $result['synced'],
            'listing_id'      => $listingId,
            'listing_name'    => $listingName,
            'stats'           => $stats,
            'skipped'         => $summary['count'],
            'skipped_members' => $summary['members'],
        ];
    }

    // -----------------------------------------------------------------------
    // AJAX — check a single member URL
    // -----------------------------------------------------------------------

    /**
     * Checks the URL stored in a single lstr_member_link_checks row and updates its status.
     *
     * Performs a live HTTP check via LinkChecker::check() and stores the result.
     * Returns JSON with the new link_status, http_code, redirect_url, and a
     * checked_at timestamp. Returns 503 if the cURL extension is not available.
     */
    public function checkMember(Request $request): Response
    {
        if (!$this->validCsrf($request)) {
            return Response::json(['error' => 'Invalid CSRF token'], 403);
        }
        if (!function_exists('curl_init')) {
            return Response::json(['error' => 'The link checker requires the PHP cURL extension. Enable cURL on your server and try again.'], 503);
        }

        $id     = (int) ($request->post('id') ?? 0);
        $db     = $this->app->getDatabase();
        $repo   = new MemberLinkCheckRepo($db, $this->app->getConfig());
        $member = $repo->getById($id);

        if ($member === null) {
            return Response::json(['error' => 'Not found'], 404);
        }

        // No URL means nothing to check — LinkChecker::check('') would
        // otherwise misreport this as a dead link. syncFromListing() already
        // stamped these rows 'no_url' up front, so there's nothing to update.
        if ($member->member_url === '') {
            return Response::json([
                'link_status'     => 'no_url',
                'http_code'       => 0,
                'redirect_url'    => null,
                'content_flags'   => null,
                'backlink_status' => (string) ($member->backlink_status ?? 'unchecked'),
                'checked_at'      => $member->link_checked_at !== null ? date($this->dateFormat(), strtotime((string) $member->link_checked_at)) : null,
            ]);
        }

        $result = LinkChecker::check($member->member_url);
        $repo->updateLinkStatus($id, $result['status'], $result['redirect_url']);

        $listingUrl     = '';
        $backlinkStatus = 'unchecked';
        if ($result['status'] !== 'dead' && $member->member_url !== '') {
            $listing    = (new ListingRepo($db, $this->app->getConfig()))->getById((int) $member->listing_id);
            $listingUrl = $listing !== null ? (string) $listing->url : '';
        }
        if ($listingUrl !== '') {
            $backlinkStatus = LinkChecker::checkReciprocalDeep($member->member_url, $listingUrl);
        }
        $repo->updateBacklinkStatus($id, $backlinkStatus);

        return Response::json([
            'link_status'     => $result['status'],
            'http_code'       => $result['http_code'],
            'redirect_url'    => $result['redirect_url'],
            'content_flags'   => $result['content_flags'],
            'backlink_status' => $backlinkStatus,
            'checked_at'      => date($this->dateFormat()),
        ]);
    }

    // -----------------------------------------------------------------------
    // Apply stored redirect URL to a member record
    // -----------------------------------------------------------------------

    /**
     * Applies the stored redirect URL to both the member link check row and the actual member record.
     *
     * Looks up the listing to obtain its dbprefix, then calls
     * MemberLinkCheckRepo::applyRedirectUrl(), which writes the new URL into both
     * lstr_member_link_checks and the member's row in the per-listing member table.
     * Resets link_status to 'unchecked' so the admin can re-verify the new URL.
     * Logs the change. Returns a flash error if the record is not in redirect state.
     */
    public function applyRedirectMember(Request $request): Response
    {
        if (!$this->validCsrf($request)) {
            $this->app->getSession()->set('lstr_flash_error', 'Invalid security token.');
            return $this->backToPage($request, '/admin/link-checker');
        }

        $id        = (int) ($request->post('id')         ?? 0);
        $listingId = (int) ($request->post('listing_id') ?? 0);

        if ($listingId <= 0) {
            $this->app->getSession()->set('lstr_flash_error', 'Listing not found.');
            return $this->backToPage($request, '/admin/link-checker');
        }

        $db      = $this->app->getDatabase();
        $config  = $this->app->getConfig();
        $listing = (new ListingRepo($db, $config))->getById($listingId);

        if ($listing === null) {
            $this->app->getSession()->set('lstr_flash_error', 'Listing not found.');
            return $this->backToPage($request, '/admin/link-checker');
        }

        if (!(new MemberRepo($db, $config))->hasTable($listing->dbprefix)) {
            $this->app->getSession()->set('lstr_flash_error', 'This listing has no member table, so the member\'s URL can\'t be changed. Nothing was changed.');
            return $this->backToPage($request, '/admin/link-checker?listing_id=' . $listingId);
        }

        if ($id <= 0 || !(new MemberLinkCheckRepo($db, $config))->applyRedirectUrl($id, $listing->dbprefix)) {
            $this->app->getSession()->set('lstr_flash_error', 'Could not update URL — record not found or not in redirect state.');
            return $this->backToPage($request, '/admin/link-checker?listing_id=' . $listingId);
        }

        $this->app->getSession()->set('lstr_flash_success', 'Member URL updated to redirect target and queued for re-check.');

        (new ActivityRepo($db))->log(
            (int) $this->app->getSession()->get('lstr_admin_id', 0) ?: null,
            'link-checker',
            "Applied redirect URL to member link check record #{$id}",
            $request->ip(),
        );

        return $this->backToPage($request, '/admin/link-checker?listing_id=' . $listingId);
    }

    // -----------------------------------------------------------------------
    // Reset all member link statuses for a listing
    // -----------------------------------------------------------------------

    /**
     * Resets the link_status and redirect_url on every lstr_member_link_checks row for a listing.
     *
     * Requires a positive listing_id POST field. Returns a flash error if none
     * is provided. Logs the action and redirects back to the member tab for
     * the same listing.
     */
    public function resetMembers(Request $request): Response
    {
        if (!$this->validCsrf($request)) {
            return $this->backToPage($request, '/admin/link-checker');
        }

        $listingId = (int) ($request->post('listing_id') ?? 0);
        if ($listingId <= 0) {
            $this->app->getSession()->set('lstr_flash_error', 'No listing selected.');
            return $this->backToPage($request, '/admin/link-checker');
        }

        $db = $this->app->getDatabase();
        (new MemberLinkCheckRepo($db, $this->app->getConfig()))->resetLinkStatus($listingId);

        $this->app->getSession()->set('lstr_flash_success', 'Member link statuses have been reset.');

        (new ActivityRepo($db))->log(
            (int) $this->app->getSession()->get('lstr_admin_id', 0) ?: null,
            'link-checker',
            "Reset member link statuses for listing #{$listingId}",
            $request->ip(),
        );

        return $this->backToPage($request, '/admin/link-checker?listing_id=' . $listingId);
    }

    // -----------------------------------------------------------------------
    // Reset all link statuses (affiliates + joined listings)
    // -----------------------------------------------------------------------

    /**
     * Resets link statuses across affiliates, joined listings, and all member check rows.
     *
     * Calls resetLinkStatus() on all three repos in sequence. Useful before a
     * full re-scan after a domain change. Logs a single combined activity entry
     * and sets a flash success message.
     */
    public function resetAll(Request $request): Response
    {
        if (!$this->validCsrf($request)) {
            return $this->backToPage($request, '/admin/link-checker', '/admin/link-checker/settings');
        }

        $db = $this->app->getDatabase();
        (new AffiliateRepo($db))->resetLinkStatus();
        (new JoinedListingRepo($db))->resetLinkStatus();
        (new MemberLinkCheckRepo($db, $this->app->getConfig()))->resetLinkStatusAll();

        $this->app->getSession()->set('lstr_flash_success', 'All link statuses have been reset.');

        (new ActivityRepo($db))->log(
            (int) $this->app->getSession()->get('lstr_admin_id', 0) ?: null,
            'link-checker',
            'Reset all affiliate, joined-listing, and member link statuses',
            $request->ip(),
        );

        return $this->backToPage($request, '/admin/link-checker', '/admin/link-checker/settings');
    }

    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

    /**
     * Returns the date format string from lstr_site_settings, defaulting to 'j M Y'.
     *
     * Used to format the checked_at timestamp in AJAX responses so it matches
     * the date style the admin sees elsewhere in the panel.
     */
    private function dateFormat(): string
    {
        try {
            return (new SiteSettingsRepo($this->app->getDatabase()))->get('date_format', 'j M Y') ?? 'j M Y';
        } catch (\Throwable) {
            return 'j M Y';
        }
    }

    /**
     * Validates the _csrf POST field against the current session token.
     *
     * Returns true when the token is present and matches; false otherwise.
     * Callers gate their POST handlers on this return value rather than
     * letting CsrfMiddleware throw, because the link-checker endpoints need
     * to return structured error responses (JSON or flash+redirect) rather
     * than a generic 403 page.
     */
    private function validCsrf(Request $request): bool
    {
        $token = (string) ($request->post('_csrf') ?? '');
        return $this->app->getCSRF()->validate($token);
    }

    /**
     * Back to the page an action was clicked on: the same tab, filters, sorting and
     * page, rather than wherever the action happens to be about (a member's own
     * listing, say).
     *
     * Each action form sends that page's query string as return_to (admin.js fills it
     * in from the address bar as the form goes, so a tab picked after the page loaded
     * counts). Only a query string is taken, and it always goes on $page, one of the
     * Link Checker's own pages, so return_to can't send anyone anywhere else. With no
     * usable return_to (an older form), it's $fallback, where the action used to go.
     */
    private function backToPage(Request $request, string $fallback, string $page = '/admin/link-checker'): Response
    {
        $query = $request->post('return_to');
        if (is_string($query) && self::isPageQuery($query)) {
            return Response::redirect($this->adminUrl($page . $query));
        }

        return Response::redirect($this->adminUrl($fallback));
    }

    /**
     * A Link Checker form whose security token was refused. CsrfMiddleware turns those
     * away before any action runs, so nothing changes; this sends the form back to the
     * page it was sent from (its return_to, as backToPage() takes it), saying why,
     * instead of a bare 403 page. Null for anything that isn't a Link Checker form,
     * which keeps the 403.
     */
    public static function turnedAway(Request $request, Application $app): ?Response
    {
        $path = $request->path();
        if ($path !== '/' && str_ends_with($path, '/')) {
            $path = rtrim($path, '/');   // as the Router has it
        }

        $page = self::FORM_PAGES[$path] ?? null;
        if ($page === null) {
            return null;
        }

        $query = $request->post('return_to');
        $query = is_string($query) && self::isPageQuery($query) ? $query : '';

        $app->getSession()->set('lstr_flash_error', 'That form had expired, so nothing was changed. Please try again.');

        return Response::redirect($app->getBaseUrl() . $page . $query);
    }

    /**
     * Whether $query is a page's query string as the address bar has it: empty, or a
     * "?" and then no more than 2,000 characters, none of them a control character or
     * a "#".
     */
    private static function isPageQuery(string $query): bool
    {
        return $query === ''
            || ($query[0] === '?' && strlen($query) <= 2000 && preg_match('/[\x00-\x1F\x7F#]/', $query) !== 1);
    }

    /**
     * The page's own query string for the return_to fields its action forms carry,
     * as the page was asked for. admin.js replaces it with the address bar's as each
     * form is sent.
     */
    private static function currentQuery(Request $request): string
    {
        $query = (string) parse_url($request->uri(), PHP_URL_QUERY);
        $query = $query !== '' ? '?' . $query : '';

        return self::isPageQuery($query) ? $query : '';
    }

    /**
     * Atomically writes an updated config array to config/app.php.
     *
     * Writes to a .tmp sidecar file first, then renames over the real file so
     * a partial write cannot corrupt the live config. Throws RuntimeException
     * if either the write or the rename fails.
     */
    private function writeConfig(array $config): void
    {
        $configPath = $this->app->getBasePath() . '/config/app.php';
        $tmpPath    = $configPath . '.tmp';

        $export  = "<?php\n\ndeclare(strict_types=1);\n\nreturn ";
        $export .= var_export($config, true);
        $export .= ";\n";

        $bytes = file_put_contents($tmpPath, $export, LOCK_EX);
        if ($bytes === false) {
            throw new \RuntimeException('Could not write temp config file: ' . $tmpPath);
        }

        if (!rename($tmpPath, $configPath)) {
            throw new \RuntimeException('Could not rename temp config to: ' . $configPath);
        }

        if (function_exists('opcache_invalidate')) {
            opcache_invalidate($configPath, true);
        }
    }

    // -----------------------------------------------------------------------
    // AJAX — check whether a member's site links back to the fanlisting (4.1+4.2)
    // -----------------------------------------------------------------------

    /**
     * Checks whether the member's website links back to the fanlisting.
     *
     * Uses LinkChecker::checkReciprocalDeep(), which first checks the member's
     * URL directly and, on a 'missing' result, probes up to three common sub-paths
     * (/fanlistings/, /affiliates/, /links/) before giving up.
     *
     * Requires POST fields: id (lstr_member_link_checks row), listing_url (the
     * fanlisting's public URL to search for in the member page body).
     */
    public function checkBacklinkMember(Request $request): Response
    {
        if (!$this->validCsrf($request)) {
            return Response::json(['error' => 'Invalid CSRF token'], 403);
        }
        if (!function_exists('curl_init')) {
            return Response::json(['error' => 'The link checker requires the PHP cURL extension. Enable cURL on your server and try again.'], 503);
        }

        $id         = (int) ($request->post('id') ?? 0);
        $listingUrl = trim((string) ($request->post('listing_url') ?? ''));

        $db     = $this->app->getDatabase();
        $repo   = new MemberLinkCheckRepo($db, $this->app->getConfig());
        $member = $repo->getById($id);

        if ($member === null) {
            return Response::json(['error' => 'Not found'], 404);
        }

        if ($member->member_url === '' || $listingUrl === '') {
            $repo->updateBacklinkStatus($id, 'unchecked');
            return Response::json([
                'backlink_status' => 'unchecked',
                'checked_at'      => date($this->dateFormat()),
            ]);
        }

        $status = LinkChecker::checkReciprocalDeep($member->member_url, $listingUrl);
        $repo->updateBacklinkStatus($id, $status);

        return Response::json([
            'backlink_status' => $status,
            'checked_at'      => date($this->dateFormat()),
        ]);
    }

    // -----------------------------------------------------------------------
    // AJAX — check whether the site owner is listed on a joined fanlisting (4.3)
    // -----------------------------------------------------------------------

    /**
     * Checks whether the site owner's name appears as a member on a joined fanlisting.
     *
     * Uses LinkChecker::checkOwnerListed(), which fetches the fanlisting's homepage,
     * discovers the members page (or probes common sub-paths), then searches the
     * visible text for the owner's name. Never reports 'not_found' when pagination
     * is detected. Total outbound requests are capped at 5.
     *
     * Requires POST fields: id (lstr_joined row), owner_name (name to search for).
     */
    public function checkListedJoined(Request $request): Response
    {
        if (!$this->validCsrf($request)) {
            return Response::json(['error' => 'Invalid CSRF token'], 403);
        }
        if (!function_exists('curl_init')) {
            return Response::json(['error' => 'The link checker requires the PHP cURL extension. Enable cURL on your server and try again.'], 503);
        }

        $id        = (int) ($request->post('id') ?? 0);
        $ownerName = trim((string) ($request->post('owner_name') ?? ''));

        $db   = $this->app->getDatabase();
        $repo = new JoinedListingRepo($db);
        $item = $repo->getById($id);

        if ($item === null) {
            return Response::json(['error' => 'Not found'], 404);
        }

        if ($item->url === '' || $ownerName === '') {
            $repo->updateListedStatus($id, 'unchecked', null);
            return Response::json([
                'listed_status' => 'unchecked',
                'members_url'   => null,
                'checked_at'    => date($this->dateFormat()),
            ]);
        }

        $result = LinkChecker::checkOwnerListed($item->url, $ownerName);
        $repo->updateListedStatus($id, $result['status'], $result['members_url']);

        return Response::json([
            'listed_status' => $result['status'],
            'members_url'   => $result['members_url'],
            'heuristic'     => $result['heuristic'],
            'checked_at'    => date($this->dateFormat()),
        ]);
    }

    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

    /**
     * Returns the URL to search for in affiliate pages when performing a
     * reciprocal-link check: the saved Reciprocal URL, or else the Website
     * Public URL (see ReciprocalUrl).
     */
    private function resolveReciprocalUrl(): string
    {
        return ReciprocalUrl::resolve($this->app->getConfig());
    }
}
