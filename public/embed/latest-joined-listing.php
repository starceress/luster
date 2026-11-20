<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Embeddable latest joined listing widget. Renders the most recently joined
 listing (by date_joined) using the admin-editable Latest Joined Listing
 template from Collective Templates. No $luster_fanlisting_id is required.
 Outputs a harmless HTML comment when no active joined listings exist.
*/

declare(strict_types=1);

use Luster\Repositories\JoinedListingRepo;
use Luster\Repositories\SiteSettingsRepo;
use Luster\Support\JoinedListingRowRenderer;

// ---------------------------------------------------------------------------
// 1. Bootstrap Luster
// ---------------------------------------------------------------------------

$_lusterRoot = dirname(__DIR__, 2);

if (!is_file($_lusterRoot . '/vendor/autoload.php') || !is_file($_lusterRoot . '/config/app.php')) {
    $_lusterHtml = '<!-- Luster embed error: Luster is not installed correctly. -->';
    if ($luster_return ?? false) {
        return $_lusterHtml;
    }
    echo $_lusterHtml;
    return;
}

defined('LUSTER_BASE') || define('LUSTER_BASE', $_lusterRoot);

/** @var \Luster\Core\Application $_lusterApp */
$_lusterApp = require $_lusterRoot . '/bootstrap.php';
$luster_attribution = \Luster\Core\View::attribution();

// ---------------------------------------------------------------------------
// 2. Fetch the most recently joined active, approved listing
// ---------------------------------------------------------------------------

$_lusterRepo   = new JoinedListingRepo($_lusterApp->getDatabase());
$_lusterLatest = $_lusterRepo->getLatestJoined(1);

if (empty($_lusterLatest)) {
    $_lusterHtml = '<!-- Luster latest-joined-listing: no active joined listings found. -->';
    if ($luster_return ?? false) {
        return $_lusterHtml;
    }
    echo $_lusterHtml;
    return;
}

$_lusterListing = $_lusterLatest[0];

// ---------------------------------------------------------------------------
// 3. Load latest joined listing template from DB
// ---------------------------------------------------------------------------

$_lusterSiteRepo = new SiteSettingsRepo($_lusterApp->getDatabase());
$_lusterTemplate = $_lusterSiteRepo->get('latest_joined_listing_template')
    ?? SiteSettingsRepo::collectiveDefaults()['latest_joined_listing_template'];
if (trim($_lusterTemplate) === '') {
    $_lusterTemplate = SiteSettingsRepo::collectiveDefaults()['latest_joined_listing_template'];
}

$_lusterTemplate = str_replace('{site_name}', htmlspecialchars((string) $_lusterApp->getConfig()->get('site_name', 'Collective'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), $_lusterTemplate);

// "?luster_img=joined" instead of a direct uploads URL — keeps the real
// Luster install path out of every <img src>. Requires the host page to have
// the serveUploadedImage() guard next to the existing serveCss() one (see
// Luster\Core\View::serveUploadedImage() docblock).
$_lusterUploadsUrl = '?luster_img=joined';

$_lusterHtml = JoinedListingRowRenderer::renderTemplate($_lusterTemplate, [$_lusterListing], $_lusterUploadsUrl, (string) ($luster_date_format ?? ''));

// ---------------------------------------------------------------------------
// 4. Return or echo
// ---------------------------------------------------------------------------

$_lusterHtml .= $luster_attribution;

// The check for due emails, when one is due (VisitorChecks): only ever on a page's
// finished HTML, once a page.
$_lusterHtml .= \Luster\Support\VisitorChecks::tag($_lusterApp);

if ($luster_return ?? false) {
    return $_lusterHtml;
}

echo $_lusterHtml;
