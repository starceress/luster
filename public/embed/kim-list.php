<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Embeddable KIM (Keep In Mind) List display. Has three modes: overview mode
 shows all fanlistings that have KIM sign-ups, with links to drill into each
 one; subject mode shows the approved KIM members for a single fanlisting;
 grouped mode ($luster_kim_group_by_subject = true, with no listing set) shows
 every listing's approved members under its name, as Fanatically's KIM page
 did, at most $luster_kim_group_limit (50) a listing with a "See all N" link
 past that, and $luster_kim_groups_per_page (25) listings a page. Supports
 configurable URLs for the sign-up form and list base, and pagination in
 subject and grouped mode. A saved template without {pagination} (or, in
 grouped mode, without the "See all" link) still gets Luster's, so nobody past
 the first page goes missing.

 $luster_kim_id_param names the address parameter a listing's links use (id
 when it isn't set, as always). A page that sets it also keeps its own address
 parameters in the list's page links. The compatibility bridges set it to
 kim_id, so an old page's own ?id= never picks a listing.

 While the KIM add-on is switched off (Disable on the Add-ons page), this
 prints nothing. The saved sign-ups stay put.
*/

declare(strict_types=1);

use Luster\Addons\Kim\KimFormLinks;
use Luster\Addons\Kim\KimGroupedList;
use Luster\Addons\Kim\KimGroups;
use Luster\Addons\Kim\KimMemberRepo;
use Luster\Addons\Kim\KimNav;
use Luster\Addons\Kim\KimPageLink;
use Luster\Core\Pagination;
use Luster\Core\TemplateEngine;
use Luster\Core\View;
use Luster\Repositories\ListingLifecycleRepo;
use Luster\Repositories\ListingRepo;
use Luster\Repositories\SiteSettingsRepo;

// ---------------------------------------------------------------------------
// 1. Bootstrap Luster
// ---------------------------------------------------------------------------

$_lusterRoot = dirname(__DIR__, 2);

if (!is_file($_lusterRoot . '/vendor/autoload.php') || !is_file($_lusterRoot . '/config/app.php')) {
    $_lusterHtml = '<p class="fl-errors">Luster embed error: Luster is not installed correctly.</p>';
    if ($luster_return ?? false) {
        return $_lusterHtml;
    }
    echo $_lusterHtml;
    return;
}

defined('LUSTER_BASE') || define('LUSTER_BASE', $_lusterRoot);

/** @var \Luster\Core\Application $_lusterApp */
$_lusterApp = require $_lusterRoot . '/bootstrap.php';

// Switched off: nothing on the page. Before the session starts, so a
// switched-off list doesn't start one either.
if (!$_lusterApp->isAddonInstalled('Kim')) {
    if ($luster_return ?? false) {
        return '';
    }
    return;
}

$luster_attribution = \Luster\Core\View::attribution();
$_lusterSessionError = View::startEmbedSession($_lusterApp->getSession());
if ($_lusterSessionError !== null) {
    if ($luster_return ?? false) {
        return $_lusterSessionError;
    }
    echo $_lusterSessionError;
    return;
}

// ---------------------------------------------------------------------------
// 2. Resolve mode + override variables
// ---------------------------------------------------------------------------

$_lusterSubjectId       = (int) ($luster_kim_subject_id ?? 0);
$_lusterOnlyWithSignups = (bool) ($luster_kim_only_with_signups ?? true);
$_lusterGrouped         = $_lusterSubjectId <= 0 && (bool) ($luster_kim_group_by_subject ?? false);
$_lusterPerPage         = isset($luster_per_page) ? max(1, (int) $luster_per_page) : 25;
$_lusterGroupLimit      = isset($luster_kim_group_limit) ? max(1, (int) $luster_kim_group_limit) : 50;
$_lusterGroupsPerPage   = isset($luster_kim_groups_per_page) ? max(1, (int) $luster_kim_groups_per_page) : 25;
$_lusterPage            = max(1, (int) ($_GET['page'] ?? 1));
$_lusterListBaseOverride = isset($luster_kim_list_base) && (string) $luster_kim_list_base !== ''
    ? (string) $luster_kim_list_base
    : null;

// The address parameter a listing's links use. Only a plain name, since it goes in every link.
$_lusterIdParam = isset($luster_kim_id_param) && preg_match('/^[A-Za-z][A-Za-z0-9_]*$/', (string) $luster_kim_id_param) === 1
    ? (string) $luster_kim_id_param
    : 'id';

// Where this page's own page links start: the address without its query, as on
// Luster's own pages, or the whole address, its own parameters kept, once the page
// names the parameter (the bridges). Pagination only adds or replaces "page".
$_lusterPageBase = isset($luster_kim_id_param)
    ? KimPageLink::thisPage((string) ($_SERVER['REQUEST_URI'] ?? ''))
    : (strtok($_SERVER['REQUEST_URI'] ?? '', '?') ?: '/');

// ---------------------------------------------------------------------------
// 3. Resolve KIM page URLs (signup link; fallback to site-settings values)
// ---------------------------------------------------------------------------

$_lusterSiteSettings = new SiteSettingsRepo($_lusterApp->getDatabase());
$_lusterKimMemberTemplate = $_lusterSiteSettings->get('kim_member_template');
$_lusterKimUrls      = $_lusterSiteSettings->getMany([
    'kim_url_signup', 'kim_url_update', 'kim_url_reset', 'kim_url_list',
]);

$_lusterKimConfig  = $_lusterApp->getConfig();
$_lusterKimSiteUrl = ((string) $_lusterKimConfig->get('site_url', '')) ?: (string) $_lusterKimConfig->get('app_url', '');

// Every KIM page's address, one rule for all of them (KimNav); this page is the list,
// so the menu's View List is this page's own list (below).
$_lusterKimNavUrls = KimNav::urls($_lusterKimUrls, $_lusterKimSiteUrl, [
    'signup' => $luster_kim_signup_url ?? null,
    'update' => $luster_kim_update_url ?? null,
    'reset'  => $luster_kim_reset_url ?? null,
]);
$_lusterLinkSignup = $_lusterKimNavUrls['signup'];
$_lusterListBase   = $_lusterListBaseOverride ?? KimPageLink::to($_lusterKimUrls['kim_url_list'] ?? null, $_lusterKimSiteUrl, KimNav::DEFAULT_PAGES['list']);

// A listing's own list ("See all", the overview's links), and the whole list (the KIM
// menu's View List), which leaves the listing (and the page number) out.
$_lusterKimUrl  = static fn(int $listingId): string => $_lusterListBase !== null
    ? KimPageLink::withParams($_lusterListBase, [$_lusterIdParam => $listingId], ['page'])
    : '#';
$_lusterBackUrl = $_lusterListBase !== null ? KimPageLink::withParams($_lusterListBase, [], [$_lusterIdParam, 'page']) : null;
// The KIM menu: View List is the whole list (this page without a listing or a page
// number). On one listing's sign-ups it's still in bold, and a link back to the list.
$_lusterKimNavUrls['list'] = (string) ($_lusterBackUrl ?? '');
// $luster_kim_nav = false leaves the menu out.
$_lusterKimNavShown = ($luster_kim_nav ?? true) !== false;
$_lusterKimNav = $_lusterKimNavShown ? KimNav::html($_lusterKimNavUrls, 'list') : '';
$_lusterPaginationTemplate = (string) ($_lusterSiteSettings->get('collective_pagination_template') ?? '');

// ---------------------------------------------------------------------------
// 4. Render the appropriate fragment
// ---------------------------------------------------------------------------

$_lusterKimRepo = new KimMemberRepo($_lusterApp->getDatabase());
$_lusterBaseUrl = $_lusterApp->getBaseUrl();

if ($_lusterSubjectId > 0) {
    // -----------------------------------------------------------------------
    // Subject mode — approved KIM members for one fanlisting
    // -----------------------------------------------------------------------
    $_lusterListingRepo = new ListingRepo($_lusterApp->getDatabase(), $_lusterApp->getConfig());
    $_lusterListing     = $_lusterListingRepo->getById($_lusterSubjectId);

    if ($_lusterListing === null) {
        $_lusterHtml = '<p class="fl-errors">Luster embed error: that fanlisting does not exist.</p>';
        if ($luster_return ?? false) {
            return $_lusterHtml;
        }
        echo $_lusterHtml;
        return;
    }

    $_lusterTotal   = $_lusterKimRepo->countApprovedByFanlisting($_lusterSubjectId);
    $_lusterPages   = max(1, (int) ceil($_lusterTotal / $_lusterPerPage));
    $_lusterMembers = $_lusterKimRepo->getApprovedByFanlistingPaged($_lusterSubjectId, $_lusterPage, $_lusterPerPage);

    $_lusterPagination = Pagination::render(
        $_lusterPage,
        $_lusterPages,
        $_lusterPageBase,
        $_lusterPaginationTemplate,
        [$_lusterIdParam => $_lusterSubjectId],
    );

    // Apply kim_member_template if set
    $_lusterKimMemberHtml = null;
    if ($_lusterKimMemberTemplate !== null && trim($_lusterKimMemberTemplate) !== '') {
        $_lusterKimMemberHtml = TemplateEngine::loop(
            $_lusterKimMemberTemplate,
            'kim_member',
            $_lusterMembers,
            static function (string $inner, object $member) use ($_lusterListing): string {
                return TemplateEngine::render(
                    $inner,
                    [
                        'kim_name'        => $member->name,
                        'kim_url'         => $member->url,
                        'listing_title'   => $_lusterListing->title,
                        'listing_subject' => $_lusterListing->subject,
                    ],
                    [],
                    [
                        'kim_url'    => $member->url !== '',
                        'no_kim_url' => $member->url === '',
                    ],
                );
            },
        );
    }

    // One listing's sign-ups are part of the list: View List is in bold, and a link back.
    $_lusterKimNav     = $_lusterKimNavShown ? KimNav::html($_lusterKimNavUrls, 'list', linkCurrent: true) : '';
    $_lusterSubjectTpl = $_lusterSiteSettings->get('collective_kim_list_subject_template') ?? '';
    if ($_lusterSubjectTpl !== '') {
        // The shell's own tokens first, before any sign-up's name is put in.
        $_lusterSubjectTpl = str_replace(
            ['{site_name}', KimFormLinks::NAV],
            [htmlspecialchars((string) $_lusterApp->getConfig()->get('site_name', 'Collective'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), $_lusterKimNav],
            $_lusterSubjectTpl,
        );
    }
    $_lusterSubjectTemplateHtml = null;
    if ($_lusterSubjectTpl !== '') {
        $_lusterHasMembers     = count($_lusterMembers) > 0;
        $_lusterKimOverviewUrl = $_lusterBackUrl ?? '';
        $_lusterKimSignupUrl   = $_lusterLinkSignup ?? '';

        // All four conditions are evaluated in a single pass, before the
        // loop splices in member names - member names come from the public
        // KIM sign-up form and could contain literal {if_x}/{/if_x} text
        // that would hijack a conditionals() pass run afterward.
        $_lusterTplOut = TemplateEngine::conditionals($_lusterSubjectTpl, [
            'has_kim_members'  => $_lusterHasMembers,
            'no_kim_members'   => !$_lusterHasMembers,
            'kim_overview_url' => $_lusterKimOverviewUrl !== '',
            'kim_signup_url'   => $_lusterKimSignupUrl !== '',
            // Whether the listing has a subject, and a title (Fanatically's {if_subject}, {if_fanlisting}).
            'listing_subject'  => $_lusterListing->subject !== '',
            'listing_title'    => $_lusterListing->title !== '',
        ]);
        $_lusterTplOut = TemplateEngine::loop(
            $_lusterTplOut,
            'kim_member',
            $_lusterMembers,
            static function (string $inner, object $member): string {
                return TemplateEngine::render(
                    $inner,
                    ['member_name' => $member->name, 'member_url' => $member->url],
                    [],
                    ['member_url' => $member->url !== '', 'no_member_url' => $member->url === ''],
                );
            },
        );
        $_lusterSubjectTemplateHtml = TemplateEngine::tokens(
            $_lusterTplOut,
            [
                'listing_title'            => $_lusterListing->title,
                'listing_subject'          => $_lusterListing->subject,
                'listing_subject_or_title' => $_lusterListing->subjectOrTitle(),
                'listing_url'              => $_lusterListing->url,
                'kim_overview_url' => $_lusterKimOverviewUrl,
                'kim_signup_url'   => $_lusterKimSignupUrl,
            ],
            ['pagination' => $_lusterPagination],
        );
        // A template without {pagination} (the built-in one included) still gets Luster's,
        // inside the same fl-embed box, so everyone past the first page stays reachable.
        if (!str_contains($_lusterSubjectTpl, '{pagination}') && $_lusterPagination !== '') {
            $_lusterSubjectTemplateHtml .= '<div class="fl-pagination-wrap">' . $_lusterPagination . '</div>';
        }
    }

    $_lusterHtml = $_lusterApp->getView()->render('default/addons/kim/subject.php', [
        'listing'                  => $_lusterListing,
        'members'                  => $_lusterMembers,
        'base_url'                 => $_lusterBaseUrl,
        'theme_path'               => $_lusterBaseUrl . '/assets/default/',
        'link_list'                => $_lusterBackUrl,
        'link_signup'              => $_lusterLinkSignup,
        'kim_nav'                  => $_lusterKimNav,
        'kim_member_template_html' => $_lusterKimMemberHtml,
        'subject_template_html'    => $_lusterSubjectTemplateHtml,
        'pagination'               => $_lusterPagination,
        'page'                     => $_lusterPage,
        'pages'                    => $_lusterPages,
        'total'                    => $_lusterTotal,
    ]);
} elseif ($_lusterGrouped) {
    // -----------------------------------------------------------------------
    // Grouped mode — every listing's approved KIM members under its name
    // -----------------------------------------------------------------------
    $_lusterAllGroups = (new KimGroups(
        new ListingRepo($_lusterApp->getDatabase(), $_lusterApp->getConfig()),
        new ListingLifecycleRepo($_lusterApp->getDatabase()),
        $_lusterKimRepo,
    ))->all();
    $_lusterGroupPages = max(1, (int) ceil(count($_lusterAllGroups) / $_lusterGroupsPerPage));

    $_lusterGroups = [];
    foreach (array_slice($_lusterAllGroups, ($_lusterPage - 1) * $_lusterGroupsPerPage, $_lusterGroupsPerPage) as $_lusterGroup) {
        $_fl = $_lusterGroup['listing'];
        $_lusterGroups[] = [
            'title'            => $_fl->title,
            'subject'          => $_fl->subject,
            'subject_or_title' => $_fl->subjectOrTitle(),
            'url'              => $_fl->url,
            'count'            => $_lusterGroup['count'],
            'more_url'         => $_lusterGroup['count'] > $_lusterGroupLimit && $_lusterListBase !== null ? $_lusterKimUrl($_fl->id) : '',
            // One bounded read a group on the page: never more than it shows.
            'members'          => $_lusterKimRepo->getApprovedByFanlistingPaged($_fl->id, 1, $_lusterGroupLimit),
        ];
    }

    $_lusterGroupedTpl = (string) ($_lusterSiteSettings->get('collective_kim_list_grouped_template') ?? '');
    $_lusterGroupedTpl = $_lusterGroupedTpl !== '' ? $_lusterGroupedTpl : SiteSettingsRepo::defaultCollectiveKimListGroupedTemplate();
    $_lusterHtml       = '<div class="fl-embed fl-embed--kim-list">' . KimGroupedList::render(
        // The menu goes in first, before any listing's or sign-up's words are put in.
        str_replace(KimFormLinks::NAV, $_lusterKimNav, $_lusterGroupedTpl),
        $_lusterGroups,
        Pagination::render($_lusterPage, $_lusterGroupPages, $_lusterPageBase, $_lusterPaginationTemplate),
        (string) $_lusterApp->getConfig()->get('site_name', 'Collective'),
    ) . '</div>';
} else {
    // -----------------------------------------------------------------------
    // Overview mode — all (or only active) fanlistings with KIM interest counts
    // -----------------------------------------------------------------------
    $_lusterListingRepo = new ListingRepo($_lusterApp->getDatabase(), $_lusterApp->getConfig());

    $_lusterFanlistings   = array_filter(
        $_lusterListingRepo->getAll(),
        static fn($fl) => !$fl->trouble,
    );
    $_lusterApprovedCounts = $_lusterKimRepo->getApprovedCountsAll();

    $_lusterFanlistingsWithCounts = [];
    foreach ($_lusterFanlistings as $_fl) {
        $_lusterCount = $_lusterApprovedCounts[$_fl->id] ?? 0;
        if ($_lusterOnlyWithSignups && $_lusterCount === 0) {
            continue;
        }
        $_lusterFanlistingsWithCounts[] = [
            'listing' => $_fl,
            'count'   => $_lusterCount,
            'kim_url' => $_lusterKimUrl($_fl->id),
        ];
    }

    $_lusterOverviewTpl = $_lusterSiteSettings->get('collective_kim_list_overview_template') ?? '';
    if ($_lusterOverviewTpl !== '') {
        // The shell's own tokens first, before any listing's words are put in.
        $_lusterOverviewTpl = str_replace(
            ['{site_name}', KimFormLinks::NAV],
            [htmlspecialchars((string) $_lusterApp->getConfig()->get('site_name', 'Collective'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), $_lusterKimNav],
            $_lusterOverviewTpl,
        );
    }
    $_lusterOverviewTemplateHtml = null;
    if ($_lusterOverviewTpl !== '') {
        $_lusterHasListings = count($_lusterFanlistingsWithCounts) > 0;
        $_lusterTplOut = TemplateEngine::conditionals($_lusterOverviewTpl, [
            'has_listings' => $_lusterHasListings,
            'no_listings'  => !$_lusterHasListings,
        ]);
        $_lusterOverviewTemplateHtml = TemplateEngine::loop(
            $_lusterTplOut,
            'kim_listing',
            array_values($_lusterFanlistingsWithCounts),
            static function (string $inner, mixed $entry): string {
                $fl    = $entry['listing'];
                $count = (int) $entry['count'];
                return TemplateEngine::render($inner, [
                    'listing_title'     => $fl->title,
                    'listing_subject'   => $fl->subject,
                    'listing_url'       => $fl->url,
                    'listing_kim_url'   => $entry['kim_url'],
                    'listing_kim_count' => (string) $count,
                ]);
            },
        );
    }

    $_lusterHtml = $_lusterApp->getView()->render('default/addons/kim/list.php', [
        'fanlistings_with_counts' => $_lusterFanlistingsWithCounts,
        'base_url'                => $_lusterBaseUrl,
        'theme_path'              => $_lusterBaseUrl . '/assets/default/',
        'link_signup'             => $_lusterLinkSignup,
        'link_list_base'          => $_lusterListBase,
        'kim_nav'                 => $_lusterKimNav,
        'overview_template_html'  => $_lusterOverviewTemplateHtml,
    ]);
}


$_lusterHtml .= $luster_attribution;

// The check for due emails, when one is due (VisitorChecks): only ever on a page's
// finished HTML, once a page.
$_lusterHtml .= \Luster\Support\VisitorChecks::tag($_lusterApp);

if ($luster_return ?? false) {
    return $_lusterHtml;
}

echo $_lusterHtml;
