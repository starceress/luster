<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Embeddable per-fanlisting newsfeed. Renders news entries for a single
 fanlisting with pagination, using the admin-editable news template. Each
 entry can optionally show category tags.

 While the News Feed add-on is switched off (Disable on the Add-ons page),
 this prints nothing. The saved news stays put.
*/

declare(strict_types=1);

use Luster\Addons\Newsfeed\NewsfeedAuthor;
use Luster\Addons\Newsfeed\NewsfeedRepo;
use Luster\Core\Pagination;
use Luster\Core\TemplateEngine;
use Luster\Repositories\AdminUserRepo;
use Luster\Repositories\ListingRepo;
use Luster\Repositories\ListingSettingsRepo;
use Luster\Repositories\SiteSettingsRepo;
use Luster\Support\ListingTemplateResolver;
use Luster\Support\NewsfeedBodySanitizer;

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

// Switched off: nothing on the page.
if (!$_lusterApp->isAddonInstalled('Newsfeed')) {
    if ($luster_return ?? false) {
        return '';
    }
    return;
}

// ---------------------------------------------------------------------------
// 2. Validate required parameter
// ---------------------------------------------------------------------------

$_lusterFid = isset($luster_fanlisting_id) ? (int) $luster_fanlisting_id : 0;

if ($_lusterFid <= 0) {
    $_lusterHtml = '<p class="fl-errors">Luster embed error: $luster_fanlisting_id is required.</p>';
    if ($luster_return ?? false) {
        return $_lusterHtml;
    }
    echo $_lusterHtml;
    return;
}

// ---------------------------------------------------------------------------
// 3. Load listing
// ---------------------------------------------------------------------------

$_lusterDb          = $_lusterApp->getDatabase();
$_lusterConfig      = $_lusterApp->getConfig();
$_lusterListingRepo = new ListingRepo($_lusterDb, $_lusterConfig);
$_lusterListing     = $_lusterListingRepo->getById($_lusterFid);

if ($_lusterListing === null) {
    $_lusterHtml = '<p class="fl-errors">Luster embed error: Listing not found.</p>';
    if ($luster_return ?? false) {
        return $_lusterHtml;
    }
    echo $_lusterHtml;
    return;
}

// ---------------------------------------------------------------------------
// 4. Resolve optional parameters
// ---------------------------------------------------------------------------

// Fixed default (20), not the admin panel's own `per_page` config value —
// that key controls admin list-view pagination and is unrelated to the
// public site (see public/embed/members.php for the same reasoning).
$_lusterPerPage  = isset($luster_per_page)  ? max(1, (int) $luster_per_page)  : 20;
$_lusterShowCats = isset($luster_show_cats) ? (bool) $luster_show_cats : true;
$_lusterPage     = max(1, (int) ($_GET['page'] ?? 1));
$_lusterCat      = trim((string) ($_GET['cat'] ?? ''));

// ---------------------------------------------------------------------------
// 5. Load newsfeed entries
// ---------------------------------------------------------------------------

try {
    $_lusterNewsfeedRepo = new NewsfeedRepo($_lusterDb);
    if ($_lusterCat !== '') {
        $_lusterUpdates = $_lusterNewsfeedRepo->getForFanlistingByCategory($_lusterFid, $_lusterCat, $_lusterPage, $_lusterPerPage);
        $_lusterTotal   = $_lusterNewsfeedRepo->countForFanlistingByCategory($_lusterFid, $_lusterCat);
    } else {
        $_lusterUpdates = $_lusterNewsfeedRepo->getForFanlisting($_lusterFid, $_lusterPage, $_lusterPerPage);
        $_lusterTotal   = $_lusterNewsfeedRepo->countForFanlisting($_lusterFid);
    }
    $_lusterPages = max(1, (int) ceil($_lusterTotal / $_lusterPerPage));
} catch (\Throwable $_lusterEx) {
    // Newsfeed add-on not installed or table missing — return empty output silently.
    if ($luster_return ?? false) {
        return '';
    }
    return;
}

// ---------------------------------------------------------------------------
// 6. Build feed URL and pagination
// ---------------------------------------------------------------------------

$_lusterFeedUrl = strtok($_SERVER['REQUEST_URI'] ?? '', '?') ?: '/';

$_lusterSettingsRepo       = new ListingSettingsRepo($_lusterDb);
$_lusterPaginationTemplate = $_lusterSettingsRepo->getPaginationTemplate($_lusterFid) ?? '';
$_lusterPagination         = Pagination::render(
    $_lusterPage, $_lusterPages, $_lusterFeedUrl, $_lusterPaginationTemplate,
    $_lusterCat !== '' ? ['cat' => $_lusterCat] : [],
);

// ---------------------------------------------------------------------------
// 6b. Apply newsfeed_template (if set) via TemplateEngine
// ---------------------------------------------------------------------------

$_lusterNewsfeedTemplateHtml = null;
$_lusterGlobalTpls          = (new SiteSettingsRepo($_lusterDb))->getGlobalTemplates();
$_lusterUpdResolved         = ListingTemplateResolver::resolve(
    $_lusterSettingsRepo->getNewsfeedTemplate($_lusterFid),
    $_lusterGlobalTpls['listing_default_newsfeed_template'] ?? null,
    ListingSettingsRepo::defaultNewsfeedTemplate(),
);
$_lusterNewsfeedTemplate = $_lusterUpdResolved['should_render_template'] ? $_lusterUpdResolved['value'] : null;

// A post saved under an admin's username shows that admin's display name
// (NewsfeedAuthor), in a saved template and in the built-in layout alike. The
// accounts are read once for the whole feed.
$_lusterAdmins    = (static function () use ($_lusterApp): array {
    try {
        return (new AdminUserRepo($_lusterApp->getDatabase()))->getAll();
    } catch (\Throwable) {
        return [];
    }
})();
$_lusterOwnerName = (string) $_lusterApp->getConfig()->get('owner_name', '');
$_lusterAuthors   = [];
foreach ($_lusterUpdates as $_lusterEntry) {
    $_lusterAuthors[$_lusterEntry->id] = NewsfeedAuthor::shown((string) ($_lusterEntry->author ?? ''), $_lusterAdmins, $_lusterOwnerName);
}

if ($_lusterNewsfeedTemplate !== null) {
    $_lusterNewsfeedTemplate = str_replace('{site_name}', htmlspecialchars((string) $_lusterApp->getConfig()->get('site_name', 'Collective'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), $_lusterNewsfeedTemplate);
    // Apply listing context tokens to the template SHELL before loop rendering
    // so that user-authored entry body text cannot accidentally match {listing_subject}.
    $tplForLoop = $_lusterFid !== null
        ? str_replace(
            ['{listing_title}', '{listing_subject}', '{listing_url}'],
            [
                htmlspecialchars((string) $_lusterListing->title,   ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
                htmlspecialchars((string) $_lusterListing->subject, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
                htmlspecialchars((string) $_lusterListing->url,     ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
            ],
            $_lusterNewsfeedTemplate,
        )
        : $_lusterNewsfeedTemplate;

    // Process page-level conditionals before the per-entry loop.
    $tplForLoop = TemplateEngine::conditionals($tplForLoop, [
        'newsfeed'    => count($_lusterUpdates) > 0,
        'no_newsfeed' => count($_lusterUpdates) === 0,
    ]);

    $_lusterNewsfeedTemplateHtml = TemplateEngine::loop(
        $tplForLoop,
        'newsfeed_entry',
        $_lusterUpdates,
        static function (string $inner, object $entry) use ($_lusterAdmins, $_lusterOwnerName): string {
            $author = NewsfeedAuthor::shown((string) ($entry->author ?? ''), $_lusterAdmins, $_lusterOwnerName);
            return TemplateEngine::render(
                $inner,
                [
                    'newsfeed_title'      => $entry->title,
                    'newsfeed_date'       => date('F j, Y', strtotime($entry->postedAt)),
                    'newsfeed_author'     => $author,
                    'newsfeed_categories' => implode(', ', $entry->categories()),
                ],
                [
                    'newsfeed_body_html' => NewsfeedBodySanitizer::toDisplayHtml($entry->body),
                ],
                [
                    'author'     => $author !== '',
                    'categories' => count($entry->categories()) > 0,
                ],
            );
        },
    );
}

// ---------------------------------------------------------------------------
// 7. Render fragment
// ---------------------------------------------------------------------------

$_lusterHtml = $_lusterApp->getView()->renderFragment('addons/newsfeed/feed.php', [
    'updates'               => $_lusterUpdates,
    'authors'               => $_lusterAuthors,
    'total'                 => $_lusterTotal,
    'page'                  => $_lusterPage,
    'pages'                 => $_lusterPages,
    'is_collective'         => false,
    'show_cats'             => $_lusterShowCats,
    'owner_name'            => (string) ($_lusterConfig->get('owner_name', '')),
    'active_cat'            => $_lusterCat,
    'feed_url'              => $_lusterFeedUrl,
    'pagination'            => $_lusterPagination,
    'newsfeed_template_html' => $_lusterNewsfeedTemplateHtml,
    'base_url'              => $_lusterApp->getBaseUrl(),
    'theme_path'            => $_lusterApp->getBaseUrl() . '/assets/default/',
]);


// The check for due emails, when one is due (VisitorChecks): only ever on a page's
// finished HTML, once a page.
$_lusterHtml .= \Luster\Support\VisitorChecks::tag($_lusterApp);

if ($luster_return ?? false) {
    return $_lusterHtml;
}

echo $_lusterHtml;
