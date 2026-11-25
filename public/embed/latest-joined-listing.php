<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Embeddable latest joined listing widget. Renders the most recently joined
 listing (by date_joined) using the admin-editable Latest Joined Listing
 template from Collective Templates. No $luster_fanlisting_id is required.
 Outputs a harmless HTML comment when no active joined listings exist.

 $luster_latest_by = 'fanatically' (the Fanatically bridge's latest joined file
 sets it) picks the way Fanatically did instead: the approved, active joined
 listing with the highest Fanatically ID among one Fanatically site's imported
 joined listings. Which site: the Source ID in $luster_fanatically_source (the
 bridge passes its LUSTER_FN_SOURCE), or else the only Fanatically site Luster
 has. Joined listings added in Luster never count there.
*/

declare(strict_types=1);

use Luster\Repositories\JoinedListingRepo;
use Luster\Repositories\SiteSettingsRepo;
use Luster\Support\FanaticallyBridgeResolver;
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
// 2. Fetch the most recently joined active, approved listing (or, in
//    Fanatically's order, the one this site imported last that still is)
// ---------------------------------------------------------------------------

$_lusterRepo   = new JoinedListingRepo($_lusterApp->getDatabase());
$_lusterLatest = [];
$_lusterNone   = '<!-- Luster latest-joined-listing: no active joined listings found. -->';

if (($luster_latest_by ?? '') === 'fanatically') {
    $_lusterPdo    = $_lusterApp->getDatabase()->pdo();
    $_lusterSource = FanaticallyBridgeResolver::latestSource(
        $_lusterPdo,
        is_string($luster_fanatically_source ?? null) ? $luster_fanatically_source : '',
    );
    if ($_lusterSource === null) {
        $_lusterNone = '<!-- Luster latest-joined-listing: more than one Fanatically site is imported, so $luster_fanatically_source has to name this one. -->';
    } else {
        $_lusterIds    = FanaticallyBridgeResolver::latestCandidates($_lusterPdo, FanaticallyBridgeResolver::LATEST_JOINED, $_lusterSource);
        $_lusterShown  = $_lusterRepo->getLatestCandidates($_lusterIds);
        foreach ($_lusterIds as $_lusterId) {
            if (isset($_lusterShown[$_lusterId])) {
                $_lusterLatest = [$_lusterShown[$_lusterId]];
                break;
            }
        }
        $_lusterNone = '<!-- Luster latest-joined-listing: no active joined listing imported from this Fanatically site. -->';
    }
} else {
    $_lusterLatest = $_lusterRepo->getLatestJoined(1);
}

if (empty($_lusterLatest)) {
    $_lusterHtml = $_lusterNone;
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
